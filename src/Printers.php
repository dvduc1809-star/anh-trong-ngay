<?php
declare(strict_types=1);

namespace App;

/**
 * Máy in: thông số ghép khổ (SPEC 8.1) và hệ số canh chỉnh (SPEC 8.4).
 * Ghép khổ luôn dùng máy mặc định; agent (giai đoạn 9) gắn với một máy và áp hệ số canh chỉnh của máy đó.
 */
final class Printers
{
    /** Giới hạn hợp lệ của thông số (mm). */
    public const LIMITS = [
        'margin_mm' => [0.0, 15.0], 'label_mm' => [0.0, 12.0], 'gap_mm' => [0.0, 10.0], 'bleed_mm' => [0.0, 3.0],
    ];

    private static ?array $default = null;

    public static function all(): array
    {
        return Db::all('SELECT * FROM printers ORDER BY is_default DESC, id');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM printers WHERE id = ?', [$id]);
    }

    /** Máy in mặc định; null nếu CSDL chưa có bảng/máy (dùng thông số mặc định). */
    public static function default(): ?array
    {
        if (self::$default === null) {
            try {
                self::$default = Db::one('SELECT * FROM printers ORDER BY is_default DESC, id LIMIT 1') ?? [];
            } catch (\PDOException) {
                self::$default = [];
            }
        }
        return self::$default ?: null;
    }

    public static function flush(): void
    {
        self::$default = null;
    }

    /** Thông số ghép khổ của một máy (định dạng của Imposition). */
    public static function spec(?array $printer): array
    {
        $d = Imposition::defaultSpec();
        if ($printer === null) {
            return $d + ['borderless' => true];
        }
        return [
            'sheet_w' => 210, 'sheet_h' => 297,
            'margin' => (float) $printer['margin_mm'], 'label' => (float) $printer['label_mm'],
            'gap' => (float) $printer['gap_mm'], 'bleed' => (float) $printer['bleed_mm'],
            'borderless' => (bool) $printer['borderless'],
        ];
    }

    /**
     * Kiểm tra thông số nhập trong admin. Trả về [dữ liệu đã chuẩn hoá, lỗi theo trường].
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    public static function validate(array $in): array
    {
        $out = [];
        $err = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            $err['name'] = 'Nhập tên máy in (tối đa 60 ký tự).';
        }
        $out['name'] = $name;
        foreach (self::LIMITS as $k => [$min, $max]) {
            $v = str_replace(',', '.', trim((string) ($in[$k] ?? '')));
            if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) {
                $err[$k] = sprintf('Nhập số từ %s đến %s mm.', self::mm($min), self::mm($max));
                continue;
            }
            $out[$k] = round((float) $v, 1);
        }
        $out['borderless'] = !empty($in['borderless']) ? 1 : 0;
        if (!$err) {
            if ($out['bleed_mm'] * 2 > $out['gap_mm']) {
                $err['bleed_mm'] = 'Phần tràn tối đa bằng nửa khe cắt, để ảnh hai tấm cạnh nhau không đè lên nhau.';
            }
            $spec = ['sheet_w' => 210, 'sheet_h' => 297, 'margin' => $out['margin_mm'], 'label' => $out['label_mm'], 'gap' => $out['gap_mm'], 'bleed' => $out['bleed_mm']];
            [$W, $H] = Imposition::area($spec);
            if ($W < 100 || $H < 150) {
                $err['margin_mm'] = 'Lề và dải nhãn quá lớn: vùng in còn quá nhỏ.';
            }
        }
        return [$out, $err];
    }

    public static function save(?int $id, array $data, string $actor): int
    {
        $now = Clock::sql();
        $cols = ['name', 'margin_mm', 'label_mm', 'gap_mm', 'bleed_mm', 'borderless'];
        $row = array_intersect_key($data, array_flip($cols));
        if ($id === null) {
            $id = Db::insert('printers', $row + ['is_default' => Db::value('SELECT COUNT(*) FROM printers') ? 0 : 1, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $set = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($row)));
            Db::run("UPDATE printers SET $set, updated_at = :u WHERE id = :id", $row + ['u' => $now, 'id' => $id]);
        }
        Log::info('printer saved', ['id' => $id, 'by' => $actor]);
        self::flush();
        return $id;
    }

    public static function makeDefault(int $id): void
    {
        Db::tx(function () use ($id): void {
            Db::run('UPDATE printers SET is_default = 0');
            Db::run('UPDATE printers SET is_default = 1 WHERE id = ?', [$id]);
        });
        self::flush();
    }

    /** Lưu số đo trang canh chỉnh và hệ số tính được. */
    public static function saveCalibration(int $id, array $m, array $c, string $actor): void
    {
        Db::run(
            'UPDATE printers SET cal_a_mm = ?, cal_b_mm = ?, cal_c_mm = ?, cal_d_mm = ?, scale_x = ?, scale_y = ?, offset_x_mm = ?, offset_y_mm = ?,
             calibrated_at = ?, calibrated_by = ?, updated_at = ? WHERE id = ?',
            [$m['a'], $m['b'], $m['c'], $m['d'], round($c['scale_x'], 6), round($c['scale_y'], 6), round($c['offset_x'], 3), round($c['offset_y'], 3),
                Clock::sql(), mb_substr($actor, 0, 60), Clock::sql(), $id]
        );
        self::flush();
    }

    public static function resetCalibration(int $id): void
    {
        Db::run('UPDATE printers SET cal_a_mm = NULL, cal_b_mm = NULL, cal_c_mm = NULL, cal_d_mm = NULL, scale_x = 1, scale_y = 1, offset_x_mm = 0, offset_y_mm = 0,
                 calibrated_at = NULL, calibrated_by = NULL, updated_at = ? WHERE id = ?', [Clock::sql(), $id]);
        self::flush();
    }

    public static function mm(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }
}
