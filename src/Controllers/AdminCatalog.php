<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Catalog;
use App\Clock;
use App\Coupons;
use App\Csrf;
use App\Db;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Settings;

/** Admin: Sản phẩm & giá (SPEC 1, 13.4) và Khuyến mãi (SPEC 1.6, 13.5). Chỉ chủ tiệm. */
final class AdminCatalog
{
    public static function products(): never
    {
        Auth::requireOwner();
        $tiers = Catalog::tiers();
        Admin::page('admin/products', [
            'title' => 'Sản phẩm & giá', 'nav' => 'products',
            'types' => Catalog::types(false), 'sizes' => Catalog::sizes(null, false), 'tiers' => $tiers,
            'addons' => Catalog::addons(false), 'media' => Catalog::media(false),
            'defaultSize' => Catalog::defaultSizeId(Catalog::sizes('print')),
        ]);
    }

    /** "20:4500, 50:4000" → [[20, 4500], [50, 4000]]. @return null|list<array{0:int,1:int}> null nếu sai định dạng */
    public static function parseTiers(string $s): ?array
    {
        $s = trim($s);
        if ($s === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[,;\n]+/', $s) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(\d{1,3})\s*[:=→>\-\s]\s*([\d.]{1,11})\s*[đ₫]?$/u', $part, $m)) {
                return null;
            }
            $min = (int) $m[1];
            $unit = (int) str_replace('.', '', $m[2]);
            if ($min < 2 || $min > 999 || $unit > 100000000) {
                return null;
            }
            $out[$min] = [$min, $unit];
        }
        ksort($out);
        return array_values($out);
    }

    /** @return array<string,string> tên theo ngôn ngữ từ form, JSON hoá được */
    private static function namesFrom(array $row, string $fallback): array
    {
        $out = [];
        foreach (I18n::ALL_LANGS as $l) {
            $v = mb_substr(trim((string) ($row['names'][$l] ?? '')), 0, 80);
            if ($v !== '') {
                $out[$l] = $v;
            }
        }
        if (!isset($out['vi'])) {
            $out['vi'] = $fallback;
        }
        return $out;
    }

    public static function saveProducts(): never
    {
        Auth::requireOwner();
        Csrf::verify();
        $section = (string) ($_POST['section'] ?? '');
        $errors = [];
        $money = function (string $raw, string $label) use (&$errors): ?int {
            $d = preg_replace('/[.,\s₫đ]/u', '', trim($raw)) ?? '';
            if ($d === '' || !ctype_digit($d) || strlen($d) > 9) {
                $errors[] = $label . ': số tiền không hợp lệ.';
                return null;
            }
            return (int) $d;
        };
        $mediaIds = array_map(fn ($m) => (int) $m['id'], Catalog::media(false));
        $sizeIds = array_map(fn ($m) => (int) $m['id'], Catalog::sizes(null, false));

        switch ($section) {
            case 'types':
                $on = array_map('strval', (array) ($_POST['enabled'] ?? []));
                foreach (Catalog::types(false) as $t) {
                    $want = in_array($t['code'], $on, true) && in_array($t['code'], Catalog::IMPLEMENTED, true);
                    Db::run('UPDATE product_types SET enabled = ? WHERE code = ?', [$want ? 1 : 0, $t['code']]);
                }
                if (!Catalog::types()) {
                    $errors[] = 'Cảnh báo: không còn loại sản phẩm nào đang bật — khách sẽ không đặt được.';
                }
                break;

            case 'sizes':
                $updates = [];
                foreach ((array) ($_POST['size'] ?? []) as $sid => $row) {
                    if (!in_array((int) $sid, $sizeIds, true) || !is_array($row)) {
                        continue;
                    }
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 40);
                    $price = $money((string) ($row['price'] ?? ''), 'Khổ ' . $name);
                    $tiers = self::parseTiers((string) ($row['tiers'] ?? ''));
                    $media = (int) ($row['media_id'] ?? 0);
                    if ($name === '') {
                        $errors[] = 'Tên khổ không được trống.';
                    }
                    if ($tiers === null) {
                        $errors[] = 'Khổ ' . $name . ': bậc giá viết dạng "20:4500, 50:4000" (từ 20 tấm giá 4.500đ).';
                    } elseif ($price !== null) {
                        foreach ($tiers as [, $u]) {
                            if ($u > $price) {
                                $errors[] = 'Khổ ' . $name . ': giá theo bậc không được cao hơn giá cơ bản.';
                                break;
                            }
                        }
                    }
                    if (!in_array($media, $mediaIds, true)) {
                        $errors[] = 'Khổ ' . $name . ': chọn chất liệu.';
                    }
                    $updates[(int) $sid] = [
                        'name' => $name, 'names' => json_encode(self::namesFrom($row, $name), JSON_UNESCAPED_UNICODE),
                        'price' => $price, 'tiers' => $tiers, 'media_id' => $media,
                        'enabled' => !empty($row['enabled']) ? 1 : 0, 'sort' => max(-999, min(999, (int) ($row['sort'] ?? 0))),
                    ];
                }
                $new = (array) ($_POST['new'] ?? []);
                $newName = mb_substr(trim((string) ($new['name'] ?? '')), 0, 40);
                $insert = null;
                if ($newName !== '') {
                    $w = (int) ($new['w'] ?? 0);
                    $h = (int) ($new['h'] ?? 0);
                    $product = (string) ($new['product'] ?? 'print');
                    if ($w < 20 || $h < 20 || max($w, $h) > 297 || min($w, $h) > 210) {
                        $errors[] = 'Khổ mới: kích thước (mm) phải từ 20 và không lớn hơn A4 (210×297).';
                    }
                    if (!in_array($product, Catalog::PRODUCTS, true)) {
                        $errors[] = 'Khổ mới: loại sản phẩm không hợp lệ.';
                    }
                    $np = $money((string) ($new['price'] ?? ''), 'Khổ mới');
                    $insert = ['product' => $product, 'name' => $newName, 'w_mm' => min($w, $h), 'h_mm' => max($w, $h), 'price' => $np ?? 0,
                        'media_id' => in_array((int) ($new['media_id'] ?? 0), $mediaIds, true) ? (int) $new['media_id'] : ($mediaIds[0] ?? null),
                        'enabled' => 1, 'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM sizes')];
                }
                $def = (int) ($_POST['default_size_id'] ?? 0);
                if ($errors) {
                    break;
                }
                Db::tx(function () use ($updates, $insert, $def): void {
                    foreach ($updates as $sid => $u) {
                        Db::run('UPDATE sizes SET name = ?, names = ?, price = ?, media_id = ?, enabled = ?, sort = ? WHERE id = ?',
                            [$u['name'], $u['names'], $u['price'], $u['media_id'], $u['enabled'], $u['sort'], $sid]);
                        Db::run('DELETE FROM price_tiers WHERE size_id = ?', [$sid]);
                        foreach ($u['tiers'] as [$min, $unit]) {
                            Db::insert('price_tiers', ['size_id' => $sid, 'min_qty' => $min, 'unit_price' => $unit]);
                        }
                    }
                    if ($insert !== null) {
                        Db::insert('sizes', $insert);
                    }
                    Settings::set('default_size_id', (string) max(0, $def));
                });
                if (!Catalog::sizes('print')) {
                    $errors[] = 'Cảnh báo: không còn khổ in ảnh nào đang bật — khách sẽ không đặt được.';
                }
                break;

            case 'addons':
                $rows = [];
                foreach ((array) ($_POST['addon'] ?? []) as $aid => $row) {
                    if (!is_array($row) || ($aid === 'new' && trim((string) ($row['names']['vi'] ?? '')) === '')) {
                        continue;
                    }
                    $label = trim((string) ($row['names']['vi'] ?? ''));
                    $price = $money((string) ($row['price'] ?? ''), $label);
                    $products = array_values(array_intersect(Catalog::PRODUCTS, array_map('strval', (array) ($row['products'] ?? []))));
                    $sizes = array_values(array_intersect($sizeIds, array_map('intval', (array) ($row['sizes'] ?? []))));
                    $cons = in_array($row['consumable'] ?? '', ['pouch'], true) ? 'pouch' : null;
                    $rows[$aid] = ['names' => json_encode(self::namesFrom($row, $label), JSON_UNESCAPED_UNICODE), 'price' => $price,
                        'products' => implode(',', $products), 'size_ids' => implode(',', $sizes), 'consumable' => $cons, 'enabled' => !empty($row['enabled']) ? 1 : 0];
                    if (trim($label) === '') {
                        $errors[] = 'Tên tuỳ chọn (tiếng Việt) không được trống.';
                    }
                }
                if ($errors) {
                    break;
                }
                foreach ($rows as $aid => $r) {
                    if ($aid === 'new') {
                        $r['code'] = 'addon' . bin2hex(random_bytes(3));
                        $r['sort'] = (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM addons');
                        Db::insert('addons', $r);
                        continue;
                    }
                    Db::run('UPDATE addons SET names = ?, price = ?, products = ?, size_ids = ?, consumable = ?, enabled = ? WHERE id = ?',
                        [$r['names'], $r['price'], $r['products'], $r['size_ids'], $r['consumable'], $r['enabled'], (int) $aid]);
                }
                break;

            case 'media':
                foreach ((array) ($_POST['media'] ?? []) as $mid => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 80);
                    if ($mid === 'new' && $name === '') {
                        continue;
                    }
                    $cost = $money((string) ($row['cost'] ?? '0'), 'Giá vốn ' . $name);
                    $w = (int) ($row['w'] ?? 210);
                    $h = (int) ($row['h'] ?? 297);
                    if ($name === '') {
                        $errors[] = 'Tên chất liệu không được trống.';
                    }
                    if ($w < 50 || $h < 50 || $w > 1000 || $h > 1000) {
                        $errors[] = 'Kích thước tờ ' . $name . ' không hợp lệ.';
                    }
                    if ($errors) {
                        continue;
                    }
                    $data = ['name' => $name, 'sheet_w_mm' => min($w, $h), 'sheet_h_mm' => max($w, $h), 'cost_per_sheet' => $cost ?? 0,
                        'stock' => (int) ($row['stock'] ?? 0), 'warn_at' => max(0, (int) ($row['warn_at'] ?? 0)), 'enabled' => !empty($row['enabled']) ? 1 : 0];
                    if ($mid === 'new') {
                        Db::insert('media', $data + ['code' => 'media' . bin2hex(random_bytes(3)), 'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM media')]);
                    } elseif (in_array((int) $mid, $mediaIds, true)) {
                        Db::run('UPDATE media SET name = ?, sheet_w_mm = ?, sheet_h_mm = ?, cost_per_sheet = ?, stock = ?, warn_at = ?, enabled = ? WHERE id = ?',
                            [$data['name'], $data['sheet_w_mm'], $data['sheet_h_mm'], $data['cost_per_sheet'], $data['stock'], $data['warn_at'], $data['enabled'], (int) $mid]);
                    }
                }
                break;

            default:
                throw new HttpException(400, 'bad_section');
        }
        Settings::flush();
        Admin::flash($errors ? implode(' ', $errors) : 'Đã lưu.', $errors ? 'err' : 'ok');
        Http::redirect('/admin/san-pham#' . $section);
    }

    public static function coupons(): never
    {
        Auth::requireOwner();
        $edit = isset($_GET['id']) ? Db::one('SELECT * FROM coupons WHERE id = ?', [(int) $_GET['id']]) : null;
        Admin::page('admin/coupons', [
            'title' => 'Khuyến mãi', 'nav' => 'coupons',
            'coupons' => Db::all('SELECT * FROM coupons ORDER BY enabled DESC, id DESC'), 'stats' => Coupons::stats(),
            'edit' => $edit, 'sizes' => Catalog::sizes(null, false), 'types' => Catalog::types(false), 'now' => Clock::now(),
        ]);
    }

    public static function saveCoupon(): never
    {
        Auth::requireOwner();
        Csrf::verify();
        $id = (int) ($_POST['id'] ?? 0);
        $errors = [];
        $num = function (string $k) use (&$errors): int {
            $d = preg_replace('/[.,\s₫đ%]/u', '', trim((string) ($_POST[$k] ?? '0'))) ?? '';
            if ($d === '') {
                return 0;
            }
            if (!ctype_digit($d) || strlen($d) > 9) {
                $errors[] = 'Giá trị không hợp lệ: ' . $k;
                return 0;
            }
            return (int) $d;
        };
        $dt = function (string $k) use (&$errors): ?string {
            $v = trim((string) ($_POST[$k] ?? ''));
            if ($v === '') {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $v) ?: \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if (!$d) {
                $errors[] = 'Ngày giờ không hợp lệ.';
                return null;
            }
            return $d->format('Y-m-d H:i:s');
        };
        $code = Coupons::normalizeCode((string) ($_POST['code'] ?? ''));
        $kind = (string) ($_POST['kind'] ?? '');
        $value = $num('value');
        if ($code === '' || strlen($code) < 3 || strlen($code) > 30) {
            $errors[] = 'Mã gồm 3–30 chữ cái, số, dấu - hoặc _.';
        }
        if (!isset(Coupons::KINDS[$kind])) {
            $errors[] = 'Chọn kiểu giảm giá.';
        } elseif ($kind === 'percent' && ($value < 1 || $value > 100)) {
            $errors[] = 'Giảm % phải từ 1 đến 100.';
        } elseif ($kind === 'amount' && $value < 1000) {
            $errors[] = 'Số tiền giảm tối thiểu 1.000đ.';
        }
        $starts = $dt('starts_at');
        $ends = $dt('ends_at');
        if ($starts && $ends && $ends <= $starts) {
            $errors[] = 'Ngày kết thúc phải sau ngày bắt đầu.';
        }
        $dup = Db::value('SELECT id FROM coupons WHERE code = ? AND id <> ?', [$code, $id]);
        if ($dup) {
            $errors[] = 'Mã ' . $code . ' đã có.';
        }
        $sizeIds = array_map(fn ($s) => (int) $s['id'], Catalog::sizes(null, false));
        $data = [
            'code' => $code, 'kind' => $kind, 'value' => $kind === 'freeship' ? 0 : $value, 'max_discount' => $num('max_discount'),
            'min_subtotal' => $num('min_subtotal'),
            'products' => implode(',', array_values(array_intersect(Catalog::PRODUCTS, array_map('strval', (array) ($_POST['products'] ?? []))))),
            'size_ids' => implode(',', array_values(array_intersect($sizeIds, array_map('intval', (array) ($_POST['sizes'] ?? []))))),
            'starts_at' => $starts, 'ends_at' => $ends, 'max_uses' => $num('max_uses'), 'per_phone' => $num('per_phone'),
            'first_order_only' => ($_POST['first_order_only'] ?? '') === '1' ? 1 : 0, 'enabled' => ($_POST['enabled'] ?? '') === '1' ? 1 : 0,
            'note' => mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 200) ?: null, 'updated_at' => Clock::sql(),
        ];
        if ($errors) {
            Admin::flash(implode(' ', $errors), 'err');
            Http::redirect('/admin/khuyen-mai' . ($id ? '?id=' . $id : '') . '#form');
        }
        if ($id > 0) {
            $cols = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($data)));
            Db::run("UPDATE coupons SET $cols WHERE id = :id", $data + ['id' => $id]);
        } else {
            Db::insert('coupons', $data + ['created_at' => Clock::sql()]);
        }
        Admin::flash('Đã lưu mã ' . $code . '.');
        Http::redirect('/admin/khuyen-mai');
    }
}
