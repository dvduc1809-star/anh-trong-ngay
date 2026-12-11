<?php
// Giai đoạn 2: đơn nhiều dòng, giá theo bậc, tuỳ chọn thêm, mã giảm giá, số tờ, in lại đơn.
use App\Clock;
use App\Coupons;
use App\Db;
use App\HttpException;
use App\Images;
use App\Orders;
use App\Schedule;
use App\Settings;

function oi_draft(array $sizes = [[3000, 2000]]): array
{
    $o = Orders::createDraft('vi');
    foreach ($sizes as [$w, $h]) {
        Orders::addPhoto($o, Images::store(make_jpeg($w, $h)), "p{$w}.jpg");
    }
    return Orders::find((int) $o['id']);
}

function oi_in(array $items, array $over = []): array
{
    return $over + ['items' => $items, 'method' => 'pickup', 'slot' => Schedule::current(1)[0]['value'] ?? '',
        'name' => 'Khách Test', 'phone' => '0905123456', 'note' => ''];
}

function oi_coupon(array $over = []): int
{
    return Db::insert('coupons', $over + ['code' => 'GIAM10', 'kind' => 'percent', 'value' => 10, 'max_discount' => 0, 'min_subtotal' => 0,
        'products' => '', 'size_ids' => '', 'starts_at' => null, 'ends_at' => null, 'max_uses' => 0, 'per_phone' => 0,
        'first_order_only' => 0, 'enabled' => 1, 'created_at' => Clock::sql(), 'updated_at' => Clock::sql()]);
}

test('một đơn nhiều khổ: cùng một ảnh in 2 tấm 10×15 + 1 tấm 13×18', function () {
    $o = oi_draft([[3000, 2000]]);
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $r = Orders::submit($o, oi_in([
        ['photo_id' => $pid, 'size_id' => 3, 'qty' => 2],
        ['photo_id' => $pid, 'size_id' => 4, 'qty' => 1, 'addons' => [1]],
    ]));
    eq([], $r['errors']);
    $items = Orders::items((int) $o['id']);
    eq(['10×15', '13×18'], array_column($items, 'size_name'));
    eq([10000, 12000], array_map(fn ($i) => (int) $i['line_total'], $items));
    eq(22000, (int) $r['order']['total']);
    eq(3, (int) $r['order']['qty_total']);
    eq(1, (int) $r['order']['sheets_est'], '2 tấm 10×15 nằm ngang hàng + 1 tấm 13×18 xoay ngang bên dưới: vừa 1 tờ');
    eq('2 × 10×15 · 1 × 13×18', Orders::summary($items));
    eq(1, count(Orders::photos((int) $o['id'])), 'ảnh dùng chung không bị nhân đôi');
});

test('giá theo bậc tính theo tổng số tấm cùng khổ trong đơn', function () {
    $o = oi_draft([[3000, 2000], [3000, 2000]]);
    $ph = Orders::photos((int) $o['id']);
    $r = Orders::submit($o, oi_in([
        ['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 12],
        ['photo_id' => $ph[1]['id'], 'size_id' => 3, 'qty' => 8],
    ]));
    eq([], $r['errors']);
    eq([4500, 4500], array_map(fn ($i) => (int) $i['unit_price'], Orders::items((int) $o['id'])), 'đủ 20 tấm 10×15 → 4.500đ/tấm');
    eq(90000, (int) $r['order']['total']);
    eq(7, (int) $r['order']['sheets_est']);
});

test('dòng 0 tấm bị bỏ; ảnh không có dòng nào bị xoá khỏi đơn', function () {
    $o = oi_draft([[3000, 2000], [3000, 2000]]);
    $ph = Orders::photos((int) $o['id']);
    $r = Orders::submit($o, oi_in([['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 1], ['photo_id' => $ph[1]['id'], 'size_id' => 3, 'qty' => 0]]));
    eq([], $r['errors']);
    eq(1, count(Orders::photos((int) $o['id'])));
    eq(null, Images::path('uploads', $ph[1]['file']));
});

test('tuỳ chọn thêm không áp dụng cho khổ / đã tắt → báo lỗi, không tạo đơn', function () {
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    Db::run("UPDATE addons SET size_ids = '1' WHERE id = 1");
    $r = Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 1, 'addons' => [1]]]));
    eq('addon', $r['errors']['items'] ?? null);
    $r = Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 1, 'addons' => [99]]]));
    eq('addon', $r['errors']['items'] ?? null);
    eq('draft', Orders::find((int) $o['id'])['status']);
});

test('loại sản phẩm bị tắt thì khổ của nó không đặt được; khổ ảnh thẻ không đặt qua dòng in ảnh', function () {
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    Db::run("UPDATE product_types SET enabled = 0 WHERE code = 'print'");
    $r = Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 1]]));
    eq('size', $r['errors']['items'] ?? null);
    Db::run("UPDATE product_types SET enabled = 1 WHERE code = 'print'");
    $sid = Db::insert('sizes', ['product' => 'id_photo', 'name' => '3×4', 'w_mm' => 30, 'h_mm' => 40, 'price' => 20000, 'enabled' => 1, 'sort' => 9, 'media_id' => 1]);
    $r = Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => $sid, 'qty' => 1]]));
    eq('size', $r['errors']['items'] ?? null);
});

test('giới hạn số dòng mỗi ảnh và tổng số tấm', function () {
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $lines = array_fill(0, Orders::MAX_LINES_PER_PHOTO + 1, ['photo_id' => $pid, 'size_id' => 3, 'qty' => 1]);
    eq('too_many', Orders::submit($o, oi_in($lines))['errors']['items'] ?? null);
    eq('qty', Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 100]]))['errors']['items'] ?? null);
    eq('qty', Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 'abc']]))['errors']['items'] ?? null);
});

test('mã giảm giá: giảm %, ghi vào đơn, tính lượt dùng; đơn hết hạn trả lượt', function () {
    $cid = oi_coupon(['max_uses' => 1]);
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $r = Orders::submit($o, oi_in([['photo_id' => $pid, 'size_id' => 4, 'qty' => 3]], ['coupon' => ' giam10 ']));
    eq([], $r['errors']);
    eq(30000, (int) $r['order']['subtotal']);
    eq(3000, (int) $r['order']['discount']);
    eq(27000, (int) $r['order']['total']);
    eq('GIAM10', $r['order']['coupon_code']);
    eq(1, Coupons::uses($cid, null)['total']);
    // lượt đã hết: đơn khác dùng mã bị từ chối
    $o2 = oi_draft();
    $r2 = Orders::submit($o2, oi_in([['photo_id' => Orders::photos((int) $o2['id'])[0]['id'], 'size_id' => 3, 'qty' => 1]], ['coupon' => 'GIAM10']));
    eq('used_up', $r2['errors']['coupon'] ?? null);
    eq('draft', Orders::find((int) $o2['id'])['status']);
    // đơn đầu hết hạn giữ chỗ → trả lượt
    Clock::fix(new DateTimeImmutable('2026-12-10 10:20:00'));
    Orders::expireStale();
    eq(0, Coupons::uses($cid, null)['total']);
    eq([], Orders::submit($o2, oi_in([['photo_id' => Orders::photos((int) $o2['id'])[0]['id'], 'size_id' => 3, 'qty' => 1]], ['coupon' => 'GIAM10']))['errors']);
});

test('mã giảm giá: sai mã, hết hạn, chưa tới ngày, chưa đủ giá trị, tắt, lượt theo số điện thoại, đơn đầu tiên', function () {
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $sub = fn (string $code, array $over = []) => Orders::submit(Orders::find((int) $o['id']), oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 2]], ['coupon' => $code] + $over))['errors']['coupon'] ?? 'ok';
    eq('not_found', $sub('KHONGCO'));
    oi_coupon(['code' => 'CU', 'ends_at' => '2026-12-09 23:59:59']);
    eq('expired', $sub('CU'));
    oi_coupon(['code' => 'MOI', 'starts_at' => '2026-12-11 00:00:00']);
    eq('not_started', $sub('MOI'));
    oi_coupon(['code' => 'LON', 'min_subtotal' => 50000]);
    eq('min_subtotal', $sub('LON'));
    oi_coupon(['code' => 'TAT', 'enabled' => 0]);
    eq('disabled', $sub('TAT'));
    oi_coupon(['code' => 'A4ONLY', 'size_ids' => '6']);
    eq('not_applicable', $sub('A4ONLY'));
    $phoneCoupon = oi_coupon(['code' => 'MOTLAN', 'per_phone' => 1]);
    $first = oi_coupon(['code' => 'DAUTIEN', 'first_order_only' => 1, 'kind' => 'amount', 'value' => 3000]);
    make_order(['coupon' => 'MOTLAN', 'phone' => '0905123456']);
    eq('per_phone', $sub('MOTLAN'));
    eq('ok', $sub('MOTLAN', ['phone' => '0912000111']), 'số khác vẫn dùng được');
    ok($phoneCoupon > 0 && $first > 0);
});

test('mã chỉ đơn đầu tiên; mã miễn phí giao; giảm tối đa', function () {
    oi_coupon(['code' => 'DAUTIEN', 'first_order_only' => 1, 'kind' => 'amount', 'value' => 3000]);
    oi_coupon(['code' => 'FREESHIP', 'kind' => 'freeship', 'value' => 0]);
    oi_coupon(['code' => 'MAX5K', 'kind' => 'percent', 'value' => 50, 'max_discount' => 5000]);
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $line = [['photo_id' => $pid, 'size_id' => 4, 'qty' => 2]];
    eq(5000, (int) Orders::quote($o, oi_in($line, ['coupon' => 'MAX5K']))['quote']['discount']);
    $q = Orders::quote($o, oi_in($line, ['coupon' => 'FREESHIP', 'method' => 'ship', 'zone_id' => 1]));
    eq(['ok', 0, 20000], [$q['coupon']['status'], $q['quote']['ship_fee'], $q['quote']['total']]);
    eq('ship_only', Orders::quote($o, oi_in($line, ['coupon' => 'FREESHIP']))['coupon']['status']);
    eq('ok', Orders::quote($o, oi_in($line, ['coupon' => 'DAUTIEN']))['coupon']['status']);
    make_order(['phone' => '0905123456']);
    eq('first_order', Orders::quote($o, oi_in($line, ['coupon' => 'DAUTIEN']))['coupon']['status']);
    eq('ok', Orders::quote($o, oi_in($line, ['coupon' => 'DAUTIEN', 'phone' => '']))['coupon']['status'], 'chưa biết số điện thoại thì để khi chốt mới kiểm');
});

test('miễn phí giao so với số tiền SAU giảm giá', function () {
    Settings::set('free_ship_from', '30000');
    oi_coupon(['code' => 'G5K', 'kind' => 'amount', 'value' => 5000]);
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $in = oi_in([['photo_id' => $pid, 'size_id' => 4, 'qty' => 3]], ['method' => 'ship', 'zone_id' => 1, 'address' => 'Khách sạn ABC']);
    eq(0, Orders::quote($o, $in)['quote']['ship_fee'], '30.000đ đủ miễn phí giao');
    $q = Orders::quote($o, $in + ['coupon' => 'G5K'])['quote'];
    eq([5000, 15000, 40000], [$q['discount'], $q['ship_fee'], $q['total']], 'sau giảm còn 25.000đ → tính phí giao');
});

test('báo giá: số tờ, khung giờ theo số tờ, gợi ý bậc giá; không ghi gì vào CSDL', function () {
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $q = Orders::quote($o, oi_in([['photo_id' => $pid, 'size_id' => 3, 'qty' => 17]]));
    ok($q['ok']);
    eq(6, $q['sheets']);
    eq(['need' => 3, 'unit' => 4500, 'min_qty' => 20], $q['quote']['hints'][3]);
    ok(count($q['slots']) > 0);
    eq('draft', Orders::find((int) $o['id'])['status']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM order_items'));
});

test('công suất theo tờ: đơn nhiều tờ không vào được ngày đã gần đầy', function () {
    Settings::set('daily_cap_sheets', '10');
    make_order([], [[3000, 2000]]); // 1 tờ hôm nay
    $o = oi_draft();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $big = [['photo_id' => $pid, 'size_id' => 3, 'qty' => 30]]; // 10 tờ
    $slots = Orders::quote($o, oi_in($big))['slots'];
    ok($slots !== [] && $slots[0]['day'] === 1, 'hôm nay còn 9 tờ → dời sang ngày mai');
    $r = Orders::submit($o, oi_in($big, ['slot' => '2026-12-10 18:00']));
    eq('unavailable', $r['errors']['slot'] ?? null);
});

test('giao tận nơi: sẵn sàng → đang giao → xong; nhận tại tiệm: sẵn sàng → xong', function () {
    $ship = make_order(['method' => 'ship', 'zone_id' => 1, 'address' => 'Khách sạn ABC, phòng 12']);
    foreach (['paid', 'printing', 'printed', 'ready'] as $st) {
        Orders::transition((int) $ship['id'], $st, 'admin');
    }
    $ship = Orders::find((int) $ship['id']);
    eq('shipping', Orders::next($ship));
    $pick = make_order();
    eq('paid', Orders::next($pick));
    eq('done', Orders::next(['status' => 'ready', 'method' => 'pickup']));
    eq(null, Orders::next(['status' => 'done', 'method' => 'pickup']));
});

test('In lại đơn này: bản nháp mới, ảnh được chép (file mới), giữ khổ / số tấm / khung cắt', function () {
    $o = make_order(['laminate' => true, 'photos' => []], [[3000, 2000], [2000, 3000]]);
    $r = Orders::reorder($o);
    $d = $r['order'];
    eq('draft', $d['status']);
    ok($d['track_token'] !== $o['track_token']);
    eq(2, count($r['photos']));
    $old = array_column(Orders::photos((int) $o['id']), 'file');
    foreach ($r['photos'] as $p) {
        ok(!in_array($p['file'], $old, true), 'tên file mới');
        ok(Images::path('uploads', $p['file']) !== null);
    }
    eq(2, count($r['items']));
    eq([3, 1, [1]], [$r['items'][0]['size_id'], $r['items'][0]['qty'], $r['items'][0]['addons']]);
    $sub = Orders::submit($d, oi_in($r['items']));
    eq([], $sub['errors']);
    eq((int) $o['total'], (int) $sub['order']['total']);
});

test('In lại: ảnh đã xoá theo hạn thì báo photos_deleted', function () {
    $o = make_order();
    Clock::fix(new DateTimeImmutable('2026-12-18 10:00:00'));
    Orders::cleanup();
    throws(HttpException::class, fn () => Orders::reorder(Orders::find((int) $o['id'])), 'photos_deleted');
    ok(!Orders::photosKept(Orders::find((int) $o['id'])));
});

test('EXIF: đọc ngày chụp, bỏ ngày vô lý', function () {
    eq('2026-11-30 08:15:02', Images::parseExifDate('2026:11:30 08:15:02'));
    eq(null, Images::parseExifDate('0000:00:00 00:00:00'));
    eq(null, Images::parseExifDate('2026:02:30 08:15:02'));
    eq(null, Images::parseExifDate('1985:01:01 00:00:00'));
    eq(null, Images::parseExifDate('2030:01:01 00:00:00'));
    eq(null, Images::parseExifDate('<script>'));
});
