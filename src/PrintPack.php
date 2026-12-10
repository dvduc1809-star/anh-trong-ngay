<?php
declare(strict_types=1);

namespace App;

use ZipArchive;

/** Đóng gói tệp in của một đơn thành file zip, tên tệp ghi rõ khổ và số tấm. */
final class PrintPack
{
    /** @return array{path:string, name:string, files:int} */
    public static function build(array $order, bool $copies = true): array
    {
        @set_time_limit(0);
        $photos = array_values(array_filter(Orders::photos((int) $order['id']), fn ($p) => (int) $p['qty'] > 0));
        if (!$photos) {
            throw new HttpException(404, 'no_photos');
        }
        $code = (string) $order['code'];
        $size = self::slug((string) $order['size_name']);
        $tmp = tempnam(sys_get_temp_dir(), 'pack');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('zip open');
        }
        $files = 0;
        $lines = [];
        foreach ($photos as $i => $p) {
            if ($p['file'] === '' || Images::path('uploads', $p['file']) === null) {
                throw new HttpException(410, 'photos_deleted');
            }
            $print = Config::storage('print') . '/' . (int) $order['id'] . '/' . (int) $p['id'] . '.jpg';
            if (!is_file($print)) {
                $print = Images::renderPrint($p, $order);
            }
            $n = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
            $qty = (int) $p['qty'];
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
            $lines[] = sprintf('Ảnh %s: %d tấm — %s%s', $n, $qty, $p['orig_name'], $p['low_res'] ? '  (ẢNH NHỎ, CÓ THỂ MỜ)' : '');
        }
        $summary = implode("\r\n", array_merge([
            'Đơn ' . Orders::displayCode($code),
            'Khách: ' . $order['name'] . ' · ' . $order['phone'],
            'Khổ: ' . $order['size_name'] . ' · ' . ($order['fit_mode'] === 'fit' ? 'giữ trọn ảnh (viền trắng)' : 'in tràn'),
            'Ép plastic: ' . ($order['laminate'] ? 'CÓ' : 'không'),
            'Tổng số tấm: ' . $order['qty_total'],
            'Nhận: ' . ($order['method'] === 'ship' ? 'giao tới ' . $order['address'] . ' (' . $order['zone_name'] . ')' : 'tại tiệm') . ' · ' . date('H:i d/m/Y', strtotime((string) $order['slot_at'])),
            'Ghi chú: ' . ($order['note'] ?: '—'),
            '',
        ], $lines)) . "\r\n";
        $zip->addFromString('PHIEU-IN.txt', "\xEF\xBB\xBF" . $summary);
        $zip->close();
        return ['path' => $tmp, 'name' => $code . '_' . $size . '.zip', 'files' => $files];
    }

    public static function slug(string $s): string
    {
        return str_replace(['×', ' '], ['x', ''], $s);
    }
}
