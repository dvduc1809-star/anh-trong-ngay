<?php
declare(strict_types=1);

namespace App;

use ZipArchive;

/** Đóng gói tệp in của một đơn thành file zip, tên tệp ghi rõ khổ và số tấm, kèm PHIEU-IN.txt. */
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
        foreach ($items as $it) {
            if ((string) $it['file'] === '' || Images::path('uploads', (string) $it['file']) === null) {
                throw new HttpException(410, 'photos_deleted');
            }
            $photoNo[(int) $it['photo_id']] ??= count($photoNo) + 1;
            $n = str_pad((string) $photoNo[(int) $it['photo_id']], 2, '0', STR_PAD_LEFT);
            $size = self::slug((string) $it['size_name']);
            $print = Config::storage('print') . '/' . (int) $order['id'] . '/' . (int) $it['id'] . '.jpg';
            if (!is_file($print)) {
                $print = Images::renderPrint($it, (int) $order['id']);
            }
            $qty = (int) $it['qty'];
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
            $addons = implode(', ', array_map(fn ($a) => mb_strtoupper((string) $a['name']), $it['addon_list']));
            $lines[] = sprintf(
                'Ảnh %s · %s · %d tấm · %s%s — %s%s',
                $n,
                $it['size_name'],
                $qty,
                $it['fit_mode'] === 'fit' ? 'giữ trọn (viền trắng)' : 'in tràn',
                $addons !== '' ? ' · ' . $addons : '',
                $it['orig_name'],
                $it['low_res'] ? '  (ẢNH NHỎ, CÓ THỂ MỜ)' : ''
            );
        }
        $bySize = Orders::piecesBySize($items);
        $sizeLines = [];
        foreach ($bySize as $s => $q) {
            $sizeLines[] = '  ' . $s . ': ' . $q . ' tấm';
        }
        $summary = implode("\r\n", array_merge([
            'Đơn ' . Orders::displayCode($code),
            'Khách: ' . $order['name'] . ' · ' . $order['phone'],
            'Tổng số tấm: ' . $order['qty_total'] . ' · khoảng ' . (int) $order['sheets_est'] . ' tờ A4',
        ], $sizeLines, [
            'Nhận: ' . ($order['method'] === 'ship' ? 'giao tới ' . $order['address'] . ' (' . $order['zone_name'] . ')' : 'tại tiệm') . ' · ' . date('H:i d/m/Y', strtotime((string) $order['slot_at'])),
            'Ghi chú: ' . ($order['note'] ?: '—'),
            '',
        ], $lines)) . "\r\n";
        $zip->addFromString('PHIEU-IN.txt', "\xEF\xBB\xBF" . $summary);
        $zip->close();
        $zipName = count($bySize) === 1 ? $code . '_' . self::slug((string) array_key_first($bySize)) . '.zip' : $code . '.zip';
        return ['path' => $tmp, 'name' => $zipName, 'files' => $files];
    }

    public static function slug(string $s): string
    {
        return preg_replace('/[^A-Za-z0-9x._-]/', '', str_replace(['×', ' '], ['x', ''], $s)) ?? '';
    }
}
