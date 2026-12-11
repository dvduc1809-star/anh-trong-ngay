<?php
declare(strict_types=1);

namespace App;

/**
 * Biên nhận thanh toán (SPEC 3.8): trang in được (views/receipt.php) và PDF tải về, theo ngôn ngữ của khách,
 * ghi rõ "Biên nhận, không phải hoá đơn GTGT" (kèm câu tiếng Việt khi khách dùng ngôn ngữ khác).
 * Chỉ có khi đơn đã nhận tiền (chuyển khoản hoặc tiền mặt).
 *
 * PDF: khổ A5 dọc, chữ được vẽ thành ảnh xám 200 dpi bằng TextRender (phông tự host đủ Việt/Nga/Trung/Hàn),
 * nhúng không nén mất dữ liệu (Flate). Dòng giống nhau (cùng khổ, tuỳ chọn, đơn giá) được gộp.
 */
final class Receipt
{
    public const DPI = 200;
    public const PAGE_W = 148.0;
    public const PAGE_H = 210.0;

    public static function available(array $o): bool
    {
        return (int) $o['paid_amount'] > 0 && $o['paid_at'] !== null;
    }

    public static function lang(array $o): string
    {
        $q = $_GET['lang'] ?? null;
        return I18n::valid(is_string($q) ? $q : null) ? (string) $q : (I18n::valid($o['lang'] ?? null) ? (string) $o['lang'] : 'vi');
    }

    /**
     * Nội dung biên nhận (dùng chung cho trang HTML và PDF).
     * @return array{lang:string, no:string, issued:string, shop:array<string,string>, customer:string, phone:string,
     *   method:string, rows:list<array{label:string, qty:int, unit:int, total:int}>, sums:list<array{0:string,1:string,2:bool}>}
     */
    public static function data(array $o, string $lang): array
    {
        $tr = fn (string $k, array $v = []) => I18n::t($k, $v, $lang);
        $addonRows = [];
        foreach (Catalog::addons(false) as $a) {
            $addonRows[(int) $a['id']] = $a;
        }
        $groups = [];
        foreach (Orders::items((int) $o['id']) as $it) {
            $size = Catalog::size((int) $it['size_id']);
            $label = $size ? Catalog::name($size, $lang) : (string) $it['size_name'];
            $names = [];
            foreach (Orders::itemAddons($it) as $ad) {
                $row = $addonRows[(int) ($ad['id'] ?? 0)] ?? null;
                $names[] = $row ? Catalog::name($row, $lang) : (string) ($ad['name'] ?? '');
            }
            if ($names) {
                $label .= ' · ' . implode(', ', $names);
            }
            $unit = (int) $it['unit_price'] + (int) $it['addons_price'];
            $key = $label . '|' . $unit;
            $groups[$key] ??= ['label' => $label, 'qty' => 0, 'unit' => $unit, 'total' => 0];
            $groups[$key]['qty'] += (int) $it['qty'];
            $groups[$key]['total'] += (int) $it['line_total'];
        }
        $sums = [[$tr('rc.subtotal'), I18n::vnd((int) $o['subtotal']), false]];
        if ((int) $o['discount'] > 0) {
            $sums[] = [$tr('rc.discount') . ($o['coupon_code'] ? ' · ' . $o['coupon_code'] : ''), I18n::vnd(-(int) $o['discount']), false];
        }
        if ($o['method'] === 'ship') {
            $sums[] = [$tr('rc.delivery') . ($o['zone_name'] ? ' · ' . Settings::zoneLabel($o['zone_id'] !== null ? (int) $o['zone_id'] : null, (string) $o['zone_name'], $lang) : ''), I18n::vnd((int) $o['ship_fee']), false];
            if ((int) $o['ship_discount'] > 0) {
                $sums[] = [$tr('rc.ship_discount'), I18n::vnd(-(int) $o['ship_discount']), false];
            }
        }
        $sums[] = [$tr('rc.total'), I18n::vnd((int) $o['total']), true];
        $sums[] = [$tr('rc.paid'), I18n::vnd((int) $o['paid_amount']), true];
        if ((int) $o['refunded_amount'] > 0) {
            $sums[] = [$tr('rc.refunded'), I18n::vnd(-(int) $o['refunded_amount']), false];
        }
        $due = Orders::amountDue($o);
        if ($due > 0) {
            $sums[] = [$tr('rc.due'), I18n::vnd($due), true];
        }
        $paidAt = new \DateTimeImmutable((string) $o['paid_at']);
        return [
            'lang' => $lang,
            'no' => Orders::displayCode((string) $o['code']),
            'issued' => I18n::dateTime($paidAt, $lang),
            'shop' => [
                'name' => Settings::get('shop_name'),
                'address' => Settings::get('shop_address'),
                'phone' => Settings::get('shop_phone'),
            ],
            'customer' => (string) $o['name'],
            'phone' => Phone::mask((string) $o['phone']),
            'method' => $tr(($o['pay_method'] ?? 'bank') === 'cash' ? 'rc.method_cash' : 'rc.method_bank'),
            'rows' => array_values($groups),
            'sums' => $sums,
        ];
    }

    /** Ghi PDF biên nhận, trả nội dung tệp. */
    public static function pdf(array $o, string $lang): string
    {
        if (!TextRender::available()) {
            throw new HttpException(503, 'fonts_missing');
        }
        @ini_set('memory_limit', '384M');
        $d = self::data($o, $lang);
        $pages = self::render($d);
        $tmp = tempnam(sys_get_temp_dir(), 'rcpt');
        $pdf = new Pdf((string) $tmp, I18n::t('rc.title', [], $lang) . ' ' . $d['no']);
        foreach ($pages as $i => $im) {
            $pdf->page(self::PAGE_W, self::PAGE_H);
            $pdf->grayZlib('p' . $i, imagesx($im), imagesy($im), (string) gzcompress(TextRender::grayBytes($im), 6), 0, 0, self::PAGE_W, self::PAGE_H);
            imagedestroy($im);
        }
        $pdf->close();
        $bytes = (string) file_get_contents((string) $tmp);
        @unlink((string) $tmp);
        return $bytes;
    }

    /**
     * Dựng các trang (ảnh GD) của biên nhận.
     * @return list<\GdImage>
     */
    public static function render(array $d): array
    {
        $k = self::DPI / 25.4; // điểm ảnh mỗi mm
        $W = (int) round(self::PAGE_W * $k);
        $H = (int) round(self::PAGE_H * $k);
        $mm = fn (float $v): int => (int) round($v * $k);
        $lang = $d['lang'];
        $tr = fn (string $key) => I18n::t($key, [], $lang);
        $pages = [];
        $im = null;
        $black = $gray = $rule = 0;
        $y = 0;
        $left = $mm(12);
        $right = $W - $mm(12);
        $newPage = function () use (&$im, &$pages, &$black, &$gray, &$rule, &$y, $W, $H, $mm): void {
            $im = imagecreatetruecolor($W, $H);
            imagefill($im, 0, 0, 0xFFFFFF);
            imageantialias($im, true);
            $black = imagecolorallocate($im, 20, 20, 24);
            $gray = imagecolorallocate($im, 100, 100, 110);
            $rule = imagecolorallocate($im, 190, 190, 198);
            $pages[] = $im;
            $y = $mm(14);
        };
        $newPage();
        $f = 3.2 * $k / 1.0; // cỡ chữ thân ~ 3,2 mm cao em (≈ 9 pt)
        $line = fn (float $sizeMm): int => $mm($sizeMm * 1.45);

        // Đầu trang: tiệm
        $y += $mm(5);
        TextRender::draw($im, $d['shop']['name'], $mm(5.2), $left, $y, $black, true);
        foreach (array_filter([$d['shop']['address'], $d['shop']['phone']]) as $s) {
            foreach (TextRender::wrap($s, $f, $right - $left) as $l) {
                $y += $line(3.2);
                TextRender::draw($im, $l, $f, $left, $y, $gray);
            }
        }
        $y += $mm(9);
        TextRender::draw($im, mb_strtoupper($tr('rc.title')), $mm(4.6), $left, $y, $black, true);
        $y += $mm(5.5);
        $notice = $tr('rc.not_vat') . ($lang !== 'vi' ? ' · ' . I18n::t('rc.not_vat', [], 'vi') : '');
        foreach (TextRender::wrap($notice, $mm(2.9), $right - $left, true) as $l) {
            TextRender::draw($im, $l, $mm(2.9), $left, $y, $black, true);
            $y += $line(2.9);
        }
        $y += $mm(3);
        imageline($im, $left, $y, $right, $y, $rule);
        $y += $mm(2);

        // Thông tin đơn
        $meta = [
            [$tr('rc.no'), $d['no']], [$tr('rc.issued'), $d['issued']], [$tr('rc.customer'), $d['customer']],
            [$tr('rc.phone'), $d['phone']], [$tr('rc.method'), $d['method']],
        ];
        $labelW = $mm(38);
        foreach ($meta as [$lab, $val]) {
            $y += $line(3.2);
            TextRender::draw($im, $lab, $f, $left, $y, $gray);
            $vals = TextRender::wrap($val, $f, $right - $left - $labelW);
            foreach ($vals as $i => $v) {
                if ($i > 0) {
                    $y += $line(3.2);
                }
                TextRender::draw($im, $v, $f, $left + $labelW, $y, $black);
            }
        }
        $y += $mm(4);

        // Bảng dòng
        $cQty = $right - $mm(52);
        $cUnit = $right - $mm(26);
        $header = function () use (&$im, &$y, &$gray, &$rule, $tr, $left, $right, $cQty, $cUnit, $mm, $f): void {
            $y += $mm(4);
            TextRender::draw($im, $tr('rc.item'), $f * 0.9, $left, $y, $gray);
            TextRender::draw($im, $tr('rc.qty'), $f * 0.9, $cQty, $y, $gray, false, 'R');
            TextRender::draw($im, $tr('rc.unit'), $f * 0.9, $cUnit, $y, $gray, false, 'R');
            TextRender::draw($im, $tr('rc.amount'), $f * 0.9, $right, $y, $gray, false, 'R');
            $y += $mm(2);
            imageline($im, $left, $y, $right, $y, $rule);
        };
        $header();
        $bottom = $H - $mm(18);
        foreach ($d['rows'] as $r) {
            $labelLines = TextRender::wrap($r['label'], $f, $cQty - $left - $mm(12));
            if ($y + $line(3.2) * count($labelLines) > $bottom) {
                $newPage();
                $header();
            }
            $y += $line(3.2);
            TextRender::draw($im, (string) $r['qty'], $f, $cQty, $y, $black, false, 'R');
            TextRender::draw($im, I18n::vnd($r['unit']), $f, $cUnit, $y, $black, false, 'R');
            TextRender::draw($im, I18n::vnd($r['total']), $f, $right, $y, $black, false, 'R');
            foreach ($labelLines as $i => $l) {
                if ($i > 0) {
                    $y += $line(3.2);
                }
                TextRender::draw($im, $l, $f, $left, $y, $black);
            }
        }
        $y += $mm(3);
        imageline($im, $left, $y, $right, $y, $rule);

        // Tổng
        if ($y + $line(3.4) * (count($d['sums']) + 3) > $bottom) {
            $newPage();
        }
        foreach ($d['sums'] as [$lab, $val, $strong]) {
            $y += $line(3.4);
            TextRender::draw($im, $lab, $f, $cQty - $mm(20), $y, $strong ? $black : $gray, $strong);
            TextRender::draw($im, $val, $f, $right, $y, $black, $strong, 'R');
        }
        $y += $mm(10);
        foreach (TextRender::wrap($tr('rc.thanks'), $f, $right - $left) as $l) {
            TextRender::draw($im, $l, $f, $left, $y, $gray);
            $y += $line(3.2);
        }
        // Số trang
        $n = count($pages);
        foreach ($pages as $i => $p) {
            TextRender::draw($p, $d['no'] . ' · ' . ($i + 1) . '/' . $n, $f * 0.8, $right, $H - $mm(8), $gray, false, 'R');
        }
        return $pages;
    }
}
