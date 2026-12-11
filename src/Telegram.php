<?php
declare(strict_types=1);

namespace App;

final class Telegram
{
    /** @var list<string> tin đã gửi — dùng cho test */
    public static array $sent = [];

    public static function send(string $text): bool
    {
        self::$sent[] = $text;
        $token = Settings::get('telegram_token');
        $chat = Settings::get('telegram_chat_id');
        if ($token === '' || $chat === '' || Config::get('env') === 'test') {
            return false;
        }
        $ch = curl_init('https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => 'true']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false || $code !== 200) {
            Log::error('telegram_failed', ['code' => $code]);
            return false;
        }
        return true;
    }

    public static function orderPaid(array $o, string $extra = ''): void
    {
        $slot = $o['slot_at'] ? date('H:i d/m', strtotime($o['slot_at'])) : '';
        $how = $o['method'] === 'ship' ? 'Giao: ' . ($o['zone_name'] ?? '') : 'Lấy tại tiệm';
        $items = Orders::items((int) $o['id']);
        $addons = [];
        foreach ($items as $i) {
            foreach ($i['addon_list'] as $a) {
                $addons[$a['name']] = ($addons[$a['name']] ?? 0) + (int) $i['qty'];
            }
        }
        $addonText = implode(', ', array_map(fn ($n, $q) => mb_strtolower((string) $n) . ' ' . $q, array_keys($addons), $addons));
        self::send(trim(sprintf(
            "Đơn mới đã thanh toán %s\n%s · ~%d tờ A4%s\n%s · %s\n%s · %s\nTổng %s%s\n%s",
            Orders::displayCode($o['code']),
            Orders::summary($items),
            (int) $o['sheets_est'],
            $addonText !== '' ? ' · ' . $addonText : '',
            $how,
            $slot,
            $o['name'],
            $o['phone'],
            Pricing::vnd((int) $o['total']),
            $o['coupon_code'] ? ' (mã ' . $o['coupon_code'] . ' −' . Pricing::vnd((int) $o['discount']) . ')' : '',
            $extra
        )));
    }
}
