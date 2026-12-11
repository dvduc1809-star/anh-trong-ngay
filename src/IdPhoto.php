<?php
declare(strict_types=1);

namespace App;

/**
 * Ảnh thẻ (SPEC 4): thông số mẫu và hình học đặt đầu theo mẫu. Hàm thuần, khớp public/assets/js/idgeo.js
 * (ca mẫu chung tests/fixtures/geometry.json, khoá "id_photo").
 *
 * Quy ước toạ độ: điểm trên ảnh gốc tính theo TỈ LỆ (0…1) của chiều rộng / chiều cao ảnh, nên không phụ thuộc ảnh
 * đã được thu nhỏ bao nhiêu. "Phép đặt" (transform) gồm:
 *   cx, cy  tâm khung cắt trên ảnh gốc (tỉ lệ rộng / cao),
 *   s       chiều cao khung cắt chia chiều cao ảnh gốc (khung rộng = s × cao ảnh × rộng mẫu / cao mẫu),
 *   a       góc nghiêng của khung (độ, chiều kim đồng hồ trên màn hình) — đặt bằng góc đường nối hai mắt để mắt nằm ngang.
 * Điểm (u, v) trên ảnh ra (mm, gốc trên trái) ứng với điểm ảnh gốc: tâm + R(a)·((u/rộng − ½)·W, (v/cao − ½)·H).
 */
final class IdPhoto
{
    public const TYPE = 'id_photo';
    public const KIND_SRC = 'id_src';
    public const KIND_OUT = 'id_out';
    /** Kiểm tra tự động (chỉ cảnh báo, không chặn — SPEC 4). */
    public const CHECKS = ['no_face', 'multi_face', 'tilted', 'dark', 'low_res', 'head_size', 'head_position', 'no_bg'];
    public const FEATHER_MAX = 10;
    public const MODES = ['auto', 'manual'];

    /**
     * Thông số mẫu (cột sizes.spec, JSON) đã chuẩn hoá.
     * @return array{head:array{0:float,1:float}, top:array{0:float,1:float}, bgs:list<string>, per_set:int, notes:array<string,string>, checked:bool}
     */
    public static function spec(array $size): array
    {
        $d = json_decode((string) ($size['spec'] ?? ''), true);
        $d = is_array($d) ? $d : [];
        $pair = function (mixed $v, float $lo, float $hi, array $def): array {
            if (!is_array($v) || count($v) !== 2 || !is_numeric($v[0] ?? null) || !is_numeric($v[1] ?? null)) {
                return $def;
            }
            $a = max($lo, min($hi, (float) $v[0]));
            $b = max($lo, min($hi, (float) $v[1]));
            return $a <= $b ? [$a, $b] : [$b, $a];
        };
        $bgs = [];
        foreach ((array) ($d['bgs'] ?? []) as $c) {
            $c = self::color((string) $c);
            if ($c !== null && !in_array($c, $bgs, true)) {
                $bgs[] = $c;
            }
        }
        $notes = [];
        foreach ((array) ($d['notes'] ?? []) as $l => $n) {
            if (in_array($l, I18n::LANGS, true) && trim((string) $n) !== '') {
                $notes[(string) $l] = mb_substr(trim((string) $n), 0, 300);
            }
        }
        return [
            'head' => $pair($d['head'] ?? null, 0.3, 0.95, [0.6, 0.72]),
            'top' => $pair($d['top'] ?? null, 0.0, 30.0, [2.0, 5.0]),
            'bgs' => $bgs ?: ['#ffffff'],
            'per_set' => max(1, min(48, (int) ($d['per_set'] ?? 4))),
            'notes' => $notes,
            'checked' => !empty($d['checked']),
        ];
    }

    /** Màu nền dạng "#rrggbb" (chữ thường), null nếu sai. */
    public static function color(string $c): ?string
    {
        $c = strtolower(trim($c));
        return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : null;
    }

    /** Lưu ý của mẫu theo ngôn ngữ (thiếu thì tiếng Anh rồi tiếng Việt). */
    public static function note(array $spec, ?string $lang = null): string
    {
        $lang ??= I18n::lang();
        foreach ([$lang, 'en', 'vi'] as $l) {
            if (isset($spec['notes'][$l])) {
                return $spec['notes'][$l];
            }
        }
        return '';
    }

    /** Điểm ảnh của ảnh ra ở 300 DPI. @return array{0:int,1:int} */
    public static function outPx(array $preset): array
    {
        return [Images::pxF((float) $preset['w']), Images::pxF((float) $preset['h'])];
    }

    /** Đường hướng dẫn (mm từ mép trên): đỉnh đầu, cằm theo giữa khoảng cho phép; khoảng cằm nhỏ nhất / lớn nhất. */
    public static function guides(array $preset): array
    {
        $h = (float) $preset['h'];
        $top = ($preset['top'][0] + $preset['top'][1]) / 2;
        $r = ($preset['head'][0] + $preset['head'][1]) / 2;
        return [
            'top' => round($top, 4), 'chin' => round($top + $r * $h, 4),
            'chin_min' => round($top + $preset['head'][0] * $h, 4), 'chin_max' => round($top + $preset['head'][1] * $h, 4),
            'center' => round((float) $preset['w'] / 2, 4),
        ];
    }

    /**
     * Phép đặt mặc định khi không có khuôn mặt (chế độ chỉnh tay): khung lớn nhất trong ảnh, đặt giữa, hơi lệch lên.
     * @return array{cx:float, cy:float, s:float, a:float}
     */
    public static function defaultTransform(int $imgW, int $imgH, array $preset): array
    {
        $s = min(1.0, ($imgW * (float) $preset['h']) / ($imgH * (float) $preset['w']));
        $cy = max($s / 2, min(1 - $s / 2, 0.45));
        return ['cx' => 0.5, 'cy' => round($cy, 6), 's' => round($s, 6), 'a' => 0.0];
    }

    /**
     * Tự đặt theo khuôn mặt (SPEC 4 bước 2): xoay cho hai mắt nằm ngang, co để chiều cao đầu (đỉnh đầu → cằm) bằng giữa
     * khoảng tỉ lệ cho phép, đỉnh đầu cách mép trên bằng giữa khoảng cho phép, trục giữa đi qua điểm giữa hai mắt.
     * @param array{eyeL:array{0:float,1:float}, eyeR:array{0:float,1:float}, chin:array{0:float,1:float}, crown:array{0:float,1:float}} $pts tỉ lệ 0…1
     * @return array{cx:float, cy:float, s:float, a:float}
     */
    public static function autoLayout(int $imgW, int $imgH, array $pts, array $preset): array
    {
        $P = fn (array $p): array => [(float) $p[0] * $imgW, (float) $p[1] * $imgH];
        [$lx, $ly] = $P($pts['eyeL']);
        [$rx, $ry] = $P($pts['eyeR']);
        $th = atan2($ry - $ly, $rx - $lx);
        $c = cos($th);
        $sn = sin($th);
        $rot = fn (array $p): array => [$p[0] * $c + $p[1] * $sn, -$p[0] * $sn + $p[1] * $c]; // R(−θ)
        $crown = $rot($P($pts['crown']));
        $chin = $rot($P($pts['chin']));
        $mid = $rot([($lx + $rx) / 2, ($ly + $ry) / 2]);
        $len = max(1e-6, $chin[1] - $crown[1]);
        $w = (float) $preset['w'];
        $h = (float) $preset['h'];
        $r = ($preset['head'][0] + $preset['head'][1]) / 2;
        $top = ($preset['top'][0] + $preset['top'][1]) / 2;
        $H = $len / $r;
        $cyR = $crown[1] - $top / $h * $H + $H / 2;
        $cxR = $mid[0];
        $x = $cxR * $c - $cyR * $sn; // R(θ)
        $y = $cxR * $sn + $cyR * $c;
        return ['cx' => round($x / $imgW, 6), 'cy' => round($y / $imgH, 6), 's' => round($H / $imgH, 6), 'a' => round(rad2deg($th), 4)];
    }

    /**
     * Điểm trên ảnh gốc (tỉ lệ) → vị trí trên ảnh ra (mm từ góc trên trái).
     * @param array{0:float,1:float} $p
     * @return array{0:float,1:float}
     */
    public static function toOutput(array $t, int $imgW, int $imgH, array $preset, array $p): array
    {
        $th = deg2rad((float) $t['a']);
        $c = cos($th);
        $sn = sin($th);
        $H = (float) $t['s'] * $imgH;
        $W = $H * (float) $preset['w'] / (float) $preset['h'];
        $dx = (float) $p[0] * $imgW - (float) $t['cx'] * $imgW;
        $dy = (float) $p[1] * $imgH - (float) $t['cy'] * $imgH;
        $u = $dx * $c + $dy * $sn;
        $v = -$dx * $sn + $dy * $c;
        return [($u / $W + 0.5) * (float) $preset['w'], ($v / $H + 0.5) * (float) $preset['h']];
    }

    /**
     * Điểm trên ảnh ra (mm) → điểm ảnh gốc (tỉ lệ). Ngược của toOutput().
     * @param array{0:float,1:float} $mm
     * @return array{0:float,1:float}
     */
    public static function fromOutput(array $t, int $imgW, int $imgH, array $preset, array $mm): array
    {
        $th = deg2rad((float) $t['a']);
        $c = cos($th);
        $sn = sin($th);
        $H = (float) $t['s'] * $imgH;
        $W = $H * (float) $preset['w'] / (float) $preset['h'];
        $u = ((float) $mm[0] / (float) $preset['w'] - 0.5) * $W;
        $v = ((float) $mm[1] / (float) $preset['h'] - 0.5) * $H;
        return [((float) $t['cx'] * $imgW + $u * $c - $v * $sn) / $imgW, ((float) $t['cy'] * $imgH + $u * $sn + $v * $c) / $imgH];
    }

    /** Độ phân giải thực của ảnh ra theo ảnh gốc (điểm ảnh gốc trên mỗi inch giấy). */
    public static function dpi(array $t, int $imgH, array $preset): float
    {
        return (float) $t['s'] * $imgH / ((float) $preset['h'] / 25.4);
    }

    /**
     * Đo đầu trên ảnh ra: tỉ lệ chiều cao đầu / chiều cao ảnh, khoảng đỉnh đầu → mép trên (mm), lệch trục giữa (mm).
     * @return array{head:float, top:float, offset:float}
     */
    public static function measure(array $t, int $imgW, int $imgH, array $pts, array $preset): array
    {
        $crown = self::toOutput($t, $imgW, $imgH, $preset, $pts['crown']);
        $chin = self::toOutput($t, $imgW, $imgH, $preset, $pts['chin']);
        $l = self::toOutput($t, $imgW, $imgH, $preset, $pts['eyeL']);
        $r = self::toOutput($t, $imgW, $imgH, $preset, $pts['eyeR']);
        return [
            'head' => round(($chin[1] - $crown[1]) / (float) $preset['h'], 4),
            'top' => round($crown[1], 4),
            'offset' => round(($l[0] + $r[0]) / 2 - (float) $preset['w'] / 2, 4),
        ];
    }

    /**
     * Cảnh báo hình học tính lại ở server: ảnh thiếu điểm ảnh, đầu to/nhỏ, đỉnh đầu sai vị trí (dung sai nhỏ cho làm tròn).
     * @return list<string>
     */
    public static function geometryChecks(array $t, int $imgW, int $imgH, ?array $pts, array $preset): array
    {
        $out = [];
        if (self::dpi($t, $imgH, $preset) < Images::WARN_DPI) {
            $out[] = 'low_res';
        }
        if ($pts !== null) {
            $m = self::measure($t, $imgW, $imgH, $pts, $preset);
            if ($m['head'] < $preset['head'][0] - 0.01 || $m['head'] > $preset['head'][1] + 0.01) {
                $out[] = 'head_size';
            }
            if ($m['top'] < $preset['top'][0] - 0.5 || $m['top'] > $preset['top'][1] + 0.5) {
                $out[] = 'head_position';
            }
        }
        return $out;
    }

    /** Chuẩn hoá phép đặt khách gửi. Null nếu thiếu / sai. @return null|array{cx:float, cy:float, s:float, a:float} */
    public static function sanitizeTransform(mixed $t): ?array
    {
        if (!is_array($t)) {
            return null;
        }
        foreach (['cx', 'cy', 's', 'a'] as $k) {
            if (!isset($t[$k]) || !is_numeric($t[$k]) || !is_finite((float) $t[$k])) {
                return null;
            }
        }
        $cx = (float) $t['cx'];
        $cy = (float) $t['cy'];
        $s = (float) $t['s'];
        $a = (float) $t['a'];
        if ($cx < -1 || $cx > 2 || $cy < -1 || $cy > 2 || $s < 0.02 || $s > 5 || abs($a) > 45) {
            return null;
        }
        return ['cx' => round($cx, 6), 'cy' => round($cy, 6), 's' => round($s, 6), 'a' => round($a, 4)];
    }

    /** Chuẩn hoá các điểm mốc (tỉ lệ). Null nếu thiếu / sai. */
    public static function sanitizePoints(mixed $p): ?array
    {
        if (!is_array($p)) {
            return null;
        }
        $out = [];
        foreach (['eyeL', 'eyeR', 'chin', 'crown'] as $k) {
            $v = $p[$k] ?? null;
            if (!is_array($v) || count($v) !== 2 || !is_numeric($v[0] ?? null) || !is_numeric($v[1] ?? null)) {
                return null;
            }
            $x = (float) $v[0];
            $y = (float) $v[1];
            if ($x < -0.5 || $x > 1.5 || $y < -0.5 || $y > 1.5) {
                return null;
            }
            $out[$k] = [round($x, 5), round($y, 5)];
        }
        // cằm phải ở dưới đỉnh đầu (theo chiều ảnh đã xoay cho mắt nằm ngang thì gần như luôn đúng)
        return $out['chin'][1] > $out['crown'][1] ? $out : null;
    }

    /**
     * Tham số xử lý khách gửi kèm ảnh thẻ (JSON) → dữ liệu lưu ở order_photos.meta. Server tính lại các cảnh báo hình học;
     * các cảnh báo cần nhìn ảnh (không thấy mặt, nhiều mặt, nghiêng, tối, không tách được nền) lấy từ trình duyệt.
     * @param array $preset kết quả preset()
     * @return null|array{preset:int, bg:string, mode:string, t:array, pts:?array, feather:int, checks:list<string>, dpi:float}
     */
    public static function sanitizeMeta(mixed $raw, array $preset, int $srcW, int $srcH): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return null;
        }
        $t = self::sanitizeTransform($raw['t'] ?? null);
        if ($t === null) {
            return null;
        }
        $bg = self::color((string) ($raw['bg'] ?? ''));
        if ($bg === null || !in_array($bg, $preset['bgs'], true)) {
            $bg = $preset['bgs'][0];
        }
        $mode = in_array($raw['mode'] ?? '', self::MODES, true) ? (string) $raw['mode'] : 'manual';
        $pts = self::sanitizePoints($raw['pts'] ?? null);
        $client = array_values(array_intersect(['no_face', 'multi_face', 'tilted', 'dark', 'no_bg'], array_map('strval', (array) ($raw['checks'] ?? []))));
        $checks = array_values(array_unique(array_merge($client, self::geometryChecks($t, $srcW, $srcH, $pts, $preset))));
        $order = array_flip(self::CHECKS);
        usort($checks, fn ($a, $b) => $order[$a] <=> $order[$b]);
        return [
            'preset' => (int) $preset['id'], 'bg' => $bg, 'mode' => $mode, 't' => $t, 'pts' => $pts,
            'feather' => max(0, min(self::FEATHER_MAX, (int) ($raw['feather'] ?? 3))), 'checks' => $checks,
            'dpi' => round(self::dpi($t, $srcH, $preset), 1),
        ];
    }

    /**
     * Mẫu ảnh thẻ cho trình duyệt / kiểm tra: dòng sizes + thông số đã chuẩn hoá.
     * @return array{id:int, name:string, w:int, h:int, price:int, media:int, head:array, top:array, bgs:list<string>, per_set:int, note:string, checked:bool, row:array}
     */
    public static function preset(array $size, ?string $lang = null): array
    {
        $sp = self::spec($size);
        return [
            'id' => (int) $size['id'], 'name' => Catalog::name($size, $lang), 'w' => (int) $size['w_mm'], 'h' => (int) $size['h_mm'],
            'price' => (int) $size['price'], 'media' => (int) $size['media_id'], 'head' => $sp['head'], 'top' => $sp['top'], 'bgs' => $sp['bgs'],
            'per_set' => $sp['per_set'], 'note' => self::note($sp, $lang), 'checked' => $sp['checked'], 'row' => $size,
        ];
    }

    /** Mẫu đang bật (loại "Ảnh thẻ" phải đang bật). @return list<array> */
    public static function presets(?string $lang = null): array
    {
        return array_map(fn ($s) => self::preset($s, $lang), Catalog::sizes(self::TYPE));
    }

    /** Dữ liệu mẫu cho trang đặt in (JavaScript). */
    public static function forClient(string $lang): array
    {
        return array_map(function (array $p): array {
            unset($p['row']);
            $p['guides'] = self::guides($p);
            return $p;
        }, self::presets($lang));
    }

    public const MODEL_DIR = '/public/assets/vendor/mediapipe/';

    /**
     * Model AI tự host cho công cụ ảnh thẻ (scripts/vendor-mediapipe.sh). Thiếu model thì công cụ chạy chế độ chỉnh tay.
     * @return array{landmarks:bool, segment:bool}
     */
    public static function aiReady(): array
    {
        $bundle = is_file(APP_ROOT . self::MODEL_DIR . 'vision_bundle.mjs');
        return [
            'landmarks' => $bundle && is_file(APP_ROOT . self::MODEL_DIR . 'face_landmarker.task'),
            'segment' => $bundle && is_file(APP_ROOT . self::MODEL_DIR . 'selfie_segmenter.tflite'),
        ];
    }

    /** Tham số xử lý đã lưu của ảnh thẻ (order_photos.meta). */
    public static function meta(array $photo): ?array
    {
        $m = json_decode((string) ($photo['meta'] ?? ''), true);
        return is_array($m) ? $m : null;
    }

    /** Trạng thái đơn còn sửa ảnh thẻ được (trước khi in). */
    public const REEDIT_STATUSES = ['pending', 'pending_cash', 'expired', 'review', 'paid'];

    /** Chủ tiệm / nhân viên còn mở lại công cụ để sửa ảnh thẻ của dòng này được không (chưa có tờ nào đang / đã in). */
    public static function canReedit(array $order, array $item): bool
    {
        if (($item['product_type'] ?? '') !== self::TYPE || !in_array($order['status'], self::REEDIT_STATUSES, true)) {
            return false;
        }
        $c = PrintFiles::counts((int) $order['id']);
        return $c['printing'] + $c['printed'] === 0;
    }

    /** Nhãn cảnh báo cho admin (tiếng Việt). */
    public const CHECK_LABELS = [
        'no_face' => 'không thấy khuôn mặt', 'multi_face' => 'nhiều khuôn mặt', 'tilted' => 'mặt nghiêng', 'dark' => 'ảnh tối',
        'low_res' => 'thiếu độ phân giải', 'head_size' => 'cỡ đầu sai mẫu', 'head_position' => 'đỉnh đầu sai vị trí', 'no_bg' => 'chưa thay nền',
    ];

    /**
     * Admin sửa ảnh thẻ trước khi in (SPEC 4): thay ảnh đã xử lý của dòng bằng ảnh mới (cùng mẫu), ghi lịch sử,
     * bỏ tờ in cũ và xếp tạo lại file in nếu đơn đã trả tiền. $out: kết quả Images::store của ảnh mới.
     */
    public static function replaceProcessed(array $order, array $item, array $out, array $meta, string $actor): array
    {
        return Db::tx(function () use ($order, $item, $out, $meta, $actor): array {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order['id']]);
            $photo = Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ?', [$item['photo_id'], $order['id']]);
            if ($o === null || $photo === null || !self::canReedit($o, $item)) {
                Images::delete($out['file']);
                throw new HttpException(409, 'not_editable');
            }
            Db::run('UPDATE order_photos SET file = ?, w_px = ?, h_px = ?, meta = ? WHERE id = ?',
                [$out['file'], $out['w'], $out['h'], (string) json_encode($meta), $photo['id']]);
            Db::run('UPDATE order_items SET low_res = ? WHERE photo_id = ? AND order_id = ?',
                [in_array('low_res', $meta['checks'], true) ? 1 : 0, $photo['id'], $order['id']]);
            Images::delete((string) $photo['file']);
            PrintFiles::invalidate((int) $o['id'], $actor, 'ảnh thẻ được chỉnh lại');
            $labels = array_map(fn ($c) => self::CHECK_LABELS[$c] ?? $c, $meta['checks']);
            Orders::event((int) $o['id'], $o['status'], $o['status'], $actor, 'Chỉnh lại ảnh thẻ (' . $item['size_name'] . ', nền ' . $meta['bg'] . ')'
                . ($labels ? ' — cảnh báo: ' . implode(', ', $labels) : ''));
            if ($o['status'] === 'paid') {
                PrintFiles::enqueue((int) $o['id']);
            }
            return Db::one('SELECT * FROM order_photos WHERE id = ?', [$photo['id']]) ?? $photo;
        });
    }

    /** Ảnh ra có đúng điểm ảnh của mẫu ở 300 DPI không (cho sai số làm tròn ±2 px). */
    public static function sizeMatches(int $w, int $h, array $preset): bool
    {
        [$W, $H] = self::outPx($preset);
        return abs($w - $W) <= 2 && abs($h - $H) <= 2;
    }
}
