<?php
declare(strict_types=1);

namespace App;

use App\Channels\Mailer;
use App\Channels\Sms;
use App\Channels\WebPush;
use App\Channels\Zns;

/**
 * Thông báo (SPEC 10): hàng đợi "outbox" trong bảng notifications.
 *
 * - Sự kiện của đơn (đã nhận tiền, sắp hết giữ chỗ, sẵn sàng nhận…) được xếp vào hàng đợi NGAY TRONG giao dịch đổi trạng thái,
 *   nên không mất tin khi máy chủ lỗi giữa chừng và không có tin cho trạng thái bị huỷ (rollback).
 * - Mỗi dòng = một tin cho một người nhận qua một kênh. Khoá `dedupe` (UNIQUE) = sự kiện + kênh + người nhận → không gửi trùng
 *   dù trạng thái được bấm hai lần hoặc webhook gửi lại.
 * - Cron (và cuối mỗi yêu cầu web, nếu máy chủ cho trả trang trước) gửi tin tới hạn; lỗi tạm thời thì thử lại sau 1, 5, 15, 60 phút.
 * - Giờ im lặng (mặc định 22:00–07:00): tin không khẩn được hẹn tới hết giờ im lặng. Zalo chỉ cho gửi ZNS 06:00–22:00.
 * - Gửi xong (hoặc bỏ hẳn) thì số điện thoại / email trong nhật ký được che (SPEC 14).
 */
final class Notify
{
    /** Sự kiện gửi cho khách (SPEC 10.1). */
    public const EVENTS = ['paid', 'cash_accepted', 'expiring', 'expired', 'ready', 'shipping', 'done', 'topup', 'refund'];

    /** Sự kiện khẩn: vẫn gửi trong giờ im lặng (khách vừa thao tác, đang chờ). */
    public const URGENT = ['paid', 'cash_accepted', 'expiring', 'expired'];

    /** Kênh cho khách. Web Push khách bật ở trang theo dõi; ba kênh còn lại khách chọn lúc đặt. */
    public const CHANNELS = ['webpush', 'zns', 'sms', 'email'];
    public const CHOOSABLE = ['zns', 'sms', 'email'];

    /** Tên kênh trong admin. */
    public const CHANNEL_LABEL = ['webpush' => 'Web Push', 'zns' => 'Zalo ZNS', 'sms' => 'SMS', 'email' => 'Email', 'telegram' => 'Telegram'];

    /** Tên sự kiện trong admin. */
    public const EVENT_LABEL = [
        'paid' => 'Đã nhận tiền', 'cash_accepted' => 'Đã nhận đơn tiền mặt', 'expiring' => 'Sắp hết hạn giữ chỗ (trước 5 phút)',
        'expired' => 'Đã hết hạn giữ chỗ', 'ready' => 'In xong, sẵn sàng nhận', 'shipping' => 'Đang giao', 'done' => 'Hoàn tất',
        'topup' => 'Cần thu thêm', 'refund' => 'Cần hoàn tiền', 'shop' => 'Tin cho tiệm', 'test' => 'Gửi thử',
    ];

    public const STATUS_LABEL = ['queued' => 'Chờ gửi', 'sending' => 'Đang gửi', 'sent' => 'Đã gửi', 'failed' => 'Lỗi', 'skipped' => 'Bỏ qua'];

    public const BACKOFF = [60, 300, 900, 3600];
    public const MAX_ATTEMPTS = 5;
    public const LEASE = 120;
    /** Báo "sắp hết hạn" khi còn ≤ 5 phút giữ chỗ (SPEC 10.1). */
    public const EXPIRING_BEFORE = 300;
    private const LOCK = 'inanh_notify';
    /** Zalo chỉ cho gửi ZNS từ 06:00 tới 22:00. */
    public const ZNS_WINDOW = ['06:00', '22:00'];

    /** @var null|array<string, callable(array): array{ok:bool, retry:bool, error:?string, id:?string}> kênh giả trong test */
    public static ?array $drivers = null;

    private static bool $flushRegistered = false;

    // ------------------------------------------------------------------ kênh

    /** Kênh bật trong admin VÀ đã điền đủ cấu hình. */
    public static function enabled(string $channel): bool
    {
        return Settings::get('notify_' . $channel) === '1' && self::configured($channel);
    }

    public static function configured(string $channel): bool
    {
        return match ($channel) {
            'webpush' => Settings::get('vapid_public') !== '' && Settings::secret('vapid_private') !== '',
            'zns' => Settings::get('zns_endpoint') !== '' && (Settings::secret('zns_access_token') !== '' || (Settings::secret('zns_refresh_token') !== '' && Settings::get('zns_app_id') !== '')),
            'sms' => Settings::get('sms_provider') === 'http' ? Settings::get('sms_url') !== '' : Settings::secret('sms_api_key') !== '' && Settings::secret('sms_secret_key') !== '' && Settings::get('sms_brandname') !== '',
            'email' => Settings::get('smtp_host') !== '' && Settings::get('smtp_from') !== '',
            'telegram' => Settings::secret('telegram_token') !== '' && Telegram::chatIds() !== [],
            default => false,
        };
    }

    /** @return list<string> kênh đang dùng được */
    public static function enabledChannels(): array
    {
        return array_values(array_filter(self::CHANNELS, fn ($c) => self::enabled($c)));
    }

    /** Số điện thoại Việt Nam (đã chuẩn hoá bởi Phone::normalize): 0 + 9 chữ số. ZNS / SMS chỉ cho số VN (SPEC 3.7). */
    public static function isVnPhone(?string $phone): bool
    {
        return $phone !== null && preg_match('/^0\d{9}$/', $phone) === 1;
    }

    /**
     * Kênh khách được chọn lúc đặt (hàm thuần): chỉ kênh đang bật và hợp với số điện thoại / email.
     * @param list<string> $enabled
     * @return list<string>
     */
    public static function offered(array $enabled, ?string $phone, ?string $email): array
    {
        $out = [];
        foreach (self::CHOOSABLE as $c) {
            if (!in_array($c, $enabled, true)) {
                continue;
            }
            if (($c === 'zns' || $c === 'sms') && !self::isVnPhone($phone)) {
                continue;
            }
            if ($c === 'email' && ($email === null || $email === '')) {
                continue;
            }
            $out[] = $c;
        }
        return $out;
    }

    /**
     * Lọc kênh khách gửi lên (hàm thuần). Khách không gửi gì (trang cũ, API) → mặc định:
     * Zalo nếu có (rẻ hơn SMS), không thì SMS; cộng email nếu khách nhập email.
     * @param list<string> $offered
     * @return list<string>
     */
    public static function chosen(mixed $raw, array $offered): array
    {
        if (!is_array($raw)) {
            $out = [];
            if (in_array('zns', $offered, true)) {
                $out[] = 'zns';
            } elseif (in_array('sms', $offered, true)) {
                $out[] = 'sms';
            }
            if (in_array('email', $offered, true)) {
                $out[] = 'email';
            }
            return $out;
        }
        $want = array_map('strval', array_filter($raw, 'is_scalar'));
        return array_values(array_filter($offered, fn ($c) => in_array($c, $want, true)));
    }

    /** @return list<string> kênh đơn đã chọn */
    public static function orderChannels(array $o): array
    {
        $s = trim((string) ($o['notify'] ?? ''));
        return $s === '' ? [] : array_values(array_intersect(explode(',', $s), self::CHOOSABLE));
    }

    // ------------------------------------------------------------------ giờ im lặng (hàm thuần)

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]);
        return $h * 60 + $m;
    }

    /** $t có nằm trong khoảng [start, end) không; khoảng có thể vắt qua nửa đêm (22:00–07:00). start = end → không có giờ im lặng. */
    public static function inWindow(\DateTimeImmutable $t, string $start, string $end): bool
    {
        $s = self::minutes($start);
        $e = self::minutes($end);
        $m = (int) $t->format('H') * 60 + (int) $t->format('i');
        if ($s === $e) {
            return false;
        }
        return $s < $e ? ($m >= $s && $m < $e) : ($m >= $s || $m < $e);
    }

    /** Lần tới đồng hồ chỉ $hm (sau hoặc bằng $t). */
    public static function nextAt(\DateTimeImmutable $t, string $hm): \DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]);
        $d = $t->setTime($h, $m, 0);
        return $d < $t ? $d->modify('+1 day') : $d;
    }

    /**
     * Thời điểm gửi (hàm thuần). Tin khẩn gửi ngay; tin khác trong giờ im lặng được hẹn tới hết giờ im lặng.
     * ZNS ngoài 06:00–22:00 luôn được hẹn tới 06:00 (quy định của Zalo), kể cả tin khẩn. Tin cho tiệm không có giờ im lặng.
     */
    public static function sendAt(string $event, string $channel, \DateTimeImmutable $now, string $quietStart, string $quietEnd): \DateTimeImmutable
    {
        if ($channel === 'telegram') {
            return $now;
        }
        $at = $now;
        if (!in_array($event, self::URGENT, true) && self::inWindow($at, $quietStart, $quietEnd)) {
            $at = self::nextAt($at, $quietEnd);
        }
        if ($channel === 'zns' && !self::inWindow($at, self::ZNS_WINDOW[0], self::ZNS_WINDOW[1])) {
            $at = self::nextAt($at, self::ZNS_WINDOW[0]);
        }
        return $at;
    }

    // ------------------------------------------------------------------ nội dung

    /** Biến chủ tiệm dùng được trong mẫu tin (trang admin hiện danh sách này). */
    public const VARS = [
        'code' => 'mã đơn (IA-0412)', 'pay_code' => 'nội dung chuyển khoản (IA0412)', 'name' => 'tên khách', 'total' => 'tổng tiền',
        'total_num' => 'tổng tiền, chỉ số', 'due' => 'số tiền thu thêm / hoàn', 'due_num' => 'số tiền thu thêm / hoàn, chỉ số',
        'slot' => 'giờ hẹn theo ngôn ngữ khách', 'slot_time' => 'giờ hẹn dạng 14:30 11/12/2026', 'minutes' => 'số phút giữ chỗ còn lại',
        'link' => 'link trang theo dõi đơn', 'shop' => 'tên tiệm', 'address' => 'địa chỉ nhận (tiệm hoặc địa chỉ giao)',
    ];

    /** Biến dùng trong mẫu tin. */
    public static function vars(array $o, string $lang, array $extra = []): array
    {
        $slot = $o['slot_at'] ? new \DateTimeImmutable((string) $o['slot_at']) : null;
        $due = Orders::amountDue($o);
        $expires = $o['expires_at'] ? new \DateTimeImmutable((string) $o['expires_at']) : null;
        return $extra + [
            'code' => Orders::displayCode($o['code']),
            'pay_code' => (string) $o['code'],
            'name' => (string) $o['name'],
            'total' => I18n::vnd((int) $o['total']),
            'total_num' => (string) (int) $o['total'],
            'due' => I18n::vnd(abs($due)),
            'due_num' => (string) abs($due),
            'slot' => $slot ? I18n::date($slot, 'daymonth', $lang) . ' ' . I18n::time($slot, $lang) : '',
            'slot_time' => $slot ? $slot->format('H:i d/m/Y') : '',
            'minutes' => $expires ? (string) max(1, (int) ceil(($expires->getTimestamp() - Clock::now()->getTimestamp()) / 60)) : '',
            'link' => Config::baseUrl() . '/don/' . $o['track_token'],
            'shop' => Settings::get('shop_name'),
            'address' => $o['method'] === 'ship' ? (string) $o['address'] : Settings::get('shop_address'),
        ];
    }

    /** Mẫu tin chủ tiệm đã sửa, hoặc null (dùng mẫu mặc định trong từ điển). */
    public static function template(string $event, string $lang): ?array
    {
        return Db::one('SELECT subject, body FROM notify_templates WHERE event = ? AND lang = ?', [$event, $lang]);
    }

    /** Mẫu mặc định (từ điển ngôn ngữ). @return array{subject:string, body:string} */
    public static function defaultTemplate(string $event, string $lang): array
    {
        $d = I18n::dict($lang) + I18n::dict('vi');
        return ['subject' => (string) ($d['ntf.' . $event . '_subject'] ?? ''), 'body' => (string) ($d['ntf.' . $event] ?? '')];
    }

    /** @return array{subject:string, body:string} */
    public static function render(string $event, string $lang, array $vars): array
    {
        $tpl = self::template($event, $lang) ?? self::defaultTemplate($event, $lang);
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }
        return ['subject' => trim(strtr((string) ($tpl['subject'] ?? ''), $map)), 'body' => trim(strtr((string) $tpl['body'], $map))];
    }

    /** Tin SMS: bỏ dấu (tin không dấu rẻ hơn, mọi máy đọc được), gộp khoảng trắng, tối đa 3 tin nhắn ghép (459 ký tự). */
    public static function smsText(string $body): string
    {
        $s = Text::ascii($body);
        $s = str_replace(["\u{00A0}", '₫', '–', '—', '“', '”', '‘', '’', '…'], [' ', 'd', '-', '-', '"', '"', "'", "'", '...'], $s);
        $s = preg_replace('/[^\x20-\x7E\n]/', '', $s) ?? '';
        $s = trim(preg_replace('/[ \t]+/', ' ', $s) ?? '');
        return mb_substr($s, 0, 459);
    }

    // ------------------------------------------------------------------ xếp hàng

    /** Sự kiện theo bước chuyển trạng thái đơn (gọi trong Orders::transition). */
    public static function eventFor(array $o, string $from, string $to): ?string
    {
        if ($from === $to) {
            return null;
        }
        return match ($to) {
            'paid' => 'paid',
            'expired' => 'expired',
            'ready' => $o['method'] === 'ship' ? null : 'ready', // đơn giao: báo khi bắt đầu giao
            'shipping' => 'shipping',
            'done' => 'done',
            default => null,
        };
    }

    public static function onStatus(array $o, string $from, string $to): void
    {
        $ev = self::eventFor($o, $from, $to);
        if ($ev !== null) {
            self::forOrder($o, $ev);
        }
    }

    /**
     * Xếp tin của một sự kiện cho mọi kênh của đơn. $key phân biệt các lần cùng sự kiện (vd hai lần sửa đơn cần thu thêm).
     * Trả về số tin mới được xếp.
     */
    public static function forOrder(array $o, string $event, string $key = '', array $extraVars = []): int
    {
        if (!in_array($event, self::EVENTS, true) || $o['status'] === 'draft') {
            return 0;
        }
        $lang = I18n::valid($o['lang'] ?? null) ? (string) $o['lang'] : 'vi';
        $vars = self::vars($o, $lang, $extraVars);
        $msg = self::render($event, $lang, $vars);
        if ($msg['body'] === '') {
            return 0;
        }
        $now = Clock::now();
        $qs = Settings::get('quiet_start');
        $qe = Settings::get('quiet_end');
        $n = 0;
        $chosen = self::orderChannels($o);
        foreach ($chosen as $ch) {
            if (!self::enabled($ch)) {
                continue;
            }
            $to = null;
            $data = null;
            $body = $msg['body'];
            if ($ch === 'zns' || $ch === 'sms') {
                if (!self::isVnPhone($o['phone'] ?? null)) {
                    continue;
                }
                $to = (string) $o['phone'];
                if ($ch === 'zns') {
                    $tpl = Zns::templateFor($event);
                    if ($tpl === null) {
                        continue; // chủ tiệm chưa có mẫu ZNS được Zalo duyệt cho sự kiện này
                    }
                    $data = ['template_id' => $tpl['id'], 'template_data' => Zns::templateData($tpl['params'], $vars)];
                } else {
                    $body = self::smsText($body);
                }
            } elseif ($ch === 'email') {
                if (($o['email'] ?? '') === '' || $o['email'] === null) {
                    continue;
                }
                $to = (string) $o['email'];
            }
            if ($to === null) {
                continue;
            }
            $n += self::queue((int) $o['id'], $event, $ch, $to, $lang, $ch === 'email' ? $msg['subject'] : null, $body, $data,
                self::sendAt($event, $ch, $now, $qs, $qe), $key);
        }
        if (self::enabled('webpush')) {
            foreach (Db::all('SELECT id FROM push_subscriptions WHERE order_id = ?', [$o['id']]) as $sub) {
                $payload = ['title' => $msg['subject'] !== '' ? $msg['subject'] : Settings::get('shop_name'), 'body' => $msg['body'],
                    'url' => '/don/' . $o['track_token'], 'tag' => 'o' . $o['id']];
                $n += self::queue((int) $o['id'], $event, 'webpush', 'sub:' . $sub['id'], $lang, null, $msg['body'], $payload,
                    self::sendAt($event, 'webpush', $now, $qs, $qe), $key);
            }
        }
        if ($n > 0) {
            self::flushSoon();
        }
        return $n;
    }

    /** Tin cho tiệm (Telegram). Không chống trùng theo nội dung: hai tin giống nhau ở hai lúc là hai việc khác nhau. */
    public static function shop(string $chatId, string $text): void
    {
        self::queue(null, 'shop', 'telegram', $chatId, 'vi', null, $text, null, Clock::now(), bin2hex(random_bytes(8)));
        self::flushSoon();
    }

    /** Thêm một dòng vào hàng đợi; trả 1 nếu là tin mới, 0 nếu đã có (chống trùng). */
    public static function queue(?int $orderId, string $event, string $channel, string $to, string $lang, ?string $subject, string $body, ?array $data,
        \DateTimeImmutable $at, string $key = ''): int
    {
        $now = Clock::sql();
        $st = Db::run(
            'INSERT IGNORE INTO notifications (order_id, event, channel, recipient, lang, subject, body, data, dedupe, status, attempts, run_after, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
            [$orderId, $event, $channel, mb_substr($to, 0, 191), $lang, $subject !== null ? mb_substr($subject, 0, 200) : null, $body,
                $data !== null ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                sha1(($orderId ?? 0) . '|' . $event . '|' . $channel . '|' . $to . '|' . $key), 'queued', Clock::sql($at), $now, $now]
        );
        return $st->rowCount() > 0 ? 1 : 0;
    }

    /** Cron: đơn chờ tiền còn ≤ 5 phút giữ chỗ → báo "sắp hết hạn" (một lần mỗi đơn, nhờ khoá chống trùng). */
    public static function scanExpiring(): int
    {
        $now = Clock::now();
        $rows = Db::all(
            "SELECT * FROM orders WHERE status = 'pending' AND expires_at > ? AND expires_at <= ?",
            [Clock::sql($now->modify('+30 seconds')), Clock::sql($now->modify('+' . self::EXPIRING_BEFORE . ' seconds'))]
        );
        $n = 0;
        foreach ($rows as $o) {
            $n += self::forOrder($o, 'expiring');
        }
        return $n;
    }

    // ------------------------------------------------------------------ gửi

    /**
     * Gửi các tin tới hạn cho tới $deadline (microtime).
     * @return array{sent:int, failed:int, retry:int, skipped:int, busy:bool}
     */
    public static function run(float $deadline, ?int $limit = null): array
    {
        $res = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'busy' => false];
        if ((int) Db::value("SELECT GET_LOCK('" . self::LOCK . "', 0)") !== 1) {
            $res['busy'] = true;
            return $res;
        }
        try {
            $done = 0;
            $seen = [];
            while (microtime(true) < $deadline && ($limit === null || $done < $limit)) {
                $row = self::claim($seen);
                if ($row === null) {
                    break;
                }
                $seen[] = (int) $row['id'];
                $res[self::sendOne($row)]++;
                $done++;
            }
        } finally {
            Db::value("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
        return $res;
    }

    /** @param list<int> $skip */
    private static function claim(array $skip): ?array
    {
        return Db::tx(function () use ($skip): ?array {
            $now = Clock::sql();
            $not = $skip ? ' AND id NOT IN (' . implode(',', array_map('intval', $skip)) . ')' : '';
            $row = Db::one(
                "SELECT * FROM notifications WHERE status IN ('queued', 'sending') AND run_after <= ? AND (lease_until IS NULL OR lease_until < ?)$not
                 ORDER BY run_after, id LIMIT 1 FOR UPDATE",
                [$now, $now]
            );
            if ($row === null) {
                return null;
            }
            Db::run("UPDATE notifications SET status = 'sending', lease_until = ?, updated_at = ? WHERE id = ?",
                [Clock::sql(Clock::now()->modify('+' . self::LEASE . ' seconds')), $now, $row['id']]);
            return $row;
        });
    }

    /** @return 'sent'|'failed'|'retry'|'skipped' */
    private static function sendOne(array $row): string
    {
        $o = $row['order_id'] !== null ? Orders::find((int) $row['order_id']) : null;
        $skip = null;
        if ($row['order_id'] !== null && $o === null) {
            $skip = 'Đơn không còn';
        } elseif ($row['event'] === 'expiring' && $o !== null && $o['status'] !== 'pending') {
            $skip = 'Đơn đã đổi trạng thái';
        } elseif ($row['channel'] !== 'telegram' && $row['event'] !== 'test' && !self::enabled((string) $row['channel'])) {
            $skip = 'Kênh đã tắt';
        }
        if ($skip !== null) {
            self::finish($row, 'skipped', $skip, null, $o);
            return 'skipped';
        }
        try {
            $r = self::driver((string) $row['channel'])($row);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'retry' => true, 'error' => get_class($e) . ': ' . $e->getMessage(), 'id' => null];
        }
        if ($r['ok']) {
            self::finish($row, 'sent', null, $r['id'] ?? null, $o);
            return 'sent';
        }
        $attempts = (int) $row['attempts'] + 1;
        $err = mb_substr((string) ($r['error'] ?? 'lỗi'), 0, 500);
        Log::error('notify_failed', ['id' => $row['id'], 'channel' => $row['channel'], 'event' => $row['event'], 'attempt' => $attempts, 'error' => $err]);
        if ($r['retry'] && $attempts < self::MAX_ATTEMPTS) {
            $delay = self::BACKOFF[min($attempts - 1, count(self::BACKOFF) - 1)];
            Db::run("UPDATE notifications SET status = 'queued', attempts = ?, last_error = ?, lease_until = NULL, run_after = ?, updated_at = ? WHERE id = ?",
                [$attempts, $err, Clock::sql(Clock::now()->modify("+$delay seconds")), Clock::sql(), $row['id']]);
            return 'retry';
        }
        Db::run('UPDATE notifications SET attempts = ? WHERE id = ?', [$attempts, $row['id']]);
        self::finish($row, 'failed', $err, null, $o);
        return 'failed';
    }

    /** Đóng một tin (đã gửi / lỗi hẳn / bỏ qua) và che thông tin cá nhân trong nhật ký. */
    private static function finish(array $row, string $status, ?string $err, ?string $providerId, ?array $o): void
    {
        $phone = (string) ($o['phone'] ?? '');
        $body = (string) $row['body'];
        $data = $row['data'];
        if ($phone !== '' && strlen($phone) > 6) {
            $body = str_replace($phone, Phone::mask($phone), $body);
        }
        if ($row['channel'] === 'zns' || $row['channel'] === 'webpush') {
            $data = null; // chứa tên / nội dung đầy đủ, không cần giữ sau khi gửi
        }
        Db::run(
            'UPDATE notifications SET status = ?, last_error = ?, provider_id = ?, recipient = ?, body = ?, data = ?, lease_until = NULL, sent_at = ?, updated_at = ? WHERE id = ?',
            [$status, $err, $providerId !== null ? mb_substr($providerId, 0, 100) : null, self::maskRecipient((string) $row['channel'], (string) $row['recipient']),
                $body, $data, $status === 'sent' ? Clock::sql() : null, Clock::sql(), $row['id']]
        );
    }

    public static function maskRecipient(string $channel, string $to): string
    {
        if ($channel === 'zns' || $channel === 'sms') {
            return Phone::mask($to);
        }
        if ($channel === 'email' && str_contains($to, '@')) {
            [$u, $d] = explode('@', $to, 2);
            return mb_substr($u, 0, 1) . '•••@' . $d;
        }
        return $to;
    }

    /** @return callable(array): array{ok:bool, retry:bool, error:?string, id:?string} */
    private static function driver(string $channel): callable
    {
        if (self::$drivers !== null && isset(self::$drivers[$channel])) {
            return self::$drivers[$channel];
        }
        return match ($channel) {
            'webpush' => [WebPush::class, 'send'],
            'zns' => [Zns::class, 'send'],
            'sms' => [Sms::class, 'send'],
            'email' => [Mailer::class, 'send'],
            'telegram' => [Telegram::class, 'deliverRow'],
            default => fn (array $r): array => ['ok' => false, 'retry' => false, 'error' => 'unknown channel', 'id' => null],
        };
    }

    /**
     * Gửi ngay một tin thử (nút "Gửi thử" trong admin) — đi đúng đường của tin thật, ghi vào nhật ký với sự kiện "test".
     * @return array{ok:bool, error:?string}
     */
    public static function sendTest(string $channel, string $to, string $text, ?array $data = null, ?string $subject = null): array
    {
        $id = Db::insert('notifications', [
            'order_id' => null, 'event' => 'test', 'channel' => $channel, 'recipient' => mb_substr($to, 0, 191), 'lang' => 'vi',
            'subject' => $subject, 'body' => $text, 'data' => $data !== null ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'dedupe' => sha1('test|' . bin2hex(random_bytes(10))), 'status' => 'sending', 'attempts' => 1, 'run_after' => Clock::sql(),
            'created_at' => Clock::sql(), 'updated_at' => Clock::sql(),
        ]);
        $row = (array) Db::one('SELECT * FROM notifications WHERE id = ?', [$id]);
        try {
            $r = self::driver($channel)($row);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'retry' => false, 'error' => get_class($e) . ': ' . $e->getMessage(), 'id' => null];
        }
        self::finish($row, $r['ok'] ? 'sent' : 'failed', $r['ok'] ? null : mb_substr((string) $r['error'], 0, 500), $r['id'] ?? null, null);
        return ['ok' => $r['ok'], 'error' => $r['ok'] ? null : (string) $r['error']];
    }

    /**
     * Gửi luôn sau khi trả trang cho khách (PHP-FPM / LiteSpeed), không bắt khách chờ. Máy chủ không hỗ trợ thì để cron gửi.
     */
    public static function flushSoon(): void
    {
        if (self::$flushRegistered || Config::get('env') === 'test' || PHP_SAPI === 'cli') {
            return;
        }
        if (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request')) {
            return;
        }
        self::$flushRegistered = true;
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            try {
                self::run(microtime(true) + 8, 10);
            } catch (\Throwable $e) {
                Log::error('notify_flush_failed', ['error' => $e->getMessage()]);
            }
        });
    }

    // ------------------------------------------------------------------ dọn dẹp, xem

    /** Xoá nhật ký cũ (90 ngày) và đăng ký Web Push của đơn đã xong / huỷ / hết hạn quá 7 ngày. */
    public static function cleanup(): array
    {
        $now = Clock::now();
        $logs = Db::run('DELETE FROM notifications WHERE created_at < ? AND status IN (\'sent\', \'failed\', \'skipped\')', [Clock::sql($now->modify('-90 days'))])->rowCount();
        $subs = Db::run(
            "DELETE ps FROM push_subscriptions ps JOIN orders o ON o.id = ps.order_id
             WHERE (o.status IN ('done', 'cancelled', 'expired') AND o.updated_at < ?) OR ps.created_at < ?",
            [Clock::sql($now->modify('-7 days')), Clock::sql($now->modify('-60 days'))]
        )->rowCount();
        return ['logs' => $logs, 'subs' => $subs];
    }

    public static function forOrderLog(int $orderId): array
    {
        return Db::all('SELECT * FROM notifications WHERE order_id = ? ORDER BY id', [$orderId]);
    }
}
