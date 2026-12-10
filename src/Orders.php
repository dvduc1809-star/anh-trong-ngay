<?php
declare(strict_types=1);

namespace App;

final class Orders
{
    public const STATUSES = ['draft', 'pending', 'expired', 'review', 'paid', 'printing', 'ready', 'done', 'cancelled'];

    /** Các bước chuyển trạng thái hợp lệ. */
    public const TRANSITIONS = [
        'draft' => ['pending'],
        'pending' => ['paid', 'review', 'expired', 'cancelled'],
        'expired' => ['paid', 'review', 'cancelled'],
        'review' => ['paid', 'cancelled'],
        'paid' => ['printing', 'cancelled'],
        'printing' => ['ready', 'cancelled'],
        'ready' => ['done'],
        'done' => [],
        'cancelled' => [],
    ];

    /** Bước kế tiếp admin bấm được ở mỗi trạng thái. */
    public const NEXT = [
        'pending' => 'paid',
        'expired' => 'paid',
        'review' => 'paid',
        'paid' => 'printing',
        'printing' => 'ready',
        'ready' => 'done',
    ];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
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

    public static function addPhoto(array $order, array $stored, string $origName): array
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
            'qty' => 1,
            'landscape' => $stored['w'] > $stored['h'] ? 1 : 0,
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
     * Khách chốt đơn. Kiểm toàn bộ dữ liệu, tính tiền theo bảng giá hiện tại, giữ đơn trong hold_minutes phút.
     * @return array{order:array, errors:array<string,string>}
     */
    public static function submit(array $order, array $in): array
    {
        if ($order['status'] !== 'draft') {
            throw new HttpException(409, 'already_submitted');
        }
        $errors = [];
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        if (!Settings::bankReady()) {
            throw new HttpException(503, 'payment_not_configured');
        }
        $size = Db::one('SELECT * FROM sizes WHERE id = ? AND enabled = 1', [(int) ($in['size_id'] ?? 0)]);
        if ($size === null) {
            $errors['size'] = 'invalid';
        }
        $fit = ($in['fit_mode'] ?? 'fill') === 'fit' ? 'fit' : 'fill';
        $laminate = !empty($in['laminate']);

        $photos = self::photos((int) $order['id']);
        $byId = [];
        foreach ($photos as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $lines = [];
        foreach ((array) ($in['photos'] ?? []) as $line) {
            $pid = (int) ($line['id'] ?? 0);
            if (!isset($byId[$pid])) {
                continue;
            }
            $q = (int) ($line['qty'] ?? 0);
            if ($q < 0 || $q > 99) {
                $errors['photos'] = 'qty';
                continue;
            }
            $lines[$pid] = ['qty' => $q, 'crop' => $line['crop'] ?? null];
        }
        foreach ($byId as $pid => $_) {
            if (!isset($lines[$pid])) {
                $lines[$pid] = ['qty' => 1, 'crop' => null];
            }
        }
        $qtys = array_column($lines, 'qty');
        $qtyTotal = array_sum($qtys);
        if ($qtyTotal < 1) {
            $errors['photos'] = 'empty';
        } elseif ($qtyTotal > 999) {
            $errors['photos'] = 'too_many';
        }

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

        $slot = (string) ($in['slot'] ?? '');
        if (!Schedule::isValid($slot, Schedule::current(max(1, $qtyTotal)))) {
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
        if ($errors) {
            return ['order' => $order, 'errors' => $errors];
        }

        $quote = Pricing::quote(
            (int) $size['price'],
            $laminate,
            Settings::int('laminate_price'),
            $qtys,
            $zone ? (int) $zone['fee'] : null,
            Settings::int('free_ship_from')
        );

        $order = Db::tx(function () use ($order, $size, $fit, $laminate, $lines, $byId, $quote, $method, $zone, $address, $slot, $name, $phone, $note): array {
            $locked = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if ($locked['status'] !== 'draft') {
                throw new HttpException(409, 'already_submitted');
            }
            $sort = 0;
            foreach ($lines as $pid => $line) {
                $p = $byId[$pid];
                if ($line['qty'] === 0) {
                    Db::run('DELETE FROM order_photos WHERE id = ?', [$pid]);
                    Images::delete($p['file']);
                    continue;
                }
                $crop = Images::sanitizeCrop($line['crop'], (int) $p['w_px'], (int) $p['h_px'], (int) $size['w_mm'], (int) $size['h_mm'], $fit);
                $low = Images::isLowRes((int) $p['w_px'], (int) $p['h_px'], $crop, (int) $size['w_mm'], (int) $size['h_mm']);
                Db::run(
                    'UPDATE order_photos SET qty = ?, crop_x = ?, crop_y = ?, crop_w = ?, crop_h = ?, low_res = ?, sort = ? WHERE id = ?',
                    [$line['qty'], round($crop['x'], 4), round($crop['y'], 4), round($crop['w'], 4), round($crop['h'], 4), $low ? 1 : 0, $sort++, $pid]
                );
            }
            Db::run("UPDATE counters SET v = LAST_INSERT_ID(v + 1) WHERE k = 'order_no'");
            $n = (int) Db::value('SELECT LAST_INSERT_ID()');
            $code = 'IA' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $now = Clock::now();
            Db::run(
                'UPDATE orders SET code = ?, status = ?, name = ?, phone = ?, note = ?, method = ?, zone_id = ?, zone_name = ?, address = ?,
                 slot_at = ?, size_id = ?, size_name = ?, size_w_mm = ?, size_h_mm = ?, fit_mode = ?, laminate = ?, unit_price = ?,
                 laminate_price = ?, qty_total = ?, subtotal = ?, ship_fee = ?, total = ?, expires_at = ?, submitted_at = ?, updated_at = ?
                 WHERE id = ?',
                [
                    $code, 'pending', $name, $phone, $note !== '' ? $note : null, $method, $zone['id'] ?? null, $zone['name'] ?? null,
                    $address !== '' ? $address : null, $slot . ':00', $size['id'], $size['name'], $size['w_mm'], $size['h_mm'], $fit,
                    $laminate ? 1 : 0, $quote['unit'], $laminate ? Settings::int('laminate_price') : 0, $quote['qty'], $quote['subtotal'],
                    $quote['ship_fee'], $quote['total'],
                    Clock::sql($now->modify('+' . max(1, Settings::int('hold_minutes')) . ' minutes')),
                    Clock::sql($now), Clock::sql($now), $order['id'],
                ]
            );
            self::event((int) $order['id'], 'draft', 'pending', 'khách');
            return self::find((int) $order['id']);
        });
        return ['order' => $order, 'errors' => []];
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

    /** Ảnh gốc và tệp in được xoá sau 7 ngày; bản nháp bỏ dở bị xoá sau 1 ngày. */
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
            [Clock::sql($now->modify('-7 days'))]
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
