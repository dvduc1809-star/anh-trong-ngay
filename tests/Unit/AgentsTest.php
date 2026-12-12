<?php
use App\Agents;
use App\Calibration;
use App\Clock;
use App\Db;
use App\HttpException;
use App\Jobs;
use App\Orders;
use App\PrintFiles;
use App\Printers;
use App\Schedule;
use App\Settings;
use App\Telegram;

/** Đơn đã trả tiền, đã có file in (10×15 ×4 → 2 tờ giấy ảnh). */
function agent_paid_order(int $qty = 4): array
{
    $o = make_order(['lines' => fn ($photos) => [['photo_id' => (int) $photos[0]['id'], 'size_id' => 3, 'qty' => $qty, 'fit' => 'fill']]]);
    Orders::transition((int) $o['id'], 'paid', 'test');
    Jobs::run(microtime(true) + 60);
    $o = (array) Orders::find((int) $o['id']);
    eq('ready', $o['print_state']);
    return $o;
}

/** Thiết bị đã ghép nối, đang nạp giấy ảnh (chất liệu 1). @return array{0:array,1:string} */
function paired_agent(string $name = 'Máy quầy'): array
{
    $c = Agents::create($name, null, 'admin');
    $r = Agents::pair($c['code'], ['version' => '1.0.0', 'hostname' => 'QUAY-PC'], '127.0.0.1');
    $a = Agents::touch($r['agent'], ['mode' => 'ask', 'media_id' => 1, 'printer' => ['state' => 'ok']], '127.0.0.1');
    return [$a, $r['token']];
}

function calibrate_default(): void
{
    $p = (array) Printers::default();
    $m = ['a' => 100.0, 'b' => 100.0, 'c' => 15.0, 'd' => 15.0];
    Printers::saveCalibration((int) $p['id'], $m, Calibration::compute($m), 'test');
}

function order_sheet_ids(int $orderId): array
{
    return array_map('intval', array_column(Db::all("SELECT id FROM print_sheets WHERE order_id = ? ORDER BY kind = 'reprint', seq", [$orderId]), 'id'));
}

test('mã ghép nối: chuẩn hoá, định dạng; hàm thuần cảnh báo', function () {
    eq('ABCDEFGH', Agents::normalizeCode(' abcd-efgh '));
    eq('ABCD-EFGH', Agents::formatCode('abcdefgh'));
    $now = new DateTimeImmutable('2026-12-10 10:00:00');
    // mất kết nối: > 10 phút, chỉ trong giờ mở cửa, một lần mỗi lần mất
    ok(Agents::offlineDue('2026-12-10 09:49:00', null, $now, true));
    ok(!Agents::offlineDue('2026-12-10 09:51:00', null, $now, true), 'chưa quá 10 phút');
    ok(!Agents::offlineDue('2026-12-10 09:00:00', null, $now, false), 'ngoài giờ mở cửa');
    ok(!Agents::offlineDue('2026-12-10 09:00:00', '2026-12-10 09:15:00', $now, true), 'đã báo rồi');
    ok(!Agents::offlineDue(null, null, $now, true), 'chưa từng kết nối');
    // đổi giấy: báo khi đợt mới bắt đầu, nhắc khi tăng và đã qua 30 phút
    ok(Agents::mediaAlertDue(null, 3, $now));
    ok(!Agents::mediaAlertDue(null, 0, $now));
    ok(!Agents::mediaAlertDue(['n' => 3, 'at' => '2026-12-10 09:50:00'], 5, $now), 'chưa qua 30 phút');
    ok(Agents::mediaAlertDue(['n' => 3, 'at' => '2026-12-10 09:20:00'], 5, $now));
    ok(!Agents::mediaAlertDue(['n' => 3, 'at' => '2026-12-10 09:20:00'], 3, $now), 'không tăng thì không nhắc');
    // giờ mở cửa
    ok(Schedule::isOpen($now, '08:00', '21:00'));
    ok(!Schedule::isOpen(new DateTimeImmutable('2026-12-10 21:00:00'), '08:00', '21:00'));
    ok(!Schedule::isOpen($now, '08:00', '21:00', ['closed' => true, 'open' => null, 'close' => null]));
    ok(!Schedule::isOpen($now, '08:00', '21:00', ['closed' => false, 'open' => '11:00', 'close' => null]), 'ngày đặc biệt mở muộn');
});

test('ghép nối: mã dùng một lần, hết hạn sau 10 phút, chỉ lưu băm; token chỉ lưu băm', function () {
    $c = Agents::create('Máy quầy', null, 'admin');
    ok((bool) preg_match('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $c['code']), 'mã 8 ký tự dễ đọc');
    $row = (array) Agents::find($c['id']);
    eq(hash('sha256', str_replace('-', '', $c['code'])), $row['pair_hash']);
    throws(HttpException::class, fn () => Agents::pair('ZZZZ-ZZZZ', [], '1.1.1.1'), 'bad_code');
    $r = Agents::pair(strtolower($c['code']), ['version' => '1.2.3', 'hostname' => "QUAY\nPC"], '1.1.1.1');
    ok((bool) preg_match('/^atn_[0-9a-f]{64}$/', $r['token']));
    $row = (array) Agents::find($c['id']);
    eq(hash('sha256', $r['token']), $row['token_hash']);
    eq(substr($r['token'], -4), $row['token_hint']);
    eq(null, $row['pair_hash']);
    eq('1.2.3', $row['version']);
    eq('QUAY PC', $row['hostname']);
    $dump = json_encode(Db::all('SELECT * FROM agents')) . json_encode(Db::all('SELECT * FROM agent_events'));
    ok(!str_contains($dump, $r['token']) && !str_contains($dump, str_replace('-', '', $c['code'])), 'không lưu token / mã dạng chữ thường');
    throws(HttpException::class, fn () => Agents::pair($c['code'], [], '1.1.1.1'), 'bad_code'); // đã dùng
    eq($c['id'], (int) Agents::authenticate($r['token'])['id']);
    // mã hết hạn
    $code = Agents::newPairCode($c['id'], 'admin');
    Clock::fix(Clock::now()->modify('+11 minutes'));
    throws(HttpException::class, fn () => Agents::pair($code, [], '1.1.1.1'), 'bad_code');
    // ghép nối lại bằng mã mới thay token cũ
    $code = Agents::newPairCode($c['id'], 'admin');
    $r2 = Agents::pair($code, [], '1.1.1.1');
    throws(HttpException::class, fn () => Agents::authenticate($r['token']), 'bad_token');
    eq($c['id'], (int) Agents::authenticate($r2['token'])['id']);
});

test('xác thực: thiếu, sai dạng, sai, thu hồi; đọc Bearer từ header', function () {
    [$a, $tok] = paired_agent();
    throws(HttpException::class, fn () => Agents::authenticate(''), 'no_token');
    throws(HttpException::class, fn () => Agents::authenticate('abc'), 'bad_token');
    throws(HttpException::class, fn () => Agents::authenticate('atn_' . str_repeat('0', 64)), 'bad_token');
    eq($tok, Agents::bearer(['HTTP_AUTHORIZATION' => 'Bearer ' . $tok]));
    eq($tok, Agents::bearer(['REDIRECT_HTTP_AUTHORIZATION' => 'bearer ' . $tok]));
    eq($tok, Agents::bearer(['HTTP_X_AGENT_TOKEN' => $tok]));
    Agents::revoke((int) $a['id'], 'admin');
    throws(HttpException::class, fn () => Agents::authenticate($tok), 'bad_token'); // băm đã xoá
    throws(HttpException::class, fn () => Agents::newPairCode((int) $a['id'], 'admin'), 'not_found');
});

test('hỏi việc → nhận tờ (thuê có hạn) → báo đã in: đơn Đang in rồi Đã in, nhật ký đầy đủ', function () {
    $o = agent_paid_order();
    [$a] = paired_agent();
    $p = Agents::poll($a, ['mode' => 'ask', 'media_id' => 1, 'printer' => ['state' => 'ok']], '127.0.0.1');
    $ids = order_sheet_ids((int) $o['id']);
    eq(2, count($ids));
    eq($ids, array_column($p['sheets'], 'id'));
    $s0 = $p['sheets'][0];
    eq('1/2', $s0['name']);
    eq(Orders::displayCode($o['code']), $s0['order']);
    ok(!isset($s0['phone']) && !str_contains(json_encode($p), '0905123456'), 'không lộ số điện thoại khách');
    eq(false, $p['calibrated']);
    $r = Agents::claim($a, [$ids[0]], 1, 'ask', false);
    eq([$ids[0]], array_column($r['sheets'], 'id'));
    eq('/api/agent/sheets/' . $ids[0] . '.pdf', $r['sheets'][0]['pdf']);
    eq('2026-12-10 10:10:00', $r['lease_until']);
    eq('printing', Orders::find((int) $o['id'])['status']);
    $s = (array) PrintFiles::sheet($ids[0]);
    eq('printing', $s['status']);
    eq((int) $a['id'], (int) $s['agent_id']);
    eq($ids[0], (int) Agents::leased($a, $ids[0])['id']);
    // tờ đã có người nhận
    eq(['sheets' => [], 'rejected' => [$ids[0] => 'taken']], array_intersect_key(Agents::claim($a, [$ids[0]], 1, 'ask', false), ['sheets' => 1, 'rejected' => 1]));
    Agents::report($a, $ids[0], 'printed', '');
    eq('printing', Orders::find((int) $o['id'])['status'], 'còn tờ 2');
    Agents::claim($a, [$ids[1]], 1, 'ask', false);
    Agents::report($a, $ids[1], 'printed', '');
    eq('printed', Orders::find((int) $o['id'])['status']);
    $notes = implode("\n", array_column(Orders::events((int) $o['id']), 'note'));
    ok(str_contains($notes, 'agent nhận để in') && str_contains($notes, 'Đã in') && str_contains($notes, 'Agent đã in xong mọi tờ'), $notes);
    $actors = array_unique(array_column(Orders::events((int) $o['id']), 'actor'));
    ok(in_array('agent: Máy quầy', $actors, true));
    eq('printed', PrintFiles::sheet($ids[1])['status']);
    eq(null, PrintFiles::sheet($ids[1])['lease_until']);
    $ev = array_column(Agents::events((int) $a['id'], 50), 'event');
    ok(in_array('claim', $ev, true) && in_array('printed', $ev, true) && in_array('paired', $ev, true));
    throws(HttpException::class, fn () => Agents::report($a, $ids[1], 'printed', ''), 'not_leased'); // báo lần hai
});

test('chỉ in đúng chất liệu đang nạp; tờ khác chất liệu → báo đổi giấy một lần', function () {
    Settings::setSecret('telegram_token', '1:A');
    Settings::set('telegram_chat_id', '111');
    $o = agent_paid_order();
    $ids = order_sheet_ids((int) $o['id']);
    Db::run('UPDATE print_sheets SET media_id = 2 WHERE order_id = ?', [$o['id']]); // giả: hai tờ decal
    [$a] = paired_agent();
    Telegram::$sent = [];
    throws(HttpException::class, fn () => Agents::claim($a, [$ids[0]], 2, 'ask', false), 'media_mismatch'); // agent báo đang nạp giấy ảnh
    eq(['sheets' => [], 'rejected' => [$ids[0] => 'wrong_media']], array_intersect_key(Agents::claim($a, [$ids[0]], 1, 'ask', false), ['sheets' => 1, 'rejected' => 1]));
    $p = Agents::poll($a, ['mode' => 'auto', 'media_id' => 1], '127.0.0.1');
    eq([], $p['sheets']);
    eq([['id' => 2, 'name' => (string) Db::value('SELECT name FROM media WHERE id = 2'), 'n' => 2]], $p['other_media']);
    eq(1, count(Telegram::$sent));
    ok(str_contains(Telegram::$sent[0], 'Có 2 tờ') && str_contains(Telegram::$sent[0], 'đổi giấy'), Telegram::$sent[0]);
    Agents::poll(Agents::find((int) $a['id']), ['mode' => 'auto', 'media_id' => 1], '127.0.0.1');
    eq(1, count(Telegram::$sent), 'không báo lại mỗi 10 giây');
    // đổi giấy → nhận được
    $a = Agents::touch((array) Agents::find((int) $a['id']), ['mode' => 'ask', 'media_id' => 2], '127.0.0.1');
    eq([$ids[0]], array_column(Agents::claim($a, [$ids[0]], 2, 'ask', false)['sheets'], 'id'));
});

test('hết hạn thuê: tờ về hàng đợi có nhãn kiểm tra; Tự động không in lại; người vận hành xác nhận mới in; báo trễ vẫn nhận', function () {
    Settings::setSecret('telegram_token', '1:A');
    Settings::set('telegram_chat_id', '111');
    calibrate_default();
    $o = agent_paid_order();
    $ids = order_sheet_ids((int) $o['id']);
    [$a] = paired_agent();
    Agents::claim($a, $ids, 1, 'auto', false);
    Clock::fix(Clock::now()->modify('+11 minutes'));
    throws(HttpException::class, fn () => Agents::leased($a, $ids[0]), 'not_leased');
    Telegram::$sent = [];
    eq(2, Agents::expireLeases());
    eq(0, Agents::expireLeases(), 'chạy lại không trùng');
    $s = (array) PrintFiles::sheet($ids[0]);
    eq('queued', $s['status']);
    eq(1, (int) $s['needs_check']);
    eq(2, count(Telegram::$sent));
    ok(str_contains(Telegram::$sent[0], 'Có thể đã in một phần'), Telegram::$sent[0]);
    $p = Agents::poll($a, ['mode' => 'auto', 'media_id' => 1], '127.0.0.1');
    eq(true, $p['sheets'][0]['needs_check']);
    eq([$ids[0] => 'needs_check', $ids[1] => 'needs_check'], Agents::claim($a, $ids, 1, 'auto', false)['rejected']);
    eq([$ids[0] => 'needs_check'], Agents::claim($a, [$ids[0]], 1, 'ask', false)['rejected']);
    // báo trễ của tờ 2: vẫn ghi đúng là đã in
    Agents::report($a, $ids[1], 'printed', '');
    eq('printed', PrintFiles::sheet($ids[1])['status']);
    eq(0, (int) PrintFiles::sheet($ids[1])['needs_check']);
    // người vận hành xác nhận trên agent (Hỏi trước)
    eq([$ids[0]], array_column(Agents::claim($a, [$ids[0]], 1, 'ask', true)['sheets'], 'id'));
    eq(0, (int) PrintFiles::sheet($ids[0])['needs_check']);
    // admin xác nhận
    Agents::giveBack($a, $ids[0], 'thử');
    Db::run('UPDATE print_sheets SET needs_check = 1 WHERE id = ?', [$ids[0]]);
    Agents::clearCheck($ids[0], 'admin');
    eq(0, (int) PrintFiles::sheet($ids[0])['needs_check']);
    ok(str_contains(implode("\n", array_column(Orders::events((int) $o['id']), 'note')), 'đã kiểm tra, cho in lại'));
});

test('chế độ Tự động: cần canh chỉnh và giờ mở cửa; Tạm dừng không nhận; trả lại tờ chưa in', function () {
    $o = agent_paid_order();
    $ids = order_sheet_ids((int) $o['id']);
    [$a] = paired_agent();
    throws(HttpException::class, fn () => Agents::claim($a, [$ids[0]], 1, 'auto', false), 'not_calibrated');
    throws(HttpException::class, fn () => Agents::claim($a, [$ids[0]], 1, 'paused', false), 'paused');
    throws(HttpException::class, fn () => Agents::claim($a, [], 1, 'ask', false), 'bad_ids');
    throws(HttpException::class, fn () => Agents::claim($a, [1, 2, 3, 4, 5, 6], 1, 'ask', false), 'bad_ids');
    calibrate_default();
    Clock::fix(new DateTimeImmutable('2026-12-10 22:00:00'));
    throws(HttpException::class, fn () => Agents::claim($a, [$ids[0]], 1, 'auto', false), 'closed');
    eq([$ids[0]], array_column(Agents::claim($a, [$ids[0]], 1, 'ask', false)['sheets'], 'id'), 'Hỏi trước: in ngoài giờ được');
    Agents::giveBack($a, $ids[0], 'máy in hết giấy');
    $s = (array) PrintFiles::sheet($ids[0]);
    eq('queued', $s['status']);
    eq(0, (int) $s['needs_check']);
    throws(HttpException::class, fn () => Agents::giveBack($a, $ids[0], ''), 'not_leased');
    // báo lỗi → tờ "Lỗi" + Telegram
    Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
    Agents::claim($a, [$ids[0]], 1, 'auto', false);
    Telegram::$sent = [];
    Agents::report($a, $ids[0], 'failed', 'Máy in báo kẹt giấy');
    $s = (array) PrintFiles::sheet($ids[0]);
    eq('failed', $s['status']);
    eq('Máy in báo kẹt giấy', $s['error']);
    ok(str_contains(implode("\n", Telegram::$sent), 'Tờ in lỗi'));
    throws(HttpException::class, fn () => Agents::report($a, $ids[0], 'done', ''), 'bad_status');
});

test('thu hồi khi đang giữ tờ: tờ về hàng đợi có nhãn kiểm tra; agent khác không báo được tờ không phải của mình', function () {
    $o = agent_paid_order();
    $ids = order_sheet_ids((int) $o['id']);
    [$a, $tok] = paired_agent('Máy A');
    [$b] = paired_agent('Máy B');
    Agents::claim($a, [$ids[0]], 1, 'ask', false);
    throws(HttpException::class, fn () => Agents::report($b, $ids[0], 'printed', ''), 'not_leased');
    throws(HttpException::class, fn () => Agents::leased($b, $ids[0]), 'not_leased');
    Agents::revoke((int) $a['id'], 'admin');
    $s = (array) PrintFiles::sheet($ids[0]);
    eq('queued', $s['status']);
    eq(1, (int) $s['needs_check']);
    throws(HttpException::class, fn () => Agents::authenticate($tok), 'bad_token');
    ok((string) Agents::find((int) $a['id'])['revoked_at'] !== '');
});

test('mất kết nối > 10 phút trong giờ mở cửa: báo một lần, kết nối lại thì báo', function () {
    Settings::setSecret('telegram_token', '1:A');
    Settings::set('telegram_chat_id', '111');
    [$a] = paired_agent();
    Telegram::$sent = [];
    Clock::fix(Clock::now()->modify('+5 minutes'));
    eq(0, Agents::checkOffline());
    Clock::fix(Clock::now()->modify('+6 minutes'));
    eq(1, Agents::checkOffline());
    eq(0, Agents::checkOffline());
    ok(str_contains(Telegram::$sent[0], 'mất kết nối'), Telegram::$sent[0]);
    eq(false, Agents::online((array) Agents::find((int) $a['id'])));
    Agents::touch((array) Agents::find((int) $a['id']), ['mode' => 'ask'], '127.0.0.1');
    ok(str_contains(Telegram::$sent[1], 'đã kết nối lại'));
    ok(Agents::online((array) Agents::find((int) $a['id'])));
    // ngoài giờ mở cửa: không báo
    Clock::fix(new DateTimeImmutable('2026-12-10 23:30:00'));
    eq(0, Agents::checkOffline());
});

test('trạng thái agent: chỉ nhận giá trị hợp lệ', function () {
    [$a] = paired_agent();
    $a = Agents::touch($a, ['mode' => 'xoá', 'media_id' => 999, 'printer' => ['state' => 'nổ', 'message' => str_repeat('x', 400)], 'version' => '1.0; DROP'], '127.0.0.1');
    eq('ask', $a['mode']);
    eq(null, $a['media_id']);
    eq('unknown', $a['printer_state']);
    eq(200, mb_strlen((string) $a['printer_msg']));
    eq('1.0.0', $a['version']);
    $a = Agents::touch($a, ['mode' => 'paused', 'printer' => ['state' => 'offline', 'message' => 'Máy in đang tắt']], '127.0.0.1');
    eq('paused', $a['mode']);
    ok(str_contains(implode("\n", array_column(Agents::events((int) $a['id']), 'detail')), 'Máy in: Mất kết nối — Máy in đang tắt'));
});

test('cấu hình agent: hệ số canh chỉnh của máy in gắn với thiết bị, chất liệu, giờ mở cửa', function () {
    calibrate_default();
    $id2 = Printers::save(null, ['name' => 'Máy 2', 'margin_mm' => 3, 'label_mm' => 5, 'gap_mm' => 2, 'bleed_mm' => 1, 'borderless' => 0], 'test');
    $m = ['a' => 101.0, 'b' => 99.5, 'c' => 16.0, 'd' => 14.0];
    Printers::saveCalibration($id2, $m, Calibration::compute($m), 'test');
    [$a] = paired_agent();
    $c = Agents::config($a);
    eq(true, $c['printer']['calibrated']);
    near(1.0, $c['printer']['scale_x'], 1e-9);
    Db::run('UPDATE agents SET printer_id = ? WHERE id = ?', [$id2, $a['id']]);
    $c = Agents::config((array) Agents::find((int) $a['id']));
    eq('Máy 2', $c['printer']['name']);
    near(100 / 101, $c['printer']['scale_x'], 1e-6);
    near(100 / 99.5, $c['printer']['scale_y'], 1e-6);
    eq(false, $c['printer']['borderless']);
    eq(true, $c['shop']['open_now']);
    eq(['open' => '08:00', 'close' => '21:00'], $c['shop']['today']);
    ok(count($c['media']) >= 2);
    eq(10, $c['poll_seconds']);
    eq(10, $c['lease_minutes']);
    eq(null, $c['release']);
});

test('bản agent mới: chỉ công bố tệp .exe trong storage/agent, kèm SHA-256', function () {
    $dir = Agents::releaseDir();
    file_put_contents($dir . '/AnhTrongNgayAgent-1.0.1.exe', "MZ" . str_repeat("\0", 100));
    file_put_contents($dir . '/fake.exe', 'not a program');
    try {
        throws(HttpException::class, fn () => Agents::publish('AnhTrongNgayAgent-1.0.1.exe', '1.0', 'admin'), 'bad_version');
        throws(HttpException::class, fn () => Agents::publish('fake.exe', '1.0.1', 'admin'), 'not_exe');
        throws(HttpException::class, fn () => Agents::publish('../../config.php', '1.0.1', 'admin'), 'not_found');
        $r = Agents::publish('AnhTrongNgayAgent-1.0.1.exe', '1.0.1', 'admin');
        eq(hash('sha256', "MZ" . str_repeat("\0", 100)), $r['sha256']);
        eq('1.0.1', Agents::releaseInfo()['version']);
        ok(in_array('fake.exe', Agents::releaseFiles(), true));
        Agents::unpublish();
        eq(null, Agents::releaseInfo());
    } finally {
        @unlink($dir . '/AnhTrongNgayAgent-1.0.1.exe');
        @unlink($dir . '/fake.exe');
    }
});

test('sao lưu cho agent: bản mới nhất, tên tệp kiểm chặt', function () {
    $dir = App\Backup::dir();
    $before = glob($dir . '/db-*.sql.gz') ?: [];
    $f = $dir . '/db-29991231-235959.sql.gz';
    file_put_contents($f, gzencode('-- test'));
    try {
        $b = Agents::latestBackup();
        eq('db-29991231-235959.sql.gz', $b['name']);
        eq(hash_file('sha256', $f), $b['sha256']);
        eq($f, Agents::backupPath('db-29991231-235959.sql.gz'));
        eq(null, Agents::backupPath('../config.php'));
        eq(null, Agents::backupPath('db-20000101-000000.sql.gz'));
    } finally {
        @unlink($f);
    }
    eq(count($before), count(glob($dir . '/db-*.sql.gz') ?: []));
});
