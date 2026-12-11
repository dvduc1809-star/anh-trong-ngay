<?php
declare(strict_types=1);

namespace App;

use ZipArchive;

/** Đóng gói tệp in của một đơn thành file zip, tên tệp ghi rõ khổ và số tấm; kèm PHIEU-IN.txt. */
final class PrintPack
{
    /** @return array{path:string, name:string, files:int} */
    public static function build(array $order, bool $copies = true): array
    {
        @set_time_limit(0);
        $items = array_values(array_filter(Orders::items((int) $order['id']), fn ($it) => (int) $it['qty'] > 0));
        if (!$items) {
            throw new HttpException(404, 'no_photos');
        }
        $photos = Orders::photosById((int) $order['id']);
        $code = (string) $order['code'];
        $sizes = array_values(array_unique(array_map(fn ($it) => self::slug((string) $it['size_name']), $items)));
        $tmp = tempnam(sys_get_temp_dir(), 'pack');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('zip open');
        }
        $files = 0;
        $lines = [];
        $photoNo = [];
        foreach ($items as $i => $it) {
            $p = $photos[(int) $it['photo_id']] ?? null;
            foreach (Design::photoIds($it) as $pid) {
                $q = $photos[$pid] ?? null;
                if ($q === null || $q['file'] === '' || Images::path('uploads', $q['file']) === null) {
                    throw new HttpException(410, 'photos_deleted');
                }
            }
            if ($p === null) {
                throw new HttpException(410, 'photos_deleted');
            }
            $photoNo[(int) $p['id']] ??= count($photoNo) + 1;
            $print = Config::storage('print') . '/' . (int) $order['id'] . '/' . (int) $it['id'] . '.jpg';
            if (!is_file($print)) {
                $print = Images::renderPrint($p, $it, $photos);
            }
            $n = str_pad((string) $photoNo[(int) $p['id']], 2, '0', STR_PAD_LEFT);
            $size = self::slug((string) $it['size_name']);
            $qty = Orders::pieceCount($it);
            $isId = ($it['product_type'] ?? '') === IdPhoto::TYPE;
            $addons = array_map(fn ($a) => (string) $a['name'], Orders::itemAddons($it));
            if ($copies) {
                for ($k = 1; $k <= $qty; $k++) {
                    $name = sprintf('%s_%s_anh%s_tam%d-%d.jpg', $code, $size, $n, $k, $qty);
                    $zip->addFile($print, $name);
                    $zip->setCompressionName($name, ZipArchive::CM_STORE);
                    $files++;
                }
            } else {
                $name = sprintf('%s_%s_anh%s_SL%d.jpg', $code, $size, $n, $qty);
                $zip->addFile($print, $name);
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
                $files++;
            }
            $lines[] = sprintf(
                'Ảnh %s · %s · %s · %s%s — %s%s',
                $n, $it['size_name'], $isId ? sprintf('%d bộ × %d = %d tấm', (int) $it['qty'], (int) $it['pieces'], $qty) : $qty . ' tấm',
                $isId ? 'ảnh thẻ (đã xử lý)' : (Design::is((string) $it['product_type']) ? self::designLabel($it)
                    : ($it['fit_mode'] === 'fit' ? 'giữ trọn (viền trắng)' : 'in tràn')),
                $addons ? ' · ' . mb_strtoupper(implode(', ', $addons)) : '', $p['orig_name'], $it['low_res'] ? '  (ẢNH NHỎ, CÓ THỂ MỜ)' : ''
            );
        }
        $lines = array_merge($lines, self::sheetLines($order));
        $summary = implode("\r\n", array_merge([
            'Đơn ' . Orders::displayCode($code),
            'Khách: ' . $order['name'] . ' · ' . $order['phone'],
            'Các khổ: ' . $order['summary'],
            'Tổng số tấm: ' . $order['qty_total'] . ' · ước tính ' . $order['sheets'] . ' tờ A4',
            'Nhận: ' . ($order['method'] === 'ship' ? 'giao tới ' . $order['address'] . ' (' . $order['zone_name'] . ')' : 'tại tiệm') . ' · ' . date('H:i d/m/Y', strtotime((string) $order['slot_at'])),
            'Ghi chú: ' . ($order['note'] ?: '—'),
            '',
        ], $lines)) . "\r\n";
        $zip->addFromString('PHIEU-IN.txt', "\xEF\xBB\xBF" . $summary);
        $zip->close();
        return ['path' => $tmp, 'name' => $code . (count($sizes) === 1 ? '_' . $sizes[0] : '') . '.zip', 'files' => $files];
    }

    /**
     * Danh sách tờ ghép A4 cho PHIEU-IN.txt (SPEC 8.4): số tờ theo chất liệu và nội dung từng tờ.
     * @return list<string>
     */
    public static function sheetLines(array $order): array
    {
        $sheets = PrintFiles::plan($order);
        if (!$sheets) {
            return [];
        }
        $media = PrintFiles::mediaNames();
        $items = [];
        foreach (Orders::items((int) $order['id']) as $it) {
            $items[(int) $it['id']] = $it;
        }
        $orig = array_values(array_filter($sheets, fn ($s) => $s['kind'] === 'order'));
        $byMedia = [];
        foreach ($orig as $s) {
            $byMedia[$media[(int) $s['media_id']] ?? '?'] = ($byMedia[$media[(int) $s['media_id']] ?? '?'] ?? 0) + 1;
        }
        $out = ['', 'TỜ GHÉP A4 (file PDF): ' . count($orig) . ' tờ — ' . implode(', ', array_map(fn ($k, $v) => "$k: $v", array_keys($byMedia), $byMedia))];
        foreach ($sheets as $s) {
            $by = [];
            foreach ($s['items'] as $p) {
                $name = (string) ($items[(int) $p['item']]['size_name'] ?? '?');
                $by[$name] = ($by[$name] ?? 0) + 1;
            }
            $out[] = sprintf('  %s · %s · %s · %s%s',
                $s['kind'] === 'reprint' ? 'In lại #' . $s['seq'] : 'Tờ ' . $s['seq'] . '/' . count($orig),
                $media[(int) $s['media_id']] ?? '?', implode(', ', array_map(fn ($k, $v) => $v . "×" . $k, array_keys($by), $by)),
                PrintFiles::STATUS_LABEL[$s['status']] ?? $s['status'], $s['reason'] ? ' — lý do: ' . $s['reason'] : '');
        }
        return $out;
    }

    public static function slug(string $s): string
    {
        return str_replace(['×', ' '], ['x', ''], $s);
    }

    /** Mô tả dòng polaroid / collage / sticker trong PHIEU-IN.txt. */
    private static function designLabel(array $it): string
    {
        $kind = ['polaroid' => 'polaroid', 'collage' => 'collage', 'sticker' => 'sticker trên decal'][(string) $it['product_type']] ?? '';
        return $kind . ' (' . Design::describe($it) . ')';
    }
}
