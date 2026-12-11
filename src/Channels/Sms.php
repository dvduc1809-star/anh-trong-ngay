<?php
declare(strict_types=1);

namespace App\Channels;

use App\HttpClient;
use App\Settings;

/**
 * SMS (SPEC 10.1), chỉ cho số Việt Nam. Hai nhà cung cấp:
 * - "esms": eSMS.vn, tin chăm sóc khách hàng qua brandname (SmsType 2), theo tài liệu API công khai:
 *   POST https://rest.esms.vn/MainService.svc/json/SendMultipleMessage_V4_post_json/
 *   {ApiKey, SecretKey, Phone, Content, Brandname, SmsType:"2", IsUnicode:"0", Sandbox, RequestId} → {"CodeResult":"100", "SMSID":…}.
 *   Lưu ý: nội dung tin CSKH phải khớp mẫu đã đăng ký với nhà mạng (xem docs/HANDOFF.md).
 * - "http": nhà cung cấp khác — POST JSON {"to":"84…","message":"…"} tới địa chỉ chủ tiệm nhập, kèm header Authorization tuỳ chọn;
 *   mã 2xx là thành công.
 */
final class Sms
{
    public const ESMS_URL = 'https://rest.esms.vn/MainService.svc/json/SendMultipleMessage_V4_post_json/';
    public const PROVIDERS = ['esms' => 'eSMS.vn', 'http' => 'Nhà cung cấp khác (HTTP JSON)'];

    /** Mã lỗi eSMS nên thử lại (lỗi phía nhà cung cấp, quá tải). */
    private const ESMS_RETRY = ['99', '146'];

    /** @return array{ok:bool, retry:bool, error:?string, id:?string} */
    public static function send(array $row): array
    {
        $phone = (string) $row['recipient'];
        $text = (string) $row['body'];
        if (Settings::get('sms_provider') === 'http') {
            $headers = [];
            $auth = Settings::secret('sms_auth');
            if ($auth !== '') {
                $headers['Authorization'] = $auth;
            }
            $r = HttpClient::postJson(Settings::get('sms_url'), ['to' => Zns::phone84($phone), 'message' => $text, 'ref' => 'atn-' . $row['id']], $headers);
            if ($r['status'] >= 200 && $r['status'] < 300) {
                return ['ok' => true, 'retry' => false, 'error' => null, 'id' => null];
            }
            return ['ok' => false, 'retry' => $r['status'] === 0 || $r['status'] === 429 || $r['status'] >= 500,
                'error' => 'HTTP ' . $r['status'] . ' ' . mb_substr($r['body'], 0, 200), 'id' => null];
        }
        $r = HttpClient::postJson(self::ESMS_URL, [
            'ApiKey' => Settings::secret('sms_api_key'),
            'SecretKey' => Settings::secret('sms_secret_key'),
            'Phone' => $phone,
            'Content' => $text,
            'Brandname' => Settings::get('sms_brandname'),
            'SmsType' => '2',
            'IsUnicode' => '0',
            'Sandbox' => Settings::get('sms_sandbox') === '1' ? '1' : '0',
            'RequestId' => 'atn-' . $row['id'] . '-' . (int) $row['attempts'],
        ]);
        if ($r['status'] === 0 || $r['status'] >= 500) {
            return ['ok' => false, 'retry' => true, 'error' => 'HTTP ' . $r['status'] . ' ' . (string) $r['error'], 'id' => null];
        }
        $j = json_decode($r['body'], true);
        $code = is_array($j) ? (string) ($j['CodeResult'] ?? '') : '';
        if ($code === '100') {
            return ['ok' => true, 'retry' => false, 'error' => null, 'id' => (string) ($j['SMSID'] ?? '')];
        }
        return ['ok' => false, 'retry' => in_array($code, self::ESMS_RETRY, true),
            'error' => 'eSMS ' . ($code !== '' ? $code : 'HTTP ' . $r['status']) . ': ' . (is_array($j) ? (string) ($j['ErrorMessage'] ?? '') : mb_substr($r['body'], 0, 200)), 'id' => null];
    }
}
