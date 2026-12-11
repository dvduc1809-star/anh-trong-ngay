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
use App\IdPhoto;
use App\Settings;

/** Admin: sản phẩm & giá (SPEC 1, 13.4) và mã giảm giá (SPEC 1.6, 13.5). Chỉ chủ tiệm. */
final class AdminCatalog
{
    /** Ngôn ngữ có tên dịch (tiếng Việt nằm ở cột name). */
    public const LANGS = ['en' => 'English', 'zh' => '中文', 'ru' => 'Русский', 'ko' => '한국어'];

    public static function catalog(): never
    {
        Auth::requireOwner();
        Admin::page('admin/catalog', [
            'title' => 'Sản phẩm & giá', 'nav' => 'catalog',
            'types' => Catalog::productTypes(), 'sizes' => Catalog::sizes(null, false), 'media' => Catalog::media(),
            'addons' => Catalog::addons(false), 'defaultSize' => Settings::int('default_size_id'),
            'layouts' => \App\Design::layouts(false), 'stickerShapes' => \App\Design::stickerShapes(),
        ]);
    }

    /** Đọc số tiền admin nhập ("5.000", "5000đ"). */
    public static function money(string $raw): ?int
    {
        $d = preg_replace('/[.,\s₫đ]/u', '', trim($raw)) ?? '';
        return ($d !== '' && ctype_digit($d) && strlen($d) <= 9) ? (int) $d : null;
    }

    /**
     * Đọc bậc giá dạng "20:4500, 50:4000" (từ 20 tấm 4.500 ₫/tấm…).
     * @return null|list<array{0:int,1:int}> null nếu sai cú pháp
     */
    public static function parseTiers(string $raw, int $base): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[,;\n]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(\d{1,4})\s*[:=]\s*([\d.\s]+)$/u', $part, $m)) {
                return null;
            }
            $min = (int) $m[1];
            $price = self::money($m[2]);
            if ($min < 2 || $price === null || $price > $base || isset($out[$min])) {
                return null;
            }
            $out[$min] = $price;
        }
        ksort($out);
        $prev = $base;
        $list = [];
        foreach ($out as $min => $p) {
            if ($p > $prev) {
                return null; // bậc sau không được đắt hơn bậc trước
            }
            $prev = $p;
            $list[] = [$min, $p];
        }
        return $list;
    }

    /** Tên 4 ngôn ngữ khác (dùng chung với AdminDesign). @return array<string,string> */
    public static function namesOf(mixed $in): array
    {
        return self::names($in);
    }

    /** @return array<string,string> */
    private static function names(mixed $in): array
    {
        $out = [];
        foreach (self::LANGS as $l => $_) {
            $v = mb_substr(trim((string) (is_array($in) ? ($in[$l] ?? '') : '')), 0, 60);
            if ($v !== '') {
                $out[$l] = $v;
            }
        }
        return $out;
    }

    public static function saveCatalog(): never
    {
        Auth::requireOwner();
        Csrf::verify();
        $section = (string) ($_POST['section'] ?? '');
        $errors = [];
        switch ($section) {
            case 'types':
                foreach (Catalog::productTypes() as $t) {
                    $on = !empty($_POST['type'][$t['code']]);
                    if ($on && !in_array($t['code'], Catalog::IMPLEMENTED, true)) {
                        $errors[] = '"' . $t['name'] . '" chưa có ở bản này, chưa bật được.';
                        continue;
                    }
                    Db::run('UPDATE product_types SET enabled = ? WHERE code = ?', [$on ? 1 : 0, $t['code']]);
                }
                break;
            case 'sizes':
                $media = array_map(fn ($m) => (int) $m['id'], Catalog::media());
                $types = array_column(Catalog::productTypes(), 'code');
                $rows = (array) ($_POST['size'] ?? []);
                if (is_array($_POST['new'] ?? null) && trim((string) ($_POST['new']['name'] ?? '')) !== '') {
                    $rows['new'] = $_POST['new'] + ['enabled' => '1'];
                }
                $save = [];
                foreach ($rows as $sid => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 40);
                    $w = (int) ($row['w'] ?? 0);
                    $h = (int) ($row['h'] ?? 0);
                    $price = self::money((string) ($row['price'] ?? ''));
                    $label = $name !== '' ? $name : ('khổ #' . $sid);
                    if ($name === '') {
                        $errors[] = 'Tên khổ không được trống.';
                        continue;
                    }
                    if ($w < 20 || $h < 20 || min($w, $h) > 210 || max($w, $h) > 297) {
                        $errors[] = $label . ': kích thước phải từ 20 mm và không lớn hơn A4 (210×297).';
                        continue;
                    }
                    if ($price === null || $price < 1) {
                        $errors[] = $label . ': giá không hợp lệ.';
                        continue;
                    }
                    $tiers = self::parseTiers((string) ($row['tiers'] ?? ''), $price);
                    if ($tiers === null) {
                        $errors[] = $label . ': bậc giá viết dạng "20:4500, 50:4000" (từ 20 tấm giá 4.500), giá giảm dần và không cao hơn giá gốc.';
                        continue;
                    }
                    $mid = (int) ($row['media'] ?? 1);
                    $type = (string) ($row['type'] ?? 'print');
                    // mẫu ảnh thẻ và kiểu polaroid có thông số riêng — sửa ở khối của chúng
                    $type = in_array($type, [IdPhoto::TYPE, 'polaroid'], true) ? 'print' : $type;
                    $save[$sid] = [
                        'name' => $name, 'names' => self::names($row['names'] ?? []), 'w' => min($w, $h), 'h' => max($w, $h), 'price' => $price,
                        'tiers' => $tiers, 'media' => in_array($mid, $media, true) ? $mid : 1, 'type' => in_array($type, $types, true) ? $type : 'print',
                        'enabled' => !empty($row['enabled']) ? 1 : 0, 'sort' => (int) ($row['sort'] ?? 0),
                    ];
                }
                if ($errors) {
                    break;
                }
                Db::tx(function () use ($save): void {
                    foreach ($save as $sid => $r) {
                        $names = $r['names'] ? json_encode($r['names'], JSON_UNESCAPED_UNICODE) : null;
                        if ($sid === 'new') {
                            $sort = $r['sort'] ?: (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM sizes');
                            $sid = Db::insert('sizes', [
                                'product_type' => $r['type'], 'name' => $r['name'], 'names' => $names, 'w_mm' => $r['w'], 'h_mm' => $r['h'],
                                'media_id' => $r['media'], 'price' => $r['price'], 'enabled' => $r['enabled'], 'sort' => $sort,
                            ]);
                        } else {
                            Db::run(
                                'UPDATE sizes SET product_type = ?, name = ?, names = ?, w_mm = ?, h_mm = ?, media_id = ?, price = ?, enabled = ?, sort = ? WHERE id = ? AND product_type NOT IN (\'id_photo\', \'polaroid\')',
                                [$r['type'], $r['name'], $names, $r['w'], $r['h'], $r['media'], $r['price'], $r['enabled'], $r['sort'], (int) $sid]
                            );
                        }
                        Db::run('DELETE FROM price_tiers WHERE size_id = ?', [(int) $sid]);
                        foreach ($r['tiers'] as [$min, $p]) {
                            Db::run('INSERT INTO price_tiers (size_id, min_qty, price) VALUES (?, ?, ?)', [(int) $sid, $min, $p]);
                        }
                    }
                });
                $def = (int) ($_POST['default_size'] ?? 0);
                if ($def > 0) {
                    Settings::set('default_size_id', (string) $def);
                }
                Catalog::flush();
                if (Catalog::sizes('print') === []) {
                    $errors[] = 'Cảnh báo: không còn khổ in ảnh nào đang bật — khách sẽ không đặt được.';
                }
                break;
            case 'id_presets':
                $errors = self::saveIdPresets((array) ($_POST['idp'] ?? []));
                break;
            case 'polaroids':
                $errors = AdminDesign::savePolaroids((array) ($_POST['pol'] ?? []));
                break;
            case 'layouts':
                $errors = AdminDesign::saveLayouts((array) ($_POST['lay'] ?? []));
                break;
            case 'stickers':
                $errors = AdminDesign::saveStickers($_POST);
                break;
            case 'media':
                $rows = (array) ($_POST['media'] ?? []);
                if (is_array($_POST['new'] ?? null) && trim((string) ($_POST['new']['name'] ?? '')) !== '') {
                    $rows['new'] = $_POST['new'] + ['enabled' => '1'];
                }
                foreach ($rows as $mid => $row) {
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 80);
                    $cost = self::money((string) ($row['cost'] ?? '0'));
                    $stock = (int) ($row['stock'] ?? 0);
                    $warn = max(0, (int) ($row['warn'] ?? 0));
                    if ($name === '' || $cost === null) {
                        $errors[] = 'Chất liệu: cần tên và giá vốn hợp lệ.';
                        continue;
                    }
                    $data = ['name' => $name, 'cost_per_sheet' => $cost, 'stock' => $stock, 'warn_at' => $warn, 'enabled' => !empty($row['enabled']) ? 1 : 0];
                    if ($mid === 'new') {
                        Db::insert('media', $data + ['sheet_w_mm' => 210, 'sheet_h_mm' => 297, 'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM media')]);
                    } else {
                        Db::run('UPDATE media SET name = ?, cost_per_sheet = ?, stock = ?, warn_at = ?, enabled = ? WHERE id = ?', [...array_values($data), (int) $mid]);
                    }
                }
                break;
            case 'addons':
                $types = array_column(Catalog::productTypes(), 'code');
                $sizeIds = array_map(fn ($s) => (int) $s['id'], Catalog::sizes(null, false));
                $rows = (array) ($_POST['addon'] ?? []);
                if (is_array($_POST['new'] ?? null) && trim((string) ($_POST['new']['name'] ?? '')) !== '') {
                    $rows['new'] = $_POST['new'] + ['enabled' => '1'];
                }
                foreach ($rows as $aid => $row) {
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 80);
                    $price = self::money((string) ($row['price'] ?? ''));
                    if ($name === '' || $price === null) {
                        $errors[] = 'Tuỳ chọn thêm: cần tên và giá hợp lệ.';
                        continue;
                    }
                    $ts = array_values(array_intersect($types, array_map('strval', (array) ($row['types'] ?? []))));
                    $ss = array_values(array_intersect($sizeIds, array_map('intval', (array) ($row['sizes'] ?? []))));
                    $names = self::names($row['names'] ?? []);
                    $data = [
                        'name' => $name, 'names' => $names ? json_encode($names, JSON_UNESCAPED_UNICODE) : null, 'price' => $price,
                        'product_types' => implode(',', $ts), 'size_ids' => implode(',', $ss),
                        'consumable' => mb_substr(trim((string) ($row['consumable'] ?? '')), 0, 40) ?: null, 'enabled' => !empty($row['enabled']) ? 1 : 0,
                    ];
                    if ($aid === 'new') {
                        $code = strtolower(preg_replace('/[^a-z0-9]+/i', '_', \App\Text::ascii($name)) ?? '') ?: 'addon';
                        $code = substr(trim($code, '_'), 0, 20) . '_' . bin2hex(random_bytes(2));
                        Db::insert('addons', $data + ['code' => $code, 'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM addons')]);
                    } else {
                        Db::run(
                            'UPDATE addons SET name = ?, names = ?, price = ?, product_types = ?, size_ids = ?, consumable = ?, enabled = ? WHERE id = ?',
                            [...array_values($data), (int) $aid]
                        );
                    }
                }
                break;
            default:
                throw new HttpException(400, 'bad_section');
        }
        Catalog::flush();
        Admin::flash($errors ? implode(' ', $errors) : 'Đã lưu.', $errors ? 'err' : 'ok');
        Http::redirect('/admin/san-pham#' . $section);
    }

    /** Số thập phân admin nhập ("62,5" hoặc "62.5"); null nếu sai. */
    private static function dec(mixed $v): ?float
    {
        $v = str_replace(',', '.', trim((string) $v));
        return is_numeric($v) ? (float) $v : null;
    }

    /**
     * Mẫu ảnh thẻ (SPEC 4): khổ có product_type = id_photo, giá mỗi bộ, thông số trong cột spec (JSON).
     * Dòng "new" có tên thì thêm mẫu mới. Trả về danh sách lỗi (không lưu dòng lỗi).
     * @return list<string>
     */
    public static function saveIdPresets(array $rows): array
    {
        $errors = [];
        $save = [];
        foreach ($rows as $sid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 40);
            if ($sid === 'new' && $name === '') {
                continue;
            }
            $label = $name !== '' ? $name : ('mẫu #' . $sid);
            $w = (int) ($row['w'] ?? 0);
            $h = (int) ($row['h'] ?? 0);
            $price = self::money((string) ($row['price'] ?? ''));
            $perSet = (int) ($row['per_set'] ?? 0);
            $h0 = self::dec($row['head0'] ?? '');
            $h1 = self::dec($row['head1'] ?? '');
            $t0 = self::dec($row['top0'] ?? '');
            $t1 = self::dec($row['top1'] ?? '');
            $bgs = [];
            foreach (preg_split('/[\s,;]+/', (string) ($row['bgs'] ?? '')) ?: [] as $c) {
                if (trim($c) === '') {
                    continue;
                }
                $c = IdPhoto::color(str_starts_with(trim($c), '#') ? $c : '#' . $c);
                if ($c === null) {
                    $bgs = null;
                    break;
                }
                $bgs[] = $c;
            }
            $why = match (true) {
                $name === '' => 'tên không được trống',
                $w < 20 || $h < 20 || $w > 100 || $h > 100 => 'kích thước ảnh thẻ từ 20 đến 100 mm',
                $price === null || $price < 1 => 'giá mỗi bộ không hợp lệ',
                $perSet < 1 || $perSet > 48 => 'số tấm mỗi bộ từ 1 đến 48',
                $h0 === null || $h1 === null || $h0 < 30 || $h1 > 95 || $h0 > $h1 => 'tỉ lệ đầu phải từ 30% đến 95%, số đầu không lớn hơn số sau',
                $t0 === null || $t1 === null || $t0 < 0 || $t1 > 30 || $t0 > $t1 => 'khoảng đỉnh đầu từ 0 đến 30 mm, số đầu không lớn hơn số sau',
                $t1 + $h1 / 100 * $h > $h => 'đầu lớn nhất cộng khoảng đỉnh đầu vượt quá chiều cao ảnh',
                $bgs === null || $bgs === [] => 'màu nền viết dạng #ffffff, cách nhau dấu phẩy',
                default => null,
            };
            if ($why !== null) {
                $errors[] = $label . ': ' . $why . '.';
                continue;
            }
            $notes = [];
            foreach ((array) ($row['notes'] ?? []) as $l => $n) {
                if (in_array($l, I18n::LANGS, true) && trim((string) $n) !== '') {
                    $notes[(string) $l] = mb_substr(trim((string) $n), 0, 300);
                }
            }
            $spec = ['head' => [round($h0 / 100, 4), round($h1 / 100, 4)], 'top' => [$t0, $t1], 'bgs' => array_values(array_unique((array) $bgs)),
                'per_set' => $perSet, 'notes' => $notes, 'checked' => !empty($row['checked'])];
            $save[$sid] = ['name' => $name, 'names' => self::names($row['names'] ?? []), 'w' => $w, 'h' => $h, 'price' => $price,
                'spec' => (string) json_encode($spec, JSON_UNESCAPED_UNICODE), 'enabled' => $sid === 'new' || !empty($row['enabled']) ? 1 : 0, 'sort' => (int) ($row['sort'] ?? 0)];
        }
        foreach ($save as $sid => $r) {
            $names = $r['names'] ? json_encode($r['names'], JSON_UNESCAPED_UNICODE) : null;
            if ($sid === 'new') {
                Db::insert('sizes', [
                    'product_type' => IdPhoto::TYPE, 'name' => $r['name'], 'names' => $names, 'w_mm' => $r['w'], 'h_mm' => $r['h'], 'media_id' => 1,
                    'spec' => $r['spec'], 'price' => $r['price'], 'enabled' => 1, 'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM sizes'),
                ]);
            } else {
                Db::run("UPDATE sizes SET name = ?, names = ?, w_mm = ?, h_mm = ?, spec = ?, price = ?, enabled = ?, sort = ? WHERE id = ? AND product_type = 'id_photo'",
                    [$r['name'], $names, $r['w'], $r['h'], $r['spec'], $r['price'], $r['enabled'], $r['sort'], (int) $sid]);
            }
        }
        return $errors;
    }

    public static function coupons(): never
    {
        Auth::requireOwner();
        $edit = isset($_GET['sua']) ? Db::one('SELECT * FROM coupons WHERE id = ?', [(int) $_GET['sua']]) : null;
        Admin::page('admin/coupons', [
            'title' => 'Mã giảm giá', 'nav' => 'coupons',
            'rows' => Db::all('SELECT * FROM coupons ORDER BY enabled DESC, id DESC'), 'stats' => Coupons::stats(), 'edit' => $edit,
            'types' => Catalog::productTypes(), 'sizes' => Catalog::sizes(null, false), 'now' => Clock::sql(),
        ]);
    }

    public static function saveCoupon(): never
    {
        Auth::requireOwner();
        Csrf::verify();
        I18n::use('vi');
        $id = (int) ($_POST['id'] ?? 0);
        $errors = [];
        $code = Coupons::normalize((string) ($_POST['code'] ?? ''));
        if (strlen($code) < 3 || strlen($code) > 30) {
            $errors[] = 'Mã gồm 3–30 ký tự chữ, số, gạch ngang.';
        } elseif (Db::value('SELECT 1 FROM coupons WHERE code = ? AND id <> ?', [$code, $id])) {
            $errors[] = 'Mã ' . $code . ' đã có.';
        }
        $kind = (string) ($_POST['kind'] ?? '');
        if (!isset(Coupons::KINDS[$kind])) {
            $errors[] = 'Chọn kiểu giảm.';
        }
        $value = $kind === 'free_ship' ? 0 : self::money((string) ($_POST['value'] ?? ''));
        if ($value === null || ($kind === 'percent' && ($value < 1 || $value > 100)) || ($kind === 'amount' && $value < 1)) {
            $errors[] = $kind === 'percent' ? 'Phần trăm giảm từ 1 đến 100.' : 'Số tiền giảm không hợp lệ.';
        }
        $maxDiscount = self::money((string) ($_POST['max_discount'] ?? '0') ?: '0') ?? 0;
        $min = self::money((string) ($_POST['min_subtotal'] ?? '0') ?: '0') ?? 0;
        $dt = function (string $k, string $time) use (&$errors): ?string {
            $v = trim((string) ($_POST[$k] ?? ''));
            if ($v === '') {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if ($d === false || $d->format('Y-m-d') !== $v) {
                $errors[] = 'Ngày phải có dạng NĂM-THÁNG-NGÀY.';
                return null;
            }
            return $v . ' ' . $time;
        };
        $starts = $dt('starts_at', '00:00:00');
        $ends = $dt('ends_at', '23:59:59');
        if ($starts && $ends && $starts > $ends) {
            $errors[] = 'Ngày kết thúc phải sau ngày bắt đầu.';
        }
        $types = array_values(array_intersect(array_column(Catalog::productTypes(), 'code'), array_map('strval', (array) ($_POST['types'] ?? []))));
        $sizes = array_values(array_intersect(array_map(fn ($s) => (int) $s['id'], Catalog::sizes(null, false)), array_map('intval', (array) ($_POST['sizes'] ?? []))));
        if ($errors) {
            Admin::flash(implode(' ', $errors), 'err');
            Http::redirect('/admin/khuyen-mai' . ($id ? '?sua=' . $id : '') . '#form');
        }
        $data = [
            'code' => $code, 'kind' => $kind, 'value' => (int) $value, 'max_discount' => $kind === 'percent' ? $maxDiscount : 0, 'min_subtotal' => $min,
            'product_types' => implode(',', $types), 'size_ids' => implode(',', $sizes), 'starts_at' => $starts, 'ends_at' => $ends,
            'max_uses' => max(0, (int) ($_POST['max_uses'] ?? 0)), 'max_per_phone' => max(0, (int) ($_POST['max_per_phone'] ?? 0)),
            'first_order_only' => !empty($_POST['first_order_only']) ? 1 : 0, 'enabled' => !empty($_POST['enabled']) ? 1 : 0,
            'note' => mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 200) ?: null, 'updated_at' => Clock::sql(),
        ];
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
