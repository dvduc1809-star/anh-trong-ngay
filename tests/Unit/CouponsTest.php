<?php
use App\Clock;
use App\Coupons;
use App\Db;
use App\Orders;
use App\Schedule;

function coupon(array $over = []): array
{
    $row = $over + ['code' => 'GIAM10', 'kind' => 'percent', 'value' => 10, 'max_discount' => 0, 'min_subtotal' => 0, 'types' => '', 'size_ids' => '',
        'starts_at' => null, 'ends_at' => null, 'max_uses' => 0, 'max_per_phone' => 0, 'first_order_only' => 0, 'enabled' => 1, 'created_at' => Clock::sql()];
    $id = Db::insert('coupons', $row);
    return Db::one('SELECT * FROM coupons WHERE id = ?', [$id]);
}

/** Đơn chờ tiền có mã giảm giá. */
function coupon_order(string $code, string $phone = '0905123456', int $qty = 4): array
{
    $o = Orders::createDraft('vi');
    Orders::addPhoto($o, App\Images::store(make_jpeg(1800, 1200)), 'a.jpg');
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    return Orders::submit(Orders::find((int) $o['id']), [
        'items' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => $qty]], 'coupon' => $code,
        'method' => 'pickup', 'slot' => Schedule::current(1)[0]['value'], 'name' => 'Khách Mã', 'phone' => $phone,
    ]);
}

test('mã hợp lệ: đơn được giảm, ghi mã và số tiền giảm', function () {
    coupon();
    $r = coupon_order(' giam10 ');
    eq([], $r['errors']);
    eq(20000, (int) $r['order']['subtotal']);
    eq(2000, (int) $r['order']['discount']);
    eq(18000, (int) $r['order']['total']);
    eq('GIAM10', $r['order']['coupon_code']);
});

test('các lỗi mã: không có, tắt, chưa tới ngày, hết hạn, chưa đủ giá trị, không áp dụng khổ', function () {
    eq('not_found', Coupons::check('KHONGCO')['error']);
    coupon(['code' => 'TAT', 'enabled' => 0]);
    eq('not_found', Coupons::check('TAT')['error']);
    coupon(['code' => 'SAU', 'starts_at' => '2026-12-11 00:00:00']);
    eq('not_started', Coupons::check('SAU')['error']);
    coupon(['code' => 'CU', 'ends_at' => '2026-12-09 23:59:59']);
    eq('expired', Coupons::check('CU')['error']);
    coupon(['code' => 'LON', 'min_subtotal' => 50000]);
    eq(['ok' => false, 'error' => 'min_subtotal', 'min' => 50000], Coupons::check('LON', 20000));
    ok(Coupons::check('LON', 50000)['ok']);
    coupon(['code' => 'A4ONLY', 'size_ids' => '6']);
    eq('not_applicable', coupon_order('A4ONLY')['errors']['coupon']);
    App\Settings::set('coupons_enabled', '0');
    coupon(['code' => 'BAT']);
    eq('not_found', Coupons::check('BAT')['error'], 'tắt tính năng mã giảm giá');
});

test('lượt dùng: đơn giữ chỗ tính là đã dùng, hết hạn / huỷ thì trả lượt', function () {
    $c = coupon(['code' => 'MOTLAN', 'max_uses' => 1]);
    $a = coupon_order('MOTLAN', '0905000001');
    eq([], $a['errors']);
    eq('used_up', coupon_order('MOTLAN', '0905000002')['errors']['coupon']);
    // đơn đầu hết hạn giữ chỗ → trả lượt
    Clock::fix(new DateTimeImmutable('2026-12-10 10:20:00'));
    Orders::expireStale();
    eq(0, Coupons::usedCount((int) $c['id']));
    $b = coupon_order('MOTLAN', '0905000002');
    eq([], $b['errors']);
    Orders::transition((int) $b['order']['id'], 'cancelled', 'admin', 'test');
    eq(0, Coupons::usedCount((int) $c['id']), 'huỷ cũng trả lượt');
});

test('giới hạn mỗi số điện thoại và chỉ đơn đầu', function () {
    coupon(['code' => 'MOISDT', 'max_per_phone' => 1]);
    eq([], coupon_order('MOISDT', '0905111222')['errors']);
    eq('phone_limit', coupon_order('MOISDT', '+84 905 111 222')['errors']['coupon'], 'số chuẩn hoá giống nhau');
    eq([], coupon_order('MOISDT', '0905111333')['errors']);
    coupon(['code' => 'DAUTIEN', 'first_order_only' => 1]);
    eq('first_order', coupon_order('DAUTIEN', '0905111222')['errors']['coupon']);
    eq([], coupon_order('DAUTIEN', '0905999888')['errors']);
});

test('miễn phí giao và giảm tối đa', function () {
    coupon(['code' => 'FREESHIP', 'kind' => 'free_ship']);
    $o = Orders::createDraft('vi');
    Orders::addPhoto($o, App\Images::store(make_jpeg(1800, 1200)), 'a.jpg');
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $r = Orders::submit(Orders::find((int) $o['id']), [
        'items' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 2]], 'coupon' => 'FREESHIP', 'method' => 'ship', 'zone_id' => 1,
        'address' => '12 Trần Phú, Nha Trang', 'slot' => Schedule::current(1)[0]['value'], 'name' => 'Khách Ship', 'phone' => '0905123456',
    ]);
    eq([], $r['errors']);
    eq(0, (int) $r['order']['ship_fee']);
    eq(10000, (int) $r['order']['total']);
    coupon(['code' => 'TOIDA', 'kind' => 'percent', 'value' => 50, 'max_discount' => 3000]);
    eq(3000, (int) coupon_order('TOIDA', '0905222333')['order']['discount']);
});

test('thống kê lượt dùng và doanh thu theo đơn đã trả tiền', function () {
    $c = coupon(['code' => 'TK']);
    $r = coupon_order('TK');
    Orders::transition((int) $r['order']['id'], 'paid', 'admin');
    eq(['paid' => 1, 'revenue' => 18000, 'discount' => 2000], Coupons::stats()[(int) $c['id']]);
});
