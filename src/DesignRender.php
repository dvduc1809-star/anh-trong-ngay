<?php
declare(strict_types=1);

namespace App;

/**
 * Dựng ảnh polaroid / collage / sticker bằng GD (chỉ cần GD + FreeType) từ tham số đã kiểm (App\Design).
 * Cùng một hàm cho tấm in trên tờ ghép, file in rời và ảnh xem trước — khách thấy đúng thứ sẽ in (SPEC 3.4).
 *
 * Ảnh ra có kích thước (pw + trái + phải) × (ph + trên + dưới) mm ở $dpi; phần tràn [trái, trên, phải, dưới]:
 *  - polaroid: màu viền thẻ (lệch dao vẫn ra màu viền);
 *  - collage: màu nền;
 *  - sticker: ảnh tràn ra ngoài đường cắt một chút, ngoài nữa để trắng (decal không in), kèm đường cắt xám nhạt bám hình.
 */
final class DesignRender
{
    /** @var array<string, \GdImage> ảnh nguồn đã mở trong lượt dựng (collage dùng lại một ảnh nhiều ô) */
    private static array $open = [];

    /**
     * @param array $item dòng (order_items, hoặc dòng dựng từ giỏ khi xem trước): product_type, crop_*, params
     * @param array{0:float,1:float,2:float,3:float} $pb phần tràn mm
     * @param array<int, array> $photos ảnh của đơn theo id (collage cần ảnh của mọi ô)
     */
    public static function render(array $photo, array $item, float $pw, float $ph, array $pb, int $dpi, array $photos = []): \GdImage
    {
        @ini_set('memory_limit', '384M');
        $p = Design::params($item['params'] ?? null);
        $photos[(int) $photo['id']] = $photo;
        try {
            return match ((string) $item['product_type']) {
                'polaroid' => self::polaroid($photo, $item, $p, $pw, $ph, $pb, $dpi),
                'collage' => self::collage($p, $photos, $pw, $ph, $pb, $dpi),
                'sticker' => self::sticker($photo, $item, $p, $pw, $ph, $pb, $dpi),
                default => throw new \InvalidArgumentException('not a design item'),
            };
        } finally {
            foreach (self::$open as $im) {
                imagedestroy($im);
            }
            self::$open = [];
        }
    }

    private static function source(array $photo): \GdImage
    {
        $path = Images::path('uploads', (string) ($photo['file'] ?? ''));
        if ($path === null) {
            throw new HttpException(410, 'photos_deleted');
        }
        if (!isset(self::$open[$path])) {
            $im = @imagecreatefromjpeg($path);
            if (!$im) {
                throw new \RuntimeException('cannot read upload');
            }
            self::$open[$path] = $im;
        }
        return self::$open[$path];
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        $h = Design::color($hex, '#ffffff');
        return [(int) hexdec(substr($h, 1, 2)), (int) hexdec(substr($h, 3, 2)), (int) hexdec(substr($h, 5, 2))];
    }

    private static function canvas(float $pw, float $ph, array $pb, int $dpi, string $bg): \GdImage
    {
        [$L, $T, $R, $B] = $pb;
        $out = imagecreatetruecolor(Images::pxF($pw + $L + $R, $dpi), Images::pxF($ph + $T + $B, $dpi));
        [$r, $g, $b] = self::rgb($bg);
        imagefill($out, 0, 0, imagecolorallocate($out, $r, $g, $b));
        return $out;
    }

    private static function px(float $mm, int $dpi): int
    {
        return (int) round($mm / 25.4 * $dpi);
    }

    /**
     * Đặt phần ảnh theo khung cắt (% ảnh) vào ô x,y,w,h (mm, đã cộng phần tràn trái/trên), làm nét nếu là bản in.
     * @param array{x:float|string,y:float|string,w:float|string,h:float|string} $crop
     */
    private static function place(\GdImage $out, array $photo, array $crop, float $x, float $y, float $w, float $h, int $dpi): void
    {
        $src = self::source($photo);
        $iw = imagesx($src);
        $ih = imagesy($src);
        $dw = Images::pxF($w, $dpi);
        $dh = Images::pxF($h, $dpi);
        $sx = max(0, (int) round($iw * (float) $crop['x'] / 100));
        $sy = max(0, (int) round($ih * (float) $crop['y'] / 100));
        $sw = max(1, min($iw - $sx, (int) round($iw * (float) $crop['w'] / 100)));
        $sh = max(1, min($ih - $sy, (int) round($ih * (float) $crop['h'] / 100)));
        $tile = imagecreatetruecolor($dw, $dh);
        Images::resample($tile, $src, 0, 0, $sx, $sy, $sw, $sh, $dw, $dh);
        if ($dpi >= 200 && Settings::get('sharpen') === '1') {
            $tile = Images::sharpen($tile, min($w, $h));
        }
        imagecopy($out, $tile, self::px($x, $dpi), self::px($y, $dpi), 0, 0, $dw, $dh);
        imagedestroy($tile);
    }

    /** Khung cắt của ảnh chính lưu ở cột crop_* (hoặc khoá crop của dòng dựng từ giỏ). */
    private static function crop(array $item): array
    {
        return ['x' => (float) ($item['crop_x'] ?? 0), 'y' => (float) ($item['crop_y'] ?? 0), 'w' => (float) ($item['crop_w'] ?? 100), 'h' => (float) ($item['crop_h'] ?? 100)];
    }

    /* ---------------- polaroid ---------------- */

    private static function polaroid(array $photo, array $item, array $p, float $pw, float $ph, array $pb, int $dpi): \GdImage
    {
        $card = is_array($p['card'] ?? null) ? $p['card'] : Design::polaroidSpec(['w_mm' => $pw, 'h_mm' => $ph]);
        $spec = Design::polaroidSpec(['w_mm' => $pw, 'h_mm' => $ph, 'spec' => json_encode($card)]);
        $out = self::canvas($pw, $ph, $pb, $dpi, $spec['color']);
        [$L, $T] = $pb;
        [$wx, $wy, $ww, $wh] = $spec['window'];
        self::place($out, $photo, self::crop($item), $L + $wx, $T + $wy, $ww, $wh, $dpi);
        $cap = (string) ($p['caption'] ?? '');
        if ($cap !== '') {
            [$bx, $by, $bw, $bh] = Design::captionBand($spec, $pw, $ph);
            self::caption($out, $cap, (string) ($p['font'] ?? $spec['font']), $spec['font_mm'], $spec['text'], $L + $bx, $T + $by, $bw, $bh, 2, $dpi);
        }
        return $out;
    }

    /**
     * Vẽ chú thích canh giữa trong dải x,y,w,h (mm): tối đa $maxLines dòng; dài quá thì thu nhỏ chữ (tới 55 %) rồi mới cắt.
     */
    private static function caption(\GdImage $out, string $text, string $face, float $fontMm, string $color, float $x, float $y, float $w, float $h, int $maxLines, int $dpi): void
    {
        $px0 = $fontMm / 25.4 * $dpi;
        $maxW = max(1, self::px($w - 2.0, $dpi));
        $px = $px0;
        $lines = TextRender::wrap($text, $px, $maxW, false, $face);
        while ((count($lines) > $maxLines || $px * (1.25 * count($lines)) > $h / 25.4 * $dpi) && $px > 0.55 * $px0) {
            $px *= 0.92;
            $lines = TextRender::wrap($text, $px, $maxW, false, $face);
        }
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $last = $lines[$maxLines - 1];
            while (mb_strlen($last) > 1 && TextRender::width($last . '…', $px, false, $face) > $maxW) {
                $last = mb_substr($last, 0, -1);
            }
            $lines[$maxLines - 1] = rtrim($last) . '…';
        }
        [$r, $g, $b] = self::rgb($color);
        $col = imagecolorallocate($out, $r, $g, $b);
        $lh = 1.25 * $px;
        $top = $y / 25.4 * $dpi + ($h / 25.4 * $dpi - $lh * count($lines)) / 2;
        $cx = (int) round(($x + $w / 2) / 25.4 * $dpi);
        foreach ($lines as $i => $line) {
            // chân chữ ≈ 0,92 em dưới đỉnh dòng (khoảng trống trên/dưới chia đều trong dòng cao 1,25 em)
            $base = (int) round($top + $i * $lh + 0.125 * $px + 0.92 * $px);
            TextRender::draw($out, $line, $px, $cx, $base, $col, false, 'C', $face);
        }
    }

    /* ---------------- collage ---------------- */

    private static function collage(array $p, array $photos, float $pw, float $ph, array $pb, int $dpi): \GdImage
    {
        $bg = Design::color($p['bg'] ?? '', '#ffffff');
        $out = self::canvas($pw, $ph, $pb, $dpi, $bg);
        [$L, $T] = $pb;
        $cells = (array) ($p['cells'] ?? []);
        $layout = array_map(fn ($c) => array_map('floatval', (array) ($c['r'] ?? [0, 0, 100, 100])), $cells);
        $cap = (string) ($p['caption'] ?? '');
        $band = $cap !== '' ? Design::collageBand($pw, $ph) : 0.0;
        $rects = Design::cellRects($layout, $pw, $ph, (float) ($p['gap'] ?? 0), $band);
        $radius = (float) ($p['radius'] ?? 0);
        foreach ($rects as $i => [$x, $y, $w, $h]) {
            $ph0 = $photos[(int) ($cells[$i]['p'] ?? 0)] ?? null;
            if ($ph0 === null) {
                throw new HttpException(410, 'photos_deleted');
            }
            self::place($out, $ph0, (array) $cells[$i]['c'], $L + $x, $T + $y, $w, $h, $dpi);
            if ($radius > 0) {
                self::roundCorners($out, self::px($L + $x, $dpi), self::px($T + $y, $dpi), Images::pxF($w, $dpi), Images::pxF($h, $dpi), max(1, self::px($radius, $dpi)), $bg);
            }
        }
        if ($cap !== '') {
            // chữ sáng trên nền tối, chữ tối trên nền sáng
            $dark = array_sum(self::rgb($bg)) < 3 * 110;
            self::caption($out, $cap, (string) ($p['font'] ?? 'sans'), $band * 0.5, $dark ? '#f2f2f2' : '#333333', $L, $T + $ph - $band, $pw, $band, 1, $dpi);
        }
        return $out;
    }

    /** Bo góc ô ảnh: tô màu nền phần nằm ngoài cung tròn ở 4 góc (khử răng cưa bằng cách vẽ to 4 lần rồi thu nhỏ). */
    private static function roundCorners(\GdImage $out, int $x, int $y, int $w, int $h, int $r, string $bg): void
    {
        $r = min($r, intdiv(min($w, $h), 2));
        if ($r < 1) {
            return;
        }
        $k = 4;
        $big = imagecreatetruecolor($r * $k, $r * $k);
        imagealphablending($big, false);
        imagesavealpha($big, true);
        [$cr, $cg, $cb] = self::rgb($bg);
        imagefilledrectangle($big, 0, 0, $r * $k - 1, $r * $k - 1, imagecolorallocatealpha($big, $cr, $cg, $cb, 0));
        // lỗ tròn: tâm ở góc dưới phải của ô vuông (đây là góc trên trái của ảnh)
        imagefilledellipse($big, $r * $k, $r * $k, 2 * $r * $k, 2 * $r * $k, imagecolorallocatealpha($big, $cr, $cg, $cb, 127));
        $corner = imagecreatetruecolor($r, $r);
        imagealphablending($corner, false);
        imagesavealpha($corner, true);
        imagecopyresampled($corner, $big, 0, 0, 0, 0, $r, $r, $r * $k, $r * $k);
        imagedestroy($big);
        imagealphablending($out, true);
        foreach ([[0, $x, $y], [270, $x + $w - $r, $y], [180, $x + $w - $r, $y + $h - $r], [90, $x, $y + $h - $r]] as [$deg, $cx, $cy]) {
            $c = $deg === 0 ? $corner : imagerotate($corner, $deg, imagecolorallocatealpha($corner, 0, 0, 0, 127));
            imagealphablending($c, true);
            imagesavealpha($c, true);
            imagecopy($out, $c, $cx, $cy, 0, 0, $r, $r);
            if ($c !== $corner) {
                imagedestroy($c);
            }
        }
        imagedestroy($corner);
    }

    /* ---------------- sticker ---------------- */

    private static function sticker(array $photo, array $item, array $p, float $pw, float $ph, array $pb, int $dpi): \GdImage
    {
        [$L, $T, $R, $B] = $pb;
        $W = Images::pxF($pw + $L + $R, $dpi);
        $H = Images::pxF($ph + $T + $B, $dpi);
        $out = imagecreatetruecolor($W, $H);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        // ảnh phủ cả phần tràn (như tấm in tràn): lấy thêm ảnh quanh khung cắt
        $src = self::source($photo);
        $iw = imagesx($src);
        $ih = imagesy($src);
        [$x0, $y0, $x1, $y1] = Images::bleedSource($iw, $ih, self::crop($item), $pw, $ph, $pb);
        $sx = max(0, (int) round($x0));
        $sy = max(0, (int) round($y0));
        Images::resample($out, $src, 0, 0, $sx, $sy, max(1, min($iw - $sx, (int) round($x1 - $x0))), max(1, min($ih - $sy, (int) round($y1 - $y0))), $W, $H);
        if ($dpi >= 200 && Settings::get('sharpen') === '1') {
            $out = Images::sharpen($out, min($pw, $ph));
        }
        $shape = in_array($p['shape'] ?? null, Design::SHAPES, true) ? (string) $p['shape'] : 'rect';
        // ngoài hình (nới ra bằng phần tràn tối đa 1 mm) để trắng — decal không in mực ở đó
        $e = min(1.0, max($L, $T, $R, $B));
        $x = $L / 25.4 * $dpi;
        $y = $T / 25.4 * $dpi;
        $w = $pw / 25.4 * $dpi;
        $h = $ph / 25.4 * $dpi;
        $ep = $e / 25.4 * $dpi;
        if ($shape !== 'rect') {
            $m = imagecreatetruecolor($W, $H);
            imagealphablending($m, false);
            imagesavealpha($m, true);
            imagefilledrectangle($m, 0, 0, $W - 1, $H - 1, imagecolorallocatealpha($m, 255, 255, 255, 0));
            $hole = imagecolorallocatealpha($m, 255, 255, 255, 127);
            if ($shape === 'circle') {
                imagefilledellipse($m, (int) round($x + $w / 2), (int) round($y + $h / 2), (int) round($w + 2 * $ep), (int) round($h + 2 * $ep), $hole);
            } else {
                $rr = Design::roundRadius($pw, $ph) / 25.4 * $dpi + $ep;
                self::fillRounded($m, $x - $ep, $y - $ep, $w + 2 * $ep, $h + 2 * $ep, $rr, $hole);
            }
            imagealphablending($out, true);
            imagecopy($out, $m, 0, 0, 0, 0, $W, $H);
            imagedestroy($m);
        }
        // đường cắt xám nhạt đúng mép hình
        [$cr, $cg, $cb] = Design::CUT_COLOR;
        $col = imagecolorallocate($out, $cr, $cg, $cb);
        $t = max(1, (int) round(Design::CUT_MM / 25.4 * $dpi));
        $rr = $shape === 'rounded' ? Design::roundRadius($pw, $ph) / 25.4 * $dpi : ($shape === 'circle' ? -1.0 : 0.0);
        self::outline($out, $x, $y, $w, $h, $rr, $col, $t);
        return $out;
    }

    private static function fillRounded(\GdImage $im, float $x, float $y, float $w, float $h, float $r, int $col): void
    {
        $r = min($r, $w / 2, $h / 2);
        $X = (int) round($x);
        $Y = (int) round($y);
        $X1 = (int) round($x + $w) - 1;
        $Y1 = (int) round($y + $h) - 1;
        $R = (int) round($r);
        imagefilledrectangle($im, $X + $R, $Y, $X1 - $R, $Y1, $col);
        imagefilledrectangle($im, $X, $Y + $R, $X1, $Y1 - $R, $col);
        foreach ([[$X + $R, $Y + $R], [$X1 - $R, $Y + $R], [$X + $R, $Y1 - $R], [$X1 - $R, $Y1 - $R]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, 2 * $R, 2 * $R, $col);
        }
    }

    /**
     * Viền theo hình: $r = 0 chữ nhật, $r > 0 bo góc bán kính r (px), $r < 0 elip nội tiếp. Nét dày $t px, nằm giữa mép hình.
     */
    private static function outline(\GdImage $im, float $x, float $y, float $w, float $h, float $r, int $col, int $t): void
    {
        $pts = [];
        if ($r < 0) {
            $n = 240;
            for ($i = 0; $i <= $n; $i++) {
                $a = 2 * M_PI * $i / $n;
                $pts[] = [$x + $w / 2 + cos($a) * $w / 2, $y + $h / 2 + sin($a) * $h / 2];
            }
        } else {
            $r = min($r, $w / 2, $h / 2);
            $corners = [[$x + $w - $r, $y + $r, -90], [$x + $w - $r, $y + $h - $r, 0], [$x + $r, $y + $h - $r, 90], [$x + $r, $y + $r, 180]];
            foreach ($corners as [$cx, $cy, $a0]) {
                $steps = $r > 0 ? 24 : 1;
                for ($i = 0; $i <= $steps; $i++) {
                    $a = deg2rad($a0 + 90 * $i / $steps);
                    $pts[] = [$cx + cos($a) * $r, $cy + sin($a) * $r];
                }
            }
            $pts[] = $pts[0];
        }
        imagesetthickness($im, $t);
        $prev = null;
        foreach ($pts as $pt) {
            if ($prev !== null) {
                imageline($im, (int) round($prev[0]), (int) round($prev[1]), (int) round($pt[0]), (int) round($pt[1]), $col);
            }
            $prev = $pt;
        }
        imagesetthickness($im, 1);
    }
}
