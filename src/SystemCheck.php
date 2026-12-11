<?php
declare(strict_types=1);

namespace App;

/** Kiểm tra máy chủ có đủ điều kiện chạy web không (hiện ở trang admin). */
final class SystemCheck
{
    public static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /** @return list<array{label:string, value:string, ok:bool, hint:string}> */
    public static function run(): array
    {
        $up = self::bytes((string) ini_get('upload_max_filesize'));
        $post = self::bytes((string) ini_get('post_max_size'));
        $mem = self::bytes((string) ini_get('memory_limit'));
        $cronFile = Config::storage('logs') . '/cron.last';
        $cron = is_file($cronFile) ? trim((string) file_get_contents($cronFile)) : '';
        $cronOk = $cron !== '' && strtotime($cron) > Clock::now()->getTimestamp() - 900;
        $backups = glob(Config::storage('backups') . '/db-*.sql.gz') ?: [];
        sort($backups);
        $last = $backups ? basename(end($backups)) : '';
        $mig = Migrator::default();
        $pendingMig = count($mig->pending());
        $changedMig = $mig->changed();
        $migValue = $pendingMig ? $pendingMig . ' bước đang chờ' : 'mới nhất';
        if ($changedMig) {
            $migValue .= ' · file đã chạy bị sửa: ' . implode(', ', $changedMig);
        }
        $writable = is_writable(Config::storage('uploads')) && is_writable(Config::storage('print'));
        return [
            ['label' => 'PHP', 'value' => PHP_VERSION, 'ok' => version_compare(PHP_VERSION, '8.1', '>='), 'hint' => 'Cần PHP 8.1 trở lên'],
            ['label' => 'Thư viện ảnh GD (JPEG, PNG, WebP)', 'value' => extension_loaded('gd') ? 'có' : 'thiếu', 'ok' => extension_loaded('gd') && function_exists('imagecreatefromwebp'), 'hint' => 'Bật extension gd trong PHP Selector'],
            ['label' => 'Imagick (không bắt buộc)', 'value' => extension_loaded('imagick') ? 'có — dùng để quản lý màu và làm nét tốt hơn' : 'không có — web vẫn chạy đủ bằng GD', 'ok' => true, 'hint' => ''],
            ['label' => 'Quản lý màu (hồ sơ sRGB)', 'value' => (is_file(APP_ROOT . Color::SRGB_FILE) ? 'có hồ sơ sRGB' : 'thiếu resources/icc/sRGB.icc')
                . (Color::canConvert() ? ' · máy chủ chuyển ảnh P3/Adobe RGB → sRGB' : ' · trình duyệt khách chuyển màu (máy chủ không có Imagick)'),
                'ok' => is_file(APP_ROOT . Color::SRGB_FILE), 'hint' => 'Tải lại đủ thư mục resources/ của gói phát hành'],
            ['label' => 'Phông ghi ngày chụp', 'value' => is_file(APP_ROOT . '/resources/fonts/date-stamp.ttf') && function_exists('imagettftext') ? 'có' : 'thiếu',
                'ok' => is_file(APP_ROOT . '/resources/fonts/date-stamp.ttf') && function_exists('imagettftext'), 'hint' => 'Cần GD có FreeType và file resources/fonts/date-stamp.ttf'],
            // giai đoạn 7: chú thích polaroid / collage (Latin, Việt, Nga + Trung, Hàn)
            ['label' => 'Phông chú thích polaroid / collage', 'value' => (function_exists('imagettftext') && !array_filter(['sans', 'serif', 'hand', 'cjk'], fn ($f) => !is_file(TextRender::font($f)))) ? 'có' : 'thiếu',
                'ok' => function_exists('imagettftext') && !array_filter(['sans', 'serif', 'hand', 'cjk'], fn ($f) => !is_file(TextRender::font($f))), 'hint' => 'Cần GD có FreeType và các tệp resources/fonts/caption-*.ttf, text-sans.ttf, text-cjk.otf'],
            ['label' => 'Cắt thông minh (model khuôn mặt)', 'value' => Images::faceModelReady() ? (Settings::get('smart_crop') === '1' ? 'đang bật' : 'đã tắt trong cài đặt') : 'thiếu model — khung cắt đặt giữa',
                'ok' => Images::faceModelReady(), 'hint' => 'Gói phát hành có sẵn model; bản tự dựng thì chạy scripts/vendor-mediapipe.sh'],
            ['label' => 'Ảnh thẻ tự căn + tách nền (model)', 'value' => (function (): string {
                $ai = IdPhoto::aiReady();
                return $ai['landmarks'] && $ai['segment'] ? 'đủ model' : 'thiếu ' . implode(', ', array_keys(array_filter([
                    'điểm mốc khuôn mặt' => !$ai['landmarks'], 'tách nền' => !$ai['segment'],
                ]))) . ' — khách chỉ chỉnh tay được';
            })(), 'ok' => IdPhoto::aiReady()['landmarks'] && IdPhoto::aiReady()['segment'], 'hint' => 'Gói phát hành có sẵn model; bản tự dựng thì chạy scripts/vendor-mediapipe.sh'],
            ['label' => 'Zip, EXIF, Intl', 'value' => implode(' · ', array_map(fn ($e) => $e . (extension_loaded($e) ? ' ✓' : ' ✗'), ['zip', 'exif', 'intl'])), 'ok' => extension_loaded('zip'), 'hint' => 'zip bắt buộc; exif, intl nên bật'],
            ['label' => 'upload_max_filesize', 'value' => (string) ini_get('upload_max_filesize'), 'ok' => $up >= 20 * 1024 ** 2, 'hint' => 'Nên ≥ 20M'],
            ['label' => 'post_max_size', 'value' => (string) ini_get('post_max_size'), 'ok' => $post >= 25 * 1024 ** 2, 'hint' => 'Nên ≥ 25M'],
            ['label' => 'memory_limit', 'value' => (string) ini_get('memory_limit'), 'ok' => $mem >= 256 * 1024 ** 2, 'hint' => 'Nên ≥ 256M'],
            ['label' => 'Thư mục lưu ảnh ghi được', 'value' => $writable ? 'có' : 'không', 'ok' => $writable, 'hint' => 'Kiểm tra quyền thư mục storage'],
            ['label' => 'Cron chạy gần nhất', 'value' => $cron ?: 'chưa chạy', 'ok' => $cronOk, 'hint' => 'Đặt cron 5 phút/lần — xem README'],
            ['label' => 'Sao lưu gần nhất', 'value' => $last ?: 'chưa có', 'ok' => $last !== '', 'hint' => 'Cron tự sao lưu sau 02:00 mỗi ngày'],
            ['label' => 'Cấu trúc CSDL', 'value' => $migValue, 'ok' => $pendingMig === 0 && !$changedMig, 'hint' => 'Vào Admin › Cập nhật CSDL (/admin/cap-nhat-csdl) và bấm nút cập nhật'],
            ['label' => 'Tài khoản nhận tiền', 'value' => Settings::bankReady() ? 'đã cài' : 'chưa cài', 'ok' => Settings::bankReady(), 'hint' => 'Khách chưa thể đặt đơn khi chưa cài'],
        ];
    }
}
