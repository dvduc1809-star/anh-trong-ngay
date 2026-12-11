<?php
use App\Clock;
use App\Db;
use App\HttpException;
use App\Images;
use App\Orders;
use App\Schedule;
use App\Settings;

function draft_with(array $sizes = [[3000, 2000]]): array
{
    $o = Orders::createDraft('vi');
    foreach ($sizes as [$w, $h]) {
        Orders::addPhoto($o, Images::store(make_jpeg($w, $h)), "p{$w}.jpg");
    }
    return Orders::find((int) $o['id']);
}
function base_input(array $over = []): array
{
    return $over + ['size_id' => 3, 'fit_mode' => 'fill', 'laminate' => false, 'photos' => [], 'method' => 'pickup',
        'slot' => Schedule::current(1)[0]['value'], 'name' => 'Khách Test', 'phone' => '0905123456', 'note' => ''];
}

test('chốt đơn: tính tiền, mã đơn, hạn giữ 15 phút', function () {
    $o = draft_with([[3000, 2000], [2000, 3000]]);
    $ph = Orders::photos((int) $o['id']);
    $r = Orders::submit($o, base_input(['laminate' => true, 'photos' => [['id' => $ph[0]['id'], 'qty' => 2], ['id' => $ph[1]['id'], 'qty' => 3]]]));
    eq([], $r['errors']);
    $x = $r['order'];
    eq('pending', $x['status']);
    eq('IA0001', $x['code']);
    eq(5, (int) $x['qty_total']);
    $items = Orders::items((int) $x['id']);
    eq(2, count($items));
    eq([5000, 2000, 10000 + 4000], [(int) $items[0]['unit_price'], (int) $items[0]['addon_price'], (int) $items[0]['line_total']]);
    eq(35000, (int) $x['total']);
    eq('5×10×15 · Ép plastic ×5', $x['summary']);
    eq(2, (int) $x['sheets_est'], '5 tấm 10×15, 3 tấm mỗi tờ');
    eq('2026-12-10 10:15:00', $x['expires_at']);
    eq('0905123456', $x['phone']);
    eq('pickup', $x['method']);
    eq(null, $x['address']);
});

test('mã đơn tăng dần, không trùng', function () {
    $a = make_order();
    $b = make_order();
    eq('IA0001', $a['code']);
    eq('IA0002', $b['code']);
    eq('IA-0002', Orders::displayCode($b['code']));
});

test('giao tận nơi: phí khu vực và địa chỉ', function () {
    $o = draft_with();
    $r = Orders::submit($o, base_input(['method' => 'ship', 'zone_id' => 2, 'address' => 'Khách sạn ABC, phòng 1203']));
    eq([], $r['errors']);
    eq(25000, (int) $r['order']['ship_fee']);
    eq(30000, (int) $r['order']['total']);
    eq('Bắc sông Cái, phía Nam thành phố', $r['order']['zone_name']);
});

test('bắt lỗi từng trường', function () {
    $o = draft_with();
    $r = Orders::submit($o, base_input(['size_id' => 99, 'method' => 'ship', 'zone_id' => 99, 'address' => 'x', 'slot' => '2020-01-01 10:00', 'name' => 'A', 'phone' => '123', 'note' => str_repeat('a', 501)]));
    eq(['size', 'zone', 'address', 'slot', 'name', 'phone', 'note'], array_keys($r['errors']));
    eq('draft', Orders::find((int) $o['id'])['status'], 'đơn chưa bị đổi');
});

test('thiếu cách nhận', function () {
    $r = Orders::submit(draft_with(), base_input(['method' => '']));
    ok(isset($r['errors']['method']));
});

test('không có ảnh thì không chốt được', function () {
    $r = Orders::submit(Orders::createDraft('vi'), base_input());
    eq('empty', $r['errors']['photos'] ?? null);
});

test('ảnh đặt 0 tấm bị bỏ khỏi đơn', function () {
    $o = draft_with([[3000, 2000], [3000, 2000]]);
    $ph = Orders::photos((int) $o['id']);
    $r = Orders::submit($o, base_input(['photos' => [['id' => $ph[0]['id'], 'qty' => 0], ['id' => $ph[1]['id'], 'qty' => 1]]]));
    eq(1, count(Orders::photos((int) $o['id'])));
    eq(1, (int) $r['order']['qty_total']);
});

test('ảnh của đơn khác không được tính', function () {
    $other = draft_with();
    $oph = Orders::photos((int) $other['id'])[0];
    $o = draft_with();
    $r = Orders::submit($o, base_input(['photos' => [['id' => $oph['id'], 'qty' => 50]]]));
    eq(1, (int) $r['order']['qty_total']);
});

test('T05 · khung cắt sai tỉ lệ được tính lại theo khổ', function () {
    $o = draft_with([[3000, 2000]]);
    $ph = Orders::photos((int) $o['id'])[0];
    Orders::submit($o, base_input(['size_id' => 6, 'photos' => [['id' => $ph['id'], 'qty' => 1, 'crop' => ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100]]]]));
    $p = Orders::items((int) $o['id'])[0];
    $c = Images::defaultCrop(3000, 2000, 210, 297);
    near($c['w'], (float) $p['crop_w'], 0.001);
    near($c['x'], (float) $p['crop_x'], 0.001);
});

test('T12 · đổi giá khi khách đang đặt: đơn đã chốt giữ giá cũ', function () {
    $o = make_order();
    Db::run('UPDATE sizes SET price = 9000 WHERE id = 3');
    eq(5000, (int) Orders::items((int) $o['id'])[0]['unit_price']);
    eq(5000, (int) Orders::find((int) $o['id'])['total']);
});

test('T11 · tạm ngưng nhận đơn thì không chốt được', function () {
    $o = draft_with();
    $in = base_input();
    Settings::set('accepting', '0');
    throws(HttpException::class, fn () => Orders::submit($o, $in), 'not_accepting');
});

test('chưa cài tài khoản ngân hàng thì không chốt được', function () {
    $o = draft_with();
    $in = base_input();
    Settings::set('bank_account', '');
    throws(HttpException::class, fn () => Orders::submit($o, $in), 'payment_not_configured');
});

test('chốt đơn 2 lần (bấm đúp) bị chặn', function () {
    $o = draft_with();
    Orders::submit($o, base_input());
    throws(HttpException::class, fn () => Orders::submit(Orders::find((int) $o['id']), base_input()), 'already_submitted');
});

test('khung giờ vừa hết chỗ thì báo lỗi slot', function () {
    Settings::set('daily_cap_sheets', '1');
    make_order(); // giữ 1 tờ cho ngày hôm nay
    $o = draft_with();
    $r = Orders::submit($o, base_input(['slot' => '2026-12-10 12:00']));
    ok(isset($r['errors']['slot']));
});

test('giới hạn số ảnh mỗi đơn', function () {
    Settings::set('max_photos', '2');
    $o = draft_with([[400, 300], [400, 300]]);
    throws(HttpException::class, fn () => Orders::addPhoto($o, Images::store(make_jpeg(400, 300)), 'x.jpg'), 'too_many_photos');
});

test('không thêm/xoá ảnh sau khi đã chốt', function () {
    $o = make_order();
    throws(HttpException::class, fn () => Orders::addPhoto($o, Images::store(make_jpeg(400, 300)), 'x.jpg'), 'not_draft');
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    throws(HttpException::class, fn () => Orders::removePhoto($o, $pid), 'not_draft');
});

test('xoá ảnh khỏi bản nháp xoá cả file', function () {
    $o = draft_with();
    $p = Orders::photos((int) $o['id'])[0];
    Orders::removePhoto($o, (int) $p['id']);
    eq(null, Images::path('uploads', $p['file']));
    eq([], Orders::photos((int) $o['id']));
});

test('khoá bản nháp sai thì không truy cập được', function () {
    $o = Orders::createDraft('vi');
    throws(HttpException::class, fn () => Orders::draftFor($o['track_token'], str_repeat('0', 32)), 'not_found');
    eq($o['id'], Orders::draftFor($o['track_token'], $o['draft_token'])['id']);
});

test('chuyển trạng thái chỉ theo đúng thứ tự', function () {
    $o = make_order();
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'printing', 'admin'), 'bad_transition');
    Orders::transition((int) $o['id'], 'paid', 'admin');
    Orders::transition((int) $o['id'], 'printing', 'admin');
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'ready', 'admin'), 'bad_transition');
    Orders::transition((int) $o['id'], 'printed', 'admin');
    Orders::transition((int) $o['id'], 'ready', 'admin');
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'shipping', 'admin'), 'bad_transition');
    $x = Orders::transition((int) $o['id'], 'done', 'admin');
    eq('done', $x['status']);
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'cancelled', 'admin'), 'bad_transition');
    eq(['pending', 'paid', 'printing', 'printed', 'ready', 'done'], array_column(Orders::events((int) $o['id']), 'to_status'));
});

test('H2 · đơn chưa trả tiền hết hạn sau 15 phút', function () {
    $o = make_order();
    Clock::fix(new DateTimeImmutable('2026-12-10 10:14:00'));
    eq(0, Orders::expireStale());
    Clock::fix(new DateTimeImmutable('2026-12-10 10:16:00'));
    eq(1, Orders::expireStale());
    eq('expired', Orders::find((int) $o['id'])['status']);
});

test('H2 · ảnh tự xoá sau 7 ngày, nháp bỏ dở xoá sau 1 ngày', function () {
    $o = make_order();
    $file = Orders::photos((int) $o['id'])[0]['file'];
    $d = draft_with();
    $dfile = Orders::photos((int) $d['id'])[0]['file'];
    Clock::fix(new DateTimeImmutable('2026-12-11 10:01:00'));
    $r = Orders::cleanup();
    eq(1, $r['drafts']);
    eq(null, Orders::find((int) $d['id']));
    eq(null, Images::path('uploads', $dfile));
    ok(Images::path('uploads', $file) !== null, 'ảnh đơn thật còn');
    Clock::fix(new DateTimeImmutable('2026-12-17 10:01:00'));
    eq(1, Orders::cleanup()['photos']);
    eq(null, Images::path('uploads', $file));
    eq('', Orders::photos((int) $o['id'])[0]['file']);
    ok(Orders::find((int) $o['id']) !== null, 'đơn vẫn giữ trong lịch sử');
});

/** Đơn nhiều dòng: trả về [đơn, id ảnh]. */
function multi_order(array $items, array $over = [], int $photos = 2): array
{
    $o = draft_with(array_fill(0, $photos, [3000, 2000]));
    $ids = array_map(fn ($p) => (int) $p['id'], Orders::photos((int) $o['id']));
    $items = array_map(fn ($it) => ['photo_id' => $ids[$it[0]], 'size_id' => $it[1], 'qty' => $it[2]] + ($it[3] ?? []), $items);
    $r = Orders::submit($o, ['items' => $items] + $over + base_input());
    return [$r, $ids];
}

test('đơn nhiều dòng: một ảnh hai khổ, giá theo bậc, tóm tắt, số tờ', function () {
    [$r, $ids] = multi_order([[0, 3, 12], [0, 4, 1, ['addons' => [1], 'fit_mode' => 'fit']], [1, 3, 10]]);
    eq([], $r['errors']);
    $o = $r['order'];
    $items = Orders::items((int) $o['id']);
    eq(3, count($items));
    eq([$ids[0], $ids[0], $ids[1]], array_map(fn ($i) => (int) $i['photo_id'], $items));
    eq(4500, (int) $items[0]['unit_price'], '22 tấm 10×15 → bậc 20');
    eq(4500, (int) $items[2]['unit_price']);
    eq([10000, 2000, 'fit'], [(int) $items[1]['unit_price'], (int) $items[1]['addon_price'], $items[1]['fit_mode']]);
    eq(22 * 4500 + 12000, (int) $o['total']);
    eq(23, (int) $o['qty_total']);
    eq('22×10×15 · 1×13×18 · Ép plastic ×1', $o['summary']);
    eq(8, (int) $o['sheets_est'], '22 tấm 10×15 + 1 tấm 13×18: tấm 10×15 lẻ ghép chung tờ với 13×18');
    eq(['x' => 0.0, 'y' => 0.0, 'w' => 100.0, 'h' => 100.0], ['x' => (float) $items[1]['crop_x'], 'y' => (float) $items[1]['crop_y'], 'w' => (float) $items[1]['crop_w'], 'h' => (float) $items[1]['crop_h']], 'giữ trọn: lấy cả ảnh');
});

test('ảnh không có dòng nào bị bỏ khỏi đơn; tuỳ chọn không áp dụng cho khổ thì báo lỗi; khổ đang tắt báo lỗi', function () {
    [$r, $ids] = multi_order([[1, 3, 1]]);
    eq([], $r['errors']);
    eq([$ids[1]], array_map(fn ($p) => (int) $p['id'], Orders::photos((int) $r['order']['id'])));
    Db::run("UPDATE addons SET size_ids = '4' WHERE code = 'laminate'");
    App\Catalog::flush();
    [$r2] = multi_order([[0, 3, 1, ['addons' => [1]]]]);
    eq('invalid', $r2['errors']['addon'] ?? null);
    Db::run('UPDATE sizes SET enabled = 0 WHERE id = 5');
    App\Catalog::flush();
    [$r3] = multi_order([[0, 5, 1]]);
    eq('invalid', $r3['errors']['size'] ?? null);
    Db::run("UPDATE product_types SET enabled = 0 WHERE code = 'print'");
    App\Catalog::flush();
    [$r4] = multi_order([[0, 3, 1]]);
    eq('invalid', $r4['errors']['size'] ?? null, 'loại sản phẩm tắt');
});

test('chủ tiệm sửa đơn chờ tiền: tính lại giá, ghi lịch sử, không tạo khoản thu thêm', function () {
    [$r] = multi_order([[0, 3, 2], [1, 3, 1]]);
    $o = $r['order'];
    $item = Orders::items((int) $o['id'])[1];
    throws(HttpException::class, fn () => Orders::editItem((int) $o['id'], (int) $item['id'], 4, 2, 'chủ', ' '), 'reason_required');
    $x = Orders::editItem((int) $o['id'], (int) $item['id'], 4, 2, 'chủ', 'Khách nhờ đổi khổ');
    eq(10000 + 20000, (int) $x['total']);
    eq('2×10×15 · 2×13×18', $x['summary']);
    $it = Orders::items((int) $o['id'])[1];
    eq(['13×18', 2, 10000], [$it['size_name'], (int) $it['qty'], (int) $it['unit_price']]);
    $c = Images::defaultCrop(3000, 2000, 130, 180);
    near($c['w'], (float) $it['crop_w'], 0.01, 'khung cắt theo khổ mới');
    eq([], Orders::adjustments((int) $o['id']));
    $ev = Orders::events((int) $o['id']);
    ok(str_contains((string) end($ev)['note'], 'Khách nhờ đổi khổ'));
    // bỏ dòng
    Orders::editItem((int) $o['id'], (int) $item['id'], 4, 0, 'chủ', 'Bỏ');
    eq(1, count(Orders::items((int) $o['id'])));
    $last = (int) Orders::items((int) $o['id'])[0]['id'];
    throws(HttpException::class, fn () => Orders::editItem((int) $o['id'], $last, 3, 0, 'chủ', 'x'), 'last_line');
});

test('sửa đơn đã trả tiền: khoản thu thêm → khách chuyển khoản → tự đóng; giảm → khoản cần hoàn → ghi nhận hoàn', function () {
    [$r] = multi_order([[0, 3, 2]]);
    $id = (int) $r['order']['id'];
    App\Payments::webhook(['id' => 9001, 'transferType' => 'in', 'accountNumber' => '1234567890', 'transferAmount' => 10000, 'content' => 'IA0001'], 'Apikey k-test-123');
    eq('paid', Orders::find($id)['status']);
    $item = (int) Orders::items($id)[0]['id'];
    Orders::editItem($id, $item, 4, 2, 'chủ', 'Đổi sang 13×18');
    eq(20000, (int) Orders::find($id)['total']);
    eq(10000, Orders::amountDue(Orders::find($id)));
    // sửa lần nữa: khoản cũ bị huỷ, tạo khoản mới đúng chênh lệch
    Orders::editItem($id, $item, 4, 3, 'chủ', 'Thêm 1 tấm');
    eq(20000, Orders::amountDue(Orders::find($id)));
    eq(['void', 'open'], array_column(Orders::adjustments($id), 'status'));
    $w = App\Payments::webhook(['id' => 9002, 'transferType' => 'in', 'accountNumber' => '1234567890', 'transferAmount' => 20000, 'content' => 'IA0001 bu'], 'Apikey k-test-123');
    eq('charge_paid', $w['body']['result']);
    eq(0, Orders::amountDue(Orders::find($id)));
    eq(30000, Orders::netPaid(Orders::find($id)));
    // giảm còn 1 tấm 13×18 → cần hoàn 20.000
    Orders::editItem($id, $item, 4, 1, 'chủ', 'Khách lấy 1 tấm');
    $adj = Orders::adjustments($id);
    eq(['refund', 20000, 'open'], [end($adj)['kind'], (int) end($adj)['amount'], end($adj)['status']]);
    throws(HttpException::class, fn () => Orders::recordRefund($id, 50000, 'quá', '', 'chủ'), 'more_than_paid');
    Orders::recordRefund($id, 20000, 'Hoàn chênh lệch', 'FT123', 'chủ');
    $adj = Orders::adjustments($id);
    eq(['done', 'FT123'], [end($adj)['status'], end($adj)['ref']]);
    eq(10000, Orders::netPaid(Orders::find($id)));
    // đã in thì không sửa được
    Orders::transition($id, 'printing', 'admin');
    throws(HttpException::class, fn () => Orders::editItem($id, $item, 3, 1, 'chủ', 'x'), 'not_editable');
});

test('admin xác nhận tay: ghi nhận số tiền đã nhận; thu thêm bằng tiền mặt', function () {
    [$r] = multi_order([[0, 3, 2]]);
    $id = (int) $r['order']['id'];
    Orders::transition($id, 'paid', 'admin', 'Admin xác nhận đã nhận tiền');
    eq(10000, (int) Orders::find($id)['paid_amount']);
    Orders::editItem($id, (int) Orders::items($id)[0]['id'], 3, 3, 'chủ', 'Thêm 1 tấm');
    $adj = Orders::adjustments($id)[0];
    eq(5000, (int) $adj['amount']);
    Orders::settleCharge($id, (int) $adj['id'], 'chủ', 'tiền mặt');
    eq(15000, (int) Orders::find($id)['paid_amount']);
    eq(0, Orders::amountDue(Orders::find($id)));
});

test('trạng thái mới: printed, shipping chỉ cho đơn giao', function () {
    eq('shipping', Orders::nextStatus(['status' => 'ready', 'method' => 'ship']));
    eq('done', Orders::nextStatus(['status' => 'ready', 'method' => 'pickup']));
    eq('printed', Orders::nextStatus(['status' => 'printing', 'method' => 'pickup']));
    $o = make_order(['method' => 'ship', 'zone_id' => 1, 'address' => 'Khách sạn ABC, phòng 1203']);
    foreach (['paid', 'printing', 'printed', 'ready', 'shipping', 'done'] as $st) {
        Orders::transition((int) $o['id'], $st, 'admin');
    }
    eq('done', Orders::find((int) $o['id'])['status']);
});
