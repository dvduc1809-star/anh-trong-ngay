<?php
declare(strict_types=1);

namespace App;

final class Telegram
{
    /** @var list<string> tin đã xếp gửi — dùng cho test */
    public static array $sent = [];

    /**
     * Danh sách chat ID (SPEC 10.2: nhiều người / nhóm nhận tin). Nhập cách nhau bằng dấu phẩy, khoảng trắng hoặc xuống dòng.
     * @return list<string>
     */
    public static function chatIds(?string $raw = null): array
    {
        $raw ??= Settings::get('telegram_chat_id');
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $id) {
            if (preg_match('/^(-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/', $id) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return array_slice($out, 0, 10);
    }

    /**
     * Báo cho tiệm: xếp một tin cho mỗi chat ID vào hàng đợi (gửi ngay sau khi trả trang, hoặc ở lượt cron kế tiếp; lỗi thì thử lại).
     * Trả về false khi chưa cấu hình Telegram.
     */
    public static function send(string $text): bool
    {
        self::$sent[] = $text;
        if (Settings::secret('telegram_token') === '') {
            return false;
        }
        $chats = self::chatIds();
        foreach ($chats as $chat) {
            Notify::shop($chat, mb_substr($text, 0, 4000));
        }
        return $chats !== [];
    }

    /**
     * Gửi một tin tới một chat (bộ gửi của hàng đợi).
     * @return array{ok:bool, retry:bool, error:?string, id:?string}
     */
    public static function deliverRow(array $row): array
    {
        $token = Settings::secret('telegram_token');
        if ($token === '') {
            return ['ok' => false, 'retry' => false, 'error' => 'Chưa có bot token', 'id' => null];
        }
        $r = HttpClient::postForm('https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage',
            ['chat_id' => (string) $row['recipient'], 'text' => (string) $row['body'], 'disable_web_page_preview' => 'true'], [], 8);
        if ($r['status'] === 200) {
            $j = json_decode($r['body'], true);
            return ['ok' => true, 'retry' => false, 'error' => null, 'id' => is_array($j) ? (string) ($j['result']['message_id'] ?? '') : null];
        }
        $j = json_decode($r['body'], true);
        $desc = is_array($j) ? (string) ($j['description'] ?? '') : '';
        // 400 (chat không tồn tại), 401 (sai token), 403 (bot bị chặn / chưa vào nhóm): lỗi cấu hình, không thử lại
        $retry = $r['status'] === 0 || $r['status'] === 429 || $r['status'] >= 500;
        return ['ok' => false, 'retry' => $retry, 'error' => 'Telegram ' . ($r['status'] ?: 'mạng') . ($desc !== '' ? ': ' . $desc : ($r['error'] ? ': ' . $r['error'] : '')), 'id' => null];
    }

    /**
     * Nút "Gửi thử" trong admin: gửi ngay tới từng chat ID và báo kết quả từng chat.
     * @return array<string, array{ok:bool, error:?string}>
     */
    public static function test(string $text): array
    {
        $out = [];
        foreach (self::chatIds() as $chat) {
            $out[$chat] = Notify::sendTest('telegram', $chat, $text);
        }
        return $out;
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
