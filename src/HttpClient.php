<?php
declare(strict_types=1);

namespace App;

/**
 * Gọi HTTP ra ngoài (Telegram, Zalo, SMS, Web Push). Một chỗ duy nhất để:
 * - đặt thời gian chờ ngắn (không làm treo cron / trang),
 * - thay bằng bản giả khi test (HttpClient::$fake nhận yêu cầu và trả về câu trả lời giả; mọi yêu cầu được ghi vào $log).
 */
final class HttpClient
{
    /** @var null|callable(array): array{status:int, body:string, headers?:array<string,string>} */
    public static $fake = null;

    /** @var list<array{method:string, url:string, headers:array<string,string>, body:string}> yêu cầu đã gửi (chỉ ghi khi dùng bản giả) */
    public static array $log = [];

    /**
     * @param array<string,string> $headers
     * @return array{status:int, body:string, headers:array<string,string>, error:?string}
     */
    public static function request(string $method, string $url, array $headers = [], string $body = '', int $timeout = 8): array
    {
        $req = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if (self::$fake !== null) {
            self::$log[] = $req;
            $r = (self::$fake)($req);
            return ['status' => (int) $r['status'], 'body' => (string) $r['body'], 'headers' => $r['headers'] ?? [], 'error' => null];
        }
        if (Config::get('env') === 'test') {
            // Test không bao giờ gọi mạng thật: thiếu bản giả là lỗi của test.
            return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'network disabled in test'];
        }
        $ch = curl_init($url);
        $hdr = [];
        foreach ($headers as $k => $v) {
            $hdr[] = $k . ': ' . $v;
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_HTTPHEADER => $hdr,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($body !== '' || $method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $res === false ? curl_error($ch) : null;
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($res) ? $res : '', 'headers' => $respHeaders, 'error' => $err];
    }

    /** @param array<string,string> $headers */
    public static function postJson(string $url, array $payload, array $headers = [], int $timeout = 8): array
    {
        return self::request('POST', $url, $headers + ['Content-Type' => 'application/json'],
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $timeout);
    }

    /** @param array<string,string> $headers */
    public static function postForm(string $url, array $fields, array $headers = [], int $timeout = 8): array
    {
        return self::request('POST', $url, $headers + ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($fields), $timeout);
    }
}
