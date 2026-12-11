<?php
declare(strict_types=1);

namespace App;

/** Danh mục sản phẩm: loại, khổ, chất liệu, tuỳ chọn thêm, giá theo bậc (SPEC 1). */
final class Catalog
{
    public const TYPES = ['print', 'id_photo', 'polaroid', 'collage', 'sticker'];

    /** Loại đã có luồng đặt hoàn chỉnh. Loại khác chưa bật được (ảnh thẻ: giai đoạn 6; polaroid/collage/sticker: giai đoạn 7). */
    public const IMPLEMENTED = ['print'];

    /** @var array<string, mixed> */
    private static array $cache = [];

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** @return list<array{code:string, enabled:int, sort:int}> */
    public static function types(): array
    {
        return self::$cache['types'] ??= Db::all('SELECT * FROM product_types ORDER BY sort, code');
    }

    public static function typeEnabled(string $code): bool
    {
        foreach (self::types() as $t) {
            if ($t['code'] === $code) {
                return (int) $t['enabled'] === 1 && in_array($code, self::IMPLEMENTED, true);
            }
        }
        return false;
    }

    /** @return array<int, list<array{min:int, price:int}>> size_id => bậc giá (tăng dần theo số lượng) */
    public static function tiers(): array
    {
        if (!isset(self::$cache['tiers'])) {
            $out = [];
            foreach (Db::all('SELECT size_id, min_qty, price FROM price_tiers ORDER BY size_id, min_qty') as $r) {
                $out[(int) $r['size_id']][] = ['min' => (int) $r['min_qty'], 'price' => (int) $r['price']];
            }
            self::$cache['tiers'] = $out;
        }
        return self::$cache['tiers'];
    }

    /**
     * Khổ (variant), kèm bậc giá. Chỉ lấy khổ đang bật của loại đang bật khi $onlyEnabled.
     * @return list<array<string,mixed>>
     */
    public static function sizes(bool $onlyEnabled = true, ?string $type = 'print'): array
    {
        $key = 'sizes:' . (int) $onlyEnabled . ':' . $type;
        if (!isset(self::$cache[$key])) {
            $rows = Db::all('SELECT * FROM sizes ORDER BY sort, id');
            $tiers = self::tiers();
            $out = [];
            foreach ($rows as $s) {
                if ($type !== null && $s['product_type'] !== $type) {
                    continue;
                }
                if ($onlyEnabled && ((int) $s['enabled'] !== 1 || !self::typeEnabled((string) $s['product_type']))) {
                    continue;
                }
                $s['tiers'] = $tiers[(int) $s['id']] ?? [];
                $out[] = $s;
            }
            self::$cache[$key] = $out;
        }
        return self::$cache[$key];
    }

    public static function size(int $id, bool $onlyEnabled = true): ?array
    {
        foreach (self::sizes($onlyEnabled, null) as $s) {
            if ((int) $s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    /** Khổ được chọn sẵn cho ảnh mới (cài đặt default_size_id; không có thì 10×15; không có nữa thì khổ đầu tiên). */
    public static function defaultSizeId(): ?int
    {
        $sizes = self::sizes();
        if (!$sizes) {
            return null;
        }
        $want = Settings::int('default_size_id');
        foreach ($sizes as $s) {
            if ((int) $s['id'] === $want) {
                return $want;
            }
        }
        foreach ($sizes as $s) {
            if ($s['name'] === '10×15') {
                return (int) $s['id'];
            }
        }
        return (int) $sizes[0]['id'];
    }

    /** @return list<array<string,mixed>> */
    public static function addons(bool $onlyEnabled = true): array
    {
        $key = 'addons:' . (int) $onlyEnabled;
        return self::$cache[$key] ??= Db::all('SELECT * FROM addons' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    public static function addonApplies(array $addon, string $type, int $sizeId): bool
    {
        $types = self::csv((string) $addon['types']);
        $sizes = array_map('intval', self::csv((string) $addon['size_ids']));
        return (!$types || in_array($type, $types, true)) && (!$sizes || in_array($sizeId, $sizes, true));
    }

    /** @return list<array<string,mixed>> */
    public static function media(bool $onlyEnabled = true): array
    {
        $key = 'media:' . (int) $onlyEnabled;
        return self::$cache[$key] ??= Db::all('SELECT * FROM media' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    /** Tên theo ngôn ngữ từ cột JSON; thiếu thì lấy tiếng Việt, rồi tên mặc định. */
    public static function name(?string $json, string $fallback, ?string $lang = null): string
    {
        $lang ??= I18n::lang();
        $names = $json ? json_decode($json, true) : null;
        if (is_array($names)) {
            foreach ([$lang, 'vi'] as $l) {
                if (isset($names[$l]) && is_string($names[$l]) && trim($names[$l]) !== '') {
                    return $names[$l];
                }
            }
        }
        return $fallback;
    }

    /** @return list<string> */
    public static function csv(string $s): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $s)), fn ($x) => $x !== ''));
    }

    /** Dữ liệu cho App\Pricing::compute (chỉ khổ và tuỳ chọn đang bật). */
    public static function pricing(bool $onlyEnabled = true): array
    {
        $sizes = [];
        foreach (self::sizes($onlyEnabled, null) as $s) {
            $sizes[(int) $s['id']] = ['price' => (int) $s['price'], 'tiers' => $s['tiers'], 'type' => (string) $s['product_type']];
        }
        $addons = [];
        foreach (self::addons($onlyEnabled) as $a) {
            $addons[(int) $a['id']] = ['price' => (int) $a['price']];
        }
        return ['sizes' => $sizes, 'addons' => $addons];
    }

    /** Dữ liệu danh mục gửi cho trang đặt in (JavaScript). */
    public static function boot(string $lang): array
    {
        $sizes = array_map(fn ($s) => [
            'id' => (int) $s['id'],
            'name' => self::name($s['names'] ?? null, (string) $s['name'], $lang),
            'w' => (int) $s['w_mm'],
            'h' => (int) $s['h_mm'],
            'price' => (int) $s['price'],
            'media' => (int) ($s['media_id'] ?? 1),
            'tiers' => $s['tiers'],
            'oversize' => Imposition::isOversize((float) $s['w_mm'], (float) $s['h_mm'], Settings::imposition()),
            'perSheet' => Imposition::capacity((float) $s['w_mm'], (float) $s['h_mm'], Settings::imposition()),
        ], self::sizes(true, 'print'));
        $addons = [];
        foreach (self::addons() as $a) {
            $addons[] = [
                'id' => (int) $a['id'],
                'code' => (string) $a['code'],
                'name' => self::name((string) $a['names'], (string) $a['code'], $lang),
                'price' => (int) $a['price'],
                'types' => self::csv((string) $a['types']),
                'sizes' => array_map('intval', self::csv((string) $a['size_ids'])),
            ];
        }
        return ['sizes' => $sizes, 'addons' => $addons, 'defaultSize' => self::defaultSizeId()];
    }
}
