<?php
declare(strict_types=1);

namespace App;

/**
 * Vẽ chữ nhiều thứ tiếng lên ảnh GD (biên nhận PDF, chú thích polaroid / collage), chỉ cần GD + FreeType.
 * Phông tự host trong resources/fonts (scripts/dev/build-fonts.py):
 *   text-sans.ttf / text-sans-bold.ttf  Latin, tiếng Việt, Cyrillic          (kiểu chữ "sans" / "bold")
 *   caption-serif.ttf, caption-hand.ttf  Latin, tiếng Việt, Cyrillic          (kiểu chữ "serif" / "hand", chú thích)
 *   text-cjk.otf                         Hán giản thể (GB2312), Hangul, kana, dấu câu CJK (mọi kiểu chữ)
 * Chuỗi được chia thành đoạn theo bảng chữ; đoạn CJK dùng phông CJK (không có bản đậm: đậm giả bằng vẽ lệch 1 px).
 * Ký tự ngoài bộ phông (vd Hán phồn thể hiếm) hiện ô trống — xem docs/I18N.md.
 * Mọi kích thước tính bằng điểm ảnh (px).
 */
final class TextRender
{
    private const CJK = '/[\x{1100}-\x{11FF}\x{2E80}-\x{A4CF}\x{A960}-\x{A97F}\x{AC00}-\x{D7FF}\x{F900}-\x{FAFF}\x{FE30}-\x{FE4F}\x{FF00}-\x{FFEF}\x{20000}-\x{2FFFF}]/u';

    /** Kiểu chữ chọn được cho chú thích (SPEC 5): mã → phông Latin/Việt/Cyrillic; chữ CJK luôn dùng text-cjk.otf. */
    public const FACES = ['sans', 'serif', 'hand'];

    public static function font(string $kind): string
    {
        return APP_ROOT . '/resources/fonts/' . match ($kind) {
            'bold' => 'text-sans-bold.ttf',
            'cjk' => 'text-cjk.otf',
            'serif' => 'caption-serif.ttf',
            'hand' => 'caption-hand.ttf',
            default => 'text-sans.ttf',
        };
    }

    /**
     * Ký tự trong chuỗi mà phông của kiểu chữ $face không vẽ được (theo đúng cách TextRender chia đoạn phông), không lặp.
     * Khoảng trắng và ký tự điều khiển bỏ qua. Dùng để báo khách trước khi đặt (SPEC 5).
     * @return list<string>
     */
    public static function missing(string $s, string $face = 'sans'): array
    {
        $out = [];
        foreach (self::runs($s, false, $face) as [$kind, $text]) {
            foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
                if (preg_match('/^[\s\p{Cc}\x{200B}-\x{200D}\x{FE0F}]$/u', $ch) || isset($out[$ch])) {
                    continue;
                }
                $cp = mb_ord($ch, 'UTF-8');
                if ($cp === false || !FontCmap::has(self::font($kind), $cp)) {
                    $out[$ch] = true;
                }
            }
        }
        return array_map('strval', array_keys($out));
    }

    public static function available(): bool
    {
        return function_exists('imagettftext') && is_file(self::font('sans')) && is_file(self::font('cjk'));
    }

    /**
     * Chia chuỗi thành đoạn cùng phông (hàm thuần).
     * @return list<array{0:string, 1:string}> [loại phông 'sans'|'bold'|'cjk', chữ]
     */
    public static function runs(string $s, bool $bold = false, string $face = 'sans'): array
    {
        $out = [];
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $face = in_array($face, self::FACES, true) ? $face : 'sans';
        foreach ($chars as $ch) {
            $kind = preg_match(self::CJK, $ch) ? 'cjk' : ($bold ? 'bold' : $face);
            $n = count($out);
            if ($n > 0 && $out[$n - 1][0] === $kind) {
                $out[$n - 1][1] .= $ch;
            } else {
                $out[] = [$kind, $ch];
            }
        }
        return $out;
    }

    /** GD đo cỡ chữ theo point ở 96 dpi. */
    private static function pt(float $px): float
    {
        return $px * 72 / 96;
    }

    public static function width(string $s, float $px, bool $bold = false, string $face = 'sans'): int
    {
        $w = 0;
        foreach (self::runs($s, $bold, $face) as [$kind, $text]) {
            $box = imagettfbbox(self::pt($px), 0, self::font($kind), $text);
            $w += $box === false ? 0 : (int) $box[2];
        }
        return $w;
    }

    /**
     * Vẽ một dòng, $y là đường chân chữ. $align: L | R | C (theo $x). Trả về x cuối dòng.
     */
    public static function draw(\GdImage $im, string $s, float $px, int $x, int $y, int $color, bool $bold = false, string $align = 'L', string $face = 'sans'): int
    {
        if ($align !== 'L') {
            $w = self::width($s, $px, $bold, $face);
            $x -= $align === 'R' ? $w : intdiv($w, 2);
        }
        foreach (self::runs($s, $bold, $face) as [$kind, $text]) {
            $box = imagettftext($im, self::pt($px), 0, $x, $y, $color, self::font($kind), $text);
            if ($kind === 'cjk' && $bold) {
                imagettftext($im, self::pt($px), 0, $x + 1, $y, $color, self::font($kind), $text);
            }
            $x = $box === false ? $x : (int) $box[2];
        }
        return $x;
    }

    /**
     * Ngắt dòng theo bề rộng: ngắt ở khoảng trắng; chữ CJK ngắt được giữa hai chữ bất kỳ; từ quá dài bị cắt cứng.
     * @return list<string>
     */
    public static function wrap(string $s, float $px, int $maxW, bool $bold = false, string $face = 'sans'): array
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if ($s === '') {
            return [''];
        }
        // Mỗi "mẩu" là một từ (Latin, Cyrillic, Hangul — tiếng Hàn ngắt ở khoảng trắng) kèm khoảng trắng sau, hoặc một chữ Hán / kana
        preg_match_all('/[\x{2E80}-\x{A4CF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]|[^\s\x{2E80}-\x{A4CF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]+\s?|\s/u', $s, $m);
        $lines = [];
        $cur = '';
        foreach ($m[0] as $piece) {
            if (self::width(rtrim($cur . $piece), $px, $bold, $face) <= $maxW) {
                $cur .= $piece;
                continue;
            }
            if (trim($cur) !== '') {
                $lines[] = rtrim($cur);
                $cur = '';
            }
            $piece = ltrim($piece);
            // Mẩu dài hơn cả dòng: cắt theo ký tự
            while (self::width(rtrim($piece), $px, $bold, $face) > $maxW && mb_strlen($piece) > 1) {
                $cut = mb_strlen($piece) - 1;
                while ($cut > 1 && self::width(mb_substr($piece, 0, $cut), $px, $bold, $face) > $maxW) {
                    $cut--;
                }
                $lines[] = mb_substr($piece, 0, $cut);
                $piece = mb_substr($piece, $cut);
            }
            $cur = $piece;
        }
        if (trim($cur) !== '') {
            $lines[] = rtrim($cur);
        }
        return $lines ?: [''];
    }

    /**
     * Ảnh GD → điểm ảnh xám 8 bit liên tiếp (từ trên xuống), để nhúng PDF bằng Pdf::grayZlib.
     * Nhanh nhờ GD lượng tử hoá + xuất BMP 8 bit (không duyệt từng điểm ảnh bằng PHP).
     */
    public static function grayBytes(\GdImage $im): string
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $pal = imagecreatetruecolor($w, $h);
        imagecopy($pal, $im, 0, 0, 0, 0, $w, $h);
        imagefilter($pal, IMG_FILTER_GRAYSCALE);
        imagetruecolortopalette($pal, false, 256);
        $map = '';
        $n = imagecolorstotal($pal);
        for ($i = 0; $i < 256; $i++) {
            if ($i < $n) {
                $c = imagecolorsforindex($pal, $i);
                $map .= chr((int) round(($c['red'] + $c['green'] + $c['blue']) / 3));
            } else {
                $map .= chr(255);
            }
        }
        ob_start();
        imagebmp($pal, null, false);
        $bmp = (string) ob_get_clean();
        $off = unpack('V', substr($bmp, 10, 4))[1];
        $bpp = unpack('v', substr($bmp, 28, 2))[1];
        if ($bpp !== 8) {
            // Bản GD khác xuất BMP kiểu khác: chậm hơn nhưng chắc chắn đúng
            $out = '';
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $out .= $map[imagecolorat($pal, $x, $y)];
                }
            }
            imagedestroy($pal);
            return $out;
        }
        $row = (($w * 8 + 31) >> 5) << 2;
        $out = '';
        for ($y = $h - 1; $y >= 0; $y--) {
            $out .= substr($bmp, $off + $y * $row, $w);
        }
        imagedestroy($pal);
        $idx = '';
        for ($i = 0; $i < 256; $i++) {
            $idx .= chr($i);
        }
        return strtr($out, $idx, $map);
    }
}
