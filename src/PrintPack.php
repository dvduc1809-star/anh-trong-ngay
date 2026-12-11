<?php
declare(strict_types=1);

namespace App;

use ZipArchive;

/** Đóng gói tệp in của một đơn thành file zip: mỗi dòng một tệp, tên tệp ghi rõ khổ và số tấm, kèm PHIEU-IN.txt. */
final class PrintPack
{
    /** @return array{path:string, name:string, files:int} */
    public static function build(array $order, bool $copies = true): array
    {
        @set_time_limit(0);
        $items = array_values(array_filter(Orders::items((int) $order['id']), fn ($i) => (int) $i['qty'] > 0));
        if (!$items) {
            throw new HttpException(404, 'no_photos');
        }
        $code = (string) $order['code'];
        $tmp = tempnam(sys_get_temp_dir(), 'pack');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('zip open');
        }
        $files = 0;
        $lines = [];
        $photoNo = [];
        foreach ($items as $i => $it) {
            if ((string) $it['file'] === '' || Images::path('uploads', (string) $it['file']) === null) {
                throw new HttpException(410, 'photos_deleted');
            }
            $print = Config::storage('print') . '/' . (int) $order['id'] . '/i' . (int) $it['id'] . '.jpg';
            if (!is_file($print)) {
                $print = Images::renderItem($it, (int) $order['id']);
            }
            $photoNo[(int) $it['photo_id']] ??= count($photoNo) + 1;
            $n = str_pad((string) $photoNo[(int) $it['photo_id']], 2, '0', STR_PAD_LEFT);
            $size = self::slug((string) $it['size_name']);
            $qty = (int) $it['qty'];
            $addons = array_map(fn ($a) => (string) $a['name'], json_decode((string) $it['addons'], true) ?: []);
            $tag = $addons ? '_' . self::slug(implode('-', array_map(fn ($a) => self::ascii($a), $addons))) : '';
            if ($copies) {
                for ($k = 1; $k <= $qty; $k++) {
                    $name = sprintf('%s_d%02d_%s%s_anh%s_tam%d-%d.jpg', $code, $i + 1, $size, $tag, $n, $k, $qty);
                    $zip->addFile($print, $name);
                    $zip->setCompressionName($name, ZipArchive::CM_STORE);
                    $files++;
                }
            } else {
                $name = sprintf('%s_d%02d_%s%s_anh%s_SL%d.jpg', $code, $i + 1, $size, $tag, $n, $qty);
                $zip->addFile($print, $name);
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
                $files++;
            }
            $lines[] = sprintf(
                'Dòng %02d · ảnh %s: %d tấm %s · %s%s — %s%s',
                $i + 1, $n, $qty, $it['size_name'], $it['fit_mode'] === 'fit' ? 'giữ trọn ảnh (viền trắng)' : 'in tràn',
                $addons ? ' · ' . mb_strtoupper(implode(', ', $addons)) : '', $it['orig_name'], $it['low_res'] ? '  (ẢNH NHỎ, CÓ THỂ MỜ)' : ''
            );
        }
        $summary = implode("\r\n", array_merge([
            'Đơn ' . Orders::displayCode($code),
            'Khách: ' . $order['name'] . ' · ' . $order['phone'],
            'Tóm tắt: ' . ($order['summary'] ?: '—'),
            'Tổng số tấm: ' . $order['qty_total'] . ' · ước tính ' . $order['sheets_est'] . ' tờ A4',
            'Nhận: ' . ($order['method'] === 'ship' ? 'giao tới ' . $order['address'] . ' (' . $order['zone_name'] . ')' : 'tại tiệm') . ' · ' . date('H:i d/m/Y', strtotime((string) $order['slot_at'])),
            'Ghi chú: ' . ($order['note'] ?: '—'),
            '',
        ], $lines)) . "\r\n";
        $zip->addFromString('PHIEU-IN.txt', "\xEF\xBB\xBF" . $summary);
        $zip->close();
        return ['path' => $tmp, 'name' => $code . '.zip', 'files' => $files];
    }

    public static function slug(string $s): string
    {
        return str_replace(['×', ' '], ['x', ''], $s);
    }

    /** Bỏ dấu tiếng Việt cho tên tệp. */
    public static function ascii(string $s): string
    {
        $s = strtr($s, ['đ' => 'd', 'Đ' => 'D']);
        $t = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($s, \Normalizer::FORM_D) : $s;
        return preg_replace('/[^A-Za-z0-9\-]/', '', $t) ?? '';
    }
}
