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
        self::send(trim(sprintf(
            "Đơn mới đã thanh toán %s\n%d tấm (%s) · ~%d tờ A4\n%s · %s\n%s · %s\nTổng %s\n%s",
            Orders::displayCode($o['code']),
            $o['qty_total'],
            (string) $o['summary'],
            (int) $o['sheets'],
            $how,
            $slot,
            $o['name'],
            $o['phone'],
            Pricing::vnd((int) $o['total']),
            $extra
        )));
    }

    /** Đơn trả tiền mặt mới (SPEC 10.2): báo để tiệm biết đơn chưa thu tiền, giờ bắt đầu in. */
    public static function cashOrder(array $o): void
    {
        $slot = $o['slot_at'] ? date('H:i d/m', strtotime($o['slot_at'])) : '';
        $print = $o['print_after'] ? date('H:i d/m', strtotime($o['print_after'])) : '';
        self::send(sprintf(
            "Đơn TIỀN MẶT mới %s (chưa thu tiền)\n%d tấm (%s) · ~%d tờ A4\nLấy tại tiệm · %s\n%s · %s\nThu %s khi khách tới\nIn từ %s",
            Orders::displayCode($o['code']),
            $o['qty_total'],
            (string) $o['summary'],
            (int) $o['sheets'],
            $slot,
            $o['name'],
            $o['phone'],
            Pricing::vnd((int) $o['total']),
            $print
        ));
    }
}
