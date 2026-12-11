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
     * @return array{file:string, w:int, h:int, taken_at:?string}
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
        // Hồ sơ màu (SPEC 9): ảnh khác sRGB được chuyển sang sRGB nếu máy chủ có Imagick
        $icc = Color::iccFromFile($tmpPath);
        $converted = Color::toSrgb($tmpPath, $icc);
        $color = Color::isSrgb($icc) ? 'srgb' : ($converted !== null ? 'converted' : 'unconverted');
        $orientation = 1;
        $takenAt = null;
        if ($info[2] === IMAGETYPE_JPEG) {
            $orientation = self::exifOrientation($tmpPath);
            $takenAt = self::exifDate($tmpPath);
        }
        $src = $converted ?? $tmpPath;
        $type = $converted !== null ? IMAGETYPE_PNG : $info[2];
        $img = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
            IMAGETYPE_PNG => @imagecreatefrompng($src),
            IMAGETYPE_WEBP => @imagecreatefromwebp($src),
        };
        if ($converted !== null) {
            @unlink($converted);
        }
        if (!$img) {
            throw new HttpException(415, 'not_an_image');
        }
        $img = self::orient($img, $orientation);
        $img = self::flatten($img);
        $img = self::fitWithin($img, self::maxEdge());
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
        return ['file' => $name, 'w' => $w, 'h' => $h, 'taken_at' => $takenAt,
            'icc' => $icc !== null ? Color::describe($icc)['name'] : null, 'color' => $color];
    }

    /**
     * Cạnh dài tối đa khi lưu ảnh (SPEC 9): đủ điểm ảnh cho khổ lớn nhất đang bật ở 300 DPI (cộng phần tràn 2 mm),
     * không dưới 3600 px như v1 và không quá 4800 px để giữ trong giới hạn bộ nhớ 384 MB.
     */
    public static function maxEdge(): int
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $long = 0;
        try {
            $long = (int) Db::value('SELECT COALESCE(MAX(GREATEST(w_mm, h_mm)), 0) FROM sizes WHERE enabled = 1');
        } catch (\Throwable) {
            $long = 0;
        }
        return $cache = max(self::MAX_EDGE, min(4800, self::px($long + 2)));
    }

    /** Ngày chụp (EXIF DateTimeOriginal) dạng 'Y-m-d H:i:s', null nếu không có. */
    public static function exifDate(string $path): ?string
    {
        if (!function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data($path, 'EXIF');
        return self::normalizeTakenAt((string) ($exif['DateTimeOriginal'] ?? $exif['DateTimeDigitized'] ?? ''));
    }

    /** Chuẩn hoá ngày chụp ('2024:05:01 12:34:56' hoặc '2024-05-01 12:34:56'); năm 1990 → năm sau. */
    public static function normalizeTakenAt(string $v): ?string
    {
        if (!preg_match('/^(\d{4})[:\-](\d{2})[:\-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', trim($v), $m)) {
            return null;
        }
        [$y, $mo, $d, $h, $mi, $se] = array_map('intval', array_slice($m, 1));
        if ($y < 1990 || $y > (int) Clock::now()->format('Y') + 1 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $se > 59) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $se);
    }

    /** Sao chép ảnh đã lưu (cả thumbnail) sang tên mới. Trả về tên mới, null nếu ảnh gốc không còn. */
    public static function copy(string $file): ?string
    {
        $src = self::path('uploads', $file);
        if ($src === null) {
            return null;
        }
        $name = bin2hex(random_bytes(16)) . '.jpg';
        if (!copy($src, Config::storage('uploads') . '/' . $name)) {
            return null;
        }
        $thumb = self::path('thumbs', $file);
        if ($thumb !== null) {
            copy($thumb, Config::storage('thumbs') . '/' . $name);
        }
        return $name;
    }

    public static function delete(string $file): void
    {
        if (!preg_match('/^[0-9a-f]{32}\.jpg$/', $file)) {
            return;
        }
        foreach (glob(Config::storage('preview') . '/' . substr($file, 0, 32) . '-*.jpg') ?: [] as $pv) {
            @unlink($pv);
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
        $n = [];
        foreach (['x', 'y', 'w', 'h'] as $k) {
            if (!isset($c[$k]) || !is_numeric($c[$k])) {
                return $def;
            }
            $n[$k] = (float) $c[$k];
        }
        $c = $n;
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
     * Tạo tệp in rời của một dòng (một ảnh, một khổ) đúng kích thước pixel ở 300 DPI, có nhúng hồ sơ sRGB. Trả về đường dẫn.
     * $item: dòng order_items (w_mm, h_mm, fit_mode, crop_*, params, id, order_id); $photo: dòng order_photos.
     */
    public static function renderPrint(array $photo, array $item, array $photos = []): string
    {
        [$pw, $ph] = self::itemPaper($photo, $item);
        $out = self::lineImage($photo, $item, $pw, $ph, [0.0, 0.0, 0.0, 0.0], self::PRINT_DPI, $photos);
        imageresolution($out, self::PRINT_DPI, self::PRINT_DPI);
        $dir = Config::storage('print') . '/' . (int) $item['order_id'];
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $path = $dir . '/' . (int) $item['id'] . '.jpg';
        Color::writeJpeg($out, $path, 95);
        imagedestroy($out);
        return $path;
    }

    /**
     * Dựng ảnh của một dòng trên giấy pw×ph mm (đã theo hướng giấy của dòng) cộng phần tràn [trái, trên, phải, dưới] mm,
     * ở $dpi điểm ảnh/inch: xoay ảnh, cắt (in tràn) hoặc giữ trọn ảnh, viền trắng, lọc màu, ghi ngày chụp, làm nét.
     * Dùng chung cho tấm in trên tờ ghép, file in rời và ảnh xem trước (SPEC 3.4: khách thấy đúng thứ sẽ in).
     * Polaroid / collage / sticker (giai đoạn 7) dựng bằng DesignRender; $photos: ảnh của đơn theo id (collage cần mọi ô).
     * @param array{0:float,1:float,2:float,3:float} $pb
     */
    public static function lineImage(array $photo, array $item, float $pw, float $ph, array $pb, int $dpi, array $photos = []): \GdImage
    {
        if (Design::is((string) ($item['product_type'] ?? ''))) {
            return DesignRender::render($photo, $item, $pw, $ph, $pb, $dpi, $photos);
        }
        $src = self::path('uploads', (string) $photo['file']);
        if ($src === null) {
            throw new HttpException(410, 'photos_deleted');
        }
        @ini_set('memory_limit', '384M');
        if (($item['product_type'] ?? '') === IdPhoto::TYPE) {
            return self::idImage($src, $pw, $ph, $pb, $dpi);
        }
        $p = self::params($item['params'] ?? null);
        $img = @imagecreatefromjpeg($src);
        if (!$img) {
            throw new \RuntimeException('cannot read upload');
        }
        if ($p['rotate'] !== 0) {
            $r = imagerotate($img, -$p['rotate'], 0); // GD xoay ngược chiều kim đồng hồ
            imagedestroy($img);
            $img = $r;
        }
        $iw = imagesx($img);
        $ih = imagesy($img);
        [$L, $T, $R, $B] = $pb;
        $W = self::pxF($pw + $L + $R, $dpi);
        $H = self::pxF($ph + $T + $B, $dpi);
        $out = imagecreatetruecolor($W, $H);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        $b = (float) $p['border'];
        // vùng ảnh (trong viền trắng), toạ độ điểm ảnh trên ảnh ra
        $ax = (int) round(($L + $b) / 25.4 * $dpi);
        $ay = (int) round(($T + $b) / 25.4 * $dpi);
        $aw = self::pxF($pw - 2 * $b, $dpi);
        $ah = self::pxF($ph - 2 * $b, $dpi);
        if ($item['fit_mode'] === 'fit') {
            $scale = min($aw / $iw, $ah / $ih);
            $dw = max(1, (int) round($iw * $scale));
            $dh = max(1, (int) round($ih * $scale));
            self::resample($out, $img, $ax + intdiv($aw - $dw, 2), $ay + intdiv($ah - $dh, 2), 0, 0, $iw, $ih, $dw, $dh);
        } else {
            $crop = ['x' => (float) $item['crop_x'], 'y' => (float) $item['crop_y'], 'w' => (float) $item['crop_w'], 'h' => (float) $item['crop_h']];
            if ($b > 0) {
                // có viền: không tràn; khung cắt thu lại quanh tâm cho đúng tỉ lệ phần ảnh bên trong viền
                $sw = $iw * $crop['w'] / 100;
                $sh = $ih * $crop['h'] / 100;
                $cx = $iw * $crop['x'] / 100 + $sw / 2;
                $cy = $ih * $crop['y'] / 100 + $sh / 2;
                $want = ($pw - 2 * $b) / ($ph - 2 * $b);
                if ($sw / $sh > $want) {
                    $sw = $sh * $want;
                } else {
                    $sh = $sw / $want;
                }
                self::resample($out, $img, $ax, $ay, (int) round($cx - $sw / 2), (int) round($cy - $sh / 2), max(1, (int) round($sw)), max(1, (int) round($sh)), $aw, $ah);
            } else {
                [$x0, $y0, $x1, $y1] = self::bleedSource($iw, $ih, $crop, $pw, $ph, $pb);
                $sx = max(0, (int) round($x0));
                $sy = max(0, (int) round($y0));
                self::resample($out, $img, 0, 0, $sx, $sy, max(1, min($iw - $sx, (int) round($x1 - $x0))), max(1, min($ih - $sy, (int) round($y1 - $y0))), $W, $H);
            }
        }
        imagedestroy($img);
        if ($p['filter'] === 'bw') {
            imagefilter($out, IMG_FILTER_GRAYSCALE);
        } elseif ($p['filter'] === 'sepia') {
            imagefilter($out, IMG_FILTER_GRAYSCALE);
            imagefilter($out, IMG_FILTER_COLORIZE, 90, 55, 15);
        }
        if ($dpi >= 200 && Settings::get('sharpen') === '1') {
            $out = self::sharpen($out, min($pw, $ph));
        }
        if ($p['date'] && !empty($photo['taken_at'])) {
            self::dateStamp($out, (string) $photo['taken_at'], $ax + $aw, $ay + $ah, min($pw, $ph) - 2 * $b, $dpi);
        }
        return $out;
    }

    /**
     * Ảnh thẻ đã xử lý (đúng tỉ lệ mẫu) đặt KHÍT vùng pw×ph mm, không phóng, không cắt — để giữ đúng tỉ lệ đầu của mẫu.
     * Phần tràn lấy bằng cách kéo dài hàng / cột điểm ảnh ở mép (mép ảnh thẻ là màu nền), nên cắt lệch dao vẫn ra màu nền.
     * @param array{0:float,1:float,2:float,3:float} $pb
     */
    public static function idImage(string $src, float $pw, float $ph, array $pb, int $dpi): \GdImage
    {
        $img = @imagecreatefromjpeg($src);
        if (!$img) {
            throw new \RuntimeException('cannot read upload');
        }
        [$L, $T, $R, $B] = $pb;
        $W = self::pxF($pw + $L + $R, $dpi);
        $H = self::pxF($ph + $T + $B, $dpi);
        $x = (int) round($L / 25.4 * $dpi);
        $y = (int) round($T / 25.4 * $dpi);
        $w = self::pxF($pw, $dpi);
        $h = self::pxF($ph, $dpi);
        $out = imagecreatetruecolor($W, $H);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        $iw = imagesx($img);
        $ih = imagesy($img);
        self::resample($out, $img, $x, $y, 0, 0, $iw, $ih, $w, $h);
        imagedestroy($img);
        // kéo dài mép: trái, phải (cả chiều cao vùng ảnh), rồi trên, dưới (cả chiều rộng tờ, gồm góc)
        if ($x > 0) {
            imagecopyresized($out, $out, 0, $y, $x, $y, $x, $h, 1, $h);
        }
        if ($W - $x - $w > 0) {
            imagecopyresized($out, $out, $x + $w, $y, $x + $w - 1, $y, $W - $x - $w, $h, 1, $h);
        }
        if ($y > 0) {
            imagecopyresized($out, $out, 0, 0, 0, $y, $W, $y, $W, 1);
        }
        if ($H - $y - $h > 0) {
            imagecopyresized($out, $out, 0, $y + $h, 0, $y + $h - 1, $W, $H - $y - $h, $W, 1);
        }
        return $out;
    }

    public const PREVIEW_DPI = 80;

    /**
     * Ảnh xem trước một dòng (khách bấm "Xem bản in"): giấy theo hướng của dòng, 80 DPI, có nhúng hồ sơ sRGB.
     * $it: một phần tử của Cart::items(). Trả về đường dẫn file cache.
     */
    public static function preview(array $it): string
    {
        $photo = $it['photo'];
        $type = (string) ($it['size']['product_type'] ?? 'print');
        $item = [
            'product_type' => $type,
            'fit_mode' => $it['fit'], 'w_mm' => $it['size']['w_mm'], 'h_mm' => $it['size']['h_mm'],
            'params' => Design::is($type) ? ($it['params'] ?? []) : self::params($it['params'] ?? []),
            'crop_x' => $it['crop']['x'], 'crop_y' => $it['crop']['y'], 'crop_w' => $it['crop']['w'], 'crop_h' => $it['crop']['h'],
        ];
        $photos = $it['photos'] ?? [(int) ($photo['id'] ?? 0) => $photo];
        $files = implode(',', array_map(fn ($p) => substr((string) $p['file'], 0, 32), $photos));
        $key = substr((string) $photo['file'], 0, 32) . '-' . substr(sha1((string) json_encode($item) . $files), 0, 16);
        $dir = Config::storage('preview');
        $path = $dir . '/' . $key . '.jpg';
        if (is_file($path)) {
            return $path;
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        [$pw, $ph] = self::itemPaper($photo, $item);
        $img = self::lineImage($photo, $item, $pw, $ph, [0.0, 0.0, 0.0, 0.0], self::PREVIEW_DPI, $photos);
        Color::writeJpeg($img, $path . '.tmp', 85);
        imagedestroy($img);
        rename($path . '.tmp', $path);
        return $path;
    }

    /**
     * Khổ giấy của dòng theo hướng sẽ in (mm): ảnh in thường theo hướng ảnh / lựa chọn của khách; polaroid / collage / sticker
     * theo Design::paper. @return array{0:float,1:float}
     */
    public static function itemPaper(array $photo, array $item): array
    {
        $type = (string) ($item['product_type'] ?? 'print');
        if (Design::is($type)) {
            return Design::paper($type, (float) $item['w_mm'], (float) $item['h_mm'], Design::params($item['params'] ?? null));
        }
        $p = self::params($item['params'] ?? null);
        [$rw, $rh] = self::rotatedDims((int) $photo['w_px'], (int) $photo['h_px'], $p['rotate']);
        return self::linePaper($rw, $rh, (float) $item['w_mm'], (float) $item['h_mm'], $p['landscape']);
    }

    /** Thu nhỏ nhiều bước (mỗi bước một nửa) rồi mới về đúng cỡ, tránh răng cưa khi thu nhỏ mạnh (SPEC 9). */
    public static function resample(\GdImage $dst, \GdImage $src, int $dx, int $dy, int $sx, int $sy, int $sw, int $sh, int $dw, int $dh): void
    {
        $tmp = null;
        while ($sw >= 2 * $dw && $sh >= 2 * $dh && $dw > 0 && $dh > 0) {
            $tw = (int) ceil($sw / 2);
            $th = (int) ceil($sh / 2);
            $half = imagecreatetruecolor($tw, $th);
            imagecopyresampled($half, $src, 0, 0, $sx, $sy, $tw, $th, $sw, $sh);
            if ($tmp !== null) {
                imagedestroy($tmp);
            }
            $tmp = $src = $half;
            $sx = $sy = 0;
            $sw = $tw;
            $sh = $th;
        }
        imagecopyresampled($dst, $src, $dx, $dy, $sx, $sy, $dw, $dh, $sw, $sh);
        if ($tmp !== null) {
            imagedestroy($tmp);
        }
    }

    /**
     * Làm nét nhẹ cho in (unsharp mask), mạnh hơn chút với khổ lớn. Imagick nếu có, không thì tích chập GD.
     * $shortMm: cạnh ngắn của giấy.
     */
    public static function sharpen(\GdImage $img, float $shortMm): \GdImage
    {
        if (extension_loaded('imagick') && Color::$forceNoImagick !== true && function_exists('imagebmp')) {
            try {
                ob_start();
                imagebmp($img, null, false);
                $bmp = (string) ob_get_clean();
                $im = new \Imagick();
                $im->readImageBlob($bmp);
                $sigma = max(0.5, min(1.5, 0.5 + 0.5 * $shortMm / 100));
                $im->unsharpMaskImage(0, $sigma, 0.6, 0.02);
                $im->setImageFormat('bmp');
                $res = @imagecreatefromstring($im->getImageBlob());
                $im->clear();
                if ($res instanceof \GdImage) {
                    imagedestroy($img);
                    return $res;
                }
            } catch (\Throwable $e) {
                Log::error('sharpen_imagick_failed', ['msg' => $e->getMessage()]);
            }
        }
        imageconvolution($img, [[0, -1, 0], [-1, 12, -1], [0, -1, 0]], 8, 0);
        return $img;
    }

    /** Ghi ngày chụp kiểu máy phim (chữ cam, góc dưới phải vùng ảnh), font tự host resources/fonts/date-stamp.ttf. */
    public static function dateStamp(\GdImage $img, string $takenAt, int $right, int $bottom, float $shortMm, int $dpi): void
    {
        $font = APP_ROOT . '/resources/fonts/date-stamp.ttf';
        $t = strtotime($takenAt);
        if (!is_file($font) || $t === false || !function_exists('imagettftext')) {
            return;
        }
        $text = "'" . date('y n j', $t);
        $hMm = max(2.2, min(6.0, $shortMm * 0.035)); // chiều cao chữ số
        $hPx = $hMm / 25.4 * $dpi;
        $pt = $hPx / 0.73 * 72 / 96;               // GD: cỡ chữ theo point ở 96 DPI; chữ số cao ~0,73 em
        $box = imagettfbbox($pt, 0, $font, $text);
        if ($box === false) {
            return;
        }
        $tw = $box[2] - $box[0];
        $pad = (int) round($hPx * 0.9);
        $x = $right - $pad - $tw;
        $y = $bottom - $pad;
        $glow = imagecolorallocatealpha($img, 255, 120, 20, 90);
        foreach ([[-1, 0], [1, 0], [0, -1], [0, 1]] as [$ox, $oy]) {
            imagettftext($img, $pt, 0, $x + $ox * max(1, (int) ($hPx / 14)), $y + $oy * max(1, (int) ($hPx / 14)), $glow, $font, $text);
        }
        imagettftext($img, $pt, 0, $x, $y, imagecolorallocate($img, 255, 140, 30), $font, $text);
    }

    public const ROTATIONS = [0, 90, 180, 270];
    public const FILTERS = ['none', 'bw', 'sepia'];
    public const BORDERS = [0, 3, 5];

    /**
     * Tham số chỉnh ảnh của một dòng in (SPEC 3.3), từ JSON trong order_items.params hoặc mảng khách gửi.
     * landscape null = giấy theo chiều ảnh (sau khi xoay).
     * @return array{rotate:int, landscape:?bool, filter:string, border:int, date:bool}
     */
    public static function params(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        $raw = is_array($raw) ? $raw : [];
        $rot = (int) ($raw['rotate'] ?? 0);
        $border = (int) ($raw['border'] ?? 0);
        $land = $raw['landscape'] ?? null;
        return [
            'rotate' => in_array($rot, self::ROTATIONS, true) ? $rot : 0,
            'landscape' => $land === null || $land === '' ? null : (bool) $land,
            'filter' => in_array($raw['filter'] ?? 'none', self::FILTERS, true) ? (string) ($raw['filter'] ?? 'none') : 'none',
            'border' => in_array($border, self::BORDERS, true) ? $border : 0,
            'date' => !empty($raw['date']),
        ];
    }

    /** Tham số mặc định thì không cần lưu. */
    public static function paramsJson(array $p): ?string
    {
        $p = self::params($p);
        return $p === self::params([]) ? null : (string) json_encode($p);
    }

    /** @return array{0:int,1:int} kích thước ảnh sau khi xoay (theo chiều kim đồng hồ) */
    public static function rotatedDims(int $iw, int $ih, int $rotate): array
    {
        return $rotate % 180 === 0 ? [$iw, $ih] : [$ih, $iw];
    }

    /** @return array{0:float,1:float} kích thước giấy (mm) theo hướng: null = theo chiều ảnh đã xoay */
    public static function linePaper(int $rw, int $rh, float $w, float $h, ?bool $landscape): array
    {
        $short = min($w, $h);
        $long = max($w, $h);
        $land = $landscape ?? ($rw > $rh);
        return $land ? [$long, $short] : [$short, $long];
    }

    /** Khung phủ kín giấy (pw×ph đã theo hướng), đặt giữa ảnh. @return array{x:float,y:float,w:float,h:float} */
    public static function cropIn(int $rw, int $rh, float $pw, float $ph): array
    {
        $paperRatio = $pw / $ph;
        $imgRatio = $rw / $rh;
        if ($imgRatio > $paperRatio) {
            $wPct = $paperRatio / $imgRatio * 100;
            return ['x' => (100 - $wPct) / 2, 'y' => 0.0, 'w' => $wPct, 'h' => 100.0];
        }
        $hPct = $imgRatio / $paperRatio * 100;
        return ['x' => 0.0, 'y' => (100 - $hPct) / 2, 'w' => 100.0, 'h' => $hPct];
    }

    /**
     * Cắt thông minh (SPEC 3.3): khung lớn nhất đúng tỉ lệ giấy, dịch để giữ trọn các khuôn mặt (kèm tóc phía trên),
     * khuôn mặt nằm hơi cao hơn giữa khung. Không có khuôn mặt thì đặt giữa như v1. Hàm thuần, khớp geometry.js.
     * @param list<array{0:float,1:float,2:float,3:float}> $faces hộp [x, y, w, h] tỉ lệ 0…1 trên ảnh ĐÃ XOAY
     * @return array{x:float,y:float,w:float,h:float}
     */
    public static function smartCrop(int $rw, int $rh, float $pw, float $ph, array $faces): array
    {
        $c = self::cropIn($rw, $rh, $pw, $ph);
        if (!$faces) {
            return $c;
        }
        $x0 = 100.0;
        $y0 = 100.0;
        $x1 = 0.0;
        $y1 = 0.0;
        foreach ($faces as [$fx, $fy, $fw, $fh]) {
            $x0 = min($x0, ($fx - 0.15 * $fw) * 100);
            $x1 = max($x1, ($fx + 1.15 * $fw) * 100);
            $y0 = min($y0, ($fy - 0.45 * $fh) * 100);
            $y1 = max($y1, ($fy + 1.10 * $fh) * 100);
        }
        $x0 = max(0.0, $x0);
        $y0 = max(0.0, $y0);
        $x1 = min(100.0, $x1);
        $y1 = min(100.0, $y1);
        $clamp = fn (float $v, float $lo, float $hi): float => max($lo, min($hi, $v));
        if ($c['w'] < 100) {
            $x = ($x0 + $x1) / 2 - $c['w'] / 2;
            if ($x1 - $x0 <= $c['w']) {
                $x = $clamp($x, $x1 - $c['w'], $x0);
            }
            $c['x'] = $clamp($x, 0.0, 100 - $c['w']);
        }
        if ($c['h'] < 100) {
            $y = ($y0 + $y1) / 2 - 0.45 * $c['h'];
            if ($y1 - $y0 <= $c['h']) {
                $y = $clamp($y, $y1 - $c['h'], $y0);
            }
            $c['y'] = $clamp($y, 0.0, 100 - $c['h']);
        }
        return $c;
    }

    /**
     * Đổi hộp khuôn mặt (tỉ lệ trên ảnh đã lưu) sang ảnh đã xoay $rotate° theo chiều kim đồng hồ.
     * @param list<array{0:float,1:float,2:float,3:float}> $faces
     * @return list<array{0:float,1:float,2:float,3:float}>
     */
    public static function rotateFaces(array $faces, int $rotate): array
    {
        return array_map(fn ($f) => match ($rotate) {
            90 => [1 - ($f[1] + $f[3]), $f[0], $f[3], $f[2]],
            180 => [1 - ($f[0] + $f[2]), 1 - ($f[1] + $f[3]), $f[2], $f[3]],
            270 => [$f[1], 1 - ($f[0] + $f[2]), $f[3], $f[2]],
            default => $f,
        }, $faces);
    }

    public const FACE_MODEL = '/public/assets/vendor/mediapipe/blaze_face_short_range.tflite';

    /** Model phát hiện khuôn mặt (MediaPipe, tự host — scripts/vendor-mediapipe.sh) đã có trên máy chủ chưa. */
    public static function faceModelReady(): bool
    {
        return is_file(APP_ROOT . self::FACE_MODEL) && is_file(APP_ROOT . '/public/assets/vendor/mediapipe/vision_bundle.mjs');
    }

    /** Kiểm và chuẩn hoá danh sách khuôn mặt khách gửi (JSON [[x,y,w,h],…] tỉ lệ 0…1, tối đa 20). Null nếu rỗng/sai. */
    public static function sanitizeFaces(string $json): ?string
    {
        $d = json_decode($json, true);
        if (!is_array($d)) {
            return null;
        }
        $out = [];
        foreach (array_slice($d, 0, 20) as $f) {
            if (!is_array($f) || count($f) !== 4) {
                continue;
            }
            $f = array_map(fn ($v) => is_numeric($v) ? round((float) $v, 4) : -1.0, array_values($f));
            if ($f[0] < 0 || $f[1] < 0 || $f[2] <= 0.005 || $f[3] <= 0.005 || $f[0] + $f[2] > 1.001 || $f[1] + $f[3] > 1.001) {
                continue;
            }
            $out[] = $f;
        }
        return $out ? (string) json_encode($out) : null;
    }

    /** @return list<array{0:float,1:float,2:float,3:float}> khuôn mặt đã lưu của ảnh */
    public static function faces(array $photo): array
    {
        $d = json_decode((string) ($photo['faces'] ?? ''), true);
        return is_array($d) ? array_values(array_filter($d, fn ($f) => is_array($f) && count($f) === 4)) : [];
    }

    /**
     * Hình học đầy đủ của một dòng in: ảnh đã xoay, giấy theo hướng, khung cắt đã kiểm (khung sai → khung mặc định,
     * cắt thông minh nếu có khuôn mặt và đang bật), cảnh báo ảnh nhỏ.
     * @return array{rw:int, rh:int, pw:float, ph:float, crop:array{x:float,y:float,w:float,h:float}, dpi:float, low:bool}
     */
    public static function lineGeometry(array $photo, float $wMm, float $hMm, array $params, string $fit, ?array $rawCrop, bool $smart): array
    {
        $p = self::params($params);
        [$rw, $rh] = self::rotatedDims((int) $photo['w_px'], (int) $photo['h_px'], $p['rotate']);
        [$pw, $ph] = self::linePaper($rw, $rh, $wMm, $hMm, $p['landscape']);
        if ($fit === 'fit') {
            $crop = ['x' => 0.0, 'y' => 0.0, 'w' => 100.0, 'h' => 100.0];
            $dpi = 25.4 / min($pw / $rw, $ph / $rh);
        } else {
            $def = $smart ? self::smartCrop($rw, $rh, $pw, $ph, self::rotateFaces(self::faces($photo), $p['rotate'])) : self::cropIn($rw, $rh, $pw, $ph);
            $crop = self::checkCrop($rawCrop, $rw, $rh, $pw, $ph) ?? $def;
            $dpi = min($rw * $crop['w'] / 100 / ($pw / 25.4), $rh * $crop['h'] / 100 / ($ph / 25.4));
        }
        return ['rw' => $rw, 'rh' => $rh, 'pw' => $pw, 'ph' => $ph, 'crop' => $crop, 'dpi' => $dpi, 'low' => $dpi < self::WARN_DPI];
    }

    /** Khung khách gửi hợp lệ (trong ảnh, đúng tỉ lệ giấy ±2 %) thì trả lại, sai thì null. */
    private static function checkCrop(?array $c, int $rw, int $rh, float $pw, float $ph): ?array
    {
        if (!is_array($c)) {
            return null;
        }
        $n = [];
        foreach (['x', 'y', 'w', 'h'] as $k) {
            if (!isset($c[$k]) || !is_numeric($c[$k])) {
                return null;
            }
            $n[$k] = (float) $c[$k];
        }
        if ($n['w'] < 5 || $n['h'] < 5 || $n['x'] < -0.01 || $n['y'] < -0.01 || $n['x'] + $n['w'] > 100.01 || $n['y'] + $n['h'] > 100.01) {
            return null;
        }
        if (abs(($n['w'] * $rw) / ($n['h'] * $rh) / ($pw / $ph) - 1) > 0.02) {
            return null;
        }
        return ['x' => max(0.0, $n['x']), 'y' => max(0.0, $n['y']), 'w' => min(100.0, $n['w']), 'h' => min(100.0, $n['h'])];
    }

    /** Số pixel cho một đoạn mm (số thực) ở 300 DPI. */
    public static function pxF(float $mm, int $dpi = self::PRINT_DPI): int
    {
        return max(1, (int) round($mm / 25.4 * $dpi));
    }

    /**
     * Vùng ảnh gốc (pixel, số thực) cần lấy để dựng một tấm in tràn có phần tràn [trái, trên, phải, dưới] mm,
     * theo hướng giấy (pw×ph mm). Phần tràn lấy thêm ảnh quanh khung cắt khách chọn; nếu khung cắt sát mép ảnh
     * không đủ ảnh để lấy thêm thì phóng nhẹ quanh tâm khung (tối đa bằng tỉ lệ phần tràn / cạnh giấy, ~1–2 %).
     * @param array{x:float|string,y:float|string,w:float|string,h:float|string} $crop khung cắt theo %
     * @param array{0:float,1:float,2:float,3:float} $bleed
     * @return array{0:float,1:float,2:float,3:float} x0, y0, x1, y1
     */
    public static function bleedSource(int $iw, int $ih, array $crop, float $pw, float $ph, array $bleed): array
    {
        [$l, $t, $r, $b] = $bleed;
        $sw = $iw * (float) $crop['w'] / 100;
        $sh = $ih * (float) $crop['h'] / 100;
        $cx = $iw * (float) $crop['x'] / 100 + $sw / 2;
        $cy = $ih * (float) $crop['y'] / 100 + $sh / 2;
        $kx = $sw / $pw;
        $ky = $sh / $ph;
        // tỉ lệ thu nhỏ chung f ≤ 1 để vùng mở rộng nằm trong ảnh
        $f = 1.0;
        $lim = [
            [$cx, $kx * ($l + $pw / 2)], [$iw - $cx, $kx * ($r + $pw / 2)],
            [$cy, $ky * ($t + $ph / 2)], [$ih - $cy, $ky * ($b + $ph / 2)],
        ];
        foreach ($lim as [$room, $need]) {
            if ($need > 0 && $room < $need) {
                $f = min($f, max(0.0, $room) / $need);
            }
        }
        $kx *= $f;
        $ky *= $f;
        return [$cx - $kx * ($l + $pw / 2), $cy - $ky * ($t + $ph / 2), $cx + $kx * ($r + $pw / 2), $cy + $ky * ($b + $ph / 2)];
    }

    /**
     * Dựng ảnh một tấm để đặt lên tờ ghép: đúng hướng ô trên tờ (slotW×slotH mm), kèm phần tràn theo cạnh của ô.
     * Ảnh ra có (slotW + trái + phải) × (slotH + trên + dưới) mm ở 300 DPI, JPEG chất lượng 95.
     * @param array{0:float,1:float,2:float,3:float} $bleed phần tràn theo hướng Ô [trái, trên, phải, dưới]
     */
    public static function renderPiece(array $photo, array $item, float $slotW, float $slotH, array $bleed, string $dest, array $photos = []): void
    {
        [$pw, $ph] = self::itemPaper($photo, $item);
        $rotate = abs($pw - $ph) > 0.01 && abs($slotW - $slotH) > 0.01 && (($slotW > $slotH) !== ($pw > $ph));
        // kích thước giấy theo ô (ô có thể là tấm A4 thu nhỏ khi tắt in không lề)
        [$pw, $ph] = $rotate ? [$slotH, $slotW] : [$slotW, $slotH];
        // Đổi phần tràn từ hướng ô sang hướng giấy. Ảnh giấy được xoay 90° theo chiều kim đồng hồ khi đặt vào ô:
        // cạnh trái giấy → cạnh trên ô, cạnh trên → phải, cạnh phải → dưới, cạnh dưới → trái.
        [$L, $T, $R, $B] = $bleed;
        $pb = $rotate ? [$T, $R, $B, $L] : [$L, $T, $R, $B];
        // viền trắng / giữ trọn ảnh: lineImage để phần tràn trắng (mép tấm vốn là màu trắng)
        $out = self::lineImage($photo, $item, $pw, $ph, $pb, self::PRINT_DPI, $photos);
        if ($rotate) {
            $rot = imagerotate($out, -90, 0);
            imagedestroy($out);
            $out = $rot;
        }
        imageresolution($out, self::PRINT_DPI, self::PRINT_DPI);
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $tmp = $dest . '.tmp';
        if (!Color::writeJpeg($out, $tmp, 95)) {
            imagedestroy($out);
            throw new \RuntimeException('cannot write piece');
        }
        imagedestroy($out);
        rename($tmp, $dest);
    }

    private static function exifOrientation(string $path): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path);
        return (int) ($exif['Orientation'] ?? 1);
    }

    private static function orient(\GdImage $img, int $o): \GdImage
    {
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
        if ($edge >= self::MAX_EDGE) {
            imagedestroy($img);
        }
        return $out;
    }
}
