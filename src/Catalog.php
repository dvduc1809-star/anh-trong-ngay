<?php
declare(strict_types=1);

namespace App;

/** Danh mục sản phẩm: loại, khổ (variant), chất liệu, giá theo bậc, tuỳ chọn thêm (SPEC mục 1). */
final class Catalog
{
    /** Các loại sản phẩm đã có luồng đặt. Loại khác được bật trong admin khi giai đoạn tương ứng hoàn thành. */
    public const IMPLEMENTED = ['print'];

    public const PRODUCTS = ['print', 'id_photo', 'polaroid', 'collage', 'sticker'];

    /** Chọn tên theo ngôn ngữ từ cột JSON {"vi":…,"en":…}; thiếu thì lấy tiếng Anh, rồi tiếng Việt, rồi $fallback. */
    public static function name(?string $json, string $lang, string $fallback = ''): string
    {
        $n = $json ? json_decode($json, true) : null;
        if (!is_array($n)) {
            return $fallback;
        }
        foreach ([$lang, 'en', 'vi'] as $l) {
            if (isset($n[$l]) && is_string($n[$l]) && trim($n[$l]) !== '') {
                return $n[$l];
            }
        }
        return $fallback;
    }

    /** @return array<string,string> tên theo từng ngôn ngữ (đủ khoá I18n::LANGS) */
    public static function names(?string $json, string $fallback = ''): array
    {
        $n = $json ? json_decode($json, true) : null;
        $out = [];
        foreach (I18n::ALL_LANGS as $l) {
            $out[$l] = is_array($n) && isset($n[$l]) && is_string($n[$l]) ? $n[$l] : ($l === 'vi' ? $fallback : '');
        }
        return $out;
    }

    public static function types(bool $onlyEnabled = true): array
    {
        $rows = Db::all('SELECT * FROM product_types' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, code');
        return $onlyEnabled ? array_values(array_filter($rows, fn ($r) => in_array($r['code'], self::IMPLEMENTED, true))) : $rows;
    }

    public static function typeEnabled(string $code): bool
    {
        return in_array($code, self::IMPLEMENTED, true) && (bool) Db::value('SELECT enabled FROM product_types WHERE code = ?', [$code]);
    }

    /** Khổ đang bán (loại sản phẩm cũng đang bật). */
    public static function sizes(?string $product = null, bool $onlyEnabled = true): array
    {
        $sql = 'SELECT s.*, m.name media_name FROM sizes s LEFT JOIN media m ON m.id = s.media_id';
        $where = [];
        $params = [];
        if ($onlyEnabled) {
            $where[] = 's.enabled = 1 AND s.product IN (SELECT code FROM product_types WHERE enabled = 1)';
        }
        if ($product !== null) {
            $where[] = 's.product = ?';
            $params[] = $product;
        }
        $rows = Db::all($sql . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY s.sort, s.id', $params);
        if ($onlyEnabled) {
            $rows = array_values(array_filter($rows, fn ($r) => in_array($r['product'], self::IMPLEMENTED, true)));
        }
        return $rows;
    }

    /** @return array<int, list<array{min_qty:int,unit_price:int}>> */
    public static function tiers(): array
    {
        $out = [];
        foreach (Db::all('SELECT size_id, min_qty, unit_price FROM price_tiers ORDER BY size_id, min_qty') as $t) {
            $out[(int) $t['size_id']][] = ['min_qty' => (int) $t['min_qty'], 'unit_price' => (int) $t['unit_price']];
        }
        return $out;
    }

    public static function addons(bool $onlyEnabled = true): array
    {
        return Db::all('SELECT * FROM addons' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    public static function media(bool $onlyEnabled = true): array
    {
        return Db::all('SELECT * FROM media' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    /** Tuỳ chọn thêm có áp dụng cho loại / khổ này không. */
    public static function addonApplies(array $addon, string $product, int $sizeId): bool
    {
        $p = Coupons::csv($addon['products']);
        $s = array_map('intval', Coupons::csv($addon['size_ids']));
        return ($p === [] || in_array($product, $p, true)) && ($s === [] || in_array($sizeId, $s, true));
    }

    /**
     * Bảng giá dùng cho Pricing::quote (chỉ khổ và tuỳ chọn đang bán).
     * @return array{sizes: array<int, array>, addons: array<int, array>}
     */
    public static function pricing(): array
    {
        $tiers = self::tiers();
        $sizes = [];
        foreach (self::sizes() as $s) {
            $sizes[(int) $s['id']] = $s + ['tiers' => $tiers[(int) $s['id']] ?? []];
            $sizes[(int) $s['id']]['price'] = (int) $s['price'];
        }
        $addons = [];
        foreach (self::addons() as $a) {
            $addons[(int) $a['id']] = $a;
            $addons[(int) $a['id']]['price'] = (int) $a['price'];
        }
        return ['sizes' => $sizes, 'addons' => $addons];
    }

    /** Khổ mặc định cho ảnh mới (cài đặt default_size_id; không có thì 10×15; không có nữa thì khổ đầu tiên). */
    public static function defaultSizeId(array $sizes): ?int
    {
        $want = Settings::int('default_size_id');
        foreach ($sizes as $s) {
            if ((int) $s['id'] === $want) {
                return $want;
            }
        }
        foreach ($sizes as $s) {
            if ((int) $s['w_mm'] === 100 && (int) $s['h_mm'] === 150) {
                return (int) $s['id'];
            }
        }
        return $sizes ? (int) $sizes[0]['id'] : null;
    }

    /** Dữ liệu danh mục gửi cho trang đặt in. */
    public static function forClient(string $lang): array
    {
        $tiers = self::tiers();
        $sizes = self::sizes('print');
        return [
            'products' => array_map(fn ($t) => ['code' => $t['code'], 'name' => self::name($t['names'], $lang, $t['code'])], self::types()),
            'sizes' => array_map(fn ($s) => [
                'id' => (int) $s['id'], 'product' => $s['product'], 'name' => self::name($s['names'], $lang, $s['name']),
                'w' => (int) $s['w_mm'], 'h' => (int) $s['h_mm'], 'price' => (int) $s['price'], 'media' => (int) $s['media_id'],
                'tiers' => $tiers[(int) $s['id']] ?? [],
            ], $sizes),
            'addons' => array_map(fn ($a) => [
                'id' => (int) $a['id'], 'code' => $a['code'], 'name' => self::name($a['names'], $lang, $a['code']), 'price' => (int) $a['price'],
                'products' => Coupons::csv($a['products']), 'sizes' => array_map('intval', Coupons::csv($a['size_ids'])),
            ], self::addons()),
            'defaultSize' => self::defaultSizeId($sizes),
        ];
    }

    /** Thông số ghép khổ hiện tại (Settings, mm). */
    public static function impositionSpec(): array
    {
        return [
            'margin' => (float) Settings::get('imp_margin'), 'label' => (float) Settings::get('imp_label'),
            'gutter' => (float) Settings::get('imp_gutter'), 'sheet_w' => 210, 'sheet_h' => 297,
        ];
    }

    /**
     * Ước lượng số tờ A4 cho các dòng (ghép theo từng chất liệu, bằng chính thuật toán ghép khổ).
     * @param list<array{w:int,h:int,qty:int,media:int|string|null,key:string}> $lines
     */
    public static function sheets(array $lines): int
    {
        $byMedia = [];
        foreach ($lines as $l) {
            $m = (string) ($l['media'] ?? '0');
            $byMedia[$m][$l['key']] ??= ['key' => $l['key'], 'w' => $l['w'], 'h' => $l['h'], 'qty' => 0];
            $byMedia[$m][$l['key']]['qty'] += (int) $l['qty'];
        }
        $n = 0;
        $spec = self::impositionSpec();
        foreach ($byMedia as $groups) {
            $n += Imposition::sheetCount(array_values($groups), $spec);
        }
        return $n;
    }
}
