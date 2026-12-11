<?php
declare(strict_types=1);

namespace App;

final class Payments
{
    /** Tìm mã đơn trong nội dung chuyển khoản, chấp nhận "IA0412", "IA-0412", "ia 0412". */
    public static function findCode(string $content): ?string
    {
        if (preg_match_all('/(?<![A-Z0-9])IA[\s\-_.]?(\d{4,7})(?!\d)/i', $content, $m)) {
            foreach ($m[1] as $digits) {
                $code = 'IA' . $digits;
                if (Db::value('SELECT 1 FROM orders WHERE code = ?', [$code])) {
                    return $code;
                }
            }
        }
        return null;
    }

    /**
     * Ghi nhận một giao dịch tiền vào. An toàn khi gọi lặp lại (cùng mã giao dịch chỉ tính một lần).
     * @return array{result:string, order_code:?string}
     */
    public static function record(string $provider, string $txnId, int $amount, string $content): array
    {
        if ($txnId === '' || $amount <= 0) {
            return ['result' => 'ignored', 'order_code' => null];
        }
        return Db::tx(function () use ($provider, $txnId, $amount, $content): array {
            $exists = Db::one('SELECT id FROM payments WHERE provider = ? AND provider_txn_id = ? FOR UPDATE', [$provider, $txnId]);
            if ($exists !== null) {
                return ['result' => 'duplicate', 'order_code' => null];
            }
            $code = self::findCode($content);
            $order = $code ? Db::one('SELECT * FROM orders WHERE code = ? FOR UPDATE', [$code]) : null;
            Db::insert('payments', [
                'provider' => $provider,
                'provider_txn_id' => mb_substr($txnId, 0, 64),
                'order_id' => $order['id'] ?? null,
                'amount' => $amount,
                'content' => mb_substr($content, 0, 500),
                'matched' => $order ? 1 : 0,
                'received_at' => Clock::sql(),
            ]);
            if ($order === null) {
                Telegram::send("Tiền vào chưa khớp đơn nào: " . Pricing::vnd($amount) . "\nNội dung: " . mb_substr($content, 0, 120));
                return ['result' => 'unmatched', 'order_code' => null];
            }
            return ['result' => self::apply($order, $amount), 'order_code' => $order['code']];
        });
    }

    private static function apply(array $o, int $amount): string
    {
        $id = (int) $o['id'];
        $paid = (int) $o['paid_amount'] + $amount;
        $total = (int) $o['total'];
        Db::run('UPDATE orders SET paid_amount = ?, updated_at = ? WHERE id = ?', [$paid, Clock::sql(), $id]);
        $code = Orders::displayCode($o['code']);

        if (in_array($o['status'], ['pending', 'expired', 'review'], true)) {
            if ($paid === $total) {
                $late = $o['status'] === 'expired';
                $note = $late ? 'Tiền về sau khi đơn hết hạn — kiểm tra lại giờ hẹn' : null;
                $after = Orders::transition($id, 'paid', 'ngân hàng', $note, ['review_note' => $note]);
                Telegram::orderPaid($after, $late ? '⚠ ' . $note : '');
                return 'paid';
            }
            $note = sprintf('Đã nhận %s / cần %s', Pricing::vnd($paid), Pricing::vnd($total));
            if ($o['status'] !== 'review') {
                Orders::transition($id, 'review', 'ngân hàng', $note, ['review_note' => $note]);
            } else {
                Db::run('UPDATE orders SET review_note = ? WHERE id = ?', [$note, $id]);
                Orders::event($id, 'review', 'review', 'ngân hàng', $note);
            }
            Telegram::send("Đơn {$code} cần kiểm: {$note}");
            return 'review';
        }
        // Đơn đã trả tiền có khoản cần thu thêm (sau khi sửa đơn): đủ tiền thì đóng khoản đó
        $charge = (int) Db::value("SELECT COALESCE(SUM(amount),0) FROM order_adjustments WHERE order_id = ? AND kind = 'charge' AND status = 'open'", [$id]);
        if ($charge > 0 && $o['status'] !== 'cancelled') {
            $o['paid_amount'] = $paid;
            if (Orders::netPaid($o) >= $total) {
                Db::run("UPDATE order_adjustments SET status = 'done', done_at = ? WHERE order_id = ? AND kind = 'charge' AND status = 'open'", [Clock::sql(), $id]);
                Orders::event($id, $o['status'], $o['status'], 'ngân hàng', 'Đã thu thêm ' . Pricing::vnd($amount));
                Telegram::send("Đơn {$code}: khách đã chuyển khoản thu thêm " . Pricing::vnd($amount));
                return 'charge_paid';
            }
            $note = sprintf('Nhận thêm %s, còn thiếu %s', Pricing::vnd($amount), Pricing::vnd($total - Orders::netPaid($o)));
            Orders::event($id, $o['status'], $o['status'], 'ngân hàng', $note);
            Telegram::send("Đơn {$code}: {$note}");
            return 'charge_partial';
        }
        // Đơn đã trả đủ / đã huỷ mà vẫn nhận thêm tiền
        $note = sprintf('Nhận thêm %s (tổng đã nhận %s / đơn %s)', Pricing::vnd($amount), Pricing::vnd($paid), Pricing::vnd($total));
        Db::run('UPDATE orders SET review_note = ? WHERE id = ?', [$note, $id]);
        Orders::event($id, $o['status'], $o['status'], 'ngân hàng', $note);
        Telegram::send("Đơn {$code} ({$o['status']}) nhận thêm tiền: {$note}");
        return 'extra';
    }

    /**
     * Webhook theo định dạng SePay. Header: "Authorization: Apikey <khoá>".
     * Khi CSDL đang chờ cập nhật ($queue = true), webhook hợp lệ được cất vào hàng đợi file
     * để cron xử lý sau khi cập nhật xong — không mất tin báo tiền về.
     * @return array{status:int, body:array<string,mixed>}
     */
    public static function webhook(array $body, string $authHeader, bool $queue = false): array
    {
        $auth = self::authorize($authHeader);
        if ($auth !== null) {
            return $auth;
        }
        if ($queue) {
            self::enqueue($body);
            return ['status' => 200, 'body' => ['success' => true, 'result' => 'queued']];
        }
        return self::handle($body);
    }

    /** @return null|array{status:int, body:array<string,mixed>} null nếu khoá đúng */
    private static function authorize(string $authHeader): ?array
    {
        $key = Settings::get('webhook_key');
        if ($key === '') {
            return ['status' => 503, 'body' => ['success' => false, 'error' => 'webhook_disabled']];
        }
        if (!preg_match('/^Apikey\s+(.+)$/i', trim($authHeader), $m) || !hash_equals($key, trim($m[1]))) {
            return ['status' => 401, 'body' => ['success' => false, 'error' => 'unauthorized']];
        }
        return null;
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private static function handle(array $body): array
    {
        if (($body['transferType'] ?? 'in') !== 'in') {
            return ['status' => 200, 'body' => ['success' => true, 'result' => 'ignored']];
        }
        $acct = (string) ($body['accountNumber'] ?? '');
        $mine = Settings::get('bank_account');
        if ($acct !== '' && $mine !== '' && $acct !== $mine) {
            return ['status' => 200, 'body' => ['success' => true, 'result' => 'other_account']];
        }
        $txn = (string) ($body['id'] ?? $body['referenceCode'] ?? '');
        $amount = (int) ($body['transferAmount'] ?? 0);
        $content = (string) ($body['content'] ?? $body['description'] ?? '');
        $r = Payments::record('sepay', $txn, $amount, $content);
        return ['status' => 200, 'body' => ['success' => true] + $r];
    }

    public static function queueDir(): string
    {
        $d = Config::storage('webhook-queue');
        if (!is_dir($d)) {
            mkdir($d, 0750, true);
        }
        return $d;
    }

    private static function enqueue(array $body): void
    {
        $name = sprintf('%s-%s.json', Clock::now()->format('YmdHis'), bin2hex(random_bytes(6)));
        file_put_contents(self::queueDir() . '/' . $name, json_encode($body, JSON_UNESCAPED_UNICODE), LOCK_EX);
        Log::info('webhook_queued', ['file' => $name]);
    }

    /** Xử lý webhook đã cất trong lúc cập nhật CSDL (cron gọi). Trả về số tin đã xử lý. */
    public static function processQueue(): int
    {
        $n = 0;
        $files = glob(self::queueDir() . '/*.json') ?: [];
        sort($files);
        foreach ($files as $f) {
            $body = json_decode((string) file_get_contents($f), true);
            if (is_array($body)) {
                self::handle($body);
            }
            @unlink($f);
            $n++;
        }
        return $n;
    }

    public static function unmatched(int $limit = 20): array
    {
        return Db::all('SELECT * FROM payments WHERE matched = 0 ORDER BY id DESC LIMIT ' . max(1, $limit));
    }
}
