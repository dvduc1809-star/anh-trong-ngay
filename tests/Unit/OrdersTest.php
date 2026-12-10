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
    eq(7000, (int) $x['unit_price']);
    eq(35000, (int) $x['total']);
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
    $p = Orders::photos((int) $o['id'])[0];
    $c = Images::defaultCrop(3000, 2000, 210, 297);
    near($c['w'], (float) $p['crop_w'], 0.001);
    near($c['x'], (float) $p['crop_x'], 0.001);
});

test('T12 · đổi giá khi khách đang đặt: đơn đã chốt giữ giá cũ', function () {
    $o = make_order();
    Db::run('UPDATE sizes SET price = 9000 WHERE id = 3');
    eq(5000, (int) Orders::find((int) $o['id'])['unit_price']);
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
    Settings::set('daily_cap', '1');
    make_order(); // giữ 1 tấm cho ngày hôm nay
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
    Orders::transition((int) $o['id'], 'ready', 'admin');
    $x = Orders::transition((int) $o['id'], 'done', 'admin');
    eq('done', $x['status']);
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'cancelled', 'admin'), 'bad_transition');
    eq(['pending', 'paid', 'printing', 'ready', 'done'], array_column(Orders::events((int) $o['id']), 'to_status'));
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
