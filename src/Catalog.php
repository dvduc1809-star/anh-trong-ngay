<?php
declare(strict_types=1);

namespace App;

/** Đọc danh mục sản phẩm (SPEC 1): loại, khổ (bảng sizes), giá bậc, tuỳ chọn thêm, chất liệu. */
final class Catalog
{
    /** Loại sản phẩm đã có luồng đặt hoàn chỉnh. Loại chưa có ở đây thì không bật được trong admin. */
    public const IMPLEMENTED = ['print', 'id_photo', 'polaroid', 'collage', 'sticker'];

    /** @var array<string, mixed> */
    private static array $cache = [];

    public static function flush(): void
    {
        self::$cache = [];
    }

    public static function productTypes(): array
    {
        return self::$cache['types'] ??= Db::all('SELECT * FROM product_types ORDER BY sort, code');
    }

    /** @return list<string> mã loại đang bật và đã có luồng đặt */
    public static function enabledTypes(): array
    {
        $out = [];
        foreach (self::productTypes() as $t) {
            if ((int) $t['enabled'] === 1 && in_array($t['code'], self::IMPLEMENTED, true)) {
                $out[] = $t['code'];
            }
        }
        return $out;
    }

    /** @return array<int, list<array{0:int,1:int}>> size_id => [[min_qty, price], …] tăng dần */
    public static function tiers(): array
    {
        if (!isset(self::$cache['tiers'])) {
            $out = [];
            foreach (Db::all('SELECT * FROM price_tiers ORDER BY size_id, min_qty') as $r) {
                $out[(int) $r['size_id']][] = [(int) $r['min_qty'], (int) $r['price']];
            }
            self::$cache['tiers'] = $out;
        }
        return self::$cache['tiers'];
    }

    /**
     * Khổ in. $onlyEnabled: chỉ khổ đang bật thuộc loại đang bật.
     * Mỗi dòng có thêm 'tiers' (bậc giá).
     */
    public static function sizes(?string $type = null, bool $onlyEnabled = true): array
    {
        $rows = self::$cache['sizes'] ??= Db::all('SELECT * FROM sizes ORDER BY sort, id');
        $tiers = self::tiers();
        $types = self::enabledTypes();
        $out = [];
        foreach ($rows as $r) {
            if ($type !== null && $r['product_type'] !== $type) {
                continue;
            }
            if ($onlyEnabled && ((int) $r['enabled'] !== 1 || !in_array($r['product_type'], $types, true))) {
                continue;
            }
            $r['tiers'] = $tiers[(int) $r['id']] ?? [];
            $out[] = $r;
        }
        return $out;
    }

    public static function size(int $id): ?array
    {
        foreach (self::sizes(null, false) as $s) {
            if ((int) $s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    public static function media(bool $onlyEnabled = false): array
    {
        $rows = self::$cache['media'] ??= Db::all('SELECT * FROM media ORDER BY sort, id');
        return $onlyEnabled ? array_values(array_filter($rows, fn ($m) => (int) $m['enabled'] === 1)) : $rows;
    }

    public static function addons(bool $onlyEnabled = true): array
    {
        $rows = self::$cache['addons'] ??= Db::all('SELECT * FROM addons ORDER BY sort, id');
        return $onlyEnabled ? array_values(array_filter($rows, fn ($a) => (int) $a['enabled'] === 1)) : $rows;
    }

    /** Tuỳ chọn thêm có áp dụng cho khổ này không. */
    public static function addonApplies(array $addon, array $size): bool
    {
        $types = self::csv((string) $addon['product_types']);
        $sizes = array_map('intval', self::csv((string) $addon['size_ids']));
        return ($types === [] || in_array($size['product_type'], $types, true))
            && ($sizes === [] || in_array((int) $size['id'], $sizes, true));
    }

    /** @return list<string> */
    public static function csv(string $s): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $s)), fn ($x) => $x !== ''));
    }

    /**
     * Tên theo ngôn ngữ: cột names (JSON). Thiếu bản dịch của ngôn ngữ đó thì dùng tiếng Anh (khách nước ngoài
     * đọc được hơn), cuối cùng là tên tiếng Việt.
     */
    public static function name(array $row, ?string $lang = null): string
    {
        $lang ??= I18n::lang();
        if ($lang !== 'vi' && !empty($row['names'])) {
            $names = json_decode((string) $row['names'], true);
            foreach ([$lang, 'en'] as $l) {
                if (is_array($names) && isset($names[$l]) && trim((string) $names[$l]) !== '') {
                    return (string) $names[$l];
                }
            }
        }
        return (string) $row['name'];
    }

    /** Mô tả loại sản phẩm theo ngôn ngữ (cột product_types.descs, JSON gồm cả 'vi'). */
    public static function desc(array $row, ?string $lang = null): string
    {
        $lang ??= I18n::lang();
        $d = json_decode((string) ($row['descs'] ?? ''), true);
        if (!is_array($d)) {
            return '';
        }
        foreach ([$lang, 'en', 'vi'] as $l) {
            if (isset($d[$l]) && trim((string) $d[$l]) !== '') {
                return (string) $d[$l];
            }
        }
        return '';
    }

    /** Khổ mặc định cho ảnh mới (cài đặt default_size_id; khổ đó tắt thì lấy khổ đầu tiên đang bật). */
    public static function defaultSizeId(string $type = 'print'): ?int
    {
        $sizes = self::sizes($type);
        $want = Settings::int('default_size_id');
        foreach ($sizes as $s) {
            if ((int) $s['id'] === $want) {
                return $want;
            }
        }
        return $sizes ? (int) $sizes[0]['id'] : null;
    }

    /**
     * Dữ liệu cho hàm tính tiền thuần (Pricing::quote).
     * @return array{sizes: array<int, array{price:int, tiers:list<array{0:int,1:int}>, type:string}>, addons: array<int, array{price:int}>}
     */
    public static function pricing(): array
    {
        $sizes = [];
        foreach (self::sizes(null, false) as $s) {
            $sizes[(int) $s['id']] = ['price' => (int) $s['price'], 'tiers' => $s['tiers'], 'type' => (string) $s['product_type']];
        }
        $addons = [];
        foreach (self::addons(false) as $a) {
            $addons[(int) $a['id']] = ['price' => (int) $a['price']];
        }
        return ['sizes' => $sizes, 'addons' => $addons];
    }

    /** Danh mục gửi cho trang đặt in (JavaScript). */
    public static function forClient(string $lang, string $type = 'print'): array
    {
        $spec = Imposition::spec();
        $sizes = [];
        foreach (self::sizes($type) as $s) {
            $sizes[] = [
                'id' => (int) $s['id'], 'name' => self::name($s, $lang), 'w' => (int) $s['w_mm'], 'h' => (int) $s['h_mm'],
                'price' => (int) $s['price'], 'tiers' => $s['tiers'], 'media' => (int) $s['media_id'],
                // không vừa vùng in và máy tắt in không lề → in thu nhỏ có lề trắng (SPEC 8.2)
                'shrink' => !$spec['borderless'] && !Imposition::fitsArea((float) $s['w_mm'], (float) $s['h_mm'], $spec),
            ];
        }
        $addons = [];
        foreach (self::addons() as $a) {
            $ids = [];
            foreach (self::sizes($type) as $s) {
                if (self::addonApplies($a, $s)) {
                    $ids[] = (int) $s['id'];
                }
            }
            if ($ids) {
                $addons[] = ['id' => (int) $a['id'], 'code' => $a['code'], 'name' => self::name($a, $lang), 'price' => (int) $a['price'], 'sizes' => $ids];
            }
        }
        return ['sizes' => $sizes, 'addons' => $addons, 'defaultSize' => self::defaultSizeId($type)];
    }
}
