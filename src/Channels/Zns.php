<?php
declare(strict_types=1);

namespace App\Channels;

use App\Clock;
use App\HttpClient;
use App\Log;
use App\Settings;

/**
 * Zalo ZNS (SPEC 10.1): gửi tin theo mẫu đã được Zalo duyệt, chỉ cho số Việt Nam.
 *
 * - API gửi: POST {zns_endpoint} (mặc định https://business.openapi.zalo.me/message/template),
 *   header `access_token`, thân JSON {phone: "84…", template_id, template_data, tracking_id}. Trả về {"error":0,…} khi thành công.
 * - Access token của OA hết hạn sau khoảng 25 giờ: làm mới bằng refresh token (dùng một lần, Zalo trả refresh token mới)
 *   tại https://oauth.zaloapp.com/v4/oa/access_token (header secret_key; form app_id, refresh_token, grant_type).
 * - Mẫu: mỗi sự kiện một template ID + danh sách tham số "ten_tham_so={bien}" (tên tham số theo mẫu đã duyệt trên Zalo).
 */
final class Zns
{
    public const TOKEN_URL = 'https://oauth.zaloapp.com/v4/oa/access_token';

    /** Tham số mặc định khi chủ tiệm chưa khai báo (đổi được trong admin cho khớp mẫu đã duyệt). */
    public const DEFAULT_PARAMS = "order_code={code}\ncustomer_name={name}";

    /** Mã lỗi Zalo cho biết access token sai / hết hạn → làm mới rồi gửi lại. */
    private const TOKEN_ERRORS = [-124, -216, -14002];

    /** @return array<string, array{id:string, params:string}> */
    public static function templates(): array
    {
        $t = json_decode(Settings::get('zns_templates'), true);
        $out = [];
        foreach (is_array($t) ? $t : [] as $ev => $row) {
            if (is_array($row) && trim((string) ($row['id'] ?? '')) !== '') {
                $out[(string) $ev] = ['id' => trim((string) $row['id']), 'params' => (string) ($row['params'] ?? self::DEFAULT_PARAMS)];
            }
        }
        return $out;
    }

    /** @return null|array{id:string, params:string} */
    public static function templateFor(string $event): ?array
    {
        return self::templates()[$event] ?? null;
    }

    /**
     * "ten={bien}" mỗi dòng → template_data (hàm thuần). Dòng sai bị bỏ qua.
     * @return array<string, string>
     */
    public static function templateData(string $spec, array $vars): array
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }
        $out = [];
        foreach (preg_split('/\R/', $spec) ?: [] as $line) {
            if (!preg_match('/^\s*([A-Za-z0-9_]{1,60})\s*=\s*(.*?)\s*$/', $line, $m)) {
                continue;
            }
            $out[$m[1]] = mb_substr(strtr($m[2], $map), 0, 200);
        }
        return $out;
    }

    /** Kiểm danh sách tham số (admin). null = hợp lệ. */
    public static function checkParams(string $spec): ?string
    {
        foreach (preg_split('/\R/', trim($spec)) ?: [] as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*[A-Za-z0-9_]{1,60}\s*=/', $line)) {
                return 'Dòng ' . ($i + 1) . ' phải có dạng ten_tham_so={bien}';
            }
        }
        return null;
    }

    /** 0905123456 → 84905123456 (Zalo nhận số dạng quốc tế không dấu +). */
    public static function phone84(string $phone): string
    {
        return preg_match('/^0(\d{9})$/', $phone, $m) ? '84' . $m[1] : ltrim($phone, '+');
    }

    /** Access token còn dùng được, tự làm mới khi sắp hết hạn. */
    public static function accessToken(bool $forceRefresh = false): ?string
    {
        $token = Settings::secret('zns_access_token');
        $exp = Settings::get('zns_token_expires');
        $soon = $exp !== '' && $exp <= Clock::sql(Clock::now()->modify('+5 minutes'));
        if ($token !== '' && !$forceRefresh && !$soon) {
            return $token;
        }
        $refreshed = self::refresh();
        return $refreshed ?? ($token !== '' && !$forceRefresh ? $token : null);
    }

    /** Làm mới access token bằng refresh token. Lưu cả hai token mới (đã mã hoá). */
    public static function refresh(): ?string
    {
        $rt = Settings::secret('zns_refresh_token');
        $app = Settings::get('zns_app_id');
        $secret = Settings::secret('zns_secret');
        if ($rt === '' || $app === '' || $secret === '') {
            return null;
        }
        $r = HttpClient::postForm(self::TOKEN_URL, ['refresh_token' => $rt, 'app_id' => $app, 'grant_type' => 'refresh_token'], ['secret_key' => $secret]);
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($j) || empty($j['access_token']) || empty($j['refresh_token'])) {
            Log::error('zns_refresh_failed', ['status' => $r['status'], 'error' => is_array($j) ? ($j['error'] ?? null) : null]);
            return null;
        }
        Settings::setSecret('zns_access_token', (string) $j['access_token']);
        Settings::setSecret('zns_refresh_token', (string) $j['refresh_token']);
        Settings::set('zns_token_expires', Clock::sql(Clock::now()->modify('+' . max(60, (int) ($j['expires_in'] ?? 90000)) . ' seconds')));
        Settings::flush();
        return (string) $j['access_token'];
    }

    /** @return array{ok:bool, retry:bool, error:?string, id:?string} */
    public static function send(array $row): array
    {
        $data = json_decode((string) $row['data'], true);
        if (!is_array($data) || empty($data['template_id'])) {
            return ['ok' => false, 'retry' => false, 'error' => 'Thiếu template ID', 'id' => null];
        }
        $body = [
            'phone' => self::phone84((string) $row['recipient']),
            'template_id' => (string) $data['template_id'],
            'template_data' => (object) ($data['template_data'] ?? []),
            'tracking_id' => 'atn-' . $row['id'],
        ];
        $r = self::attempt($body, false);
        if ($r === null) {
            $r = self::attempt($body, true); // token hết hạn: làm mới rồi gửi lại một lần
        }
        return $r ?? ['ok' => false, 'retry' => false, 'error' => 'Access token Zalo không hợp lệ', 'id' => null];
    }

    /**
     * Gửi một lần. null = Zalo báo access token sai / hết hạn (người gọi làm mới rồi thử lại).
     * @return null|array{ok:bool, retry:bool, error:?string, id:?string}
     */
    private static function attempt(array $body, bool $forceRefresh): ?array
    {
        $token = self::accessToken($forceRefresh);
        if ($token === null) {
            return ['ok' => false, 'retry' => false, 'error' => 'Chưa có access token Zalo OA (hoặc làm mới thất bại)', 'id' => null];
        }
        $r = HttpClient::postJson(Settings::get('zns_endpoint'), $body, ['access_token' => $token]);
        if ($r['status'] === 0 || $r['status'] >= 500 || $r['status'] === 429) {
            return ['ok' => false, 'retry' => true, 'error' => 'HTTP ' . $r['status'] . ' ' . (string) $r['error'], 'id' => null];
        }
        $j = json_decode($r['body'], true);
        $code = is_array($j) && isset($j['error']) ? (int) $j['error'] : null;
        if ($code === 0) {
            return ['ok' => true, 'retry' => false, 'error' => null, 'id' => (string) ($j['data']['msg_id'] ?? '')];
        }
        if ($code !== null && in_array($code, self::TOKEN_ERRORS, true) && !$forceRefresh) {
            return null;
        }
        $msg = is_array($j) ? (string) ($j['message'] ?? '') : mb_substr($r['body'], 0, 200);
        return ['ok' => false, 'retry' => $code === -32, 'error' => 'Zalo lỗi ' . ($code ?? 'HTTP ' . $r['status']) . ': ' . $msg, 'id' => null];
    }
}
