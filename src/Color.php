<?php
declare(strict_types=1);

namespace App;

/**
 * Quản lý màu (SPEC 9): đọc hồ sơ màu ICC nhúng trong ảnh, chuyển sang sRGB khi máy chủ có Imagick,
 * và đánh dấu sRGB cho mọi file in (JPEG nhúng hồ sơ sRGB, PDF dùng ICCBased).
 * Không có Imagick: trình duyệt luôn mã hoá lại qua canvas với ảnh có hồ sơ khác sRGB (xem public/assets/js/icc.js).
 */
final class Color
{
    public const SRGB_FILE = '/resources/icc/sRGB.icc';

    private static ?string $srgb = null;
    public static ?bool $forceNoImagick = null; // test: giả lập máy chủ không có Imagick

    public static function srgbProfile(): string
    {
        return self::$srgb ??= (string) file_get_contents(APP_ROOT . self::SRGB_FILE);
    }

    /** Máy chủ chuyển được hồ sơ màu không (Imagick có Little CMS + có file hồ sơ sRGB). */
    public static function canConvert(): bool
    {
        if (self::$forceNoImagick === true || !extension_loaded('imagick') || !is_file(APP_ROOT . self::SRGB_FILE)) {
            return false;
        }
        $del = (string) (\Imagick::getConfigureOptions()['DELEGATES'] ?? '');
        return $del === '' || str_contains($del, 'lcms');
    }

    /** Hồ sơ ICC nhúng trong JPEG / PNG / WebP, null nếu không có. */
    public static function iccFromFile(string $path): ?string
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return null;
        }
        $head = (string) fread($fh, 16);
        fclose($fh);
        if (str_starts_with($head, "\xFF\xD8")) {
            return self::iccFromJpeg($path);
        }
        if (str_starts_with($head, "\x89PNG")) {
            return self::iccFromPng($path);
        }
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return self::iccFromWebp($path);
        }
        return null;
    }

    private static function iccFromJpeg(string $path): ?string
    {
        $d = (string) file_get_contents($path, false, null, 0, 4 * 1024 * 1024);
        $parts = [];
        $i = 2;
        $n = strlen($d);
        while ($i + 4 <= $n && $d[$i] === "\xFF") {
            $marker = ord($d[$i + 1]);
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $i += 2;
                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) {
                break; // hết phần đầu ảnh
            }
            $len = (ord($d[$i + 2]) << 8) | ord($d[$i + 3]);
            if ($len < 2) {
                break;
            }
            if ($marker === 0xE2 && substr($d, $i + 4, 12) === "ICC_PROFILE\0") {
                $parts[ord($d[$i + 16])] = substr($d, $i + 18, $len - 16);
            }
            $i += 2 + $len;
        }
        if (!$parts) {
            return null;
        }
        ksort($parts);
        return implode('', $parts);
    }

    private static function iccFromPng(string $path): ?string
    {
        $d = (string) file_get_contents($path, false, null, 0, 4 * 1024 * 1024);
        $i = 8;
        while ($i + 8 <= strlen($d)) {
            $len = unpack('N', substr($d, $i, 4))[1];
            $type = substr($d, $i + 4, 4);
            if ($type === 'iCCP') {
                $chunk = substr($d, $i + 8, $len);
                $z = strpos($chunk, "\0");
                if ($z === false) {
                    return null;
                }
                $icc = @gzuncompress(substr($chunk, $z + 2));
                return $icc === false ? null : $icc;
            }
            if ($type === 'IDAT' || $type === 'IEND') {
                return null;
            }
            $i += 12 + $len;
        }
        return null;
    }

    private static function iccFromWebp(string $path): ?string
    {
        $d = (string) file_get_contents($path, false, null, 0, 4 * 1024 * 1024);
        $i = 12;
        while ($i + 8 <= strlen($d)) {
            $type = substr($d, $i, 4);
            $len = unpack('V', substr($d, $i + 4, 4))[1];
            if ($type === 'ICCP') {
                return substr($d, $i + 8, $len);
            }
            $i += 8 + $len + ($len & 1);
        }
        return null;
    }

    /** Tên hồ sơ (thẻ "desc") và không gian màu. @return array{name:string, space:string} */
    public static function describe(string $icc): array
    {
        $space = strlen($icc) >= 20 ? trim(substr($icc, 16, 4)) : '';
        $name = '';
        if (strlen($icc) >= 132) {
            $count = unpack('N', substr($icc, 128, 4))[1];
            for ($t = 0; $t < min($count, 100); $t++) {
                $e = substr($icc, 132 + 12 * $t, 12);
                if (strlen($e) < 12 || substr($e, 0, 4) !== 'desc') {
                    continue;
                }
                ['o' => $off, 'l' => $len] = unpack('No/Nl', substr($e, 4, 8));
                $body = substr($icc, $off, $len);
                $type = substr($body, 0, 4);
                if ($type === 'desc' && strlen($body) >= 12) {
                    $n = unpack('N', substr($body, 8, 4))[1];
                    $name = rtrim(substr($body, 12, $n), "\0");
                } elseif ($type === 'mluc' && strlen($body) >= 28) {
                    ['n' => $recs] = unpack('Nn', substr($body, 8, 4));
                    if ($recs > 0) {
                        ['l' => $sl, 'o' => $so] = unpack('Nl/No', substr($body, 20, 8));
                        $name = (string) @mb_convert_encoding(substr($body, $so, $sl), 'UTF-8', 'UTF-16BE');
                    }
                }
                break;
            }
        }
        $name = trim((string) preg_replace('/[^\x20-\x7E]/', '', $name));
        return ['name' => mb_substr($name !== '' ? $name : 'không tên', 0, 60), 'space' => $space];
    }

    /** Ảnh không có hồ sơ được coi là sRGB (chuẩn của web). */
    public static function isSrgb(?string $icc): bool
    {
        if ($icc === null || $icc === '') {
            return true;
        }
        $d = self::describe($icc);
        if ($d['space'] !== '' && $d['space'] !== 'RGB') {
            return false;
        }
        return (bool) preg_match('/srgb|61966/i', $d['name']);
    }

    /**
     * Chuyển ảnh có hồ sơ khác sRGB sang sRGB bằng Imagick (Little CMS). Trả về đường dẫn file tạm (PNG, không mất chất lượng),
     * null nếu không cần / không làm được.
     */
    public static function toSrgb(string $path, ?string $icc): ?string
    {
        if ($icc === null || self::isSrgb($icc) || !self::canConvert()) {
            return null;
        }
        try {
            $im = new \Imagick($path);
            $im->profileImage('icc', self::srgbProfile());
            $im->setImageFormat('png');
            $im->setOption('png:compression-level', '1');
            $tmp = tempnam(sys_get_temp_dir(), 'srgb') . '.png';
            $im->writeImage($tmp);
            $im->clear();
            return $tmp;
        } catch (\Throwable $e) {
            Log::error('color_convert_failed', ['msg' => $e->getMessage()]);
            return null;
        }
    }

    /** Nhúng hồ sơ sRGB vào dữ liệu JPEG (đoạn APP2 ngay sau SOI/APP0). */
    public static function embedJpeg(string $jpeg): string
    {
        if (!str_starts_with($jpeg, "\xFF\xD8")) {
            return $jpeg;
        }
        $icc = self::srgbProfile();
        $seg = "\xFF\xE2" . pack('n', strlen($icc) + 16) . "ICC_PROFILE\0\x01\x01" . $icc;
        $pos = 2;
        if (substr($jpeg, 2, 2) === "\xFF\xE0") {
            $pos = 4 + ((ord($jpeg[4]) << 8) | ord($jpeg[5]));
        }
        return substr($jpeg, 0, $pos) . $seg . substr($jpeg, $pos);
    }

    /** Ghi GD ra JPEG có nhúng hồ sơ sRGB. */
    public static function writeJpeg(\GdImage $img, string $path, int $quality): bool
    {
        ob_start();
        $ok = imagejpeg($img, null, $quality);
        $data = (string) ob_get_clean();
        return $ok && file_put_contents($path, self::embedJpeg($data)) !== false;
    }
}
