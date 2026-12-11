<?php
declare(strict_types=1);

namespace App;

/**
 * Sản phẩm "thiết kế" (giai đoạn 7): ảnh kiểu Polaroid (SPEC 5), collage ghép nhiều ảnh (SPEC 6), sticker / decal (SPEC 7).
 * Cả ba do SERVER dựng từ tham số (không nhận ảnh đã dựng sẵn từ trình duyệt): khách gửi ảnh gốc + khung cắt + tham số,
 * server kiểm, tính lại khung cắt / độ phân giải rồi dựng tấm in bằng DesignRender.
 *
 * Phần hình học là hàm thuần, khớp public/assets/js/designgeo.js (ca mẫu chung tests/fixtures/geometry.json, khoá "design").
 * Đơn vị: mm, gốc trên trái của tấm; khung cắt ảnh tính theo % ảnh như dòng in thường (App\Images).
 *
 * Lưu trong order_items: photo_id = ảnh chính (polaroid / sticker: ảnh duy nhất; collage: ảnh của ô đầu tiên),
 * crop_* = khung cắt ảnh chính (collage: 0/0/100/100), params = JSON tham số riêng của loại (xem params()).
 */
final class Design
{
    public const TYPES = ['polaroid', 'collage', 'sticker'];
    public const SHAPES = ['rect', 'rounded', 'circle'];
    /** Bo góc của sticker "bo góc": bán kính = tỉ lệ này × cạnh ngắn. */
    public const ROUND_K = 0.12;
    public const GAP_MAX = 5.0;
    public const RADIUS_MAX = 3.0;
    public const CELLS_MAX = 12;
    public const COLLAGE_CAPTION_MAX = 60;
    /** Màu đường cắt sticker: xám nhạt, nét mảnh (SPEC 7). */
    public const CUT_COLOR = [176, 176, 176];
    public const CUT_MM = 0.2;
    /** Màu nền / viền collage khách chọn được. */
    public const COLLAGE_BGS = ['#ffffff', '#f4efe6', '#1c1c1c', '#f6d6d6', '#d9e7f5', '#e2efd9'];

    public static function is(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    private static function num(mixed $v, float $lo, float $hi, float $def): float
    {
        return is_numeric($v) ? max($lo, min($hi, (float) $v)) : $def;
    }

    public static function color(mixed $c, string $def): string
    {
        $c = strtolower(trim((string) $c));
        return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : $def;
    }

    /* ======================= Polaroid (SPEC 5) ======================= */

    /**
     * Thông số kiểu polaroid (cột sizes.spec, JSON) đã chuẩn hoá, kèm vùng ảnh tính từ kích thước thẻ trừ viền.
     * border = [trái, trên, phải, dưới] mm; font_mm = cỡ chữ chú thích (chiều cao em, mm).
     * @return array{border:array{0:float,1:float,2:float,3:float}, window:array{0:float,1:float,2:float,3:float}, color:string, text:string,
     *               font:string, fonts:list<string>, font_mm:float, max_chars:int}
     */
    public static function polaroidSpec(array $size): array
    {
        $W = (float) ($size['w_mm'] ?? 88);
        $H = (float) ($size['h_mm'] ?? 107);
        $d = json_decode((string) ($size['spec'] ?? ''), true);
        $d = is_array($d) ? $d : [];
        $side = round(max(2.0, $W * 0.05), 1);
        $def = [$side, $side + 1.5, $side, max($side, $H - ($side + 1.5) - ($W - 2 * $side))];
        $b = is_array($d['border'] ?? null) && count($d['border']) === 4 ? array_values($d['border']) : $def;
        $b = [
            self::num($b[0], 0, $W / 2 - 5, $def[0]), self::num($b[1], 0, $H / 2 - 5, $def[1]),
            self::num($b[2], 0, $W / 2 - 5, $def[2]), self::num($b[3], 0, $H - 10, $def[3]),
        ];
        if ($H - $b[1] - $b[3] < 10) {
            $b[3] = max(0.0, $H - $b[1] - 10);
        }
        $fonts = array_values(array_filter((array) ($d['fonts'] ?? TextRender::FACES), fn ($f) => in_array($f, TextRender::FACES, true)));
        $fonts = $fonts ?: TextRender::FACES;
        $font = in_array($d['font'] ?? null, $fonts, true) ? (string) $d['font'] : $fonts[0];
        return [
            'border' => array_map(fn ($v) => round($v, 2), $b),
            'window' => self::r4([$b[0], $b[1], $W - $b[0] - $b[2], $H - $b[1] - $b[3]]),
            'color' => self::color($d['color'] ?? '', '#ffffff'),
            'text' => self::color($d['text'] ?? '', '#333333'),
            'font' => $font,
            'fonts' => array_values(array_unique($fonts)),
            'font_mm' => round(self::num($d['font_mm'] ?? null, 2, 15, 5), 2),
            'max_chars' => (int) self::num($d['max_chars'] ?? null, 0, 80, 40),
        ];
    }

    /**
     * Dải chú thích của polaroid: phần viền dưới, trừ lề hai bên. @return array{0:float,1:float,2:float,3:float} x, y, w, h (mm)
     */
    public static function captionBand(array $spec, float $W, float $H): array
    {
        [$l, $t, $r, $b] = $spec['border'];
        $win = $spec['window'];
        return self::r4([$l, $t + $win[3], $W - $l - $r, $b]);
    }

    /**
     * Chuẩn hoá chú thích: gộp khoảng trắng, bỏ ký tự điều khiển / đảo chiều. null nếu dài quá $max ký tự.
     */
    public static function caption(mixed $raw, int $max): ?string
    {
        $s = (string) (is_scalar($raw) ? $raw : '');
        $s = preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $s) ?? '';
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if (!mb_check_encoding($s, 'UTF-8')) {
            return null;
        }
        return mb_strlen($s) > $max ? null : $s;
    }

    /* ======================= Collage (SPEC 6) ======================= */

    /**
     * Kiểm danh sách ô của bố cục (JSON [[x,y,w,h],…] theo % khổ): 1–12 ô, nằm trong khổ, mỗi cạnh ≥ 5 %, không chồng nhau.
     * @return null|list<array{0:float,1:float,2:float,3:float}>
     */
    public static function layoutCells(mixed $raw): ?array
    {
        $d = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($d) || count($d) < 1 || count($d) > self::CELLS_MAX) {
            return null;
        }
        $cells = [];
        foreach ($d as $c) {
            if (!is_array($c) || count($c) !== 4) {
                return null;
            }
            $c = array_values($c);
            foreach ($c as $v) {
                if (!is_numeric($v)) {
                    return null;
                }
            }
            $c = array_map(fn ($v) => round((float) $v, 3), $c);
            if ($c[0] < -0.01 || $c[1] < -0.01 || $c[2] < 5 || $c[3] < 5 || $c[0] + $c[2] > 100.01 || $c[1] + $c[3] > 100.01) {
                return null;
            }
            $cells[] = $c;
        }
        $n = count($cells);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $cells[$i];
                $b = $cells[$j];
                $ox = min($a[0] + $a[2], $b[0] + $b[2]) - max($a[0], $b[0]);
                $oy = min($a[1] + $a[3], $b[1] + $b[3]) - max($a[1], $b[1]);
                if ($ox > 0.05 && $oy > 0.05) {
                    return null;
                }
            }
        }
        return $cells;
    }

    /** Chiều cao dải chú thích collage (mm) khi có chú thích, theo cạnh ngắn của khổ. */
    public static function collageBand(float $W, float $H): float
    {
        return round(max(7.0, 0.08 * min($W, $H)), 4);
    }

    /**
     * Ô ảnh của collage (mm) trên khổ W×H: bố cục chiếm phần trên (trừ dải chú thích $band), mỗi ô thụt vào $gap ở cạnh ngoài
     * và $gap/2 ở cạnh giáp ô khác — khoảng cách giữa hai ô và tới mép đều bằng $gap.
     * @param list<array{0:float,1:float,2:float,3:float}> $cells
     * @return list<array{0:float,1:float,2:float,3:float}>
     */
    public static function cellRects(array $cells, float $W, float $H, float $gap, float $band = 0.0): array
    {
        $Ha = $H - $band;
        $out = [];
        foreach ($cells as [$x, $y, $w, $h]) {
            $x0 = $x / 100 * $W;
            $y0 = $y / 100 * $Ha;
            $x1 = ($x + $w) / 100 * $W;
            $y1 = ($y + $h) / 100 * $Ha;
            $l = $x <= 0.01 ? $gap : $gap / 2;
            $t = $y <= 0.01 ? $gap : $gap / 2;
            $r = $x + $w >= 99.99 ? $gap : $gap / 2;
            $b = $y + $h >= 99.99 ? $gap : $gap / 2;
            $out[] = self::r4([$x0 + $l, $y0 + $t, max(1.0, $x1 - $x0 - $l - $r), max(1.0, $y1 - $y0 - $t - $b)]);
        }
        return $out;
    }

    /** Bố cục collage đang bật (bảng layouts). */
    public static function layouts(bool $onlyEnabled = true): array
    {
        $rows = Db::all('SELECT * FROM layouts ORDER BY sort, id');
        return array_values(array_filter($rows, fn ($r) => !$onlyEnabled || ((int) $r['enabled'] === 1 && self::layoutCells($r['cells']) !== null)));
    }

    public static function layout(int $id): ?array
    {
        $r = Db::one('SELECT * FROM layouts WHERE id = ?', [$id]);
        return $r && self::layoutCells($r['cells']) !== null ? $r : null;
    }

    /* ======================= Sticker (SPEC 7) ======================= */

    /** Hình dạng sticker đang cho chọn (cài đặt sticker_shapes). */
    public static function stickerShapes(): array
    {
        $on = array_values(array_intersect(self::SHAPES, Catalog::csv(Settings::get('sticker_shapes'))));
        return $on ?: ['rect'];
    }

    /** Bán kính bo góc sticker "bo góc" (mm). */
    public static function roundRadius(float $w, float $h): float
    {
        return round(self::ROUND_K * min($w, $h), 4);
    }

    /* ======================= dùng chung ======================= */

    /**
     * Khổ giấy của dòng theo hướng: polaroid luôn dọc như kiểu đã định; collage / sticker dọc, hoặc ngang nếu khách chọn.
     * @return array{0:float,1:float}
     */
    public static function paper(string $type, float $w, float $h, array $params): array
    {
        if ($type === 'polaroid') {
            return [$w, $h];
        }
        $short = min($w, $h);
        $long = max($w, $h);
        return !empty($params['land']) ? [$long, $short] : [$short, $long];
    }

    /**
     * Khung cắt ảnh cho một khung fw×fh mm (vùng ảnh polaroid, ô collage, sticker): khung khách gửi nếu hợp lệ (đúng tỉ lệ),
     * không thì khung mặc định (cắt thông minh theo khuôn mặt nếu bật). Kèm độ phân giải in và cờ ảnh nhỏ.
     * @return array{crop:array{x:float,y:float,w:float,h:float}, dpi:float, low:bool}
     */
    public static function frame(array $photo, float $fw, float $fh, mixed $raw, bool $smart): array
    {
        $g = Images::lineGeometry($photo, $fw, $fh, ['rotate' => 0, 'landscape' => $fw > $fh], 'fill', is_array($raw) ? $raw : null, $smart);
        return ['crop' => $g['crop'], 'dpi' => $g['dpi'], 'low' => $g['low']];
    }

    /**
     * Kiểm một dòng thiết kế khách gửi và dựng lại tham số (server là nguồn chuẩn).
     * @param array $line dòng thô: photo_id, crop, params{…}
     * @param array<int, array> $photosById ảnh của đơn
     * @return array{error:?string, crop:array{x:float,y:float,w:float,h:float}, params:array, low:bool, photos:array<int,array>}
     */
    public static function line(array $size, array $photo, array $line, array $photosById, bool $smart): array
    {
        $type = (string) $size['product_type'];
        $raw = is_array($line['params'] ?? null) ? $line['params'] : [];
        $full = ['x' => 0.0, 'y' => 0.0, 'w' => 100.0, 'h' => 100.0];
        $bad = fn (string $why): array => ['error' => $why, 'crop' => $full, 'params' => [], 'low' => false, 'photos' => []];
        $usable = fn (?array $p): bool => $p !== null && in_array($p['kind'] ?? 'photo', ['photo', 'part'], true);
        if (!$usable($photo)) {
            return $bad('invalid');
        }
        $W = (float) $size['w_mm'];
        $H = (float) $size['h_mm'];
        if ($type === 'polaroid') {
            $spec = self::polaroidSpec($size);
            $cap = self::caption($raw['caption'] ?? '', $spec['max_chars']);
            if ($cap === null) {
                return $bad('caption_long');
            }
            $font = in_array($raw['font'] ?? null, $spec['fonts'], true) ? (string) $raw['font'] : $spec['font'];
            if ($cap !== '' && TextRender::missing($cap, $font) !== []) {
                return $bad('caption_glyphs');
            }
            $f = self::frame($photo, $spec['window'][2], $spec['window'][3], $line['crop'] ?? null, $smart);
            // card: thông số thẻ lúc đặt (viền, màu, cỡ chữ) — sửa kiểu sau này không làm đổi đơn đã đặt
            $card = ['border' => $spec['border'], 'color' => $spec['color'], 'text' => $spec['text'], 'font' => $spec['font'], 'fonts' => $spec['fonts'],
                'font_mm' => $spec['font_mm'], 'max_chars' => $spec['max_chars']];
            return ['error' => null, 'crop' => $f['crop'], 'params' => ['caption' => $cap, 'font' => $font, 'card' => $card], 'low' => $f['low'],
                'photos' => [(int) $photo['id'] => $photo]];
        }
        if ($type === 'sticker') {
            $shape = in_array($raw['shape'] ?? null, self::stickerShapes(), true) ? (string) $raw['shape'] : self::stickerShapes()[0];
            $land = !empty($raw['land']) && abs($W - $H) > 0.01;
            [$pw, $ph] = self::paper('sticker', $W, $H, ['land' => $land]);
            $f = self::frame($photo, $pw, $ph, $line['crop'] ?? null, $smart);
            return ['error' => null, 'crop' => $f['crop'], 'params' => ['shape' => $shape, 'land' => $land], 'low' => $f['low'],
                'photos' => [(int) $photo['id'] => $photo]];
        }
        if ($type !== 'collage') {
            return $bad('invalid');
        }
        $layout = self::layout((int) ($raw['layout'] ?? 0));
        if ($layout === null || (int) $layout['enabled'] !== 1) {
            return $bad('invalid');
        }
        $cells = (array) self::layoutCells($layout['cells']);
        $land = !empty($raw['land']) && abs($W - $H) > 0.01;
        [$pw, $ph] = self::paper('collage', $W, $H, ['land' => $land]);
        $gap = round(self::num($raw['gap'] ?? null, 0, self::GAP_MAX, 2) * 2) / 2;
        $radius = round(self::num($raw['radius'] ?? null, 0, self::RADIUS_MAX, 0) * 2) / 2;
        $bg = in_array($raw['bg'] ?? null, self::COLLAGE_BGS, true) ? (string) $raw['bg'] : self::COLLAGE_BGS[0];
        $cap = self::caption($raw['caption'] ?? '', self::COLLAGE_CAPTION_MAX);
        if ($cap === null) {
            return $bad('caption_long');
        }
        $font = in_array($raw['font'] ?? null, TextRender::FACES, true) ? (string) $raw['font'] : 'sans';
        if ($cap !== '' && TextRender::missing($cap, $font) !== []) {
            return $bad('caption_glyphs');
        }
        $rects = self::cellRects($cells, $pw, $ph, $gap, $cap !== '' ? self::collageBand($pw, $ph) : 0.0);
        $inCells = array_values(array_filter((array) ($raw['cells'] ?? []), 'is_array'));
        if (count($inCells) !== count($rects)) {
            return $bad('cells');
        }
        $outCells = [];
        $low = false;
        $photos = [];
        foreach ($rects as $i => $rc) {
            $p = $photosById[(int) ($inCells[$i]['p'] ?? 0)] ?? null;
            if (!$usable($p)) {
                return $bad('cells');
            }
            $f = self::frame($p, $rc[2], $rc[3], $inCells[$i]['c'] ?? null, $smart);
            $low = $low || $f['low'];
            // r: ô của bố cục (%) — lưu kèm dòng để chủ tiệm sửa bố cục sau này không làm đổi đơn đã đặt
            $outCells[] = ['p' => (int) $p['id'], 'c' => self::roundCrop($f['crop']), 'r' => $cells[$i]];
            $photos[(int) $p['id']] = $p;
        }
        if ((int) $outCells[0]['p'] !== (int) $photo['id']) {
            return $bad('cells');
        }
        return [
            'error' => null, 'crop' => $full, 'low' => $low, 'photos' => $photos,
            'params' => ['layout' => (int) $layout['id'], 'land' => $land, 'gap' => $gap, 'radius' => $radius, 'bg' => $bg,
                'caption' => $cap, 'font' => $font, 'cells' => $outCells],
        ];
    }

    /** Tham số đã lưu (order_items.params, JSON) của dòng thiết kế. */
    public static function params(mixed $raw): array
    {
        $d = is_array($raw) ? $raw : json_decode((string) $raw, true);
        return is_array($d) ? $d : [];
    }

    public static function paramsJson(array $p): ?string
    {
        return $p ? (string) json_encode($p, JSON_UNESCAPED_UNICODE) : null;
    }

    /** Mọi ảnh một dòng dùng (collage: ảnh của mọi ô). @return list<int> */
    public static function photoIds(array $item): array
    {
        $ids = [(int) ($item['photo_id'] ?? 0)];
        if (($item['product_type'] ?? '') === 'collage') {
            foreach ((array) (self::params($item['params'] ?? null)['cells'] ?? []) as $c) {
                $ids[] = (int) ($c['p'] ?? 0);
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /** Tóm tắt dòng cho admin / phiếu in (tiếng Việt). */
    public static function describe(array $item): string
    {
        $p = self::params($item['params'] ?? null);
        return match ((string) ($item['product_type'] ?? '')) {
            'polaroid' => ($p['caption'] ?? '') !== '' ? 'chú thích "' . $p['caption'] . '"' : 'không chú thích',
            'sticker' => match ($p['shape'] ?? 'rect') { 'circle' => 'tròn', 'rounded' => 'bo góc', default => 'vuông góc' } . (!empty($p['land']) ? ', ngang' : ''),
            'collage' => count((array) ($p['cells'] ?? [])) . ' ô' . (!empty($p['land']) ? ', ngang' : '') . ', khoảng cách ' . ($p['gap'] ?? 0) . ' mm'
                . (($p['caption'] ?? '') !== '' ? ', chú thích "' . $p['caption'] . '"' : ''),
            default => '',
        };
    }

    /**
     * Dữ liệu cho trang đặt in: mỗi loại đang bật (và có ít nhất một khổ; collage cần thêm bố cục) — khổ, giá, tuỳ chọn thêm,
     * thông số kiểu polaroid, bố cục collage, hình dạng sticker.
     */
    public static function forClient(string $lang): array
    {
        $enabled = Catalog::enabledTypes();
        $types = [];
        foreach (Catalog::productTypes() as $t) {
            $code = (string) $t['code'];
            if (!self::is($code) || !in_array($code, $enabled, true)) {
                continue;
            }
            $cat = Catalog::forClient($lang, $code);
            if ($cat['sizes'] === []) {
                continue;
            }
            $sizes = [];
            foreach (Catalog::sizes($code) as $i => $s) {
                $row = $cat['sizes'][$i];
                if ($code === 'polaroid') {
                    $sp = self::polaroidSpec($s);
                    $row['spec'] = ['border' => $sp['border'], 'window' => $sp['window'], 'color' => $sp['color'], 'text' => $sp['text'],
                        'font' => $sp['font'], 'fonts' => $sp['fonts'], 'font_mm' => $sp['font_mm'], 'max_chars' => $sp['max_chars'],
                        'band' => self::captionBand($sp, (float) $s['w_mm'], (float) $s['h_mm'])];
                }
                $sizes[] = $row;
            }
            $entry = ['code' => $code, 'name' => Catalog::name($t, $lang), 'desc' => Catalog::desc($t, $lang), 'sizes' => $sizes, 'addons' => $cat['addons']];
            if ($code === 'collage') {
                $entry['layouts'] = array_map(fn ($l) => ['id' => (int) $l['id'], 'name' => Catalog::name($l, $lang), 'cells' => self::layoutCells($l['cells'])], self::layouts());
                if ($entry['layouts'] === []) {
                    continue;
                }
                $entry['bgs'] = self::COLLAGE_BGS;
                $entry['gapMax'] = self::GAP_MAX;
                $entry['radiusMax'] = self::RADIUS_MAX;
                $entry['captionMax'] = self::COLLAGE_CAPTION_MAX;
            }
            if ($code === 'sticker') {
                $entry['shapes'] = self::stickerShapes();
                $entry['roundK'] = self::ROUND_K;
            }
            $types[] = $entry;
        }
        return $types;
    }

    /** @param array{x:float,y:float,w:float,h:float} $c */
    private static function roundCrop(array $c): array
    {
        return array_map(fn ($v) => round((float) $v, 4), $c);
    }

    /** @param array<int,float> $a @return array{0:float,1:float,2:float,3:float} */
    private static function r4(array $a): array
    {
        return [round($a[0], 4), round($a[1], 4), round($a[2], 4), round($a[3], 4)];
    }
}
