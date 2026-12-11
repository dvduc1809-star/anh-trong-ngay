<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Catalog;
use App\Clock;
use App\Coupons;
use App\Csrf;
use App\Db;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Imposition;
use App\Settings;

/** Trang quản lý danh mục sản phẩm, giá theo bậc (SPEC 1, 13.4) và mã giảm giá (SPEC 1.6, 13.5). Chỉ chủ tiệm. */
final class AdminCatalog
{
    /** @param list<string> $errors */
    private static function money(string $raw, string $label, array &$errors): ?int
    {
        $d = preg_replace('/[.,\s₫đ]/u', '', trim($raw)) ?? '';
        if ($d === '' || !ctype_digit($d) || strlen($d) > 9) {
            $errors[] = $label . ': số tiền không hợp lệ (' . $raw . ').';
            return null;
        }
        return (int) $d;
    }

    /** Tên theo 5 ngôn ngữ từ form: names[vi], names[en]… Thiếu tiếng Việt thì dùng $fallback. */
    private static function names(mixed $in, string $fallback): string
    {
        $out = [];
        foreach (I18n::ALL_LANGS as $l) {
            $v = is_array($in) ? mb_substr(trim((string) ($in[$l] ?? '')), 0, 80) : '';
            if ($v !== '') {
                $out[$l] = $v;
            }
        }
        $out['vi'] ??= $fallback;
        return (string) json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /** Bậc giá dạng "20=4.500; 50=4.000" → [[20, 4500], [50, 4000]]. @param list<string> $errors */
    public static function parseTiers(string $raw, string $label, array &$errors): array
    {
        $out = [];
        foreach (preg_split('/[;\n]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(\d{1,4})\s*[=:→>-]+\s*([\d.,\s]+)\s*[đ₫]?$/u', $part, $m) || (int) $m[1] < 2) {
                $errors[] = $label . ': bậc giá "' . $part . '" sai dạng (vd 20=4.500; 50=4.000, số lượng từ 2 trở lên).';
                continue;
            }
            $price = self::money($m[2], $label, $errors);
            if ($price !== null) {
                $out[(int) $m[1]] = $price;
            }
        }
        if (count($out) > 10) {
            $errors[] = $label . ': tối đa 10 bậc giá.';
        }
        ksort($out);
        return array_map(null, array_keys($out), array_values($out));
    }

    public static function tiersText(array $tiers): string
    {
        return implode('; ', array_map(fn ($t) => $t['min'] . '=' . number_format((int) $t['price'], 0, ',', '.'), $tiers));
    }

    public static function products(): never
    {
        Auth::requireOwner();
        Admin::page('admin/products', [
            'title' => 'Sản phẩm & giá', 'nav' => 'products',
            'types' => Catalog::types(),
            'sizes' => Catalog::sizes(false, null),
            'media' => Catalog::media(false),
            'addons' => Catalog::addons(false),
            'defaultSize' => Catalog::defaultSizeId(),
            'imp' => Settings::imposition(),
            's' => Settings::all(),
        ]);
    }

    public static function saveProducts(): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $section = (string) ($_POST['section'] ?? '');
        $errors = [];
        switch ($section) {
            case 'types':
                foreach (Catalog::TYPES as $t) {
                    $on = ($_POST['type'][$t] ?? '') === '1';
                    if ($on && !in_array($t, Catalog::IMPLEMENTED, true)) {
                        $errors[] = 'Loại "' . $t . '" chưa có luồng đặt, chưa bật được.';
                        continue;
                    }
                    Db::run('UPDATE product_types SET enabled = ? WHERE code = ?', [$on ? 1 : 0, $t]);
                }
                break;

            case 'sizes':
                $updates = [];
                $tierUpdates = [];
                $mediaIds = array_map(fn ($m) => (int) $m['id'], Catalog::media(false));
                foreach ((array) ($_POST['size'] ?? []) as $sid => $row) {
                    $sid = (int) $sid;
                    $cur = Db::one('SELECT * FROM sizes WHERE id = ?', [$sid]);
                    if ($cur === null || !is_array($row)) {
                        continue;
                    }
                    $label = 'Khổ ' . $cur['name'];
                    $price = self::money((string) ($row['price'] ?? ''), $label, $errors);
                    $media = (int) ($row['media_id'] ?? 0);
                    if (!in_array($media, $mediaIds, true)) {
                        $errors[] = $label . ': chất liệu không hợp lệ.';
                        continue;
                    }
                    $tiers = self::parseTiers((string) ($row['tiers'] ?? ''), $label, $errors);
                    if ($price !== null) {
                        $updates[$sid] = [$price, !empty($row['enabled']) ? 1 : 0, (int) ($row['sort'] ?? 0), self::names($row['names'] ?? null, (string) $cur['name']), $media];
                        $tierUpdates[$sid] = $tiers;
                    }
                }
                $newName = mb_substr(trim((string) ($_POST['new_name'] ?? '')), 0, 40);
                $np = null;
                $newW = (int) ($_POST['new_w'] ?? 0);
                $newH = (int) ($_POST['new_h'] ?? 0);
                if ($newName !== '' || trim((string) ($_POST['new_price'] ?? '')) !== '') {
                    if ($newName === '' || $newW < 20 || $newH < 20 || max($newW, $newH) > 297 || min($newW, $newH) > 210) {
                        $errors[] = 'Khổ mới: cần tên và kích thước (mm) không lớn hơn A4 (210×297).';
                    }
                    $np = self::money((string) ($_POST['new_price'] ?? ''), 'Khổ mới', $errors);
                }
                $def = (int) ($_POST['default_size_id'] ?? 0);
                if (!$errors) {
                    Db::tx(function () use ($updates, $tierUpdates, $newName, $newW, $newH, $np, $def): void {
                        foreach ($updates as $sid => [$p, $en, $sort, $names, $media]) {
                            Db::run('UPDATE sizes SET price = ?, enabled = ?, sort = ?, names = ?, media_id = ? WHERE id = ?', [$p, $en, $sort, $names, $media, $sid]);
                            Db::run('DELETE FROM price_tiers WHERE size_id = ?', [$sid]);
                            foreach ($tierUpdates[$sid] as [$min, $tp]) {
                                Db::insert('price_tiers', ['size_id' => $sid, 'min_qty' => $min, 'price' => $tp]);
                            }
                        }
                        if ($newName !== '' && $np !== null) {
                            $sort = (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM sizes');
                            Db::insert('sizes', [
                                'product_type' => 'print', 'name' => $newName, 'names' => json_encode(['vi' => $newName], JSON_UNESCAPED_UNICODE),
                                'w_mm' => min($newW, $newH), 'h_mm' => max($newW, $newH), 'media_id' => 1, 'price' => $np, 'enabled' => 1, 'sort' => $sort,
                            ]);
                        }
                        if ($def > 0) {
                            Settings::set('default_size_id', (string) $def);
                        }
                    });
                    Catalog::flush();
                    if (!Catalog::sizes()) {
                        $errors[] = 'Cảnh báo: không còn khổ nào đang bật — khách sẽ không đặt được.';
                    }
                    foreach ($tierUpdates as $sid => $tiers) {
                        $base = $updates[$sid][0];
                        foreach ($tiers as [$min, $tp]) {
                            if ($tp > $base) {
                                $errors[] = 'Lưu ý: bậc ' . $min . ' tấm của khổ #' . $sid . ' đắt hơn giá cơ bản.';
                            }
                        }
                    }
                }
                break;

            case 'media':
                foreach ((array) ($_POST['media'] ?? []) as $mid => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 80);
                    $cost = self::money((string) ($row['cost'] ?? '0'), 'Chất liệu ' . $name, $errors);
                    $warn = max(0, (int) ($row['warn_at'] ?? 0));
                    if ($name === '') {
                        $errors[] = 'Tên chất liệu không được trống.';
                        continue;
                    }
                    if ($cost !== null) {
                        Db::run('UPDATE media SET name = ?, cost_per_sheet = ?, warn_at = ?, enabled = ? WHERE id = ?', [$name, $cost, $warn, !empty($row['enabled']) ? 1 : 0, (int) $mid]);
                    }
                }
                $newName = mb_substr(trim((string) ($_POST['new_media'] ?? '')), 0, 80);
                if ($newName !== '') {
                    $cost = self::money((string) ($_POST['new_media_cost'] ?? '0'), 'Chất liệu mới', $errors);
                    if ($cost !== null) {
                        $code = 'm' . substr(bin2hex(random_bytes(4)), 0, 7);
                        $sort = (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM media');
                        Db::insert('media', ['code' => $code, 'name' => $newName, 'cost_per_sheet' => $cost, 'enabled' => 1, 'sort' => $sort]);
                    }
                }
                break;

            case 'addons':
                $sizeIds = array_map(fn ($s) => (int) $s['id'], Catalog::sizes(false, null));
                foreach ((array) ($_POST['addon'] ?? []) as $aid => $row) {
                    $cur = Db::one('SELECT * FROM addons WHERE id = ?', [(int) $aid]);
                    if ($cur === null || !is_array($row)) {
                        continue;
                    }
                    $names = self::names($row['names'] ?? null, (string) $cur['code']);
                    $price = self::money((string) ($row['price'] ?? ''), 'Tuỳ chọn ' . Catalog::name($names, (string) $cur['code'], 'vi'), $errors);
                    $types = array_values(array_intersect(Catalog::TYPES, array_keys(array_filter((array) ($row['types'] ?? [])))));
                    $sizes = array_values(array_intersect($sizeIds, array_map('intval', array_keys(array_filter((array) ($row['sizes'] ?? []))))));
                    if ($price !== null) {
                        Db::run(
                            'UPDATE addons SET names = ?, price = ?, types = ?, size_ids = ?, enabled = ? WHERE id = ?',
                            [$names, $price, implode(',', $types), implode(',', $sizes), !empty($row['enabled']) ? 1 : 0, (int) $aid]
                        );
                        if ($cur['code'] === 'laminate') {
                            Settings::set('laminate_price', (string) $price);
                        }
                    }
                }
                $newName = mb_substr(trim((string) ($_POST['new_addon'] ?? '')), 0, 80);
                if ($newName !== '') {
                    $price = self::money((string) ($_POST['new_addon_price'] ?? ''), 'Tuỳ chọn mới', $errors);
                    if ($price !== null) {
                        $sort = (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM addons');
                        Db::insert('addons', [
                            'code' => 'a' . substr(bin2hex(random_bytes(4)), 0, 7), 'names' => json_encode(['vi' => $newName], JSON_UNESCAPED_UNICODE),
                            'price' => $price, 'types' => 'print', 'size_ids' => '', 'enabled' => 1, 'sort' => $sort,
                        ]);
                    }
                }
                break;

            default:
                throw new HttpException(400, 'bad_section');
        }
        Settings::flush();
        unset($user);
        Admin::flashMsg($errors ? implode(' ', $errors) : 'Đã lưu.', $errors ? 'err' : 'ok');
        Http::redirect('/admin/san-pham#' . $section);
    }

    public static function coupons(): never
    {
        Auth::requireOwner();
        $edit = isset($_GET['sua']) ? Db::one('SELECT * FROM coupons WHERE id = ?', [(int) $_GET['sua']]) : null;
        $rows = Db::all('SELECT * FROM coupons ORDER BY enabled DESC, id DESC');
        $used = [];
        foreach ($rows as $r) {
            $used[(int) $r['id']] = Coupons::usedCount((int) $r['id']);
        }
        Admin::page('admin/coupons', [
            'title' => 'Khuyến mãi', 'nav' => 'coupons', 'rows' => $rows, 'stats' => Coupons::stats(), 'used' => $used,
            'edit' => $edit, 'sizes' => Catalog::sizes(false, null), 'now' => Clock::now(),
        ]);
    }

    public static function saveCoupon(): never
    {
        Auth::requireOwner();
        Csrf::verify();
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'toggle' && $id > 0) {
            Db::run('UPDATE coupons SET enabled = 1 - enabled WHERE id = ?', [$id]);
            Admin::flashMsg('Đã đổi trạng thái mã.');
            Http::redirect('/admin/khuyen-mai');
        }
        $errors = [];
        $code = Coupons::normalize((string) ($_POST['code'] ?? ''));
        if (strlen($code) < 3) {
            $errors[] = 'Mã cần 3–32 ký tự (chữ không dấu, số, - hoặc _).';
        }
        $kind = (string) ($_POST['kind'] ?? '');
        if (!in_array($kind, Coupons::KINDS, true)) {
            $errors[] = 'Chọn kiểu giảm giá.';
        }
        $value = $kind === 'free_ship' ? 0 : (self::money((string) ($_POST['value'] ?? ''), 'Giá trị', $errors) ?? 0);
        if ($kind === 'percent' && ($value < 1 || $value > 100)) {
            $errors[] = 'Giảm theo % phải từ 1 đến 100.';
        }
        if ($kind === 'amount' && $value < 1) {
            $errors[] = 'Số tiền giảm phải lớn hơn 0.';
        }
        $maxDisc = self::money((string) ($_POST['max_discount'] ?? '0') ?: '0', 'Giảm tối đa', $errors) ?? 0;
        $minSub = self::money((string) ($_POST['min_subtotal'] ?? '0') ?: '0', 'Đơn tối thiểu', $errors) ?? 0;
        $dt = function (string $k) use (&$errors): ?string {
            $v = trim((string) ($_POST[$k] ?? ''));
            if ($v === '') {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $v) ?: \DateTimeImmutable::createFromFormat('Y-m-d', $v);
            if ($d === false) {
                $errors[] = 'Ngày giờ không hợp lệ: ' . $v;
                return null;
            }
            return strlen($v) === 10 ? $d->format('Y-m-d') . ($k === 'ends_at' ? ' 23:59:59' : ' 00:00:00') : $d->format('Y-m-d H:i:00');
        };
        $starts = $dt('starts_at');
        $ends = $dt('ends_at');
        if ($starts !== null && $ends !== null && $ends <= $starts) {
            $errors[] = 'Ngày kết thúc phải sau ngày bắt đầu.';
        }
        $types = array_values(array_intersect(Catalog::TYPES, array_keys(array_filter((array) ($_POST['types'] ?? [])))));
        $sizeIds = array_map(fn ($s) => (int) $s['id'], Catalog::sizes(false, null));
        $sizes = array_values(array_intersect($sizeIds, array_map('intval', array_keys(array_filter((array) ($_POST['sizes'] ?? []))))));
        $dup = Db::value('SELECT id FROM coupons WHERE code = ? AND id <> ?', [$code, $id]);
        if ($dup) {
            $errors[] = 'Mã ' . $code . ' đã có.';
        }
        if ($errors) {
            Admin::flashMsg(implode(' ', $errors), 'err');
            Http::redirect('/admin/khuyen-mai' . ($id ? '?sua=' . $id : '') . '#form');
        }
        $row = [
            'code' => $code, 'kind' => $kind, 'value' => $value, 'max_discount' => $maxDisc, 'min_subtotal' => $minSub,
            'types' => implode(',', $types), 'size_ids' => implode(',', $sizes), 'starts_at' => $starts, 'ends_at' => $ends,
            'max_uses' => max(0, (int) ($_POST['max_uses'] ?? 0)), 'max_per_phone' => max(0, (int) ($_POST['max_per_phone'] ?? 0)),
            'first_order_only' => !empty($_POST['first_order_only']) ? 1 : 0, 'enabled' => !empty($_POST['enabled']) ? 1 : 0,
            'note' => mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 200) ?: null,
        ];
        if ($id > 0) {
            $cols = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($row)));
            Db::run("UPDATE coupons SET $cols WHERE id = :id", $row + ['id' => $id]);
        } else {
            Db::insert('coupons', $row + ['created_at' => Clock::sql()]);
        }
        Admin::flashMsg('Đã lưu mã ' . $code . '.');
        Http::redirect('/admin/khuyen-mai');
    }

    /** Số tấm tối đa mỗi tờ A4 cho một khổ (hiện trong trang sản phẩm để chủ tiệm thấy khổ nào tốn giấy). */
    public static function perSheet(array $size): int
    {
        return Imposition::capacity((float) $size['w_mm'], (float) $size['h_mm'], Settings::imposition());
    }
}
