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
            if ($p === null || $p['file'] === '' || Images::path('uploads', $p['file']) === null) {
                throw new HttpException(410, 'photos_deleted');
            }
            $photoNo[(int) $p['id']] ??= count($photoNo) + 1;
            $print = Config::storage('print') . '/' . (int) $order['id'] . '/' . (int) $it['id'] . '.jpg';
            if (!is_file($print)) {
                $print = Images::renderPrint($p, $it);
            }
            $n = str_pad((string) $photoNo[(int) $p['id']], 2, '0', STR_PAD_LEFT);
            $size = self::slug((string) $it['size_name']);
            $qty = (int) $it['qty'];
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
                'Ảnh %s · %s · %d tấm · %s%s — %s%s',
                $n, $it['size_name'], $qty, $it['fit_mode'] === 'fit' ? 'giữ trọn (viền trắng)' : 'in tràn',
                $addons ? ' · ' . mb_strtoupper(implode(', ', $addons)) : '', $p['orig_name'], $it['low_res'] ? '  (ẢNH NHỎ, CÓ THỂ MỜ)' : ''
            );
        }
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

    public static function slug(string $s): string
    {
        return str_replace(['×', ' '], ['x', ''], $s);
    }
}
