<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Agents;
use App\Calibration;
use App\Config;
use App\Http;
use App\HttpException;
use App\Log;
use App\PrintFiles;
use App\RateLimit;

/**
 * API cho agent in tự động (SPEC 12.2): /api/agent/* — không nằm dưới /admin (không vướng Cloudflare Access).
 * Chỉ HTTPS (trừ môi trường dev/test), xác thực Bearer token, giới hạn số lần gọi, ghi nhật ký (agent_events, order_events).
 */
final class AgentApi
{
    /** Số lần gọi tối đa mỗi phút của một agent (hỏi việc 10 giây/lần ≈ 6; còn lại cho nhận tờ, tải PDF, báo kết quả). */
    public const RATE_PER_MIN = 120;
    /** Số lần thử ghép nối mỗi giờ từ một IP (mã 40 bit, hết hạn 10 phút). */
    public const PAIR_PER_HOUR = 10;

    private static function requireHttps(): void
    {
        if (Config::isDev()) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || (Config::get('trust_cf_ip') && (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
                || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https')));
        if (!$https) {
            throw new HttpException(403, 'https_required');
        }
    }

    /** Agent đã xác thực (token hợp lệ, chưa thu hồi) + giới hạn số lần gọi. */
    private static function agent(): array
    {
        self::requireHttps();
        try {
            $a = Agents::authenticate(Agents::bearer($_SERVER));
        } catch (HttpException $e) {
            RateLimit::guard('agentbad:' . Http::ip(), 60, 3600); // dò token: chặn sau 60 lần sai mỗi giờ
            header('WWW-Authenticate: Bearer');
            throw $e;
        }
        RateLimit::guard('agent:' . $a['id'], self::RATE_PER_MIN, 60);
        return $a;
    }

    public static function pair(): never
    {
        self::requireHttps();
        RateLimit::guard('agentpair:' . Http::ip(), self::PAIR_PER_HOUR, 3600);
        $b = Http::jsonBody();
        $r = Agents::pair((string) ($b['code'] ?? ''), ['version' => $b['version'] ?? null, 'hostname' => $b['hostname'] ?? null], Http::ip());
        Http::json(['ok' => true, 'token' => $r['token'], 'config' => Agents::config($r['agent'])]);
    }

    public static function config(): never
    {
        Http::json(['ok' => true] + Agents::config(self::agent()));
    }

    public static function poll(): never
    {
        $a = self::agent();
        Http::json(['ok' => true] + Agents::poll($a, Http::jsonBody(), Http::ip()));
    }

    public static function claim(): never
    {
        $a = self::agent();
        $b = Http::jsonBody();
        $ids = is_array($b['sheet_ids'] ?? null) ? $b['sheet_ids'] : [];
        Http::json(['ok' => true] + Agents::claim($a, $ids, (int) ($b['media_id'] ?? 0), (string) ($b['mode'] ?? ''), ($b['confirm_partial'] ?? false) === true));
    }

    public static function sheetPdf(string $id): never
    {
        $a = self::agent();
        $s = Agents::leased($a, (int) $id);
        try {
            $path = PrintFiles::withLock((int) $s['order_id'], fn () => PrintFiles::sheetPdf($s));
        } catch (HttpException $e) {
            throw new HttpException($e->errorCode === 'photos_deleted' ? 410 : $e->status, $e->errorCode);
        }
        if ($path === null) {
            header('Retry-After: 5');
            throw new HttpException(503, 'busy');
        }
        self::send($path, 'application/pdf', 'to-' . (int) $s['id'] . '.pdf', Config::storage('print'));
    }

    public static function result(string $id): never
    {
        $a = self::agent();
        $b = Http::jsonBody();
        $s = Agents::report($a, (int) $id, (string) ($b['status'] ?? ''), (string) ($b['error'] ?? ''));
        Http::json(['ok' => true, 'status' => $s['status']]);
    }

    public static function release(string $id): never
    {
        $a = self::agent();
        Agents::giveBack($a, (int) $id, (string) (Http::jsonBody()['reason'] ?? ''));
        Http::json(['ok' => true]);
    }

    /** Trang canh chỉnh của máy in gắn với agent (in "thô": agent không áp hệ số khi in trang này). */
    public static function calibration(): never
    {
        $a = self::agent();
        $p = Agents::printerFor($a);
        if ($p === null) {
            throw new HttpException(404, 'no_printer');
        }
        $path = tempnam(sys_get_temp_dir(), 'cal');
        Calibration::writePdf($path, (string) $p['name']);
        Agents::event((int) $a['id'], 'calibration', 'Tải trang canh chỉnh');
        self::send($path, 'application/pdf', 'canh-chinh.pdf', null, true);
    }

    public static function backupInfo(): never
    {
        $a = self::agent();
        if (!$a['allow_backup']) {
            throw new HttpException(403, 'backup_disabled');
        }
        Http::json(['ok' => true, 'backup' => Agents::latestBackup()]);
    }

    public static function backupFile(string $name): never
    {
        $a = self::agent();
        if (!$a['allow_backup']) {
            throw new HttpException(403, 'backup_disabled');
        }
        $path = Agents::backupPath($name);
        if ($path === null) {
            throw new HttpException(404, 'not_found');
        }
        Agents::event((int) $a['id'], 'backup', 'Tải bản sao lưu ' . $name, Http::ip());
        Log::info('agent backup download', ['agent' => $a['id'], 'file' => $name]);
        header('X-Checksum-Sha256: ' . hash_file('sha256', $path));
        self::send($path, 'application/gzip', $name, dirname($path));
    }

    public static function releaseInfo(): never
    {
        self::agent();
        Http::json(['ok' => true, 'release' => Agents::releaseInfo()]);
    }

    public static function releaseFile(): never
    {
        $a = self::agent();
        $path = Agents::releasePath();
        $info = Agents::releaseInfo();
        if ($path === null || $info === null) {
            throw new HttpException(404, 'no_release');
        }
        Agents::event((int) $a['id'], 'update', 'Tải bản agent ' . $info['version']);
        header('X-Checksum-Sha256: ' . $info['sha256']);
        self::send($path, 'application/octet-stream', $info['file'], Agents::releaseDir());
    }

    private static function send(string $path, string $type, string $name, ?string $root, bool $deleteAfter = false): never
    {
        if (!is_file($path) || ($root !== null && !str_starts_with((string) realpath($path), (string) realpath($root)))) {
            throw new HttpException(404, 'not_found');
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        if ($deleteAfter) {
            @unlink($path);
        }
        exit;
    }
}
