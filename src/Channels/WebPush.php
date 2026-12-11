<?php
declare(strict_types=1);

namespace App\Channels;

use App\Clock;
use App\Config;
use App\Crypto;
use App\Db;
use App\HttpClient;
use App\Notify;
use App\Settings;

/**
 * Web Push (SPEC 10.1) viết bằng PHP thuần + OpenSSL, không cần thư viện ngoài:
 * - Khoá VAPID (RFC 8292): cặp khoá EC P-256; máy chủ ký JWT ES256 gửi kèm mỗi tin.
 * - Mã hoá nội dung (RFC 8291 + RFC 8188, kiểu "aes128gcm"): ECDH với khoá của trình duyệt, HKDF-SHA256, AES-128-GCM.
 * - Chỉ gửi tới máy chủ push của các trình duyệt lớn (danh sách HOSTS) để địa chỉ khách gửi lên không thể bị dùng
 *   để bắt máy chủ của tiệm gọi tới nơi khác (chống SSRF).
 */
final class WebPush
{
    /** Máy chủ push được phép. Mục bắt đầu bằng "." là đuôi tên miền. */
    public const HOSTS = [
        'fcm.googleapis.com', 'android.googleapis.com',                 // Chrome, Edge (Android), Opera, Samsung Internet
        'updates.push.services.mozilla.com', 'push.services.mozilla.com', // Firefox
        'web.push.apple.com', '.push.apple.com',                         // Safari (macOS, iOS ≥ 16.4 khi đã thêm vào màn hình chính)
        '.notify.windows.com',                                           // Edge (Windows)
    ];

    private const OID_EC = '2a8648ce3d0201';
    private const OID_P256 = '2a8648ce3d030107';

    public static function allowedEndpoint(string $url): bool
    {
        if (strlen($url) > 1000) {
            return false;
        }
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !isset($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if (isset($p['port']) && (int) $p['port'] !== 443) {
            return false;
        }
        $host = strtolower((string) $p['host']);
        foreach (self::HOSTS as $h) {
            if ($h[0] === '.' ? str_ends_with($host, $h) && strlen($host) > strlen($h) : $host === $h) {
                return true;
            }
        }
        return false;
    }

    /** Kiểm đăng ký trình duyệt gửi lên. @return null|array{endpoint:string, p256dh:string, auth:string} */
    public static function validSubscription(mixed $sub): ?array
    {
        if (!is_array($sub) || !is_string($sub['endpoint'] ?? null) || !is_array($sub['keys'] ?? null)) {
            return null;
        }
        $endpoint = trim($sub['endpoint']);
        $p256 = (string) ($sub['keys']['p256dh'] ?? '');
        $auth = (string) ($sub['keys']['auth'] ?? '');
        $pk = Crypto::unb64url($p256);
        $ak = Crypto::unb64url($auth);
        if (!self::allowedEndpoint($endpoint) || $pk === false || strlen($pk) !== 65 || $pk[0] !== "\x04" || $ak === false || strlen($ak) !== 16) {
            return null;
        }
        if (self::publicKey($pk) === null) {
            return null; // điểm không nằm trên đường cong
        }
        return ['endpoint' => $endpoint, 'p256dh' => Crypto::b64url($pk), 'auth' => Crypto::b64url($ak)];
    }

    // ------------------------------------------------------------------ khoá

    /** Sinh cặp khoá VAPID mới. @return array{public:string, private:string} dạng base64url (65 byte / 32 byte) */
    public static function generateKeys(): array
    {
        [$d, $pub] = self::newKeyPair();
        return ['public' => Crypto::b64url($pub), 'private' => Crypto::b64url($d)];
    }

    /** @return array{0:string, 1:string, 2:\OpenSSLAsymmetricKey} [d 32 byte, điểm công khai 65 byte, khoá] */
    private static function newKeyPair(): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($k === false) {
            throw new \RuntimeException('Không sinh được khoá EC (OpenSSL)');
        }
        $ec = (array) (openssl_pkey_get_details($k)['ec'] ?? []);
        $pad = fn (string $b): string => str_pad($b, 32, "\0", STR_PAD_LEFT);
        return [$pad((string) $ec['d']), "\x04" . $pad((string) $ec['x']) . $pad((string) $ec['y']), $k];
    }

    private static function derLen(int $n): string
    {
        return $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n));
    }

    private static function pem(string $der, string $label): string
    {
        return "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n";
    }

    /** Khoá công khai OpenSSL từ điểm 65 byte (dạng SubjectPublicKeyInfo). */
    public static function publicKey(string $point): ?\OpenSSLAsymmetricKey
    {
        $alg = "\x30\x13\x06\x07" . hex2bin(self::OID_EC) . "\x06\x08" . hex2bin(self::OID_P256);
        $bits = "\x03" . self::derLen(strlen($point) + 1) . "\x00" . $point;
        $der = "\x30" . self::derLen(strlen($alg) + strlen($bits)) . $alg . $bits;
        $k = @openssl_pkey_get_public(self::pem($der, 'PUBLIC KEY'));
        return $k === false ? null : $k;
    }

    /** Khoá bí mật OpenSSL từ d (32 byte) + điểm công khai (dạng SEC1 "EC PRIVATE KEY"). */
    public static function privateKey(string $d, string $point): ?\OpenSSLAsymmetricKey
    {
        $der = "\x30\x77\x02\x01\x01\x04\x20" . $d . "\xa0\x0a\x06\x08" . hex2bin(self::OID_P256) . "\xa1\x44\x03\x42\x00" . $point;
        $k = @openssl_pkey_get_private(self::pem($der, 'EC PRIVATE KEY'));
        return $k === false ? null : $k;
    }

    // ------------------------------------------------------------------ VAPID

    /** Chữ ký DER (SEQUENCE{INTEGER r, INTEGER s}) → r||s 64 byte. */
    public static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    /** r||s 64 byte → DER (dùng khi kiểm chữ ký trong test). */
    public static function rawToDer(string $raw): string
    {
        $int = function (string $b): string {
            $b = ltrim($b, "\0");
            if ($b === '' || (ord($b[0]) & 0x80)) {
                $b = "\0" . $b;
            }
            return "\x02" . chr(strlen($b)) . $b;
        };
        $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32, 32));
        return "\x30" . chr(strlen($seq)) . $seq;
    }

    public static function jwt(string $audience, string $subject, int $exp, string $d, string $pub): string
    {
        $h = Crypto::b64url((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $p = Crypto::b64url((string) json_encode(['aud' => $audience, 'exp' => $exp, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
        $key = self::privateKey($d, $pub);
        if ($key === null || !openssl_sign($h . '.' . $p, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Không ký được VAPID JWT');
        }
        return $h . '.' . $p . '.' . Crypto::b64url(self::derToRaw($sig));
    }

    /** "sub" của VAPID: mailto email của tiệm (cấu hình) hoặc địa chỉ web. */
    public static function subject(): string
    {
        $s = trim(Settings::get('vapid_subject'));
        if ($s !== '') {
            return str_starts_with($s, 'mailto:') || str_starts_with($s, 'https://') ? $s : 'mailto:' . $s;
        }
        $base = Config::baseUrl();
        return str_starts_with($base, 'https://') ? $base : 'mailto:admin@example.invalid';
    }

    // ------------------------------------------------------------------ mã hoá nội dung

    /**
     * Mã hoá theo RFC 8291 (aes128gcm). $uaPublic: điểm 65 byte của trình duyệt; $auth: 16 byte.
     * $asKey / $salt chỉ truyền khi test cần kết quả cố định.
     * @param null|array{0:string,1:string,2:\OpenSSLAsymmetricKey} $asKey
     */
    public static function encrypt(string $payload, string $uaPublic, string $auth, ?array $asKey = null, ?string $salt = null): string
    {
        [, $asPublic, $asPriv] = $asKey ?? self::newKeyPair();
        $salt ??= random_bytes(16);
        $peer = self::publicKey($uaPublic);
        if ($peer === null) {
            throw new \InvalidArgumentException('Khoá trình duyệt không hợp lệ');
        }
        $ecdh = openssl_pkey_derive($peer, $asPriv, 32);
        if ($ecdh === false) {
            throw new \RuntimeException('ECDH lỗi');
        }
        $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPublic . $asPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ct === false) {
            throw new \RuntimeException('AES-GCM lỗi');
        }
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $ct . $tag;
    }

    // ------------------------------------------------------------------ gửi

    /** @return array{ok:bool, retry:bool, error:?string, id:?string} */
    public static function send(array $row): array
    {
        $subId = (int) substr((string) $row['recipient'], 4);
        $sub = $row['event'] === 'test' ? json_decode((string) $row['data'], true)['sub'] ?? null : Db::one('SELECT * FROM push_subscriptions WHERE id = ?', [$subId]);
        if (!is_array($sub)) {
            return ['ok' => false, 'retry' => false, 'error' => 'Trình duyệt đã huỷ đăng ký', 'id' => null];
        }
        $endpoint = (string) $sub['endpoint'];
        if (!self::allowedEndpoint($endpoint)) {
            return ['ok' => false, 'retry' => false, 'error' => 'Địa chỉ push không được phép', 'id' => null];
        }
        $pub = Crypto::unb64url(Settings::get('vapid_public'));
        $d = Crypto::unb64url(Settings::secret('vapid_private'));
        $ua = Crypto::unb64url((string) $sub['p256dh']);
        $auth = Crypto::unb64url((string) $sub['auth']);
        if ($pub === false || $d === false || $ua === false || $auth === false || strlen($pub) !== 65 || strlen($d) !== 32) {
            return ['ok' => false, 'retry' => false, 'error' => 'Thiếu hoặc sai khoá VAPID', 'id' => null];
        }
        $data = json_decode((string) $row['data'], true);
        $payload = is_array($data) && isset($data['body']) ? $data : ['title' => Settings::get('shop_name'), 'body' => (string) $row['body'], 'url' => '/'];
        unset($payload['sub']);
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > 3000) {
            $payload['body'] = mb_substr((string) $payload['body'], 0, 600);
            $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $p = (array) parse_url($endpoint);
        $aud = 'https://' . $p['host'];
        $jwt = self::jwt($aud, self::subject(), Clock::now()->getTimestamp() + 12 * 3600, $d, $pub);
        $urgent = in_array($row['event'], Notify::URGENT, true);
        $headers = [
            'Authorization' => 'vapid t=' . $jwt . ', k=' . Crypto::b64url($pub),
            'TTL' => $urgent ? '3600' : '86400',
            'Urgency' => $urgent ? 'high' : 'normal',
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
        ];
        if (isset($payload['tag']) && preg_match('/^[A-Za-z0-9_\-]{1,32}$/', (string) $payload['tag'])) {
            $headers['Topic'] = (string) $payload['tag']; // tin mới của cùng đơn thay tin cũ chưa tới máy khách
        }
        $r = HttpClient::request('POST', $endpoint, $headers, self::encrypt($json, $ua, $auth), 10);
        $code = $r['status'];
        if ($code >= 200 && $code < 300) {
            if ($row['event'] !== 'test') {
                Db::run('UPDATE push_subscriptions SET fails = 0, last_ok_at = ? WHERE id = ?', [Clock::sql(), $subId]);
            }
            return ['ok' => true, 'retry' => false, 'error' => null, 'id' => $r['headers']['location'] ?? null];
        }
        if ($code === 404 || $code === 410) {
            if ($row['event'] !== 'test') {
                Db::run('DELETE FROM push_subscriptions WHERE id = ?', [$subId]); // trình duyệt đã huỷ / hết hạn đăng ký
            }
            return ['ok' => false, 'retry' => false, 'error' => 'Đăng ký đã hết hạn (' . $code . ')', 'id' => null];
        }
        $retry = $code === 0 || $code === 429 || $code >= 500;
        return ['ok' => false, 'retry' => $retry, 'error' => 'HTTP ' . $code . ($r['error'] ? ' ' . $r['error'] : '') . ' ' . mb_substr($r['body'], 0, 200), 'id' => null];
    }
}
