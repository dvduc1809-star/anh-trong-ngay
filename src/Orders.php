<?php
declare(strict_types=1);

namespace App;

final class Orders
{
    public const STATUSES = ['draft', 'pending', 'expired', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'cancelled'];

    /** Các bước chuyển trạng thái hợp lệ (SPEC 2). */
    public const TRANSITIONS = [
        'draft' => ['pending'],
        'pending' => ['paid', 'review', 'expired', 'cancelled'],
        'expired' => ['paid', 'review', 'cancelled'],
        'review' => ['paid', 'cancelled'],
        'paid' => ['printing', 'cancelled'],
        'printing' => ['printed', 'cancelled'],
        'printed' => ['ready', 'cancelled'],
        'ready' => ['done', 'shipping'],
        'shipping' => ['done'],
        'done' => [],
        'cancelled' => [],
    ];

    /** Giới hạn mỗi đơn. */
    public const MAX_PIECES = 999;
    public const MAX_LINES_PER_PHOTO = 6;

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /** Bước kế tiếp admin bấm được (đơn giao thì ready → shipping, nhận tại tiệm thì ready → done). */
    public static function next(array $o): ?string
    {
        return match ($o['status']) {
            'pending', 'expired', 'review' => 'paid',
            'paid' => 'printing',
            'printing' => 'printed',
            'printed' => 'ready',
            'ready' => $o['method'] === 'ship' ? 'shipping' : 'done',
            'shipping' => 'done',
            default => null,
        };
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function displayCode(?string $code): string
    {
        return $code ? preg_replace('/^([A-Z]+)(\d+)$/', '$1-$2', $code) : '';
    }

    public static function createDraft(string $lang): array
    {
        $now = Clock::sql();
        $id = Db::insert('orders', [
            'track_token' => self::token(),
            'draft_token' => self::token(),
            'status' => 'draft',
            'lang' => in_array($lang, I18n::LANGS, true) ? $lang : 'vi',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return self::find($id);
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM orders WHERE id = ?', [$id]);
    }

    public static function byTrack(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        return Db::one('SELECT * FROM orders WHERE track_token = ?', [$token]);
    }

    /** Lấy bản nháp và kiểm khoá bí mật của nó. */
    public static function draftFor(string $track, string $draftToken): array
    {
        $o = self::byTrack($track);
        if ($o === null || !hash_equals($o['draft_token'], $draftToken)) {
            throw new HttpException(404, 'not_found');
        }
        return $o;
    }

    public static function byCode(string $code): ?array
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        return $code === '' ? null : Db::one('SELECT * FROM orders WHERE code = ?', [$code]);
    }

    public static function photos(int $orderId): array
    {
        return Db::all('SELECT * FROM order_photos WHERE order_id = ? ORDER BY sort, id', [$orderId]);
    }

    /** Các dòng của đơn, kèm tên file ảnh và kích thước ảnh. */
    public static function items(int $orderId): array
    {
        $rows = Db::all(
            'SELECT i.*, p.file, p.orig_name, p.w_px, p.h_px FROM order_items i LEFT JOIN order_photos p ON p.id = i.photo_id
             WHERE i.order_id = ? ORDER BY i.sort, i.id',
            [$orderId]
        );
        foreach ($rows as &$r) {
            $r['addon_list'] = $r['addons'] ? (json_decode((string) $r['addons'], true) ?: []) : [];
        }
        return $rows;
    }

    /**
     * Tóm tắt số tấm theo khổ, ví dụ ["10×15" => 4, "13×18" => 1].
     * @return array<string,int>
     */
    public static function piecesBySize(array $items): array
    {
        $out = [];
        foreach ($items as $i) {
            $out[$i['size_name']] = ($out[$i['size_name']] ?? 0) + (int) $i['qty'];
        }
        return $out;
    }

    /** Tên tuỳ chọn thêm (bản chép trong dòng đơn) theo ngôn ngữ. */
    public static function addonName(array $a, string $lang): string
    {
        $names = is_array($a['names'] ?? null) ? $a['names'] : [];
        return (string) ($names[$lang] ?? $names['en'] ?? $a['name'] ?? $a['code'] ?? '');
    }

    public static function summary(array $items): string
    {
        $parts = [];
        foreach (self::piecesBySize($items) as $size => $n) {
            $parts[] = $n . ' × ' . $size;
        }
        return implode(' · ', $parts);
    }

    /** @param ?string $takenAt ngày chụp đọc từ EXIF ('Y-m-d H:i:s') */
    public static function addPhoto(array $order, array $stored, string $origName, ?string $takenAt = null): array
    {
        if ($order['status'] !== 'draft') {
            Images::delete($stored['file']);
            throw new HttpException(409, 'not_draft');
        }
        $count = (int) Db::value('SELECT COUNT(*) FROM order_photos WHERE order_id = ?', [$order['id']]);
        if ($count >= Settings::int('max_photos')) {
            Images::delete($stored['file']);
            throw new HttpException(422, 'too_many_photos');
        }
        $id = Db::insert('order_photos', [
            'order_id' => $order['id'],
            'file' => $stored['file'],
            'orig_name' => mb_substr($origName !== '' ? $origName : 'anh.jpg', 0, 200),
            'w_px' => $stored['w'],
            'h_px' => $stored['h'],
            'taken_at' => $takenAt,
            'sort' => $count,
            'created_at' => Clock::sql(),
        ]);
        Db::run('UPDATE orders SET updated_at = ? WHERE id = ?', [Clock::sql(), $order['id']]);
        return Db::one('SELECT * FROM order_photos WHERE id = ?', [$id]);
    }

    public static function removePhoto(array $order, int $photoId): void
    {
        if ($order['status'] !== 'draft') {
            throw new HttpException(409, 'not_draft');
        }
        $p = Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ?', [$photoId, $order['id']]);
        if ($p === null) {
            throw new HttpException(404, 'not_found');
        }
        Db::run('DELETE FROM order_photos WHERE id = ?', [$photoId]);
        Images::delete($p['file']);
    }

    /**
     * Đọc và kiểm các dòng khách gửi: [{photo_id, size_id, qty, addons:[id], fit:'fill'|'fit', crop:{x,y,w,h}}].
     * Dòng số lượng 0 bị bỏ. Ảnh, khổ, tuỳ chọn phải thuộc đơn / đang bán.
     * @return array{items: list<array>, errors: array<string,string>}
     */
    public static function parseItems(array $order, array $in, array $catalog): array
    {
        $byId = [];
        foreach (self::photos((int) $order['id']) as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $addons = [];
        foreach (Catalog::addons() as $a) {
            $addons[(int) $a['id']] = $a;
        }
        $items = [];
        $perPhoto = [];
        $error = null;
        foreach ((array) ($in['items'] ?? []) as $line) {
            if (!is_array($line)) {
                $error = 'invalid';
                continue;
            }
            $pid = (int) ($line['photo_id'] ?? 0);
            if (!isset($byId[$pid])) {
                continue; // ảnh đã xoá hoặc của đơn khác: bỏ qua dòng
            }
            $q = $line['qty'] ?? 0;
            if (!is_numeric($q) || (int) $q < 0 || (int) $q > Pricing::MAX_QTY_LINE) {
                $error = 'qty';
                continue;
            }
            $q = (int) $q;
            if ($q === 0) {
                continue;
            }
            $sid = (int) ($line['size_id'] ?? 0);
            $size = $catalog['sizes'][$sid] ?? null;
            if ($size === null || $size['product'] !== 'print') {
                $error = 'size';
                continue;
            }
            $aids = [];
            foreach ((array) ($line['addons'] ?? []) as $aid) {
                $aid = (int) $aid;
                if (!isset($addons[$aid]) || !Catalog::addonApplies($addons[$aid], 'print', $sid)) {
                    $error = 'addon';
                    continue 2;
                }
                $aids[$aid] = $aid;
            }
            $perPhoto[$pid] = ($perPhoto[$pid] ?? 0) + 1;
            if ($perPhoto[$pid] > self::MAX_LINES_PER_PHOTO) {
                $error = 'too_many';
                continue;
            }
            $items[] = [
                'photo' => $byId[$pid], 'size' => $size, 'qty' => $q, 'addons' => array_values($aids),
                'addon_rows' => array_values(array_map(fn ($id) => $addons[$id], $aids)),
                'fit' => ($line['fit'] ?? 'fill') === 'fit' ? 'fit' : 'fill',
                'crop' => is_array($line['crop'] ?? null) ? $line['crop'] : null,
            ];
        }
        $errors = [];
        if ($error !== null) {
            $errors['items'] = $error;
        } elseif (!$items) {
            $errors['items'] = 'empty';
        } elseif (array_sum(array_column($items, 'qty')) > self::MAX_PIECES) {
            $errors['items'] = 'too_many';
        }
        return ['items' => $items, 'errors' => $errors];
    }

    /** @return list<array{size_id:int, qty:int, addons:list<int>}> */
    public static function pricingLines(array $items): array
    {
        return array_map(fn ($i) => ['size_id' => (int) $i['size']['id'], 'qty' => $i['qty'], 'addons' => $i['addons']], $items);
    }

    /** Số tờ A4 ước lượng cho các dòng đã kiểm. */
    public static function sheetsFor(array $items): int
    {
        return Catalog::sheets(array_map(fn ($i) => [
            'key' => (string) $i['size']['id'], 'w' => (int) $i['size']['w_mm'], 'h' => (int) $i['size']['h_mm'],
            'qty' => $i['qty'], 'media' => $i['size']['media_id'],
        ], $items));
    }

    /**
     * Báo giá cho bản nháp (bước giỏ hàng): giá theo bậc, mã giảm giá, phí giao, số tờ, khung giờ.
     * Không ghi gì vào CSDL.
     */
    public static function quote(array $order, array $in): array
    {
        $catalog = Catalog::pricing();
        $parsed = self::parseItems($order, $in, $catalog);
        if ($parsed['errors']) {
            return ['ok' => false, 'errors' => $parsed['errors']];
        }
        $lines = self::pricingLines($parsed['items']);
        $method = in_array($in['method'] ?? null, ['pickup', 'ship'], true) ? $in['method'] : null;
        $zone = $method === 'ship' ? Db::one('SELECT * FROM zones WHERE id = ? AND enabled = 1', [(int) ($in['zone_id'] ?? 0)]) : null;
        $phone = Phone::normalize((string) ($in['phone'] ?? ''));
        $code = Coupons::normalizeCode((string) ($in['coupon'] ?? ''));
        $coupon = null;
        $couponStatus = null;
        if ($code !== '') {
            $c = Coupons::check($code, $lines, $catalog, $phone, $method, (int) $order['id']);
            $couponStatus = $c['status'];
            if ($c['status'] === 'ok') {
                $coupon = $c['coupon'];
            }
        }
        $q = Pricing::quote($lines, $catalog, $coupon ? Coupons::forPricing($coupon) : null, $zone ? (int) $zone['fee'] : null, Settings::int('free_ship_from'));
        $sheets = self::sheetsFor($parsed['items']);
        return [
            'ok' => true, 'quote' => $q, 'sheets' => $sheets, 'slots' => Schedule::current($sheets),
            'coupon' => $code === '' ? null : ['code' => $code, 'status' => $couponStatus, 'kind' => $coupon['kind'] ?? null],
        ];
    }

    /**
     * Khách chốt đơn. Kiểm toàn bộ dữ liệu, tính tiền theo bảng giá hiện tại, giữ đơn trong hold_minutes phút.
     * @return array{order:array, errors:array<string,string>}
     */
    public static function submit(array $order, array $in): array
    {
        if ($order['status'] !== 'draft') {
            throw new HttpException(409, 'already_submitted');
        }
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        if (!Settings::bankReady()) {
            throw new HttpException(503, 'payment_not_configured');
        }
        $catalog = Catalog::pricing();
        $parsed = self::parseItems($order, $in, $catalog);
        $errors = $parsed['errors'];
        $items = $parsed['items'];

        $method = ($in['method'] ?? '') === 'ship' ? 'ship' : (($in['method'] ?? '') === 'pickup' ? 'pickup' : '');
        if ($method === '') {
            $errors['method'] = 'required';
        }
        $zone = null;
        $address = trim((string) ($in['address'] ?? ''));
        if ($method === 'ship') {
            $zone = Db::one('SELECT * FROM zones WHERE id = ? AND enabled = 1', [(int) ($in['zone_id'] ?? 0)]);
            if ($zone === null) {
                $errors['zone'] = 'invalid';
            }
            if (mb_strlen($address) < 5 || mb_strlen($address) > 300) {
                $errors['address'] = 'invalid';
            }
        } else {
            $address = '';
        }
        $sheets = $items ? self::sheetsFor($items) : 1;
        $slot = (string) ($in['slot'] ?? '');
        if (!Schedule::isValid($slot, Schedule::current(max(1, $sheets)))) {
            $errors['slot'] = 'unavailable';
        }
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')) ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'invalid';
        }
        $phone = Phone::normalize((string) ($in['phone'] ?? ''));
        if ($phone === null) {
            $errors['phone'] = 'invalid';
        }
        $note = trim((string) ($in['note'] ?? ''));
        if (mb_strlen($note) > 500) {
            $errors['note'] = 'too_long';
        }
        $code = Coupons::normalizeCode((string) ($in['coupon'] ?? ''));
        if ($errors) {
            return ['order' => $order, 'errors' => $errors];
        }
        $lines = self::pricingLines($items);

        return Db::tx(function () use ($order, $items, $lines, $catalog, $code, $method, $zone, $address, $slot, $name, $phone, $note, $sheets): array {
            $locked = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if ($locked['status'] !== 'draft') {
                throw new HttpException(409, 'already_submitted');
            }
            $coupon = null;
            if ($code !== '') {
                // Khoá dòng mã giảm giá để hai đơn cùng lúc không vượt tổng lượt dùng
                $c = Coupons::check($code, $lines, $catalog, $phone, $method, (int) $order['id'], true);
                if ($c['status'] !== 'ok') {
                    return ['order' => $order, 'errors' => ['coupon' => $c['status']]];
                }
                $coupon = $c['coupon'];
            }
            $q = Pricing::quote($lines, $catalog, $coupon ? Coupons::forPricing($coupon) : null, $zone ? (int) $zone['fee'] : null, Settings::int('free_ship_from'));

            $used = [];
            $now = Clock::sql();
            foreach ($items as $k => $it) {
                $p = $it['photo'];
                $s = $it['size'];
                $crop = Images::sanitizeCrop($it['crop'], (int) $p['w_px'], (int) $p['h_px'], (int) $s['w_mm'], (int) $s['h_mm'], $it['fit']);
                $low = Images::isLowRes((int) $p['w_px'], (int) $p['h_px'], $crop, (int) $s['w_mm'], (int) $s['h_mm']);
                $addons = array_map(fn ($a) => [
                    'id' => (int) $a['id'], 'code' => $a['code'], 'name' => Catalog::name($a['names'], 'vi', $a['code']),
                    'names' => json_decode((string) $a['names'], true) ?: [], 'price' => (int) $a['price'], 'consumable' => $a['consumable'],
                ], $it['addon_rows']);
                Db::insert('order_items', [
                    'order_id' => $order['id'], 'product' => 'print', 'size_id' => $s['id'], 'size_name' => $s['name'],
                    'w_mm' => $s['w_mm'], 'h_mm' => $s['h_mm'], 'media_id' => $s['media_id'], 'media_name' => $s['media_name'],
                    'photo_id' => $p['id'], 'qty' => $it['qty'], 'fit_mode' => $it['fit'],
                    'crop_x' => round($crop['x'], 4), 'crop_y' => round($crop['y'], 4), 'crop_w' => round($crop['w'], 4), 'crop_h' => round($crop['h'], 4),
                    'low_res' => $low ? 1 : 0, 'addons' => $addons ? json_encode($addons, JSON_UNESCAPED_UNICODE) : null,
                    'unit_price' => $q['lines'][$k]['unit'], 'addon_unit' => $q['lines'][$k]['addon_unit'], 'line_total' => $q['lines'][$k]['total'],
                    'sort' => $k, 'created_at' => $now,
                ]);
                $used[(int) $p['id']] = true;
            }
            // Ảnh không nằm trong dòng nào bị bỏ khỏi đơn
            foreach (self::photos((int) $order['id']) as $p) {
                if (!isset($used[(int) $p['id']])) {
                    Db::run('DELETE FROM order_photos WHERE id = ?', [$p['id']]);
                    Images::delete($p['file']);
                }
            }
            Db::run("UPDATE counters SET v = LAST_INSERT_ID(v + 1) WHERE k = 'order_no'");
            $n = (int) Db::value('SELECT LAST_INSERT_ID()');
            $code = 'IA' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $at = Clock::now();
            Db::run(
                'UPDATE orders SET code = ?, status = ?, name = ?, phone = ?, note = ?, method = ?, zone_id = ?, zone_name = ?, address = ?,
                 slot_at = ?, qty_total = ?, sheets_est = ?, subtotal = ?, coupon_id = ?, coupon_code = ?, discount = ?, ship_fee = ?, total = ?,
                 expires_at = ?, submitted_at = ?, updated_at = ? WHERE id = ?',
                [
                    $code, 'pending', $name, $phone, $note !== '' ? $note : null, $method, $zone['id'] ?? null, $zone['name'] ?? null,
                    $address !== '' ? $address : null, $slot . ':00', $q['qty'], $sheets, $q['subtotal'],
                    $coupon['id'] ?? null, $coupon['code'] ?? null, $q['discount'], $q['ship_fee'], $q['total'],
                    Clock::sql($at->modify('+' . max(1, Settings::int('hold_minutes')) . ' minutes')),
                    Clock::sql($at), Clock::sql($at), $order['id'],
                ]
            );
            self::event((int) $order['id'], 'draft', 'pending', 'khách', $coupon ? 'Mã giảm giá ' . $coupon['code'] : null);
            return ['order' => self::find((int) $order['id']), 'errors' => []];
        });
    }

    /** Đổi trạng thái có kiểm tra. Trả về đơn sau khi đổi. */
    public static function transition(int $orderId, string $to, string $actor, ?string $note = null, array $extra = []): array
    {
        return Db::tx(function () use ($orderId, $to, $actor, $note, $extra): array {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o === null) {
                throw new HttpException(404, 'not_found');
            }
            if (!self::canTransition($o['status'], $to)) {
                throw new HttpException(409, 'bad_transition');
            }
            $set = ['status' => $to, 'updated_at' => Clock::sql()] + $extra;
            if ($to === 'paid' && $o['paid_at'] === null) {
                $set['paid_at'] = Clock::sql();
            }
            $cols = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($set)));
            Db::run("UPDATE orders SET $cols WHERE id = :id", $set + ['id' => $orderId]);
            self::event($orderId, $o['status'], $to, $actor, $note);
            return self::find($orderId);
        });
    }

    public static function event(int $orderId, ?string $from, string $to, string $actor, ?string $note = null): void
    {
        Db::insert('order_events', [
            'order_id' => $orderId,
            'from_status' => $from,
            'to_status' => $to,
            'actor' => mb_substr($actor, 0, 60),
            'note' => $note !== null ? mb_substr($note, 0, 300) : null,
            'created_at' => Clock::sql(),
        ]);
    }

    public static function events(int $orderId): array
    {
        return Db::all('SELECT * FROM order_events WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Đơn chờ tiền quá hạn → hết hạn. */
    public static function expireStale(): int
    {
        $ids = Db::all("SELECT id FROM orders WHERE status = 'pending' AND expires_at < ?", [Clock::sql()]);
        $n = 0;
        foreach ($ids as $r) {
            try {
                self::transition((int) $r['id'], 'expired', 'hệ thống');
                $n++;
            } catch (HttpException) {
                // đã đổi trạng thái ở nơi khác
            }
        }
        return $n;
    }

    /** Số ngày giữ ảnh sau khi đặt (ảnh gốc, tệp in). */
    public const KEEP_DAYS = 7;

    /** Ảnh của đơn còn lưu không (dùng cho "In lại đơn này"). */
    public static function photosKept(array $order): bool
    {
        if ($order['status'] === 'draft') {
            return false;
        }
        foreach (self::photos((int) $order['id']) as $p) {
            if ($p['file'] !== '' && Images::path('uploads', $p['file']) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * "In lại đơn này": tạo bản nháp mới, chép ảnh còn lưu (file mới, tên ngẫu nhiên mới) và các dòng còn bán được.
     * @return array{order:array, photos:list<array>, items:list<array>}
     */
    public static function reorder(array $order): array
    {
        if (!self::photosKept($order)) {
            throw new HttpException(410, 'photos_deleted');
        }
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        $draft = self::createDraft((string) $order['lang']);
        $sizes = Catalog::pricing()['sizes'];
        $map = [];
        $photos = [];
        foreach (self::photos((int) $order['id']) as $p) {
            $copy = Images::duplicate((string) $p['file']);
            if ($copy === null) {
                continue;
            }
            $np = self::addPhoto($draft, ['file' => $copy, 'w' => (int) $p['w_px'], 'h' => (int) $p['h_px']], (string) $p['orig_name'], $p['taken_at']);
            $map[(int) $p['id']] = (int) $np['id'];
            $photos[] = $np;
        }
        $items = [];
        foreach (self::items((int) $order['id']) as $i) {
            $pid = $map[(int) $i['photo_id']] ?? null;
            if ($pid === null || !isset($sizes[(int) $i['size_id']])) {
                continue;
            }
            $items[] = [
                'photo_id' => $pid, 'size_id' => (int) $i['size_id'], 'qty' => (int) $i['qty'], 'fit' => $i['fit_mode'],
                'addons' => array_map(fn ($a) => (int) $a['id'], $i['addon_list']),
                'crop' => ['x' => (float) $i['crop_x'], 'y' => (float) $i['crop_y'], 'w' => (float) $i['crop_w'], 'h' => (float) $i['crop_h']],
            ];
        }
        self::event((int) $draft['id'], null, 'draft', 'khách', 'In lại từ đơn ' . self::displayCode($order['code']));
        return ['order' => self::find((int) $draft['id']), 'photos' => $photos, 'items' => $items];
    }

    /** Ảnh gốc và tệp in được xoá sau KEEP_DAYS ngày; bản nháp bỏ dở bị xoá sau 1 ngày. */
    public static function cleanup(): array
    {
        $now = Clock::now();
        $drafts = Db::all("SELECT id FROM orders WHERE status = 'draft' AND created_at < ?", [Clock::sql($now->modify('-1 day'))]);
        foreach ($drafts as $d) {
            foreach (self::photos((int) $d['id']) as $p) {
                Images::delete($p['file']);
            }
            Db::run('DELETE FROM orders WHERE id = ?', [$d['id']]);
        }
        $old = Db::all(
            "SELECT DISTINCT o.id FROM orders o JOIN order_photos p ON p.order_id = o.id
             WHERE o.status <> 'draft' AND o.created_at < ? AND p.file <> ''",
            [Clock::sql($now->modify('-' . self::KEEP_DAYS . ' days'))]
        );
        foreach ($old as $o) {
            foreach (self::photos((int) $o['id']) as $p) {
                Images::delete($p['file']);
            }
            Db::run("UPDATE order_photos SET file = '' WHERE order_id = ?", [$o['id']]);
            self::removePrintDir((int) $o['id']);
        }
        return ['drafts' => count($drafts), 'photos' => count($old)];
    }

    public static function removePrintDir(int $orderId): void
    {
        $dir = Config::storage('print') . '/' . $orderId;
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
