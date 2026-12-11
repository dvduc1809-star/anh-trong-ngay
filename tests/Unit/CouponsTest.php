<?php
use App\Clock;
use App\Coupons;
use App\Db;
use App\Orders;
use App\Payments;

function make_coupon(array $over = []): array
{
    $id = Db::insert('coupons', $over + [
        'code' => 'GIAM10', 'kind' => 'percent', 'value' => 10, 'max_discount' => 0, 'min_subtotal' => 0, 'product_types' => '', 'size_ids' => '',
        'starts_at' => null, 'ends_at' => null, 'max_uses' => 0, 'max_per_phone' => 0, 'first_order_only' => 0, 'enabled' => 1,
        'created_at' => Clock::sql(), 'updated_at' => Clock::sql(),
    ]);
    return Db::one('SELECT * FROM coupons WHERE id = ?', [$id]);
}

test('validate: bật/tắt, ngày bắt đầu/kết thúc, tổng lượt, lượt theo số điện thoại, đơn đầu tiên', function () {
    $base = ['now' => '2026-12-10 10:00:00', 'total_uses' => 0, 'phone_uses' => 0, 'phone_has_orders' => false];
    $c = make_coupon();
    eq(null, Coupons::validate($c, $base));
    eq('disabled', Coupons::validate(['enabled' => 0] + $c, $base));
    eq('not_started', Coupons::validate(['starts_at' => '2026-12-11 00:00:00'] + $c, $base));
    eq('expired', Coupons::validate(['ends_at' => '2026-12-09 23:59:59'] + $c, $base));
    eq(null, Coupons::validate(['ends_at' => '2026-12-10 23:59:59'] + $c, $base), 'còn trong ngày cuối');
    eq('used_up', Coupons::validate(['max_uses' => 3] + $c, ['total_uses' => 3] + $base));
    eq('phone_limit', Coupons::validate(['max_per_phone' => 1] + $c, ['phone_uses' => 1] + $base));
    eq(null, Coupons::validate(['max_per_phone' => 1] + $c, ['phone_uses' => null] + $base), 'chưa biết số điện thoại thì chưa kiểm');
    eq('first_order_only', Coupons::validate(['first_order_only' => 1] + $c, ['phone_has_orders' => true] + $base));
    eq('GIAM10', Coupons::normalize(' giam10 '));
    eq('ABC-1X', Coupons::normalize('abc-1;<x>'), 'bỏ ký tự lạ');
});

test('chốt đơn có mã: giảm giá, ghi lượt dùng (đang giữ), trả tiền → đã dùng', function () {
    make_coupon();
    $o = make_order(['coupon' => 'giam10', 'lines' => fn ($ph) => [['photo_id' => $ph[0]['id'], 'size_id' => 4, 'qty' => 3]]]);
    eq(30000, (int) $o['subtotal']);
    eq(3000, (int) $o['discount']);
    eq(27000, (int) $o['total']);
    eq('GIAM10', $o['coupon_code']);
    eq('held', Db::value('SELECT status FROM coupon_uses WHERE order_id = ?', [$o['id']]));
    Payments::record('sepay', 'C1', 27000, 'IA0001');
    eq('used', Db::value('SELECT status FROM coupon_uses WHERE order_id = ?', [$o['id']]));
    eq(['uses' => 1, 'used' => 1, 'revenue' => 27000, 'given' => 3000], Coupons::stats()[(int) Db::value('SELECT id FROM coupons')]);
});

test('đơn hết hạn hoặc bị huỷ thì trả lượt dùng', function () {
    make_coupon(['max_uses' => 1]);
    $o = make_order(['coupon' => 'GIAM10']);
    // mã đã hết lượt cho đơn khác
    $d = Orders::createDraft('vi');
    Orders::addPhoto($d, App\Images::store(make_jpeg(800, 600)), 'a.jpg');
    $in = ['lines' => lines_for((int) $d['id']), 'coupon' => 'GIAM10', 'method' => 'pickup', 'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách B', 'phone' => '0905999888'];
    eq('used_up', Orders::submit(Orders::find((int) $d['id']), $in)['errors']['coupon'] ?? null);
    Clock::fix(new DateTimeImmutable('2026-12-10 10:20:00'));
    Orders::expireStale();
    eq('released', Db::value('SELECT status FROM coupon_uses WHERE order_id = ?', [$o['id']]));
    $in['slot'] = App\Schedule::current(1)[0]['value'];
    eq([], Orders::submit(Orders::find((int) $d['id']), $in)['errors'], 'lượt đã được trả, đơn khác dùng được');
    Orders::transition((int) $d['id'], 'cancelled', 'admin', 'thử');
    eq('released', Db::value('SELECT status FROM coupon_uses WHERE order_id = ?', [$d['id']]));
});

test('mã giới hạn theo số điện thoại và chỉ đơn đầu tiên', function () {
    make_coupon(['code' => 'MOT', 'max_per_phone' => 1]);
    make_coupon(['code' => 'DAU', 'first_order_only' => 1]);
    make_order(['coupon' => 'MOT']);
    $err = function (string $code, string $phone): ?string {
        $d = Orders::createDraft('vi');
        Orders::addPhoto($d, App\Images::store(make_jpeg(800, 600)), 'a.jpg');
        $in = ['lines' => lines_for((int) $d['id']), 'coupon' => $code, 'method' => 'pickup', 'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách', 'phone' => $phone];
        return Orders::submit(Orders::find((int) $d['id']), $in)['errors']['coupon'] ?? null;
    };
    eq('phone_limit', $err('MOT', '+84 905 123 456'), 'cùng số (viết kiểu khác)');
    eq(null, $err('MOT', '0905000111'));
    eq('first_order_only', $err('DAU', '0905123456'), 'số này đã có đơn');
    eq(null, $err('DAU', '0912345678'));
});

test('mã sai / chưa đủ đơn tối thiểu thì không chốt được, báo đúng lý do', function () {
    make_coupon(['code' => 'TOITHIEU', 'kind' => 'amount', 'value' => 10000, 'min_subtotal' => 100000]);
    $d = Orders::createDraft('vi');
    Orders::addPhoto($d, App\Images::store(make_jpeg(800, 600)), 'a.jpg');
    $in = ['lines' => lines_for((int) $d['id']), 'method' => 'pickup', 'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách', 'phone' => '0905123456'];
    eq('not_found', Orders::submit(Orders::find((int) $d['id']), $in + ['coupon' => 'KHONGCO'])['errors']['coupon'] ?? null);
    eq('min_subtotal', Orders::submit(Orders::find((int) $d['id']), $in + ['coupon' => 'TOITHIEU'])['errors']['coupon'] ?? null);
    eq('draft', Orders::find((int) $d['id'])['status']);
});

test('báo giá bản nháp: mã hợp lệ, số tờ, gợi ý bậc giá', function () {
    make_coupon(['code' => 'FREESHIP', 'kind' => 'free_ship']);
    $d = Orders::createDraft('vi');
    Orders::addPhoto($d, App\Images::store(make_jpeg(800, 600)), 'a.jpg');
    $r = Orders::quoteDraft(Orders::find((int) $d['id']), ['lines' => lines_for((int) $d['id'], 3, 17), 'coupon' => 'freeship', 'method' => 'ship', 'zone_id' => 1]);
    $q = $r['quote'];
    eq(true, $q['coupon']['ok']);
    eq([85000, 0, 15000, 85000], [$q['pricing']['subtotal'], $q['pricing']['ship_fee'], $q['pricing']['ship_discount'], $q['pricing']['total']]);
    eq(6, $q['sheets']);
    eq(['size_id' => 3, 'need' => 3, 'price' => 4500], $q['hint']);
});

test('mã giảm 100%: đơn 0đ được xác nhận luôn, không cần chuyển khoản', function () {
    make_coupon(['code' => 'FREE', 'value' => 100]);
    $o = make_order(['coupon' => 'FREE']);
    eq([0, 'paid'], [(int) $o['total'], $o['status']]);
    eq('used', Db::value('SELECT status FROM coupon_uses WHERE order_id = ?', [$o['id']]));
});
