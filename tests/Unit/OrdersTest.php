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
function base_input(array $o, array $over = []): array
{
    return $over + ['lines' => lines_for((int) $o['id']), 'coupon' => '', 'method' => 'pickup',
        'slot' => Schedule::current(1)[0]['value'], 'name' => 'Khách Test', 'phone' => '0905123456', 'note' => ''];
}

test('chốt đơn: tính tiền, mã đơn, hạn giữ 15 phút, ép plastic là tuỳ chọn thêm', function () {
    $o = draft_with([[3000, 2000], [2000, 3000]]);
    $ph = Orders::photos((int) $o['id']);
    $lam = laminate_id();
    $r = Orders::submit($o, base_input($o, ['lines' => [
        ['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 2, 'addons' => [$lam]],
        ['photo_id' => $ph[1]['id'], 'size_id' => 3, 'qty' => 3, 'addons' => [$lam]],
    ]]));
    eq([], $r['errors']);
    $x = $r['order'];
    eq('pending', $x['status']);
    eq('IA0001', $x['code']);
    eq(5, (int) $x['qty_total']);
    eq(35000, (int) $x['total']);
    eq('5×10×15', $x['summary']);
    eq(2, (int) $x['sheets'], '5 tấm 10×15 cần 2 tờ A4 (3 tấm / tờ)');
    eq('2026-12-10 10:15:00', $x['expires_at']);
    eq('0905123456', $x['phone']);
    eq(null, $x['address']);
    $items = Orders::items((int) $x['id']);
    eq(2, count($items));
    eq(5000, (int) $items[0]['unit_price']);
    eq(2000, (int) $items[0]['addons_price']);
    eq(14000, (int) $items[0]['line_total']);
    eq('Ép plastic', Orders::itemAddons($items[0])[0]['name']);
});

test('SPEC 2 · đơn nhiều khổ: một ảnh in nhiều khổ, mỗi dòng giá riêng', function () {
    $o = draft_with([[3000, 2000]]);
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $r = Orders::submit($o, base_input($o, ['lines' => [
        ['photo_id' => $pid, 'size_id' => 3, 'qty' => 2],
        ['photo_id' => $pid, 'size_id' => 4, 'qty' => 1, 'fit' => 'fit'],
    ]]));
    eq([], $r['errors']);
    eq(20000, (int) $r['order']['total']);
    eq('2×10×15, 1×13×18', $r['order']['summary']);
    $items = Orders::items((int) $o['id']);
    eq(['10×15', '13×18'], array_column($items, 'size_name'));
    eq(['fill', 'fit'], array_column($items, 'fit_mode'));
    eq(100.0, (float) $items[1]['crop_w'], 'giữ trọn: lấy cả ảnh');
    eq(1, count(Orders::photos((int) $o['id'])), 'một ảnh dùng cho nhiều dòng');
});

test('SPEC 1.5 · giá theo bậc tính trên tổng số tấm cùng khổ của cả đơn', function () {
    $o = draft_with([[3000, 2000], [3000, 2000]]);
    $ph = Orders::photos((int) $o['id']);
    $r = Orders::submit($o, base_input($o, ['lines' => [
        ['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 12],
        ['photo_id' => $ph[1]['id'], 'size_id' => 3, 'qty' => 8],
    ]]));
    eq(20 * 4500, (int) $r['order']['total'], 'đủ 20 tấm 10×15 → 4.500/tấm');
    eq([4500, 4500], array_map('intval', array_column(Orders::items((int) $o['id']), 'unit_price')));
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
    $r = Orders::submit($o, base_input($o, ['method' => 'ship', 'zone_id' => 2, 'address' => 'Khách sạn ABC, phòng 1203']));
    eq([], $r['errors']);
    eq(25000, (int) $r['order']['ship_fee']);
    eq(30000, (int) $r['order']['total']);
    eq('Bắc sông Cái, phía Nam thành phố', $r['order']['zone_name']);
});

test('bắt lỗi từng trường', function () {
    $o = draft_with();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    $r = Orders::submit($o, base_input($o, ['lines' => [['photo_id' => $pid, 'size_id' => 99, 'qty' => 1]], 'method' => 'ship', 'zone_id' => 99, 'address' => 'x', 'slot' => '2020-01-01 10:00', 'name' => 'A', 'phone' => '123', 'note' => str_repeat('a', 501)]));
    eq(['size', 'zone', 'address', 'slot', 'name', 'phone', 'note'], array_keys($r['errors']));
    eq('draft', Orders::find((int) $o['id'])['status'], 'đơn chưa bị đổi');
});

test('thiếu cách nhận', function () {
    $o = draft_with();
    $r = Orders::submit($o, base_input($o, ['method' => '']));
    ok(isset($r['errors']['method']));
});

test('không có dòng nào thì không chốt được', function () {
    $o = Orders::createDraft('vi');
    $r = Orders::submit($o, base_input($o));
    eq('empty', $r['errors']['photos'] ?? null);
});

test('số tấm sai (âm, quá 99) bị báo lỗi; khổ đang tắt bị từ chối', function () {
    $o = draft_with();
    $pid = (int) Orders::photos((int) $o['id'])[0]['id'];
    eq('qty', Orders::submit($o, base_input($o, ['lines' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 100]]]))['errors']['lines'] ?? null);
    eq('qty', Orders::submit($o, base_input($o, ['lines' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => -1]]]))['errors']['lines'] ?? null);
    Db::run('UPDATE sizes SET enabled = 0 WHERE id = 3');
    Settings::flush();
    eq('invalid', Orders::submit($o, base_input($o))['errors']['size'] ?? null);
});

test('ảnh không có dòng nào bị bỏ khỏi đơn (xoá cả file)', function () {
    $o = draft_with([[3000, 2000], [3000, 2000]]);
    $ph = Orders::photos((int) $o['id']);
    $r = Orders::submit($o, base_input($o, ['lines' => [['photo_id' => $ph[1]['id'], 'size_id' => 3, 'qty' => 1]]]));
    eq(1, count(Orders::photos((int) $o['id'])));
    eq(null, Images::path('uploads', $ph[0]['file']));
    eq(1, (int) $r['order']['qty_total']);
});

test('IDOR · dòng trỏ tới ảnh của đơn khác không được tính', function () {
    $other = draft_with();
    $oph = Orders::photos((int) $other['id'])[0];
    $o = draft_with();
    $lines = lines_for((int) $o['id']);
    $lines[] = ['photo_id' => $oph['id'], 'size_id' => 3, 'qty' => 50];
    $r = Orders::submit($o, base_input($o, ['lines' => $lines]));
    eq(1, (int) $r['order']['qty_total']);
    eq([], array_filter(Orders::items((int) $o['id']), fn ($i) => (int) $i['photo_id'] === (int) $oph['id']));
});

test('tuỳ chọn thêm không áp dụng cho khổ đó thì bị bỏ qua', function () {
    Db::run("UPDATE addons SET size_ids = '1' WHERE code = 'laminate'");
    Settings::flush();
    $o = draft_with();
    $r = Orders::submit($o, base_input($o, ['lines' => lines_for((int) $o['id'], 3, 1, [laminate_id(), 999])]));
    eq(5000, (int) $r['order']['total']);
});

test('T05 · khung cắt sai tỉ lệ được tính lại theo khổ', function () {
    $o = draft_with([[3000, 2000]]);
    $ph = Orders::photos((int) $o['id'])[0];
    Orders::submit($o, base_input($o, ['lines' => [['photo_id' => $ph['id'], 'size_id' => 6, 'qty' => 1, 'crop' => ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100]]]]));
    $it = Orders::items((int) $o['id'])[0];
    $c = Images::defaultCrop(3000, 2000, 210, 297);
    near($c['w'], (float) $it['crop_w'], 0.001);
    near($c['x'], (float) $it['crop_x'], 0.001);
});

test('T12 · đổi giá khi khách đang đặt: đơn đã chốt giữ giá cũ', function () {
    $o = make_order();
    Db::run('UPDATE sizes SET price = 9000 WHERE id = 3');
    eq(5000, (int) Orders::items((int) $o['id'])[0]['unit_price']);
    eq(5000, (int) Orders::find((int) $o['id'])['total']);
});

test('T11 · tạm ngưng nhận đơn thì không chốt được', function () {
    $o = draft_with();
    $in = base_input($o);
    Settings::set('accepting', '0');
    throws(HttpException::class, fn () => Orders::submit($o, $in), 'not_accepting');
});

test('chưa cài tài khoản ngân hàng thì không chốt được', function () {
    $o = draft_with();
    $in = base_input($o);
    Settings::set('bank_account', '');
    throws(HttpException::class, fn () => Orders::submit($o, $in), 'payment_not_configured');
});

test('chốt đơn 2 lần (bấm đúp) bị chặn', function () {
    $o = draft_with();
    Orders::submit($o, base_input($o));
    throws(HttpException::class, fn () => Orders::submit(Orders::find((int) $o['id']), base_input($o)), 'already_submitted');
});

test('SPEC 3.6 · khung giờ vừa hết công suất (tính theo tờ A4) thì báo lỗi slot', function () {
    Settings::set('daily_cap_sheets', '1');
    make_order(); // giữ 1 tờ cho ngày hôm nay
    $o = draft_with();
    $r = Orders::submit($o, base_input($o, ['slot' => '2026-12-10 12:00']));
    ok(isset($r['errors']['slot']));
});

test('giới hạn số ảnh mỗi đơn (mặc định 200)', function () {
    eq(200, Settings::int('max_photos'));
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

test('SPEC 2 · chuyển trạng thái: paid → printing → printed → ready → done (lấy tại tiệm)', function () {
    $o = make_order();
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'printing', 'admin'), 'bad_transition');
    foreach (['paid', 'printing'] as $s) {
        Orders::transition((int) $o['id'], $s, 'admin');
    }
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'ready', 'admin'), 'bad_transition');
    Orders::transition((int) $o['id'], 'printed', 'admin');
    Orders::transition((int) $o['id'], 'ready', 'admin');
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'shipping', 'admin'), 'bad_transition');
    eq('done', Orders::nextStatus(Orders::find((int) $o['id'])));
    $x = Orders::transition((int) $o['id'], 'done', 'admin');
    eq('done', $x['status']);
    throws(HttpException::class, fn () => Orders::transition((int) $o['id'], 'cancelled', 'admin'), 'bad_transition');
    eq(['pending', 'paid', 'printing', 'printed', 'ready', 'done'], array_column(Orders::events((int) $o['id']), 'to_status'));
});

test('SPEC 2 · đơn giao đi qua "đang giao"', function () {
    $o = make_order(['method' => 'ship', 'zone_id' => 1, 'address' => 'Khách sạn ABC, phòng 1203']);
    foreach (['paid', 'printing', 'printed', 'ready'] as $s) {
        Orders::transition((int) $o['id'], $s, 'admin');
    }
    eq('shipping', Orders::nextStatus(Orders::find((int) $o['id'])));
    Orders::transition((int) $o['id'], 'shipping', 'admin');
    eq('done', Orders::transition((int) $o['id'], 'done', 'admin')['status']);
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
    eq(1, count(Orders::items((int) $o['id'])), 'dòng của đơn vẫn giữ');
});

test('SPEC 2 · chủ tiệm sửa đơn đã trả tiền: tính lại giá, còn thiếu thì khách trả thêm qua VietQR', function () {
    $o = make_order();
    App\Payments::record('sepay', 'T1', 5000, 'IA0001');
    eq('paid', Orders::find((int) $o['id'])['status']);
    $it = Orders::items((int) $o['id'])[0];
    $r = Orders::edit((int) $o['id'], [['photo_id' => $it['photo_id'], 'size_id' => 4, 'qty' => 1, 'fit' => 'fill']], 'chutiem', 'Khách nhờ đổi sang 13×18');
    eq([], $r['errors']);
    $x = $r['order'];
    eq(10000, (int) $x['total']);
    eq('1×13×18', $x['summary']);
    eq(5000, Orders::amountDue($x));
    ok(str_contains((string) $x['review_note'], "cần thu thêm 5.000\u{a0}₫"));
    $ev = Orders::events((int) $o['id']);
    ok(str_contains((string) end($ev)['note'], 'Khách nhờ đổi sang 13×18'), 'lịch sử ghi lý do');
    eq('topup', App\Payments::record('sepay', 'T2', 5000, 'IA0001 TRA THEM')['result']);
    $x = Orders::find((int) $o['id']);
    eq(0, Orders::amountDue($x));
    eq(null, $x['review_note']);
    eq('paid', $x['status']);
});

test('SPEC 2 · sửa đơn giảm tiền → cần hoàn; ghi khoản hoàn tiền', function () {
    $o = make_order([], [[3000, 2000], [3000, 2000]]);
    App\Payments::record('sepay', 'T1', 10000, 'IA0001');
    $it = Orders::items((int) $o['id']);
    Orders::edit((int) $o['id'], [['photo_id' => $it[0]['photo_id'], 'size_id' => 3, 'qty' => 1]], 'chutiem', 'Khách bỏ 1 ảnh');
    $x = Orders::find((int) $o['id']);
    eq(-5000, Orders::amountDue($x));
    throws(HttpException::class, fn () => Orders::refund((int) $o['id'], 20000, 'thử', '', 'chutiem'), 'more_than_paid');
    throws(HttpException::class, fn () => Orders::refund((int) $o['id'], 5000, '', '', 'chutiem'), 'invalid');
    $x = Orders::refund((int) $o['id'], 5000, 'Khách bỏ 1 ảnh', 'FT123', 'chutiem');
    eq(5000, (int) $x['refunded_amount']);
    eq(0, Orders::amountDue($x));
    eq(null, $x['review_note']);
    eq(1, count(Orders::refunds((int) $o['id'])));
});

test('sửa đơn: cần lý do; đơn đã vào in thì không sửa được', function () {
    $o = make_order();
    $lines = lines_for((int) $o['id'], 3, 2);
    eq('required', Orders::edit((int) $o['id'], $lines, 'chutiem', ' ')['errors']['reason'] ?? null);
    Orders::transition((int) $o['id'], 'paid', 'admin');
    Orders::transition((int) $o['id'], 'printing', 'admin');
    throws(HttpException::class, fn () => Orders::edit((int) $o['id'], $lines, 'chutiem', 'x'), 'not_editable');
});

test('SPEC 3.9 · "In lại đơn này": bản nháp mới có ảnh (tệp riêng) và các dòng cũ', function () {
    $o = make_order(['lines' => fn ($ph) => [['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 2], ['photo_id' => $ph[0]['id'], 'size_id' => 4, 'qty' => 1]]]);
    throws(HttpException::class, fn () => Orders::reorder(Orders::find((int) $o['id'])), 'cannot_reorder');
    Orders::transition((int) $o['id'], 'paid', 'admin');
    $d = Orders::reorder(Orders::find((int) $o['id']));
    eq('draft', $d['status']);
    $ph = Orders::photos((int) $d['id']);
    eq(1, count($ph));
    ok($ph[0]['file'] !== Orders::photos((int) $o['id'])[0]['file'], 'tệp ảnh được sao chép');
    ok(Images::path('uploads', $ph[0]['file']) !== null);
    $lines = Orders::draftLines((int) $d['id']);
    eq([[3, 2], [4, 1]], array_map(fn ($l) => [$l['size_id'], $l['qty']], $lines));
    eq((int) $ph[0]['id'], $lines[0]['photo_id']);
    // ảnh đã bị xoá (quá 7 ngày) thì không in lại được
    Clock::fix(new DateTimeImmutable('2026-12-18 10:00:00'));
    Orders::cleanup();
    throws(HttpException::class, fn () => Orders::reorder(Orders::find((int) $o['id'])), 'cannot_reorder');
});

test('SPEC 3.1 · ngày chụp lưu theo ảnh, định dạng sai bị bỏ', function () {
    $o = draft_with();
    $p = Orders::addPhoto($o, Images::store(make_jpeg(400, 300)), 'x.jpg', Images::normalizeTakenAt('2024:05:01 12:34:56'));
    eq('2024-05-01 12:34:56', $p['taken_at']);
    eq(null, Images::normalizeTakenAt('2024:13:01 12:00:00'));
    eq(null, Images::normalizeTakenAt('1970:01:01 00:00:00'));
    eq(null, Images::normalizeTakenAt('<script>'));
    eq('2026-12-01 08:00:00', Images::normalizeTakenAt('2026-12-01T08:00:00'));
});
