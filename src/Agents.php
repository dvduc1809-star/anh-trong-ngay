<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/**
 * Agent in tự động (SPEC 12): thiết bị in, ghép nối, token, "thuê có hạn" từng tờ, kết quả in, cảnh báo.
 *
 * - Ghép nối: admin tạo thiết bị → mã 8 ký tự dùng một lần (hết hạn sau 10 phút), chỉ lưu dạng băm SHA-256.
 *   Agent gửi mã → nhận token riêng (64 ký tự hex sau tiền tố "atn_"); server chỉ lưu băm SHA-256. Thu hồi = xoá băm.
 * - Tờ chờ in: print_sheets.status = 'queued' của đơn đã có file in (print_state = 'ready') và đang ở bước in.
 *   Agent "thuê" tờ (status = 'printing', agent_id, lease_until). Agent báo đã in / lỗi, hoặc trả lại khi chưa in.
 *   Hết hạn thuê mà chưa báo → tờ về 'queued' với needs_check = 1 ("Có thể đã in một phần, kiểm tra trước khi in lại"):
 *   chế độ Tự động không bao giờ nhận lại tờ này; người vận hành phải xác nhận (trên agent hoặc trong admin).
 * - Chỉ phát tờ đúng chất liệu agent báo đang nạp. Tờ khác chất liệu đang chờ → báo Telegram (một lần mỗi đợt).
 */
final class Agents
{
    public const MODES = ['auto', 'ask', 'paused'];
    public const MODE_LABEL = ['auto' => 'Tự động', 'ask' => 'Hỏi trước', 'paused' => 'Tạm dừng'];
    public const PRINTER_STATES = ['ok', 'busy', 'offline', 'error', 'unknown'];
    public const PRINTER_LABEL = ['ok' => 'Sẵn sàng', 'busy' => 'Đang in', 'offline' => 'Mất kết nối', 'error' => 'Lỗi', 'unknown' => 'Chưa rõ'];
    /** Mã ghép nối hết hạn sau (giây). */
    public const PAIR_TTL = 600;
    /** Coi là mất kết nối khi không hỏi server quá (giây) — SPEC 10.2: > 10 phút trong giờ mở cửa. */
    public const OFFLINE_AFTER = 600;
    /** Agent hỏi server mỗi (giây) — SPEC 12.3. */
    public const POLL_SECONDS = 10;
    /** Tối đa số tờ một lần nhận. */
    public const MAX_CLAIM = 5;
    /** Không nhắc lại "đổi giấy" cho cùng chất liệu trong khoảng này (giây), trừ khi chưa báo lần nào trong đợt. */
    public const MEDIA_ALERT_REPEAT = 1800;
    /** Đơn ở các bước này thì tờ chờ in được phát cho agent (đã in xong vẫn nhận tờ in lại). */
    public const PRINTABLE_ORDER = ['paid', 'printing', 'printed', 'ready'];
    /** Bỏ chữ dễ nhầm (O/0, I/1): 32 ký tự → 40 bit cho 8 ký tự. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const TOKEN_PREFIX = 'atn_';

    // ------------------------------------------------------------------ thiết bị

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Db::all('SELECT * FROM agents ORDER BY revoked_at IS NOT NULL, id');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM agents WHERE id = ?', [$id]);
    }

    /**
     * Kiểm tra tên + máy in nhập trong admin.
     * @return array{0:array{name:string, printer_id:?int}, 1:array<string,string>}
     */
    public static function validate(array $in): array
    {
        $err = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            $err['name'] = 'Nhập tên thiết bị (tối đa 60 ký tự), vd "Máy tính quầy".';
        }
        $pid = (int) ($in['printer_id'] ?? 0);
        if ($pid > 0 && Printers::find($pid) === null) {
            $err['printer_id'] = 'Chọn máy in.';
        }
        return [['name' => $name, 'printer_id' => $pid > 0 ? $pid : null], $err];
    }

    /**
     * Tạo thiết bị và mã ghép nối đầu tiên.
     * @return array{id:int, code:string}
     */
    public static function create(string $name, ?int $printerId, string $actor): array
    {
        $id = Db::insert('agents', [
            'name' => mb_substr($name, 0, 60), 'printer_id' => $printerId, 'created_by' => mb_substr($actor, 0, 60),
            'created_at' => Clock::sql(), 'updated_at' => Clock::sql(),
        ]);
        self::event($id, 'created', 'Tạo bởi ' . $actor);
        return ['id' => $id, 'code' => self::newPairCode($id, $actor)];
    }

    /** Sửa tên / máy in / cho tải sao lưu. */
    public static function update(int $id, string $name, ?int $printerId, bool $allowBackup, string $actor): void
    {
        Db::run('UPDATE agents SET name = ?, printer_id = ?, allow_backup = ?, updated_at = ? WHERE id = ?',
            [mb_substr($name, 0, 60), $printerId, $allowBackup ? 1 : 0, Clock::sql(), $id]);
        self::event($id, 'updated', sprintf('Sửa thông tin (bởi %s): tên "%s", sao lưu %s', $actor, $name, $allowBackup ? 'bật' : 'tắt'));
    }

    /**
     * Mã ghép nối mới (dùng một lần, hết hạn sau PAIR_TTL). Ghép nối thành công sẽ thay token cũ của thiết bị.
     * Trả về mã dạng "ABCD-EFGH" (chỉ hiện một lần; CSDL lưu băm).
     */
    public static function newPairCode(int $id, string $actor): string
    {
        $a = self::find($id);
        if ($a === null || $a['revoked_at'] !== null) {
            throw new HttpException(404, 'not_found');
        }
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        Db::run('UPDATE agents SET pair_hash = ?, pair_expires = ?, updated_at = ? WHERE id = ?',
            [self::hash($raw), Clock::sql(Clock::now()->modify('+' . self::PAIR_TTL . ' seconds')), Clock::sql(), $id]);
        self::event($id, 'pair_code', 'Tạo mã ghép nối (bởi ' . $actor . ')');
        return self::formatCode($raw);
    }

    /** Hàm thuần: chuẩn hoá mã người dùng gõ ("abcd efgh", "ABCD-EFGH" → "ABCDEFGH"). */
    public static function normalizeCode(string $s): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($s));
    }

    public static function formatCode(string $raw): string
    {
        $c = self::normalizeCode($raw);
        return strlen($c) === 8 ? substr($c, 0, 4) . '-' . substr($c, 4) : $c;
    }

    public static function hash(string $s): string
    {
        return hash('sha256', $s);
    }

    /**
     * Ghép nối: đổi mã dùng một lần lấy token. Mã sai / hết hạn / đã dùng đều trả cùng một lỗi (bad_code).
     * @param array<string,mixed> $info {version, hostname}
     * @return array{agent:array<string,mixed>, token:string}
     */
    public static function pair(string $code, array $info, string $ip): array
    {
        $c = self::normalizeCode($code);
        if (strlen($c) !== 8) {
            throw new HttpException(400, 'bad_code');
        }
        $token = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
        $id = Db::tx(function () use ($c, $token, $info, $ip): int {
            $a = Db::one('SELECT * FROM agents WHERE pair_hash = ? FOR UPDATE', [self::hash($c)]);
            if ($a === null || $a['revoked_at'] !== null || $a['pair_expires'] === null || (string) $a['pair_expires'] < Clock::sql()) {
                throw new HttpException(400, 'bad_code');
            }
            Db::run('UPDATE agents SET token_hash = ?, token_hint = ?, pair_hash = NULL, pair_expires = NULL, paired_at = ?, last_seen_at = ?, last_ip = ?,
                     version = ?, hostname = ?, offline_alert_at = NULL, updated_at = ? WHERE id = ?', [
                self::hash($token), substr($token, -4), Clock::sql(), Clock::sql(), mb_substr($ip, 0, 45),
                self::cleanVersion($info['version'] ?? null), self::cleanText($info['hostname'] ?? null, 60), Clock::sql(), $a['id'],
            ]);
            return (int) $a['id'];
        });
        self::event($id, 'paired', 'Ghép nối thành công' . (!empty($info['hostname']) ? ' từ máy ' . self::cleanText($info['hostname'], 60) : ''), $ip);
        Log::info('agent paired', ['agent' => $id]);
        return ['agent' => (array) self::find($id), 'token' => $token];
    }

    /** Lấy token từ header (Authorization: Bearer …; dự phòng X-Agent-Token khi hosting bỏ header Authorization). */
    public static function bearer(array $server): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            $v = (string) ($server[$k] ?? '');
            if (preg_match('/^Bearer\s+(\S+)$/i', trim($v), $m)) {
                return $m[1];
            }
        }
        return trim((string) ($server['HTTP_X_AGENT_TOKEN'] ?? ''));
    }

    /** Xác thực token. Lỗi: 401 no_token | bad_token | revoked. */
    public static function authenticate(string $token): array
    {
        if ($token === '') {
            throw new HttpException(401, 'no_token');
        }
        if (!preg_match('/^' . self::TOKEN_PREFIX . '[0-9a-f]{64}$/', $token)) {
            throw new HttpException(401, 'bad_token');
        }
        $a = Db::one('SELECT * FROM agents WHERE token_hash = ?', [self::hash($token)]);
        if ($a === null) {
            throw new HttpException(401, 'bad_token');
        }
        if ($a['revoked_at'] !== null) {
            throw new HttpException(401, 'revoked');
        }
        return $a;
    }

    /** Thu hồi: token không còn dùng được ngay; tờ agent đang giữ quay lại hàng đợi với nhãn kiểm tra. */
    public static function revoke(int $id, string $actor): void
    {
        $a = self::find($id);
        if ($a === null) {
            throw new HttpException(404, 'not_found');
        }
        Db::run('UPDATE agents SET revoked_at = ?, revoked_by = ?, token_hash = NULL, pair_hash = NULL, pair_expires = NULL, updated_at = ? WHERE id = ?',
            [Clock::sql(), mb_substr($actor, 0, 60), Clock::sql(), $id]);
        foreach (Db::all("SELECT id FROM print_sheets WHERE agent_id = ? AND status = 'printing'", [$id]) as $r) {
            self::backToQueue((int) $r['id'], true, 'Thiết bị "' . $a['name'] . '" bị thu hồi khi đang giữ tờ');
        }
        self::event($id, 'revoked', 'Thu hồi bởi ' . $actor);
        Log::info('agent revoked', ['agent' => $id, 'by' => $actor]);
    }

    public static function event(int $agentId, string $event, ?string $detail = null, ?string $ip = null): void
    {
        Db::insert('agent_events', [
            'agent_id' => $agentId, 'event' => mb_substr($event, 0, 24), 'detail' => $detail !== null ? mb_substr($detail, 0, 300) : null,
            'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null, 'created_at' => Clock::sql(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function events(int $agentId, int $limit = 30): array
    {
        return Db::all('SELECT * FROM agent_events WHERE agent_id = ? ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)), [$agentId]);
    }

    /** Agent còn hỏi server trong OFFLINE_AFTER giây gần đây. */
    public static function online(array $a): bool
    {
        return $a['revoked_at'] === null && $a['last_seen_at'] !== null
            && Clock::now()->getTimestamp() - (int) strtotime((string) $a['last_seen_at']) < self::OFFLINE_AFTER;
    }

    /** Máy in gắn với agent (không gắn hoặc đã xoá → máy mặc định). */
    public static function printerFor(array $a): ?array
    {
        $p = $a['printer_id'] !== null ? Printers::find((int) $a['printer_id']) : null;
        return $p ?? Printers::default();
    }

    public static function actor(array $a): string
    {
        return mb_substr('agent: ' . $a['name'], 0, 60);
    }

    // ------------------------------------------------------------------ trạng thái agent báo về

    /**
     * Ghi trạng thái agent gửi lên (mỗi lần hỏi việc). Nếu trước đó đã báo "mất kết nối" thì báo đã kết nối lại.
     * @param array<string,mixed> $in {mode, media_id, printer:{state, message}, version, hostname}
     */
    public static function touch(array $a, array $in, string $ip): array
    {
        $mode = in_array($in['mode'] ?? null, self::MODES, true) ? (string) $in['mode'] : (string) $a['mode'];
        $media = isset($in['media_id']) && (int) $in['media_id'] > 0 && Db::value('SELECT 1 FROM media WHERE id = ?', [(int) $in['media_id']]) ? (int) $in['media_id'] : null;
        $pr = is_array($in['printer'] ?? null) ? $in['printer'] : [];
        $state = in_array($pr['state'] ?? null, self::PRINTER_STATES, true) ? (string) $pr['state'] : 'unknown';
        $back = $a['offline_alert_at'] !== null;
        Db::run('UPDATE agents SET last_seen_at = ?, last_ip = ?, mode = ?, media_id = ?, printer_state = ?, printer_msg = ?, version = COALESCE(?, version),
                 hostname = COALESCE(?, hostname), offline_alert_at = NULL, updated_at = ? WHERE id = ?', [
            Clock::sql(), mb_substr($ip, 0, 45), $mode, $media, $state, self::cleanText($pr['message'] ?? null, 200),
            self::cleanVersion($in['version'] ?? null), self::cleanText($in['hostname'] ?? null, 60), Clock::sql(), $a['id'],
        ]);
        if ($back) {
            ShopAlerts::agentBack((string) $a['name']);
            self::event((int) $a['id'], 'online', 'Kết nối lại', $ip);
        }
        if ($mode !== $a['mode']) {
            self::event((int) $a['id'], 'mode', 'Đổi chế độ: ' . self::MODE_LABEL[$mode], $ip);
        }
        if ($state !== $a['printer_state'] && in_array($state, ['offline', 'error'], true)) {
            self::event((int) $a['id'], 'printer', 'Máy in: ' . self::PRINTER_LABEL[$state] . ((string) ($pr['message'] ?? '') !== '' ? ' — ' . self::cleanText($pr['message'], 200) : ''), $ip);
        }
        return (array) self::find((int) $a['id']);
    }

    private static function cleanVersion(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $v) ? $v : null;
    }

    private static function cleanText(mixed $v, int $max): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    // ------------------------------------------------------------------ cấu hình agent

    /** Cấu hình agent cần: máy in + hệ số canh chỉnh, chất liệu, giờ mở cửa, nhịp hỏi, bản cập nhật. */
    public static function config(array $a): array
    {
        $p = self::printerFor($a);
        $hours = Schedule::todayHours();
        return [
            'agent' => ['id' => (int) $a['id'], 'name' => $a['name'], 'backup' => (bool) $a['allow_backup']],
            'shop' => ['name' => Settings::get('shop_name'), 'open_now' => Schedule::openNow(), 'today' => $hours],
            'printer' => $p === null ? null : [
                'id' => (int) $p['id'], 'name' => $p['name'], 'borderless' => (bool) $p['borderless'],
                'calibrated' => $p['calibrated_at'] !== null,
                'scale_x' => (float) $p['scale_x'], 'scale_y' => (float) $p['scale_y'],
                'offset_x_mm' => (float) $p['offset_x_mm'], 'offset_y_mm' => (float) $p['offset_y_mm'],
            ],
            'media' => array_map(fn ($m) => ['id' => (int) $m['id'], 'name' => (string) $m['name']], Db::all('SELECT id, name FROM media ORDER BY sort, id')),
            'poll_seconds' => self::POLL_SECONDS,
            'lease_minutes' => self::leaseMinutes(),
            'release' => self::releaseInfo(),
            'server_time' => Clock::now()->format(DATE_ATOM),
        ];
    }

    public static function leaseMinutes(): int
    {
        return max(2, min(60, Settings::int('agent_lease_min') ?: 10));
    }

    // ------------------------------------------------------------------ tờ chờ in

    /**
     * Tờ đang chờ in mà agent nhận được (đúng chất liệu nếu có $mediaId), đơn gấp trước.
     * @return list<array<string,mixed>>
     */
    public static function available(?int $mediaId = null, int $limit = 50): array
    {
        $in = "'" . implode("','", self::PRINTABLE_ORDER) . "'";
        $rows = Db::all(
            "SELECT s.*, o.code, o.slot_at, o.status order_status, m.name media_name,
                    (SELECT COUNT(*) FROM print_sheets t WHERE t.order_id = s.order_id AND t.kind = 'order') sheet_total
             FROM print_sheets s JOIN orders o ON o.id = s.order_id LEFT JOIN media m ON m.id = s.media_id
             WHERE s.status = 'queued' AND o.status IN ($in) AND o.print_state = 'ready'" . ($mediaId !== null ? ' AND s.media_id = ' . (int) $mediaId : '') . "
             ORDER BY o.slot_at IS NULL, o.slot_at, o.id, s.kind = 'reprint', s.seq LIMIT " . max(1, min(200, $limit))
        );
        return array_map([self::class, 'sheetJson'], $rows);
    }

    /** Thông tin một tờ gửi cho agent (không có thông tin cá nhân của khách). */
    public static function sheetJson(array $r): array
    {
        $spec = json_decode((string) $r['spec'], true) ?: [];
        $slot = $r['slot_at'] ?? null;
        return [
            'id' => (int) $r['id'],
            'order' => Orders::displayCode((string) $r['code']),
            'name' => $r['kind'] === 'reprint' ? 'in lại #' . (int) $r['seq'] : (int) $r['seq'] . '/' . (int) ($r['sheet_total'] ?? 0),
            'kind' => $r['kind'],
            'media_id' => (int) $r['media_id'],
            'media' => (string) ($r['media_name'] ?? ''),
            'full_page' => (bool) $r['full_page'],
            'borderless' => (bool) $r['full_page'] && !empty($spec['borderless']),
            'pieces' => (int) $r['pieces'],
            'needs_check' => (bool) ($r['needs_check'] ?? false),
            'reason' => $r['reason'] ?? null,
            'slot' => $slot,
            'urgent' => $slot !== null && strtotime((string) $slot) - Clock::now()->getTimestamp() < 7200,
        ];
    }

    /**
     * Số tờ chờ in theo chất liệu.
     * @return array<int, array{name:string, n:int}>
     */
    public static function waitingByMedia(): array
    {
        $in = "'" . implode("','", self::PRINTABLE_ORDER) . "'";
        $out = [];
        foreach (Db::all("SELECT s.media_id, m.name, COUNT(*) n FROM print_sheets s JOIN orders o ON o.id = s.order_id LEFT JOIN media m ON m.id = s.media_id
                          WHERE s.status = 'queued' AND o.status IN ($in) AND o.print_state = 'ready' GROUP BY s.media_id, m.name") as $r) {
            $out[(int) $r['media_id']] = ['name' => (string) $r['name'], 'n' => (int) $r['n']];
        }
        return $out;
    }

    /**
     * Agent hỏi việc (mỗi POLL_SECONDS giây): ghi trạng thái, trả tờ đúng chất liệu đang nạp và tờ chất liệu khác đang chờ.
     * @param array<string,mixed> $in
     */
    public static function poll(array $a, array $in, string $ip): array
    {
        $a = self::touch($a, $in, $ip);
        $media = $a['media_id'] !== null ? (int) $a['media_id'] : null;
        $sheets = $media !== null ? self::available($media) : [];
        $waiting = self::waitingByMedia();
        $others = [];
        foreach ($waiting as $mid => $w) {
            if ($mid !== $media) {
                $others[] = ['id' => $mid, 'name' => $w['name'], 'n' => $w['n']];
            }
        }
        self::mediaAlerts($a, $sheets === [] ? $others : [], array_keys($waiting));
        $p = self::printerFor($a);
        return [
            'sheets' => $sheets,
            'other_media' => $others,
            'open_now' => Schedule::openNow(),
            'calibrated' => $p !== null && $p['calibrated_at'] !== null,
            'mode' => $a['mode'],
            'release' => self::releaseInfo(),
            'poll_seconds' => self::POLL_SECONDS,
            'server_time' => Clock::now()->format(DATE_ATOM),
        ];
    }

    /**
     * Hàm thuần: có báo Telegram "đổi giấy" cho một chất liệu không.
     * Báo khi đợt chờ mới bắt đầu (chưa báo lần nào); nhắc lại khi số tờ tăng và đã qua MEDIA_ALERT_REPEAT.
     * @param null|array{n:int, at:string} $prev lần báo trước trong đợt này
     */
    public static function mediaAlertDue(?array $prev, int $n, DateTimeImmutable $now): bool
    {
        if ($n < 1) {
            return false;
        }
        if ($prev === null) {
            return true;
        }
        return $n > $prev['n'] && $now->getTimestamp() - (int) strtotime($prev['at']) >= self::MEDIA_ALERT_REPEAT;
    }

    /**
     * @param list<array{id:int, name:string, n:int}> $others tờ chất liệu khác đang chờ (rỗng khi agent còn việc đúng chất liệu)
     * @param list<int> $waitingIds mọi chất liệu còn tờ chờ (đợt kết thúc khi hết tờ)
     */
    private static function mediaAlerts(array $a, array $others, array $waitingIds): void
    {
        $prev = json_decode((string) ($a['media_alert'] ?? ''), true) ?: [];
        $next = [];
        foreach ($prev as $mid => $p) {
            if (in_array((int) $mid, $waitingIds, true) && is_array($p)) {
                $next[(int) $mid] = $p;
            }
        }
        $now = Clock::now();
        foreach ($others as $o) {
            $p = isset($next[$o['id']]['n'], $next[$o['id']]['at']) ? ['n' => (int) $next[$o['id']]['n'], 'at' => (string) $next[$o['id']]['at']] : null;
            if (self::mediaAlertDue($p, $o['n'], $now)) {
                ShopAlerts::mediaWaiting((string) $a['name'], $o['n'], $o['name']);
                $next[$o['id']] = ['n' => $o['n'], 'at' => Clock::sql($now)];
            }
        }
        $json = $next ? (string) json_encode($next) : null;
        if ($json !== ($a['media_alert'] ?? null)) {
            Db::run('UPDATE agents SET media_alert = ? WHERE id = ?', [$json, $a['id']]);
        }
    }

    /**
     * Nhận tờ để in (thuê có hạn). Mỗi tờ được kiểm riêng; trả tờ nhận được và lý do từ chối từng tờ.
     * - Chất liệu phải đúng chất liệu agent đang nạp.
     * - Tờ "có thể đã in một phần" chỉ nhận khi người vận hành xác nhận ($confirm) và không ở chế độ Tự động.
     * - Chế độ Tự động: máy in phải đã canh chỉnh và tiệm đang mở cửa.
     * @param list<int> $ids
     * @return array{sheets:list<array<string,mixed>>, rejected:array<int,string>, lease_until:string}
     */
    public static function claim(array $a, array $ids, int $mediaId, string $mode, bool $confirm): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)));
        if (!$ids || count($ids) > self::MAX_CLAIM) {
            throw new HttpException(422, 'bad_ids');
        }
        if (!in_array($mode, self::MODES, true) || $mode === 'paused') {
            throw new HttpException(409, 'paused');
        }
        if ($a['media_id'] === null || (int) $a['media_id'] !== $mediaId) {
            throw new HttpException(409, 'media_mismatch');
        }
        if ($mode === 'auto') {
            $p = self::printerFor($a);
            if ($p === null || $p['calibrated_at'] === null) {
                throw new HttpException(409, 'not_calibrated');
            }
            if (!Schedule::openNow()) {
                throw new HttpException(409, 'closed');
            }
        }
        $until = Clock::sql(Clock::now()->modify('+' . self::leaseMinutes() . ' minutes'));
        $actor = self::actor($a);
        $claimed = [];
        $rejected = [];
        $toPrinting = [];
        foreach ($ids as $id) {
            $why = Db::tx(function () use ($id, $a, $mediaId, $mode, $confirm, $until, $actor, &$toPrinting): ?string {
                $s = Db::one('SELECT s.*, o.status order_status, o.print_state FROM print_sheets s JOIN orders o ON o.id = s.order_id WHERE s.id = ? FOR UPDATE', [$id]);
                if ($s === null || !in_array($s['order_status'], self::PRINTABLE_ORDER, true) || $s['print_state'] !== 'ready') {
                    return 'not_available';
                }
                if ($s['status'] !== 'queued') {
                    return 'taken';
                }
                if ((int) $s['media_id'] !== $mediaId) {
                    return 'wrong_media';
                }
                if ((int) $s['needs_check'] === 1 && ($mode === 'auto' || !$confirm)) {
                    return 'needs_check';
                }
                Db::run("UPDATE print_sheets SET status = 'printing', agent_id = ?, lease_until = ?, needs_check = 0, error = NULL, updated_at = ? WHERE id = ?",
                    [$a['id'], $until, Clock::sql(), $id]);
                $name = PrintFiles::sheetName(PrintFiles::decode($s));
                self::note((int) $s['order_id'], $actor, sprintf('Tờ %s: agent nhận để in%s', $name, (int) $s['needs_check'] === 1 ? ' (người vận hành đã xác nhận in lại tờ có thể đã in một phần)' : ''));
                if ($s['order_status'] === 'paid') {
                    $toPrinting[(int) $s['order_id']] = true;
                }
                return null;
            });
            if ($why === null) {
                $claimed[] = $id;
            } else {
                $rejected[$id] = $why;
            }
        }
        // Đơn đã trả tiền → "Đang in" khi agent nhận tờ đầu tiên (mọi chuyển trạng thái qua Orders::transition)
        foreach (array_keys($toPrinting) as $oid) {
            try {
                Orders::transition($oid, 'printing', $actor);
            } catch (HttpException) {
                // đơn đã đổi bước ở nơi khác
            }
        }
        if ($claimed) {
            self::event((int) $a['id'], 'claim', 'Nhận ' . count($claimed) . ' tờ: #' . implode(', #', $claimed));
        }
        $sheets = [];
        foreach ($claimed as $id) {
            $sheets[] = self::sheetJson((array) Db::one(
                "SELECT s.*, o.code, o.slot_at, (SELECT COUNT(*) FROM print_sheets t WHERE t.order_id = s.order_id AND t.kind = 'order') sheet_total, m.name media_name
                 FROM print_sheets s JOIN orders o ON o.id = s.order_id LEFT JOIN media m ON m.id = s.media_id WHERE s.id = ?", [$id]
            )) + ['pdf' => '/api/agent/sheets/' . $id . '.pdf'];
        }
        return ['sheets' => $sheets, 'rejected' => $rejected, 'lease_until' => $until];
    }

    /** Tờ agent đang giữ (còn hạn thuê). 409 not_leased nếu không phải của agent này hoặc đã hết hạn. */
    public static function leased(array $a, int $sheetId): array
    {
        $s = PrintFiles::sheet($sheetId);
        if ($s === null) {
            throw new HttpException(404, 'not_found');
        }
        if ($s['status'] !== 'printing' || (int) ($s['agent_id'] ?? 0) !== (int) $a['id'] || (string) $s['lease_until'] < Clock::sql()) {
            throw new HttpException(409, 'not_leased');
        }
        return $s;
    }

    /**
     * Agent báo kết quả một tờ. Nhận cả báo trễ (tờ đã hết hạn thuê, đang chờ kiểm tra) nếu chưa ai khác nhận tờ đó:
     * kết quả thật quan trọng hơn hạn thuê.
     */
    public static function report(array $a, int $sheetId, string $status, string $error): array
    {
        if (!in_array($status, ['printed', 'failed'], true)) {
            throw new HttpException(422, 'bad_status');
        }
        $s = PrintFiles::sheet($sheetId);
        if ($s === null) {
            throw new HttpException(404, 'not_found');
        }
        $mine = (int) ($s['agent_id'] ?? 0) === (int) $a['id'];
        $late = $s['status'] === 'queued' && (int) $s['needs_check'] === 1;
        if (!$mine || !($s['status'] === 'printing' || $late)) {
            throw new HttpException(409, 'not_leased');
        }
        $actor = self::actor($a);
        $error = trim($error) !== '' ? mb_substr(trim($error), 0, 300) : 'Agent báo lỗi in';
        PrintFiles::setStatus($sheetId, $status, $actor, $status === 'failed' ? $error : null);
        Db::run('UPDATE print_sheets SET lease_until = NULL, needs_check = 0 WHERE id = ?', [$sheetId]);
        self::event((int) $a['id'], $status === 'printed' ? 'printed' : 'failed',
            sprintf('Tờ #%d (%s %s)%s%s', $sheetId, Orders::displayCode((string) Db::value('SELECT code FROM orders WHERE id = ?', [$s['order_id']])), PrintFiles::sheetName($s),
                $status === 'printed' ? ': đã in' : ': lỗi — ' . $error, $late ? ' (báo sau khi hết hạn thuê)' : ''));
        if ($status === 'printed') {
            self::maybePrinted((int) $s['order_id'], $actor);
        }
        return (array) PrintFiles::sheet($sheetId);
    }

    /** Mọi tờ gốc của đơn đã in và không còn tờ nào chờ / đang in → đơn sang "Đã in". */
    private static function maybePrinted(int $orderId, string $actor): void
    {
        $o = Orders::find($orderId);
        if ($o === null || $o['status'] !== 'printing') {
            return;
        }
        $left = (int) Db::value("SELECT COUNT(*) FROM print_sheets WHERE order_id = ? AND (status <> 'printed' AND (kind = 'order' OR status IN ('queued','printing')))", [$orderId]);
        if ($left === 0) {
            try {
                Orders::transition($orderId, 'printed', $actor, 'Agent đã in xong mọi tờ');
            } catch (HttpException) {
                // đã đổi bước ở nơi khác
            }
        }
    }

    /** Agent trả lại tờ CHƯA gửi tới máy in (người vận hành bỏ chọn, máy in mất kết nối trước khi in…). */
    public static function giveBack(array $a, int $sheetId, string $reason): void
    {
        $s = self::leased($a, $sheetId);
        self::backToQueue((int) $s['id'], false, sprintf('Agent "%s" trả lại tờ, chưa in%s', $a['name'], trim($reason) !== '' ? ': ' . mb_substr(trim($reason), 0, 200) : ''));
        self::event((int) $a['id'], 'release', 'Trả lại tờ #' . $sheetId . (trim($reason) !== '' ? ': ' . mb_substr(trim($reason), 0, 200) : ''));
    }

    /** Tờ về hàng đợi; $check = có thể đã in một phần (không tự in lại). */
    private static function backToQueue(int $sheetId, bool $check, string $note): void
    {
        $s = PrintFiles::sheet($sheetId);
        if ($s === null) {
            return;
        }
        Db::run("UPDATE print_sheets SET status = 'queued', lease_until = NULL, needs_check = ?, updated_at = ? WHERE id = ?", [$check ? 1 : 0, Clock::sql(), $sheetId]);
        self::note((int) $s['order_id'], 'hệ thống', sprintf('Tờ %s: %s%s', PrintFiles::sheetName($s), $note, $check ? ' — có thể đã in một phần, kiểm tra trước khi in lại' : ''));
    }

    /** Cron: tờ hết hạn thuê mà agent chưa báo → về hàng đợi với nhãn kiểm tra, báo Telegram. Trả về số tờ. */
    public static function expireLeases(): int
    {
        $rows = Db::all("SELECT s.id, s.order_id, s.agent_id, a.name agent_name FROM print_sheets s LEFT JOIN agents a ON a.id = s.agent_id
                         WHERE s.status = 'printing' AND s.agent_id IS NOT NULL AND s.lease_until < ?", [Clock::sql()]);
        foreach ($rows as $r) {
            $s = PrintFiles::sheet((int) $r['id']);
            if ($s === null) {
                continue;
            }
            self::backToQueue((int) $r['id'], true, sprintf('agent "%s" không báo kết quả trước khi hết hạn thuê', (string) $r['agent_name']));
            self::event((int) $r['agent_id'], 'expired', 'Hết hạn thuê tờ #' . (int) $r['id']);
            $o = Orders::find((int) $r['order_id']);
            if ($o !== null) {
                ShopAlerts::leaseExpired($o, PrintFiles::sheetName($s), (string) $r['agent_name']);
            }
        }
        return count($rows);
    }

    /** Người vận hành (admin) xác nhận đã kiểm tra tờ "có thể đã in một phần" → agent được in lại tờ này. */
    public static function clearCheck(int $sheetId, string $actor): void
    {
        $s = PrintFiles::sheet($sheetId);
        if ($s === null) {
            throw new HttpException(404, 'not_found');
        }
        if ((int) $s['needs_check'] !== 1) {
            return;
        }
        Db::run('UPDATE print_sheets SET needs_check = 0, updated_at = ? WHERE id = ?', [Clock::sql(), $sheetId]);
        self::note((int) $s['order_id'], $actor, sprintf('Tờ %s: đã kiểm tra, cho in lại', PrintFiles::sheetName($s)));
    }

    private static function note(int $orderId, string $actor, string $text): void
    {
        $st = (string) Db::value('SELECT status FROM orders WHERE id = ?', [$orderId]);
        Orders::event($orderId, $st, $st, $actor, $text);
    }

    // ------------------------------------------------------------------ mất kết nối

    /**
     * Hàm thuần: có báo "agent mất kết nối" không (SPEC 10.2: > 10 phút trong giờ mở cửa, báo một lần mỗi lần mất).
     */
    public static function offlineDue(?string $lastSeen, ?string $alertAt, DateTimeImmutable $now, bool $open): bool
    {
        if (!$open || $lastSeen === null || $alertAt !== null) {
            return false;
        }
        return $now->getTimestamp() - (int) strtotime($lastSeen) > self::OFFLINE_AFTER;
    }

    /** Cron: báo Telegram agent mất kết nối. Trả về số agent vừa báo. */
    public static function checkOffline(): int
    {
        $open = Schedule::openNow();
        $now = Clock::now();
        $n = 0;
        foreach (Db::all('SELECT * FROM agents WHERE revoked_at IS NULL AND paired_at IS NOT NULL') as $a) {
            if (!self::offlineDue($a['last_seen_at'], $a['offline_alert_at'], $now, $open)) {
                continue;
            }
            Db::run('UPDATE agents SET offline_alert_at = ? WHERE id = ?', [Clock::sql($now), $a['id']]);
            ShopAlerts::agentOffline((string) $a['name'], (string) $a['last_seen_at'], $now);
            self::event((int) $a['id'], 'offline', 'Mất kết nối từ ' . date('H:i d/m', (int) strtotime((string) $a['last_seen_at'])));
            $n++;
        }
        return $n;
    }

    // ------------------------------------------------------------------ bản agent mới (tự cập nhật)

    public static function releaseDir(): string
    {
        $d = Config::storage('agent');
        if (!is_dir($d)) {
            mkdir($d, 0750, true);
        }
        return $d;
    }

    /** @return null|array{version:string, sha256:string, size:int, file:string, published_at:string} */
    public static function releaseInfo(): ?array
    {
        $r = json_decode(Settings::get('agent_release'), true);
        if (!is_array($r) || !isset($r['version'], $r['sha256'], $r['file']) || !is_file(self::releaseDir() . '/' . basename((string) $r['file']))) {
            return null;
        }
        return ['version' => (string) $r['version'], 'sha256' => (string) $r['sha256'], 'size' => (int) ($r['size'] ?? 0),
            'file' => basename((string) $r['file']), 'published_at' => (string) ($r['published_at'] ?? '')];
    }

    public static function releasePath(): ?string
    {
        $r = self::releaseInfo();
        return $r === null ? null : self::releaseDir() . '/' . $r['file'];
    }

    /** Tệp .exe có trong thư mục storage/agent (tải lên qua admin hoặc FTP). @return list<string> */
    public static function releaseFiles(): array
    {
        $out = array_map('basename', glob(self::releaseDir() . '/*.exe') ?: []);
        sort($out);
        return $out;
    }

    public static function validVersion(string $v): bool
    {
        return (bool) preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $v);
    }

    /** Công bố một tệp .exe trong storage/agent làm bản mới nhất (tính SHA-256 để agent kiểm khi tải). */
    public static function publish(string $file, string $version, string $actor): array
    {
        $file = basename($file);
        $path = self::releaseDir() . '/' . $file;
        if (!self::validVersion($version)) {
            throw new HttpException(422, 'bad_version');
        }
        if (!str_ends_with(strtolower($file), '.exe') || !is_file($path)) {
            throw new HttpException(404, 'not_found');
        }
        $fh = fopen($path, 'rb');
        $magic = $fh ? (string) fread($fh, 2) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== 'MZ') {
            throw new HttpException(422, 'not_exe');
        }
        $info = ['version' => $version, 'sha256' => (string) hash_file('sha256', $path), 'size' => (int) filesize($path), 'file' => $file, 'published_at' => Clock::sql()];
        Settings::set('agent_release', (string) json_encode($info));
        Log::info('agent release published', ['version' => $version, 'by' => $actor]);
        return $info;
    }

    public static function unpublish(): void
    {
        Settings::set('agent_release', '');
    }

    // ------------------------------------------------------------------ sao lưu cho agent

    /** Bản sao lưu CSDL mới nhất (agent tải về hằng ngày, SPEC 12.3). */
    public static function latestBackup(): ?array
    {
        $all = glob(Backup::dir() . '/db-*.sql.gz') ?: [];
        sort($all);
        $last = end($all);
        if ($last === false) {
            return null;
        }
        return ['name' => basename($last), 'size' => (int) filesize($last), 'sha256' => (string) hash_file('sha256', $last),
            'created_at' => date('Y-m-d H:i:s', (int) filemtime($last))];
    }

    public static function backupPath(string $name): ?string
    {
        if (!preg_match('/^db-\d{8}-\d{6}\.sql\.gz$/', $name)) {
            return null;
        }
        $p = Backup::dir() . '/' . $name;
        return is_file($p) ? $p : null;
    }
}
