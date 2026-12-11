<?php
// Giai đoạn 8 (SPEC 10): thông báo cho khách và cho tiệm — chọn kênh theo số, giờ im lặng, chống trùng, thử lại,
// driver Web Push / Zalo ZNS / SMS / email / Telegram (gửi tới HTTP giả hoặc máy chủ SMTP giả).
declare(strict_types=1);

use App\Channels\Mailer;
use App\Channels\WebPush;
use App\Channels\Zns;
use App\Clock;
use App\Crypto;
use App\Db;
use App\HttpClient;
use App\Notify;
use App\Orders;
use App\Settings;
use App\ShopAlerts;
use App\Telegram;

/** Đơn chờ tiền có chọn kênh. */
function ntf_order(array $notify, array $over = []): array
{
    return make_order($over + ['notify' => $notify, 'email' => 'khach@example.com']);
}

/** HTTP giả: trả lần lượt các câu trả lời (lặp lại câu cuối). */
function ntf_fake(array ...$responses): void
{
    $i = 0;
    HttpClient::$fake = function (array $req) use (&$i, $responses): array {
        $r = $responses[min($i, count($responses) - 1)];
        $i++;
        return is_callable($r[0] ?? null) ? $r[0]($req) : $r;
    };
}

function ntf_rows(?string $channel = null): array
{
    return $channel === null ? Db::all('SELECT * FROM notifications ORDER BY id') : Db::all('SELECT * FROM notifications WHERE channel = ? ORDER BY id', [$channel]);
}

test('Crypto: mã hoá / giải mã bí mật; Settings::secret đọc được giá trị cũ chưa mã hoá', function () {
    fresh_db();
    $enc = Crypto::encrypt('bí mật ✓');
    ok(str_starts_with($enc, 'enc1:'));
    ok(!str_contains($enc, 'bí mật'));
    eq('bí mật ✓', Crypto::decrypt($enc));
    eq(null, Crypto::decrypt('enc1:' . base64_encode(str_repeat('x', 40))), 'chuỗi hỏng → null');
    eq(null, Crypto::decrypt(substr($enc, 0, -4) . 'AAAA'), 'bị sửa → null (GCM)');
    Settings::set('telegram_token', '123:plain-v1');
    Settings::flush();
    eq('123:plain-v1', Settings::secret('telegram_token'), 'token v1 chưa mã hoá vẫn dùng được');
    Settings::setSecret('telegram_token', '123:new');
    Settings::flush();
    ok(str_starts_with(Settings::get('telegram_token'), 'enc1:'), 'lưu lại thì được mã hoá');
    eq('123:new', Settings::secret('telegram_token'));
    eq('AQID', Crypto::b64url("\1\2\3"));
    eq("\1\2\3", Crypto::unb64url('AQID'));
    eq(false, Crypto::unb64url('a b'));
});

test('Notify::offered / chosen: ZNS & SMS chỉ cho số VN, email chỉ khi có email, chỉ kênh đang bật', function () {
    $all = ['webpush', 'zns', 'sms', 'email'];
    eq(['zns', 'sms', 'email'], Notify::offered($all, '0905123456', 'a@b.vn'));
    eq(['email'], Notify::offered($all, '+79161234567', 'a@b.vn'), 'số nước ngoài: không ZNS/SMS');
    eq([], Notify::offered($all, '+79161234567', null));
    eq(['sms'], Notify::offered(['sms'], '0905123456', 'a@b.vn'), 'chỉ kênh đang bật');
    eq(['zns', 'email'], Notify::chosen(null, ['zns', 'sms', 'email']), 'mặc định: Zalo (không kèm SMS) + email');
    eq(['sms'], Notify::chosen(null, ['sms']));
    eq(['sms', 'email'], Notify::chosen(['email', 'sms', 'telegram', ['x']], ['zns', 'sms', 'email']), 'bỏ kênh không được phép');
    eq([], Notify::chosen([], ['zns']), 'khách bỏ chọn hết');
    ok(Notify::isVnPhone('0905123456'));
    ok(!Notify::isVnPhone('+84905123456'), 'số đã chuẩn hoá luôn dạng 0…');
    ok(!Notify::isVnPhone(null));
});

test('Notify::sendAt: giờ im lặng 22:00–07:00 cho tin không khẩn; tin khẩn gửi ngay; ZNS chỉ 06:00–22:00', function () {
    $at = fn (string $ev, string $ch, string $now) => Notify::sendAt($ev, $ch, new DateTimeImmutable($now), '22:00', '07:00')->format('Y-m-d H:i');
    eq('2026-12-10 21:59', $at('ready', 'sms', '2026-12-10 21:59'));
    eq('2026-12-11 07:00', $at('ready', 'sms', '2026-12-10 22:00'), 'ngay khi bắt đầu giờ im lặng');
    eq('2026-12-11 07:00', $at('done', 'email', '2026-12-11 03:15'), 'sau nửa đêm → 07:00 cùng ngày');
    eq('2026-12-11 07:00', $at('ready', 'webpush', '2026-12-11 06:59'));
    eq('2026-12-11 07:00', $at('ready', 'webpush', '2026-12-11 07:00'));
    eq('2026-12-10 23:30', $at('paid', 'sms', '2026-12-10 23:30'), 'tin khẩn không chờ');
    eq('2026-12-10 23:30', $at('expiring', 'webpush', '2026-12-10 23:30'));
    eq('2026-12-11 06:00', $at('paid', 'zns', '2026-12-10 23:30'), 'ZNS ngoài 06–22 chờ tới 06:00 kể cả tin khẩn');
    eq('2026-12-11 07:00', $at('ready', 'zns', '2026-12-10 23:30'), 'ZNS không khẩn: chờ hết giờ im lặng');
    eq('2026-12-10 23:30', $at('ready', 'telegram', '2026-12-10 23:30'), 'tin cho tiệm không có giờ im lặng');
    eq('2026-12-10 23:30', Notify::sendAt('ready', 'sms', new DateTimeImmutable('2026-12-10 23:30'), '00:00', '00:00')->format('Y-m-d H:i'), 'tắt giờ im lặng');
    ok(Notify::inWindow(new DateTimeImmutable('2026-12-10 13:00'), '12:00', '14:00'), 'khoảng không vắt qua nửa đêm');
    ok(!Notify::inWindow(new DateTimeImmutable('2026-12-10 14:00'), '12:00', '14:00'));
});

test('Notify::smsText: bỏ dấu, đổi ₫, khoảng trắng không ngắt, tối đa 459 ký tự', function () {
    eq('Anh Trong Ngay: da nhan 150.000 d cho don IA-0001.', Notify::smsText("Ảnh Trong Ngày: đã nhận 150.000\u{00A0}₫ cho đơn IA-0001."));
    eq(459, strlen(Notify::smsText(str_repeat('ă', 600))));
    eq('', Notify::smsText('你好'));
});

test('đơn chọn SMS + email: đã nhận tiền → xếp 2 tin đúng ngôn ngữ; bấm lại / xếp lại không trùng', function () {
    fresh_db();
    enable_channel('sms');
    enable_channel('email');
    $o = ntf_order(['sms', 'email'], ['lang' => 'en']);
    eq('sms,email', Orders::find((int) $o['id'])['notify']);
    eq([], ntf_rows(), 'chưa trả tiền: chưa có tin');
    Orders::transition((int) $o['id'], 'paid', 'test');
    $rows = ntf_rows();
    eq(['sms', 'email'], array_column($rows, 'channel'));
    eq(['paid', 'paid'], array_column($rows, 'event'));
    eq('0905123456', $rows[0]['recipient']);
    ok(str_contains($rows[0]['body'], 'we received ') && str_contains($rows[0]['body'], ' d for order IA-0001') && !str_contains($rows[0]['body'], '₫'), 'SMS tiếng Anh, không dấu: ' . $rows[0]['body']);
    eq('Order IA-0001 is paid', $rows[1]['subject']);
    ok(str_contains($rows[1]['body'], 'http://127.0.0.1:8090/don/' . $o['track_token']), 'có link theo dõi');
    eq(0, Notify::forOrder(Orders::find((int) $o['id']), 'paid'), 'xếp lại cùng sự kiện: không thêm tin');
    eq(2, count(ntf_rows()));
});

test('kênh tắt hoặc thiếu cấu hình: không xếp tin; khách không chọn kênh: chỉ Web Push nếu có đăng ký', function () {
    fresh_db();
    Settings::set('notify_sms', '1'); // bật nhưng chưa có khoá API
    Settings::flush();
    ok(!Notify::enabled('sms'), 'thiếu cấu hình → coi như tắt');
    $o = ntf_order(['sms']);
    eq(null, $o['notify'], 'kênh không dùng được không lưu vào đơn');
    Orders::transition((int) $o['id'], 'paid', 'test');
    eq([], ntf_rows());
    enable_channel('sms');
    $o2 = ntf_order([]);
    eq(null, $o2['notify'], 'khách bỏ chọn hết');
    Orders::transition((int) $o2['id'], 'paid', 'test');
    eq([], ntf_rows());
});

test('sự kiện theo trạng thái: sẵn sàng (nhận tại tiệm), đang giao, hoàn tất, hết hạn; đơn giao không báo "sẵn sàng"', function () {
    eq('paid', Notify::eventFor(['method' => 'pickup'], 'pending', 'paid'));
    eq('ready', Notify::eventFor(['method' => 'pickup'], 'printed', 'ready'));
    eq(null, Notify::eventFor(['method' => 'ship'], 'printed', 'ready'));
    eq('shipping', Notify::eventFor(['method' => 'ship'], 'ready', 'shipping'));
    eq('done', Notify::eventFor(['method' => 'pickup'], 'ready', 'done'));
    eq('expired', Notify::eventFor(['method' => 'pickup'], 'pending', 'expired'));
    eq(null, Notify::eventFor(['method' => 'pickup'], 'paid', 'printing'));
    eq(null, Notify::eventFor(['method' => 'pickup'], 'paid', 'cancelled'));
    fresh_db();
    enable_channel('sms');
    $o = ntf_order(['sms']);
    foreach (['paid', 'printing', 'printed', 'ready', 'done'] as $st) {
        Orders::transition((int) $o['id'], $st, 'test');
    }
    eq(['paid', 'ready', 'done'], array_column(ntf_rows(), 'event'));
});

test('gửi SMS (eSMS) tới HTTP giả: đúng định dạng API; xong thì che số điện thoại trong nhật ký', function () {
    fresh_db();
    enable_channel('sms');
    $o = ntf_order(['sms']);
    Orders::transition((int) $o['id'], 'paid', 'test');
    ntf_fake(['status' => 200, 'body' => '{"CodeResult":"100","CountRegenerate":0,"SMSID":"sms-1"}']);
    $r = Notify::run(microtime(true) + 5);
    eq(1, $r['sent']);
    eq(1, count(HttpClient::$log));
    $req = HttpClient::$log[0];
    eq('https://rest.esms.vn/MainService.svc/json/SendMultipleMessage_V4_post_json/', $req['url']);
    $j = json_decode($req['body'], true);
    eq(['K-API', 'K-SECRET', '0905123456', 'ANHTRONGNGAY', '2', '0', '0'], [$j['ApiKey'], $j['SecretKey'], $j['Phone'], $j['Brandname'], $j['SmsType'], $j['IsUnicode'], $j['Sandbox']]);
    ok(str_starts_with($j['Content'], 'Anh Trong Ngay: da nhan'), $j['Content']);
    $row = ntf_rows()[0];
    eq('sent', $row['status']);
    eq('sms-1', $row['provider_id']);
    eq('0905•••456', $row['recipient'], 'số bị che sau khi gửi');
    eq(0, Notify::run(microtime(true) + 5)['sent'], 'không gửi lại');
});

test('lỗi tạm thời → thử lại sau 1, 5, 15, 60 phút; quá 5 lần → lỗi hẳn; lỗi cấu hình → không thử lại', function () {
    fresh_db();
    enable_channel('sms');
    $o = ntf_order(['sms']);
    Orders::transition((int) $o['id'], 'paid', 'test');
    ntf_fake(['status' => 503, 'body' => 'busy']);
    $t = Clock::now();
    foreach ([60, 300, 900, 3600] as $i => $delay) {
        eq(1, Notify::run(microtime(true) + 5)['retry'], 'lần ' . ($i + 1));
        $row = ntf_rows()[0];
        eq('queued', $row['status']);
        eq(Clock::sql($t->modify("+$delay seconds")), $row['run_after']);
        eq(0, Notify::run(microtime(true) + 5)['retry'], 'chưa tới hạn thì chưa gửi lại');
        $t = $t->modify("+$delay seconds");
        Clock::fix($t);
    }
    eq(1, Notify::run(microtime(true) + 5)['failed']);
    $row = ntf_rows()[0];
    eq('failed', $row['status']);
    eq(5, (int) $row['attempts']);
    ok(str_contains((string) $row['last_error'], 'HTTP 503'));
    // Sai brandname (104): không thử lại
    $o2 = ntf_order(['sms']);
    Orders::transition((int) $o2['id'], 'paid', 'test');
    ntf_fake(['status' => 200, 'body' => '{"CodeResult":"104","ErrorMessage":"Brand name code is not exist"}']);
    eq(1, Notify::run(microtime(true) + 5)['failed']);
    ok(str_contains((string) ntf_rows()[1]['last_error'], '104'));
});

test('giờ im lặng: "sẵn sàng" lúc 22:30 được hẹn 07:00 sáng hôm sau; đã nhận tiền lúc 22:30 vẫn gửi ngay', function () {
    fresh_db();
    enable_channel('sms');
    $o = ntf_order(['sms']);
    Clock::fix(new DateTimeImmutable('2026-12-10 22:30:00'));
    Orders::transition((int) $o['id'], 'paid', 'test');
    Orders::transition((int) $o['id'], 'printing', 'test');
    Orders::transition((int) $o['id'], 'printed', 'test');
    Orders::transition((int) $o['id'], 'ready', 'test');
    $rows = ntf_rows();
    eq('2026-12-10 22:30:00', $rows[0]['run_after']);
    eq('2026-12-11 07:00:00', $rows[1]['run_after']);
    ntf_fake(['status' => 200, 'body' => '{"CodeResult":"100","SMSID":"x"}']);
    eq(1, Notify::run(microtime(true) + 5)['sent'], 'chỉ tin khẩn');
    Clock::fix(new DateTimeImmutable('2026-12-11 07:00:00'));
    eq(1, Notify::run(microtime(true) + 5)['sent']);
});

test('sắp hết hạn giữ chỗ: cron báo một lần khi còn ≤ 5 phút; khách trả tiền trước khi gửi → bỏ qua', function () {
    fresh_db();
    enable_channel('sms');
    $o = ntf_order(['sms']);
    eq('2026-12-10 10:15:00', $o['expires_at']);
    eq(0, Notify::scanExpiring(), 'còn 15 phút: chưa báo');
    Clock::fix(new DateTimeImmutable('2026-12-10 10:10:00'));
    eq(1, Notify::scanExpiring());
    eq(0, Notify::scanExpiring(), 'không báo lại');
    $row = ntf_rows()[0];
    eq('expiring', $row['event']);
    ok(str_contains($row['body'], '5 phut') && str_contains($row['body'], 'IA0001'), $row['body']);
    Clock::fix(new DateTimeImmutable('2026-12-10 10:14:45'));
    eq(0, Notify::scanExpiring(), 'còn dưới 30 giây: không báo nữa');
    Orders::transition((int) $o['id'], 'paid', 'test');
    ntf_fake(['status' => 200, 'body' => '{"CodeResult":"100","SMSID":"x"}']);
    $r = Notify::run(microtime(true) + 5);
    eq(1, $r['skipped'], 'tin "sắp hết hạn" bị bỏ vì đơn đã trả tiền');
    eq(1, $r['sent'], 'tin "đã nhận tiền" vẫn gửi');
    eq('skipped', ntf_rows()[0]['status']);
});

test('đơn tiền mặt: báo "đã nhận đơn"; sửa đơn đã trả tiền: báo "cần thu thêm" / "sẽ hoàn"', function () {
    fresh_db();
    enable_channel('email');
    foreach (['cash_enabled' => '1', 'cash_max_total' => '500000', 'cash_print_policy' => 'print_now'] as $k => $v) {
        Settings::set($k, $v);
    }
    Settings::flush();
    $c = ntf_order(['email'], ['pay' => 'cash']);
    eq('pending_cash', $c['status']);
    eq(['cash_accepted'], array_column(ntf_rows(), 'event'));
    $o = ntf_order(['email'], ['lines' => fn ($ph) => array_map(fn ($p) => ['photo_id' => (int) $p['id'], 'size_id' => 3, 'qty' => 2, 'fit' => 'fill'], $ph)]);
    App\Payments::record('sepay', 'tx-1', (int) $o['total'], 'CK ' . $o['code']);
    eq('paid', Orders::find((int) $o['id'])['status']);
    $lines = array_map(fn ($it) => ['photo_id' => (int) $it['photo_id'], 'size_id' => (int) $it['size_id'], 'qty' => 3, 'fit' => 'fill'], Orders::items((int) $o['id']));
    Orders::edit((int) $o['id'], $lines, 'admin', 'khách thêm tấm');
    $last = ntf_rows()[count(ntf_rows()) - 1];
    eq('topup', $last['event']);
    ok(str_contains($last['subject'], 'cần thanh toán thêm'), (string) $last['subject']);
    $lines[0]['qty'] = 1;
    Orders::edit((int) $o['id'], $lines, 'admin', 'bớt');
    $last = ntf_rows()[count(ntf_rows()) - 1];
    eq('refund', $last['event'], 'đã trả cho 2 tấm, còn 1 tấm → cần hoàn');
});

test('mẫu tin: chủ tiệm sửa mẫu theo ngôn ngữ; biến được thay; mẫu trống → không gửi', function () {
    fresh_db();
    enable_channel('email');
    Db::insert('notify_templates', ['event' => 'paid', 'lang' => 'vi', 'subject' => 'Cảm ơn {name}', 'body' => 'Đơn {code} — {total} — hẹn {slot_time}', 'updated_at' => Clock::sql()]);
    $o = ntf_order(['email']);
    Orders::transition((int) $o['id'], 'paid', 'test');
    $row = ntf_rows()[0];
    eq('Cảm ơn Khách Test', $row['subject']);
    ok(preg_match('/^Đơn IA-0001 — [\d.]+\x{00A0}₫ — hẹn \d\d:\d\d \d\d\/\d\d\/2026$/u', $row['body']) === 1, $row['body']);
    Db::insert('notify_templates', ['event' => 'done', 'lang' => 'vi', 'subject' => '', 'body' => '', 'updated_at' => Clock::sql()]);
    foreach (['printing', 'printed', 'ready', 'done'] as $st) {
        Orders::transition((int) $o['id'], $st, 'test');
    }
    eq(['paid', 'ready'], array_column(ntf_rows(), 'event'), 'mẫu "hoàn tất" để trống → không gửi');
    $d = Notify::defaultTemplate('ready', 'ko');
    ok(str_contains($d['body'], '{address}') && $d['subject'] !== '');
});

test('Zalo ZNS: mẫu + tham số; token hết hạn → làm mới (lưu mã hoá) rồi gửi lại; số dạng 84…', function () {
    fresh_db();
    enable_channel('zns');
    eq(['order_code' => 'IA-0001', 'amount' => '120000', 'x' => 'a{y}'], Zns::templateData("order_code={code}\n bad line\namount = {total_num}\nx=a{y}", ['code' => 'IA-0001', 'total_num' => '120000']));
    eq(null, Zns::checkParams("a={code}\n\nb=1"));
    ok(Zns::checkParams("a={code}\nkhông hợp lệ") !== null);
    eq('84905123456', Zns::phone84('0905123456'));
    $o = ntf_order(['zns']);
    Orders::transition((int) $o['id'], 'paid', 'test');
    eq([], ntf_rows('zns'), 'chưa có template ID cho sự kiện → không xếp');
    Settings::set('zns_templates', json_encode(['paid' => ['id' => '205644', 'params' => "order_code={code}\ncustomer_name={name}\namount={total_num}"]]));
    Settings::flush();
    $o = ntf_order(['zns']);
    Orders::transition((int) $o['id'], 'paid', 'test');
    eq(1, count(ntf_rows('zns')));
    ntf_fake(
        ['status' => 200, 'body' => '{"error":-124,"message":"Access token is invalid"}'],
        ['status' => 200, 'body' => '{"access_token":"tok-2","refresh_token":"ref-2","expires_in":"90000"}'],
        ['status' => 200, 'body' => '{"error":0,"message":"Success","data":{"msg_id":"z-99"}}']
    );
    eq(1, Notify::run(microtime(true) + 5)['sent']);
    eq(3, count(HttpClient::$log));
    eq('tok-1', HttpClient::$log[0]['headers']['access_token']);
    eq(Zns::TOKEN_URL, HttpClient::$log[1]['url']);
    eq('app-secret', HttpClient::$log[1]['headers']['secret_key']);
    parse_str(HttpClient::$log[1]['body'], $form);
    eq(['ref-1', '1234567890', 'refresh_token'], [$form['refresh_token'], $form['app_id'], $form['grant_type']]);
    eq('tok-2', HttpClient::$log[2]['headers']['access_token']);
    $body = json_decode(HttpClient::$log[2]['body'], true);
    eq('84905123456', $body['phone']);
    eq('205644', $body['template_id']);
    eq(['order_code' => 'IA-0002', 'customer_name' => 'Khách Test', 'amount' => (string) $o['total']], $body['template_data']);
    Settings::flush();
    eq('tok-2', Settings::secret('zns_access_token'));
    eq('ref-2', Settings::secret('zns_refresh_token'));
    ok(str_starts_with(Settings::get('zns_refresh_token'), 'enc1:'), 'refresh token mới lưu mã hoá');
    eq('z-99', ntf_rows('zns')[0]['provider_id']);
    eq(null, ntf_rows('zns')[0]['data'], 'không giữ dữ liệu mẫu sau khi gửi');
});

test('ZNS lúc 23:00: tin "đã nhận tiền" hẹn 06:00 (Zalo không cho gửi đêm)', function () {
    fresh_db();
    enable_channel('zns');
    Settings::set('zns_templates', json_encode(['paid' => ['id' => '1', 'params' => 'order_code={code}']]));
    Settings::flush();
    $o = ntf_order(['zns']);
    Clock::fix(new DateTimeImmutable('2026-12-10 23:00:00'));
    Orders::transition((int) $o['id'], 'paid', 'test');
    eq('2026-12-11 06:00:00', ntf_rows('zns')[0]['run_after']);
});

test('email qua SMTP (máy chủ giả): đăng nhập, tiêu đề UTF-8, thân base64; sai mật khẩu → lỗi hẳn', function () {
    fresh_db();
    $port = 2525 + random_int(0, 400);
    enable_channel('email', ['smtp_port' => (string) $port, 'smtp_user' => 'tiem@example.vn']);
    Settings::setSecret('smtp_pass', 'mat-khau-smtp');
    Settings::flush();
    $log = tempnam(sys_get_temp_dir(), 'smtp');
    $proc = proc_open([PHP_BINARY, APP_ROOT . '/tests/fixtures/fake-smtp.php', (string) $port, $log, '2'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    ok(is_resource($proc));
    eq("ready\n", fgets($pipes[1]));
    try {
        $o = ntf_order(['email'], ['lang' => 'ru']);
        Orders::transition((int) $o['id'], 'paid', 'test');
        eq(1, Notify::run(microtime(true) + 10)['sent']);
        $t = (string) file_get_contents($log);
        ok(str_contains($t, 'C: AUTH LOGIN') && str_contains($t, 'S: 235'), 'đăng nhập');
        ok(str_contains($t, 'C: RCPT TO:<khach@example.com>'));
        ok(str_contains($t, 'D: Subject: =?UTF-8?B?' . base64_encode('Заказ IA-0001 оплачен') . '?='), 'tiêu đề tiếng Nga mã hoá');
        preg_match('/\nD: \n((?:D: [A-Za-z0-9+\/=]+\n)+)D: \.\n/', $t, $m);
        $text = base64_decode(str_replace(['D: ', "\n"], '', $m[1] ?? ''));
        ok(str_contains($text, 'оплата') && str_contains($text, '/don/' . $o['track_token']), 'thân thư tiếng Nga: ' . $text);
        ok(str_starts_with(ntf_rows()[0]['recipient'], 'k•••@example.com'), 'email bị che sau khi gửi');
        // sai mật khẩu
        Settings::setSecret('smtp_pass', 'sai');
        Settings::flush();
        $o2 = ntf_order(['email']);
        Orders::transition((int) $o2['id'], 'paid', 'test');
        eq(1, Notify::run(microtime(true) + 10)['failed']);
        ok(str_contains((string) ntf_rows()[1]['last_error'], 'Sai tài khoản'));
    } finally {
        proc_terminate($proc);
        @unlink($log);
    }
    // Không kết nối được → thử lại
    Settings::set('smtp_port', '1');
    Settings::flush();
    $o3 = ntf_order(['email']);
    Orders::transition((int) $o3['id'], 'paid', 'test');
    eq(1, Notify::run(microtime(true) + 10)['retry']);
});

test('Mailer::message: chống chèn header, chấm đầu dòng, mã base64', function () {
    $m = Mailer::message('a@b.vn', "Tiệm\r\nBcc: x@y.z", 'k@x.vn', "Đơn\nBcc: hack", ".dòng\nhai", 'id@b.vn', new DateTimeImmutable('2026-12-10 10:00:00'));
    ok(!preg_match('/^Bcc:/m', $m), 'không có header Bcc chèn vào');
    ok(str_contains($m, 'Content-Type: text/plain; charset=UTF-8'));
    $body = substr($m, strpos($m, "\r\n\r\n") + 4);
    eq(".dòng\r\nhai", base64_decode(str_replace("\r\n", '', $body)));
});

test('Web Push: địa chỉ push chỉ của trình duyệt lớn (chống SSRF); kiểm đăng ký', function () {
    ok(WebPush::allowedEndpoint('https://fcm.googleapis.com/fcm/send/abc'));
    ok(WebPush::allowedEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x'));
    ok(WebPush::allowedEndpoint('https://web.push.apple.com/QX'));
    ok(WebPush::allowedEndpoint('https://wns2-par02p.notify.windows.com/w/?token=x'));
    ok(!WebPush::allowedEndpoint('http://fcm.googleapis.com/fcm/send/abc'), 'phải https');
    ok(!WebPush::allowedEndpoint('https://fcm.googleapis.com.evil.com/x'));
    ok(!WebPush::allowedEndpoint('https://evilnotify.windows.com/x'), 'đuôi phải đúng ".notify.windows.com"');
    ok(!WebPush::allowedEndpoint('https://notify.windows.com/x'));
    ok(!WebPush::allowedEndpoint('https://fcm.googleapis.com:8443/x'));
    ok(!WebPush::allowedEndpoint('https://user:pw@fcm.googleapis.com/x'));
    ok(!WebPush::allowedEndpoint('https://127.0.0.1/x'));
    $k = WebPush::generateKeys();
    $good = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => $k['public'], 'auth' => Crypto::b64url(random_bytes(16))]];
    ok(WebPush::validSubscription($good) !== null);
    eq(null, WebPush::validSubscription(['keys' => ['p256dh' => Crypto::b64url("\x04" . str_repeat("\1", 64))]] + $good), 'điểm không nằm trên đường cong');
    eq(null, WebPush::validSubscription(['keys' => ['p256dh' => $k['public'], 'auth' => 'abc']] + $good));
    eq(null, WebPush::validSubscription('x'));
});

test('Web Push: mã hoá RFC 8291 giải mã lại được, VAPID JWT ký đúng, 410 → xoá đăng ký', function () {
    fresh_db();
    enable_channel('webpush');
    // Khoá "trình duyệt"
    $ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $ec = openssl_pkey_get_details($ua)['ec'];
    $uaPub = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    $auth = random_bytes(16);
    $o = ntf_order([]);
    Db::insert('push_subscriptions', ['order_id' => $o['id'], 'endpoint' => 'https://fcm.googleapis.com/fcm/send/xyz', 'endpoint_hash' => hash('sha256', 'x'),
        'p256dh' => Crypto::b64url($uaPub), 'auth' => Crypto::b64url($auth), 'lang' => 'vi', 'created_at' => Clock::sql()]);
    Orders::transition((int) $o['id'], 'paid', 'test');
    eq(['webpush'], array_column(ntf_rows(), 'channel'));
    ntf_fake(['status' => 201, 'body' => '', 'headers' => ['location' => 'https://fcm.googleapis.com/m/1']]);
    eq(1, Notify::run(microtime(true) + 5)['sent']);
    $req = HttpClient::$log[0];
    eq('https://fcm.googleapis.com/fcm/send/xyz', $req['url']);
    eq('aes128gcm', $req['headers']['Content-Encoding']);
    eq('high', $req['headers']['Urgency'], 'tin khẩn');
    eq('o' . $o['id'], $req['headers']['Topic']);
    // Giải mã như trình duyệt
    $b = $req['body'];
    $salt = substr($b, 0, 16);
    eq(4096, unpack('N', substr($b, 16, 4))[1]);
    eq(65, ord($b[20]));
    $asPub = substr($b, 21, 65);
    $ecdh = openssl_pkey_derive(WebPush::publicKey($asPub), $ua, 32);
    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = substr($b, 86);
    $plain = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($ct, -16));
    ok($plain !== false, 'giải mã được');
    eq("\x02", substr($plain, -1), 'dấu kết thúc bản ghi cuối');
    $payload = json_decode(substr($plain, 0, -1), true);
    eq('/don/' . $o['track_token'], $payload['url']);
    ok(str_contains($payload['body'], 'đã nhận'), $payload['body']);
    // VAPID
    ok(preg_match('/^vapid t=([^,]+), k=(.+)$/', $req['headers']['Authorization'], $m) === 1);
    eq(Settings::get('vapid_public'), $m[2]);
    [$h, $p, $s] = explode('.', $m[1]);
    $claims = json_decode((string) Crypto::unb64url($p), true);
    eq('https://fcm.googleapis.com', $claims['aud']);
    eq('mailto:tiem@example.vn', $claims['sub']);
    ok($claims['exp'] > Clock::now()->getTimestamp() && $claims['exp'] <= Clock::now()->getTimestamp() + 86400);
    eq(1, openssl_verify($h . '.' . $p, WebPush::rawToDer((string) Crypto::unb64url($s)), WebPush::publicKey((string) Crypto::unb64url($m[2])), OPENSSL_ALGO_SHA256), 'chữ ký ES256 hợp lệ');
    // Trình duyệt huỷ đăng ký
    Orders::transition((int) $o['id'], 'printing', 'test');
    Orders::transition((int) $o['id'], 'printed', 'test');
    Orders::transition((int) $o['id'], 'ready', 'test');
    ntf_fake(['status' => 410, 'body' => 'gone']);
    eq(1, Notify::run(microtime(true) + 5)['failed']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM push_subscriptions'), 'đăng ký hết hạn bị xoá');
});

test('WebPush::derToRaw / rawToDer khứ hồi (cả số có bit cao và số ngắn)', function () {
    foreach ([str_repeat("\xff", 32) . str_repeat("\x01", 32), "\0\0\x05" . str_repeat("\x10", 29) . "\x80" . str_repeat("\0", 31)] as $raw) {
        eq(bin2hex($raw), bin2hex(WebPush::derToRaw(WebPush::rawToDer($raw))));
    }
});

test('Telegram: nhiều chat ID; mỗi chat một tin trong hàng đợi; 403 không thử lại, 429 thử lại', function () {
    fresh_db();
    eq(['-1001234567890', '111', '@shop_group'], Telegram::chatIds("-1001234567890, 111\n@shop_group 111 bad!id"));
    eq(false, Telegram::send('chưa cấu hình'), 'chưa có token');
    eq([], ntf_rows());
    enable_channel('telegram', ['telegram_chat_id' => "111\n-222"]);
    ok(Notify::configured('telegram'));
    ok(Telegram::send('Đơn mới'));
    eq(['111', '-222'], array_column(ntf_rows('telegram'), 'recipient'));
    ntf_fake(
        ['status' => 200, 'body' => '{"ok":true,"result":{"message_id":7}}'],
        ['status' => 403, 'body' => '{"ok":false,"description":"Forbidden: bot was kicked"}']
    );
    $r = Notify::run(microtime(true) + 5);
    eq([1, 1], [$r['sent'], $r['failed']]);
    eq('https://api.telegram.org/bot123%3AABC/sendMessage', HttpClient::$log[0]['url']);
    parse_str(HttpClient::$log[0]['body'], $f);
    eq(['111', 'Đơn mới'], [$f['chat_id'], $f['text']]);
    ok(str_contains((string) ntf_rows('telegram')[1]['last_error'], 'bot was kicked'));
    Telegram::send('lần hai');
    ntf_fake(['status' => 429, 'body' => '{"ok":false,"description":"Too Many Requests"}']);
    eq(2, Notify::run(microtime(true) + 5)['retry']);
    ok(Telegram::send('lần hai'), 'cùng nội dung ở lúc khác vẫn gửi (không chống trùng tin cho tiệm)');
    eq(6, count(ntf_rows('telegram')));
});

test('Telegram::test gửi ngay từng chat và ghi nhật ký "Gửi thử"', function () {
    fresh_db();
    enable_channel('telegram', ['telegram_chat_id' => '111 222']);
    ntf_fake(['status' => 200, 'body' => '{"ok":true}'], ['status' => 400, 'body' => '{"ok":false,"description":"Bad Request: chat not found"}']);
    $r = Telegram::test('Thử');
    ok($r['111']['ok']);
    ok(!$r['222']['ok'] && str_contains((string) $r['222']['error'], 'chat not found'));
    eq(['sent', 'failed'], array_column(ntf_rows(), 'status'));
    eq(['test', 'test'], array_column(ntf_rows(), 'event'));
});

test('cảnh báo tiệm: tờ in lỗi, tạo file in lỗi, sao lưu lỗi, cron không chạy (nhắc lại sau 3 giờ)', function () {
    fresh_db();
    $now = new DateTimeImmutable('2026-12-10 10:00:00');
    ok(!ShopAlerts::cronStaleDue('', '', $now), 'cron chưa chạy lần nào: không báo');
    ok(!ShopAlerts::cronStaleDue('2026-12-10 09:46:00', '', $now));
    ok(ShopAlerts::cronStaleDue('2026-12-10 09:45:00', '', $now));
    ok(!ShopAlerts::cronStaleDue('2026-12-10 09:00:00', '2026-12-10 08:00:00', $now), 'đã báo trong 3 giờ');
    ok(ShopAlerts::cronStaleDue('2026-12-10 06:00:00', '2026-12-10 07:00:00', $now));
    @mkdir(App\Config::storage('logs'), 0775, true);
    file_put_contents(App\Config::storage('logs') . '/cron.last', '2026-12-10 09:30:00');
    ok(ShopAlerts::checkCron());
    ok(!ShopAlerts::checkCron(), 'không nhắc lại ngay');
    ok(str_contains(end(Telegram::$sent), 'Cron không chạy từ 09:30'), (string) end(Telegram::$sent));
    file_put_contents(App\Config::storage('logs') . '/cron.last', Clock::sql());

    $o = make_order();
    Orders::transition((int) $o['id'], 'paid', 'test');
    App\PrintFiles::build((int) $o['id']);
    $sheet = App\PrintFiles::sheets((int) $o['id'])[0];
    App\PrintFiles::setStatus((int) $sheet['id'], 'failed', 'agent', 'Hết giấy');
    ok(str_contains(end(Telegram::$sent), 'Tờ in lỗi — đơn IA-0001') && str_contains(end(Telegram::$sent), 'Hết giấy'));
    ok(!str_contains(implode("\n", Telegram::$sent), '0905123456') || str_contains(Telegram::$sent[0], 'Đơn mới'), 'cảnh báo không lộ số điện thoại');
    $n = count(Telegram::$sent);
    App\PrintFiles::setStatus((int) $sheet['id'], 'failed', 'agent', 'Hết giấy');
    eq($n, count(Telegram::$sent), 'tờ đã lỗi báo lỗi lại: không báo trùng');

    $o2 = make_order();
    App\Jobs::$handlers['print_file'] = function (): bool {
        throw new RuntimeException('ổ đĩa đầy');
    };
    Orders::transition((int) $o2['id'], 'paid', 'test');
    for ($i = 0; $i < App\Jobs::MAX_ATTEMPTS; $i++) {
        Db::run("UPDATE jobs SET run_after = ? WHERE type = 'print_file'", [Clock::sql()]);
        App\Jobs::run(microtime(true) + 5);
    }
    ok(str_contains(end(Telegram::$sent), 'Tạo file in lỗi — đơn IA-0002') && str_contains(end(Telegram::$sent), 'ổ đĩa đầy'), (string) end(Telegram::$sent));
    ShopAlerts::backupFailed('mysqldump: access denied');
    ok(str_contains(end(Telegram::$sent), 'Sao lưu CSDL'));
});

test('dọn dẹp: nhật ký quá 90 ngày, đăng ký Web Push của đơn đã xong quá 7 ngày', function () {
    fresh_db();
    $o = make_order();
    Orders::transition((int) $o['id'], 'cancelled', 'test', 'x');
    Db::insert('push_subscriptions', ['order_id' => $o['id'], 'endpoint' => 'https://fcm.googleapis.com/x', 'endpoint_hash' => str_repeat('a', 64), 'p256dh' => 'x', 'auth' => 'y', 'created_at' => Clock::sql()]);
    Notify::queue((int) $o['id'], 'paid', 'sms', '0905123456', 'vi', null, 'x', null, Clock::now());
    Db::run("UPDATE notifications SET status = 'sent', created_at = ?", [Clock::sql(Clock::now()->modify('-91 days'))]);
    eq(['logs' => 1, 'subs' => 0], Notify::cleanup(), 'đơn mới huỷ hôm nay: giữ đăng ký');
    Clock::fix(Clock::now()->modify('+8 days'));
    eq(['logs' => 0, 'subs' => 1], Notify::cleanup());
});
