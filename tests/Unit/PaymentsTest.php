<?php
use App\Clock;
use App\Db;
use App\Orders;
use App\Payments;
use App\Settings;
use App\Telegram;

function hook(array $body, string $key = 'k-test-123'): array
{
    return Payments::webhook($body + ['transferType' => 'in', 'accountNumber' => '1234567890'], 'Apikey ' . $key);
}

test('T06 · đúng số tiền, đúng nội dung → đã nhận tiền', function () {
    $o = make_order();
    $r = hook(['id' => 1, 'transferAmount' => 5000, 'content' => 'KHACH TEST chuyen tien IA0001 FT123']);
    eq('paid', $r['body']['result']);
    $x = Orders::find((int) $o['id']);
    eq('paid', $x['status']);
    eq(5000, (int) $x['paid_amount']);
    ok($x['paid_at'] !== null);
    ok(str_contains(Telegram::$sent[0] ?? '', 'IA-0001'), 'báo Telegram');
});

test('mã đơn viết nhiều kiểu vẫn khớp', function () {
    make_order();
    foreach (['IA-0001', 'ia 0001', 'Ck IA_0001 cam on', 'IA.0001'] as $c) {
        eq('IA0001', Payments::findCode($c), $c);
    }
    eq(null, Payments::findCode('XIA0001'));
    eq(null, Payments::findCode('IA00012'));
    eq(null, Payments::findCode('IA9999'), 'mã không tồn tại');
});

test('T07 · chuyển thiếu → cần kiểm, không tự in', function () {
    $o = make_order();
    eq('review', hook(['id' => 2, 'transferAmount' => 4000, 'content' => 'IA0001'])['body']['result']);
    $x = Orders::find((int) $o['id']);
    eq('review', $x['status']);
    ok(str_contains((string) $x['review_note'], "4.000\u{a0}₫ / cần 5.000\u{a0}₫"));
});

test('T07 · chuyển thiếu rồi chuyển bù đủ → đã nhận tiền', function () {
    $o = make_order();
    hook(['id' => 3, 'transferAmount' => 3000, 'content' => 'IA0001']);
    eq('paid', hook(['id' => 4, 'transferAmount' => 2000, 'content' => 'IA0001 bu'])['body']['result']);
    eq('paid', Orders::find((int) $o['id'])['status']);
});

test('T07 · chuyển thừa → cần kiểm', function () {
    $o = make_order();
    hook(['id' => 5, 'transferAmount' => 50000, 'content' => 'IA0001']);
    eq('review', Orders::find((int) $o['id'])['status']);
});

test('T07 · chuyển 2 lần cho đơn đã trả → giữ trạng thái, ghi chú cần kiểm', function () {
    $o = make_order();
    hook(['id' => 6, 'transferAmount' => 5000, 'content' => 'IA0001']);
    eq('extra', hook(['id' => 7, 'transferAmount' => 5000, 'content' => 'IA0001'])['body']['result']);
    $x = Orders::find((int) $o['id']);
    eq('paid', $x['status']);
    eq(10000, (int) $x['paid_amount']);
    ok(str_contains((string) $x['review_note'], 'Nhận thêm'));
});

test('T07 · sai nội dung → giao dịch chưa khớp, báo anh', function () {
    make_order();
    eq('unmatched', hook(['id' => 8, 'transferAmount' => 5000, 'content' => 'chuyen tien in anh'])['body']['result']);
    eq(1, count(Payments::unmatched()));
    ok(str_contains(end(Telegram::$sent), 'chưa khớp'));
});

test('T08 · tiền về sau khi đơn hết hạn → mở lại đơn, báo anh', function () {
    $o = make_order();
    Clock::fix(new DateTimeImmutable('2026-12-10 10:20:00'));
    Orders::expireStale();
    eq('expired', Orders::find((int) $o['id'])['status']);
    eq('paid', hook(['id' => 9, 'transferAmount' => 5000, 'content' => 'IA0001'])['body']['result']);
    $x = Orders::find((int) $o['id']);
    eq('paid', $x['status']);
    ok(str_contains((string) $x['review_note'], 'hết hạn'));
    ok(str_contains(end(Telegram::$sent), 'hết hạn'));
});

test('T09 · webhook gửi trùng chỉ tính một lần', function () {
    $o = make_order();
    hook(['id' => 10, 'transferAmount' => 5000, 'content' => 'IA0001']);
    eq('duplicate', hook(['id' => 10, 'transferAmount' => 5000, 'content' => 'IA0001'])['body']['result']);
    eq(5000, (int) Orders::find((int) $o['id'])['paid_amount']);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM payments'));
});

test('webhook: sai khoá, tắt khoá, tiền ra, tài khoản khác', function () {
    make_order();
    eq(401, hook(['id' => 11, 'transferAmount' => 5000, 'content' => 'IA0001'], 'sai')['status']);
    eq(401, Payments::webhook(['id' => 1], 'Bearer k-test-123')['status']);
    eq('ignored', hook(['id' => 12, 'transferAmount' => 5000, 'content' => 'IA0001', 'transferType' => 'out'])['body']['result']);
    eq('other_account', Payments::webhook(['id' => 13, 'transferAmount' => 5000, 'content' => 'IA0001', 'accountNumber' => '999'], 'Apikey k-test-123')['body']['result']);
    Settings::set('webhook_key', '');
    eq(503, hook(['id' => 14, 'transferAmount' => 5000, 'content' => 'IA0001'])['status']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM payments'), 'không ghi giao dịch nào');
});

test('tiền vào đơn đã huỷ → ghi chú, không đổi trạng thái', function () {
    $o = make_order();
    Orders::transition((int) $o['id'], 'cancelled', 'admin', 'khách huỷ');
    eq('extra', hook(['id' => 15, 'transferAmount' => 5000, 'content' => 'IA0001'])['body']['result']);
    eq('cancelled', Orders::find((int) $o['id'])['status']);
});

test('số tiền 0 hoặc thiếu mã giao dịch bị bỏ qua', function () {
    make_order();
    eq('ignored', hook(['id' => 16, 'transferAmount' => 0, 'content' => 'IA0001'])['body']['result']);
    eq('ignored', Payments::record('sepay', '', 5000, 'IA0001')['result']);
});
