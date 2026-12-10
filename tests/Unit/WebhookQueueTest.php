<?php
use App\Orders;
use App\Payments;

function clear_webhook_queue(): void
{
    foreach (glob(Payments::queueDir() . '/*.json') ?: [] as $f) {
        unlink($f);
    }
}

test('đang chờ cập nhật CSDL: webhook đúng khoá được cất vào hàng đợi, cron xử lý sau', function () {
    clear_webhook_queue();
    $o = make_order();
    $body = ['id' => 77, 'transferType' => 'in', 'accountNumber' => '1234567890', 'transferAmount' => 5000, 'content' => 'IA0001'];
    $r = Payments::webhook($body, 'Apikey k-test-123', true);
    eq(200, $r['status']);
    eq('queued', $r['body']['result']);
    eq('pending', Orders::find((int) $o['id'])['status'], 'chưa xử lý ngay');
    eq(1, count(glob(Payments::queueDir() . '/*.json') ?: []));
    eq(1, Payments::processQueue());
    eq('paid', Orders::find((int) $o['id'])['status']);
    eq(0, count(glob(Payments::queueDir() . '/*.json') ?: []), 'xử lý xong thì xoá khỏi hàng đợi');
    // ngân hàng gửi lại đúng giao dịch đó: không tính hai lần
    Payments::webhook($body, 'Apikey k-test-123', true);
    Payments::processQueue();
    eq(5000, (int) Orders::find((int) $o['id'])['paid_amount']);
});

test('đang chờ cập nhật CSDL: webhook sai khoá bị từ chối, không cất vào hàng đợi', function () {
    clear_webhook_queue();
    make_order();
    $r = Payments::webhook(['id' => 78, 'transferAmount' => 5000, 'content' => 'IA0001'], 'Apikey sai-khoa', true);
    eq(401, $r['status']);
    eq(0, count(glob(Payments::queueDir() . '/*.json') ?: []));
});
