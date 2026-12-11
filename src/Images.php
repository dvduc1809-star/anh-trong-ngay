<?php
declare(strict_types=1);

namespace App;

final class Images
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const MAX_PIXELS = 25_000_000;
    public const MAX_EDGE = 3600;
    public const THUMB_EDGE = 640;
    public const PRINT_DPI = 300;
    public const WARN_DPI = 150;
    private const ALLOWED = [IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /**
     * Kiểm tra và lưu ảnh khách gửi. Ảnh luôn được giải mã rồi mã hoá lại thành JPEG,
     * nên file giả dạng ảnh (ví dụ .php đổi đuôi) không thể lọt qua.
     * @return array{file:string, w:int, h:int, taken:?string} taken = ngày chụp trong EXIF (chỉ JPEG)
     */
    public static function store(string $tmpPath): array
    {
        if (!is_file($tmpPath)) {
            throw new HttpException(400, 'no_file');
        }
        $bytes = filesize($tmpPath);
        if ($bytes === false || $bytes === 0) {
            throw new HttpException(400, 'empty_file');
        }
        if ($bytes > self::MAX_BYTES) {
            throw new HttpException(413, 'file_too_large');
        }
        $info = @getimagesize($tmpPath);
        if ($info === false || !isset(self::ALLOWED[$info[2]])) {
            throw new HttpException(415, 'not_an_image');
        }
        [$w, $h] = [$info[0], $info[1]];
        if ($w < 100 || $h < 100) {
            throw new HttpException(422, 'image_too_small');
        }
        if ($w * $h > self::MAX_PIXELS) {
            throw new HttpException(422, 'image_too_many_pixels');
        }
        @ini_set('memory_limit', '384M');
        $taken = $info[2] === IMAGETYPE_JPEG ? self::takenAt($tmpPath) : null;
        $img = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($tmpPath),
            IMAGETYPE_PNG => @imagecreatefrompng($tmpPath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($tmpPath),
        };
        if (!$img) {
            throw new HttpException(415, 'not_an_image');
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $img = self::applyExifOrientation($img, $tmpPath);
        }
        $img = self::flatten($img);
        $img = self::fitWithin($img, self::MAX_EDGE);
        $w = imagesx($img);
        $h = imagesy($img);

        $name = bin2hex(random_bytes(16)) . '.jpg';
        $path = Config::storage('uploads') . '/' . $name;
        if (!imagejpeg($img, $path, 92)) {
            throw new \RuntimeException('cannot write upload');
        }
        $thumb = self::fitWithin($img, self::THUMB_EDGE);
        imagejpeg($thumb, Config::storage('thumbs') . '/' . $name, 80);
        if ($thumb !== $img) {
            imagedestroy($thumb);
        }
        imagedestroy($img);
        return ['file' => $name, 'w' => $w, 'h' => $h, 'taken' => $taken];
    }

    public static function delete(string $file): void
    {
        if (!preg_match('/^[0-9a-f]{32}\.jpg$/', $file)) {
            return;
        }
        foreach (['uploads', 'thumbs'] as $d) {
            $p = Config::storage($d) . '/' . $file;
            if (is_file($p)) {
                @unlink($p);
            }
        }
    }

    public static function path(string $dir, string $file): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}\.jpg$/', $file)) {
            return null;
        }
        $p = Config::storage($dir) . '/' . $file;
        return is_file($p) ? $p : null;
    }

    /** Số pixel cần cho một cạnh giấy ở DPI cho trước. */
    public static function px(int $mm, int $dpi = self::PRINT_DPI): int
    {
        return (int) round($mm / 25.4 * $dpi);
    }

    /**
     * Khung cắt mặc định (theo %) để ảnh phủ kín giấy, đặt giữa ảnh.
     * Giấy được xoay theo chiều ảnh: ảnh ngang in trên giấy nằm ngang.
     * @return array{x:float,y:float,w:float,h:float}
     */
    public static function defaultCrop(int $imgW, int $imgH, int $paperW, int $paperH): array
    {
        [$pw, $ph] = self::orientPaper($imgW, $imgH, $paperW, $paperH);
        $paperRatio = $pw / $ph;
        $imgRatio = $imgW / $imgH;
        if ($imgRatio > $paperRatio) {
            $wPct = $paperRatio / $imgRatio * 100;
            return ['x' => (100 - $wPct) / 2, 'y' => 0.0, 'w' => $wPct, 'h' => 100.0];
        }
        $hPct = $imgRatio / $paperRatio * 100;
        return ['x' => 0.0, 'y' => (100 - $hPct) / 2, 'w' => 100.0, 'h' => $hPct];
    }

    /** @return array{0:int,1:int} kích thước giấy sau khi xoay theo chiều ảnh */
    public static function orientPaper(int $imgW, int $imgH, int $paperW, int $paperH): array
    {
        $short = min($paperW, $paperH);
        $long = max($paperW, $paperH);
        return $imgW > $imgH ? [$long, $short] : [$short, $long];
    }

    /**
     * Chuẩn hoá khung cắt khách gửi lên. Chế độ "fit" luôn lấy cả ảnh.
     * Khung sai tỉ lệ giấy (lệch > 2%) bị thay bằng khung mặc định.
     */
    public static function sanitizeCrop(?array $c, int $imgW, int $imgH, int $paperW, int $paperH, string $fit): array
    {
        if ($fit === 'fit') {
            return ['x' => 0.0, 'y' => 0.0, 'w' => 100.0, 'h' => 100.0];
        }
        $def = self::defaultCrop($imgW, $imgH, $paperW, $paperH);
        if (!is_array($c)) {
            return $def;
        }
        foreach (['x', 'y', 'w', 'h'] as $k) {
            if (!isset($c[$k]) || !is_numeric($c[$k])) {
                return $def;
            }
            $c[$k] = (float) $c[$k];
        }
        if ($c['w'] < 5 || $c['h'] < 5 || $c['x'] < -0.01 || $c['y'] < -0.01 || $c['x'] + $c['w'] > 100.01 || $c['y'] + $c['h'] > 100.01) {
            return $def;
        }
        [$pw, $ph] = self::orientPaper($imgW, $imgH, $paperW, $paperH);
        $ratio = ($c['w'] * $imgW) / ($c['h'] * $imgH);
        if (abs($ratio / ($pw / $ph) - 1) > 0.02) {
            return $def;
        }
        return ['x' => max(0.0, $c['x']), 'y' => max(0.0, $c['y']), 'w' => min(100.0, $c['w']), 'h' => min(100.0, $c['h'])];
    }

    /** Ảnh có đủ điểm ảnh để in đẹp ở khổ này không (ngưỡng 150 DPI). */
    public static function isLowRes(int $imgW, int $imgH, array $crop, int $paperW, int $paperH): bool
    {
        [$pw, $ph] = self::orientPaper($imgW, $imgH, $paperW, $paperH);
        $cropW = $imgW * $crop['w'] / 100;
        $cropH = $imgH * $crop['h'] / 100;
        $dpi = min($cropW / ($pw / 25.4), $cropH / ($ph / 25.4));
        return $dpi < self::WARN_DPI;
    }

    /**
     * Tạo tệp in của một dòng đơn, đúng kích thước pixel ở 300 DPI. Trả về đường dẫn.
     * @param array $item dòng từ Orders::items() (có file, w_px, h_px của ảnh)
     */
    public static function renderPrint(array $item, int $orderId): string
    {
        $src = self::path('uploads', (string) $item['file']);
        if ($src === null) {
            throw new \RuntimeException('missing upload ' . $item['file']);
        }
        @ini_set('memory_limit', '384M');
        [$pwMm, $phMm] = self::orientPaper((int) $item['w_px'], (int) $item['h_px'], (int) $item['w_mm'], (int) $item['h_mm']);
        $W = self::px($pwMm);
        $H = self::px($phMm);
        $img = imagecreatefromjpeg($src);
        $iw = imagesx($img);
        $ih = imagesy($img);
        $out = imagecreatetruecolor($W, $H);
        $white = imagecolorallocate($out, 255, 255, 255);
        imagefill($out, 0, 0, $white);
        if ($item['fit_mode'] === 'fit') {
            $scale = min($W / $iw, $H / $ih);
            $dw = (int) round($iw * $scale);
            $dh = (int) round($ih * $scale);
            imagecopyresampled($out, $img, (int) (($W - $dw) / 2), (int) (($H - $dh) / 2), 0, 0, $dw, $dh, $iw, $ih);
        } else {
            $sx = (int) round($iw * (float) $item['crop_x'] / 100);
            $sy = (int) round($ih * (float) $item['crop_y'] / 100);
            $sw = max(1, min($iw - $sx, (int) round($iw * (float) $item['crop_w'] / 100)));
            $sh = max(1, min($ih - $sy, (int) round($ih * (float) $item['crop_h'] / 100)));
            imagecopyresampled($out, $img, 0, 0, $sx, $sy, $W, $H, $sw, $sh);
        }
        imageresolution($out, self::PRINT_DPI, self::PRINT_DPI);
        $dir = Config::storage('print') . '/' . $orderId;
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $path = $dir . '/' . (int) $item['id'] . '.jpg';
        imagejpeg($out, $path, 95);
        imagedestroy($img);
        imagedestroy($out);
        return $path;
    }

    /** Chép ảnh đã lưu sang tên ngẫu nhiên mới (cho "In lại đơn này"). Trả về tên file mới, null nếu ảnh đã bị xoá. */
    public static function duplicate(string $file): ?string
    {
        $src = self::path('uploads', $file);
        $thumb = self::path('thumbs', $file);
        if ($src === null) {
            return null;
        }
        $name = bin2hex(random_bytes(16)) . '.jpg';
        if (!copy($src, Config::storage('uploads') . '/' . $name)) {
            return null;
        }
        if ($thumb !== null) {
            copy($thumb, Config::storage('thumbs') . '/' . $name);
        }
        return $name;
    }

    /**
     * Ngày chụp (DateTimeOriginal) trong EXIF của file JPEG gốc, dạng 'Y-m-d H:i:s'. Đọc trước khi mã hoá lại ảnh.
     * Ngày vô lý (trước 1990 hoặc sau ngày mai) thì bỏ.
     */
    public static function takenAt(string $path): ?string
    {
        if (!function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data($path, 'EXIF');
        return self::parseExifDate(is_array($exif) ? (string) ($exif['DateTimeOriginal'] ?? $exif['DateTimeDigitized'] ?? '') : '');
    }

    public static function parseExifDate(string $v): ?string
    {
        if (!preg_match('/^(\d{4}):(\d{2}):(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', trim($v), $m)) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return null;
        }
        $s = sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
        if ($s < '1990-01-01 00:00:00' || $s > Clock::now()->modify('+1 day')->format('Y-m-d H:i:s')) {
            return null;
        }
        return $s;
    }

    private static function applyExifOrientation(\GdImage $img, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($path);
        $o = (int) ($exif['Orientation'] ?? 1);
        $r = match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
        if ($o === 2 || $o === 4 || $o === 5 || $o === 7) {
            imageflip($img, $o === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
            $r = match ($o) {
                5 => imagerotate($img, 90, 0),
                7 => imagerotate($img, -90, 0),
                default => $img,
            };
        }
        if ($r !== $img) {
            imagedestroy($img);
        }
        return $r;
    }

    /** Ảnh PNG/WebP trong suốt → nền trắng. */
    private static function flatten(\GdImage $img): \GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $img, 0, 0, 0, 0, $w, $h);
        imagedestroy($img);
        return $out;
    }

    private static function fitWithin(\GdImage $img, int $edge): \GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if (max($w, $h) <= $edge) {
            return $img;
        }
        $s = $edge / max($w, $h);
        $nw = max(1, (int) round($w * $s));
        $nh = max(1, (int) round($h * $s));
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        if ($edge === self::MAX_EDGE) {
            imagedestroy($img);
        }
        return $out;
    }
}
