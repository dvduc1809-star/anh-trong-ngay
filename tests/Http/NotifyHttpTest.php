<?php
// Giai đoạn 8 (SPEC 10): route thông báo — trang admin Thông báo (chỉ chủ tiệm), gửi thử, Web Push của khách,
// manifest riêng của trang theo dõi, tự làm mới danh sách đơn, tuỳ chọn cảnh báo theo tài khoản.
declare(strict_types=1);

require_once __DIR__ . '/../http_lib.php';

use App\Crypto;
use App\Db;
use App\Orders;
use App\Settings;

/** Đăng ký Web Push hợp lệ (khoá thật trên đường cong P-256). */
function ntf_sub(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc'): array
{
    $k = App\Channels\WebPush::generateKeys();
    return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $k['public'], 'auth' => Crypto::b64url(random_bytes(16))]];
}

test('admin Thông báo: khách → đăng nhập; nhân viên → 403; chủ tiệm xem được; menu chỉ chủ tiệm thấy', function () {
    fresh_db();
    $r = req('GET', '/admin/thong-bao');
    eq(303, $r['status']);
    eq('/admin/login', $r['headers']['location']);
    $staff = admin_jar('nv', 'staff');
    eq(403, req('GET', '/admin/thong-bao', ['jar' => $staff])['status']);
    $page = req('GET', '/admin', ['jar' => $staff]);
    ok(!str_contains($page['body'], 'href="/admin/thong-bao"'), 'nhân viên không thấy menu Thông báo');
    $p = req('POST', '/admin/thong-bao', ['jar' => $staff, 'form' => ['_csrf' => csrf_of($page['body']), 'section' => 'quiet', 'quiet_start' => '20:00', 'quiet_end' => '08:00']]);
    eq(403, $p['status'], 'nhân viên không lưu được');
    eq('22:00', Settings::get('quiet_start'));
    $owner = admin_jar('chu', 'owner');
    $p = req('GET', '/admin/thong-bao', ['jar' => $owner]);
    eq(200, $p['status']);
    ok(str_contains($p['body'], '<h1>Thông báo</h1>') && str_contains($p['body'], 'Nhật ký gửi') && str_contains($p['body'], 'Chưa có tin nào.'));
    ok(str_contains(req('GET', '/admin', ['jar' => $owner])['body'], 'href="/admin/thong-bao"'));
});

test('lưu Telegram: token mã hoá, không hiện lại; ô trống = giữ; tick xoá = xoá; chat ID sai bị báo; thiếu CSRF bị chặn', function () {
    fresh_db();
    $jar = admin_jar('chu');
    $csrf = csrf_of(req('GET', '/admin/thong-bao', ['jar' => $jar])['body']);
    $r = req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => ['section' => 'telegram', 'telegram_token' => '123:SECRET', 'telegram_chat_id' => '1']]);
    eq(303, $r['status']);
    eq('/admin', $r['headers']['location'], 'thiếu CSRF → về trang admin, không lưu');
    Settings::flush();
    eq('', Settings::get('telegram_token'));
    req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'telegram', 'telegram_token' => '123:SECRET', 'telegram_chat_id' => "-1001234567890\n111, 111"]]);
    Settings::flush();
    ok(str_starts_with(Settings::get('telegram_token'), 'enc1:'), 'lưu mã hoá');
    eq('123:SECRET', Settings::secret('telegram_token'));
    eq("-1001234567890\n111", Settings::get('telegram_chat_id'));
    $page = req('GET', '/admin/thong-bao', ['jar' => $jar])['body'];
    ok(!str_contains($page, '123:SECRET'), 'không in token ra trang');
    ok(str_contains($page, 'ĐÃ LƯU (ĐỂ TRỐNG = GIỮ)'));
    req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'telegram', 'telegram_token' => '', 'telegram_chat_id' => '111']]);
    Settings::flush();
    eq('123:SECRET', Settings::secret('telegram_token'), 'ô trống = giữ');
    $r = req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'telegram', 'telegram_chat_id' => 'abc!!']]);
    ok(str_contains(req('GET', '/admin/thong-bao', ['jar' => $jar])['body'], 'Chat ID là số'), 'báo chat ID sai');
    req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'telegram', 'clear_telegram_token' => '1', 'telegram_chat_id' => '111']]);
    Settings::flush();
    eq('', Settings::get('telegram_token'), 'đã xoá');
});

test('lưu kênh: SMS / email / ZNS / giờ im lặng kiểm dữ liệu; Web Push tạo khoá VAPID (bí mật không lộ)', function () {
    fresh_db();
    $jar = admin_jar('chu');
    $csrf = csrf_of(req('GET', '/admin/thong-bao', ['jar' => $jar])['body']);
    $post = fn (array $f) => req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => $f + ['_csrf' => $csrf]]);
    $post(['section' => 'sms', 'sms_provider' => 'esms', 'sms_api_key' => 'AK', 'sms_secret_key' => 'SK', 'sms_brandname' => 'ATN', 'notify_sms' => '1']);
    Settings::flush();
    ok(App\Notify::enabled('sms'));
    $post(['section' => 'sms', 'sms_provider' => 'http', 'sms_url' => 'http://khong-an-toan']);
    Settings::flush();
    eq('esms', Settings::get('sms_provider'), 'địa chỉ http:// bị từ chối');
    $post(['section' => 'email', 'smtp_host' => 'mail.vi du', 'smtp_port' => '587', 'smtp_security' => 'tls', 'smtp_from' => 'a@b.vn']);
    Settings::flush();
    eq('', Settings::get('smtp_host'), 'tên máy chủ sai không lưu');
    $post(['section' => 'email', 'smtp_host' => 'mail.example.vn', 'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_from' => 'a@b.vn', 'smtp_from_name' => "Tiệm\r\nBcc: x", 'smtp_pass' => 'pw', 'notify_email' => '1']);
    Settings::flush();
    eq(['mail.example.vn', '465', 'ssl', 'Tiệm  Bcc: x'], [Settings::get('smtp_host'), Settings::get('smtp_port'), Settings::get('smtp_security'), Settings::get('smtp_from_name')]);
    eq('pw', Settings::secret('smtp_pass'));
    $post(['section' => 'zns', 'zns_endpoint' => 'https://business.openapi.zalo.me/message/template', 'zns_app_id' => '99', 'zns_access_token' => 'AT',
        'tpl' => ['paid' => ['id' => '12x', 'params' => 'a={code}']], 'notify_zns' => '1']);
    Settings::flush();
    eq('', Settings::get('zns_templates'), 'template ID sai → không lưu');
    $post(['section' => 'zns', 'zns_endpoint' => 'https://business.openapi.zalo.me/message/template', 'zns_app_id' => '99', 'zns_access_token' => 'AT',
        'tpl' => ['paid' => ['id' => '205644', 'params' => "order_code={code}\ncustomer_name={name}"], 'ready' => ['id' => '', 'params' => '']], 'notify_zns' => '1']);
    Settings::flush();
    eq(['paid'], array_keys(App\Channels\Zns::templates()));
    ok(App\Notify::enabled('zns'));
    $post(['section' => 'quiet', 'quiet_start' => '21:30', 'quiet_end' => '6:45']);
    Settings::flush();
    eq(['21:30', '06:45'], [Settings::get('quiet_start'), Settings::get('quiet_end')]);
    $post(['section' => 'quiet', 'quiet_start' => '25:00', 'quiet_end' => '06:00']);
    Settings::flush();
    eq('21:30', Settings::get('quiet_start'));
    $post(['section' => 'webpush', 'generate' => '1']);
    Settings::flush();
    eq(87, strlen(Settings::get('vapid_public')), '65 byte base64url');
    $priv = Settings::secret('vapid_private');
    eq(43, strlen($priv));
    $post(['section' => 'webpush', 'notify_webpush' => '1', 'vapid_subject' => 'tiem@example.vn']);
    Settings::flush();
    ok(App\Notify::enabled('webpush'));
    $page = req('GET', '/admin/thong-bao', ['jar' => $jar])['body'];
    ok(str_contains($page, Settings::get('vapid_public')) && !str_contains($page, $priv), 'hiện khoá công khai, không hiện khoá bí mật');
    ok(str_contains($page, 'Gửi thử tới trình duyệt này'));
    $r = $post(['section' => 'khac']);
    eq(400, $r['status']);
});

test('mẫu tin: lưu theo sự kiện × ngôn ngữ, báo biến không có, dùng lại mặc định', function () {
    fresh_db();
    $jar = admin_jar('chu');
    $csrf = csrf_of(req('GET', '/admin/thong-bao', ['jar' => $jar])['body']);
    $post = fn (array $f) => req('POST', '/admin/thong-bao', ['jar' => $jar, 'form' => $f + ['_csrf' => $csrf, 'section' => 'template']]);
    $post(['event' => 'ready', 'lang' => 'zh', 'subject' => 'X', 'body' => '订单 {code} {khong_co}']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM notify_templates'));
    ok(str_contains(req('GET', '/admin/thong-bao', ['jar' => $jar])['body'], 'Biến không có: {khong_co}'));
    $post(['event' => 'ready', 'lang' => 'zh', 'subject' => '取件 {code}', 'body' => "订单 {code} 已好\r\n{link}"]);
    $t = Db::one("SELECT * FROM notify_templates WHERE event = 'ready' AND lang = 'zh'");
    eq(['取件 {code}', "订单 {code} 已好\n{link}"], [$t['subject'], $t['body']]);
    ok(str_contains(req('GET', '/admin/thong-bao', ['jar' => $jar])['body'], 'ĐÃ SỬA: ZH'));
    $post(['event' => 'ready', 'lang' => 'zh', 'reset' => '1']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM notify_templates'));
    eq(400, $post(['event' => 'khong', 'lang' => 'zh', 'body' => 'x'])['status']);
    eq(400, $post(['event' => 'ready', 'lang' => 'fr', 'body' => 'x'])['status']);
});

test('gửi thử: kiểm người nhận; máy chủ test không gọi mạng → báo lỗi rõ ràng và ghi nhật ký; Web Push qua JSON cần CSRF', function () {
    fresh_db();
    enable_channel('sms');
    $jar = admin_jar('chu');
    $csrf = csrf_of(req('GET', '/admin/thong-bao', ['jar' => $jar])['body']);
    req('POST', '/admin/thong-bao/gui-thu', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'channel' => 'sms', 'to' => '+79161234567']]);
    ok(str_contains(req('GET', '/admin/thong-bao', ['jar' => $jar])['body'], 'Nhập số điện thoại Việt Nam'));
    req('POST', '/admin/thong-bao/gui-thu', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'channel' => 'sms', 'to' => '0905 123 456']]);
    $page = req('GET', '/admin/thong-bao', ['jar' => $jar])['body'];
    ok(str_contains($page, 'Gửi thử SMS thất bại'), 'mạng bị tắt trong test → thất bại có thông báo');
    $row = Db::one("SELECT * FROM notifications WHERE event = 'test'");
    eq(['sms', 'failed', '0905•••456'], [$row['channel'], $row['status'], $row['recipient']]);
    eq(400, req('POST', '/admin/thong-bao/gui-thu', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'channel' => 'fax']])['status']);
    $staff = admin_jar('nv', 'staff');
    eq(403, req('POST', '/admin/thong-bao/gui-thu', ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'channel' => 'sms', 'to' => '0905123456']])['status']);
    enable_channel('webpush');
    $r = req('POST', '/admin/thong-bao/gui-thu', ['jar' => $jar, 'json' => ['channel' => 'webpush', 'subscription' => ntf_sub()]]);
    eq(303, $r['status'], 'JSON không có header X-CSRF → bị chặn');
    $r = req('POST', '/admin/thong-bao/gui-thu', ['jar' => $jar, 'headers' => ['X-CSRF: ' . $csrf], 'json' => ['channel' => 'webpush', 'subscription' => ntf_sub('https://evil.example/x')]]);
    eq([false, 'Trình duyệt chưa đăng ký nhận thông báo'], [$r['json']['ok'], $r['json']['error']], 'địa chỉ push lạ bị từ chối');
    $r = req('POST', '/admin/thong-bao/gui-thu', ['jar' => $jar, 'headers' => ['X-CSRF: ' . $csrf], 'json' => ['channel' => 'webpush', 'subscription' => ntf_sub()]]);
    eq(false, $r['json']['ok']);
    ok(str_contains((string) $r['json']['error'], 'HTTP 0'), 'đi tới bước gửi (mạng tắt trong test)');
});

test('khách bật Web Push: tính năng tắt → 404; sai token → 404; địa chỉ lạ → 422; tối đa 5 thiết bị; đơn đã xong → 409; tắt được', function () {
    fresh_db();
    [$tr] = http_order();
    $url = "/api/orders/$tr/push";
    eq(404, req('POST', $url, ['json' => ['subscription' => ntf_sub()]])['status'], 'chưa bật Web Push');
    enable_channel('webpush');
    eq(404, req('POST', '/api/orders/' . str_repeat('0', 32) . '/push', ['json' => ['subscription' => ntf_sub()]])['status']);
    eq(422, req('POST', $url, ['json' => ['subscription' => ntf_sub('https://127.0.0.1/x')]])['status'], 'chống SSRF');
    eq(422, req('POST', $url, ['json' => ['subscription' => ['endpoint' => 'https://fcm.googleapis.com/x', 'keys' => ['p256dh' => 'abc', 'auth' => 'def']]]])['status']);
    eq(422, req('POST', $url, ['json' => []])['status']);
    $sub = ntf_sub();
    eq(201, req('POST', $url, ['json' => ['subscription' => $sub, 'lang' => 'ko']])['status']);
    eq(200, req('POST', $url, ['json' => ['subscription' => $sub]])['status'], 'gửi lại cùng thiết bị: cập nhật, không thêm');
    $o = Orders::byTrack($tr);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM push_subscriptions WHERE order_id = ?', [$o['id']]));
    eq('ko', Db::value('SELECT lang FROM push_subscriptions'));
    for ($i = 2; $i <= 5; $i++) {
        eq(201, req('POST', $url, ['json' => ['subscription' => ntf_sub('https://fcm.googleapis.com/fcm/send/' . $i)]])['status']);
    }
    eq(409, req('POST', $url, ['json' => ['subscription' => ntf_sub('https://fcm.googleapis.com/fcm/send/6')]])['status'], 'quá 5 thiết bị');
    $del = req('DELETE', $url, ['json' => ['endpoint' => $sub['endpoint']]]);
    eq([200, 1], [$del['status'], $del['json']['removed']]);
    eq(404, req('DELETE', '/api/orders/' . str_repeat('a', 32) . '/push', ['json' => ['endpoint' => 'x']])['status']);
    Orders::transition((int) $o['id'], 'cancelled', 'test', 'x');
    eq(409, req('POST', $url, ['json' => ['subscription' => ntf_sub()]])['status'], 'đơn đã huỷ');
});

test('trang theo dõi: khối "Bật thông báo" chỉ khi Web Push bật và đơn còn xử lý; manifest riêng mở đúng đơn', function () {
    fresh_db();
    [$tr] = http_order();
    $p = req('GET', "/don/$tr");
    ok(!str_contains($p['body'], 'id="pushBox"'), 'tắt → không hiện');
    ok(str_contains($p['body'], '<link rel="manifest" href="/don/' . $tr . '/manifest.webmanifest">'));
    enable_channel('webpush');
    $p = req('GET', "/don/$tr", ['headers' => ['Accept-Language: ru']]);
    ok(str_contains($p['body'], 'id="pushBox"') && str_contains($p['body'], 'data-key="' . Settings::get('vapid_public') . '"'));
    ok(str_contains($p['body'], 'Включить уведомления'), 'theo ngôn ngữ khách');
    $m = req('GET', "/don/$tr/manifest.webmanifest");
    eq(200, $m['status']);
    ok(str_starts_with($m['headers']['content-type'], 'application/manifest+json'));
    eq(['/don/' . $tr, '/don/' . $tr, 'standalone'], [$m['json']['start_url'], $m['json']['id'], $m['json']['display']]);
    ok(!isset($m['json']['share_target']));
    eq(404, req('GET', '/don/' . str_repeat('b', 32) . '/manifest.webmanifest')['status']);
    $o = Orders::byTrack($tr);
    Orders::transition((int) $o['id'], 'cancelled', 'test', 'x');
    ok(!str_contains(req('GET', "/don/$tr")['body'], 'id="pushBox"'), 'đơn đã huỷ → không hiện');
});

test('đặt đơn qua HTTP: lưu kênh khách chọn (chỉ kênh hợp lệ); số nước ngoài không có SMS; trang đặt gửi danh sách kênh đang bật', function () {
    fresh_db();
    enable_channel('sms');
    enable_channel('email');
    ok(str_contains(req('GET', '/dat-in')['body'], '&quot;notify&quot;:[&quot;sms&quot;,&quot;email&quot;]'), 'trang đặt biết kênh đang bật');
    [$tr] = http_order(['notify' => ['sms', 'zns', 'email'], 'email' => 'k@example.com']);
    eq('sms,email', Orders::byTrack($tr)['notify']);
    [$tr2] = http_order(['notify' => ['sms'], 'phone' => '+79161234567']);
    eq(null, Orders::byTrack($tr2)['notify'], 'số Nga: không SMS');
    [$tr3] = http_order(['notify' => 'sms']);
    eq('sms', Orders::byTrack($tr3)['notify'], 'gửi sai kiểu → dùng mặc định');
});

test('tự làm mới danh sách đơn: cần đăng nhập; trả HTML + đơn mới đã thanh toán sau mốc; tuỳ chọn cảnh báo theo tài khoản', function () {
    fresh_db();
    eq(303, req('GET', '/admin/api/don')['status']);
    $jar = admin_jar('nv', 'staff');
    $page = req('GET', '/admin', ['jar' => $jar]);
    ok(str_contains($page['body'], 'id="liveBar"') && str_contains($page['body'], 'js/admin-live.js'));
    ok(!str_contains($page['body'], 'location.reload'), 'bỏ tải lại cả trang của v1');
    preg_match('/data-seq="(\d+)"/', $page['body'], $m);
    $seq = (int) $m[1];
    $r = req('GET', '/admin/api/don?since=' . $seq, ['jar' => $jar]);
    eq(200, $r['status']);
    eq([], $r['json']['newPaid']);
    ok(str_contains($r['json']['html'], 'Không có đơn nào.'));
    $o = make_order();
    App\Payments::record('sepay', 'tx-live', (int) $o['total'], 'CK ' . $o['code']);
    $r = req('GET', '/admin/api/don?tab=paid&since=' . $seq, ['jar' => $jar]);
    eq(1, count($r['json']['newPaid']));
    eq('IA-0001', $r['json']['newPaid'][0]['code']);
    ok($r['json']['seq'] > $seq);
    ok(str_contains($r['json']['html'], 'Khách Test') && str_contains($r['json']['html'], 'data-confirm') === false, 'tab "Cần in"');
    eq([], req('GET', '/admin/api/don?since=' . $r['json']['seq'], ['jar' => $jar])['json']['newPaid'], 'không báo lại');
    $html = req('GET', '/admin/api/don?q=' . rawurlencode('<script>'), ['jar' => $jar])['json']['html'];
    ok(!str_contains($html, '<script>'), 'từ khoá được thoát HTML');
    // tuỳ chọn cảnh báo
    $csrf = csrf_of($page['body']);
    eq(303, req('POST', '/admin/canh-bao', ['jar' => $jar, 'json' => ['sound' => false]])['status'], 'thiếu CSRF');
    $r = req('POST', '/admin/canh-bao', ['jar' => $jar, 'headers' => ['X-CSRF: ' . $csrf], 'json' => ['sound' => false, 'browser' => true]]);
    eq([true, false, true], [$r['json']['ok'], $r['json']['sound'], $r['json']['browser']]);
    eq(['0', '1'], array_map('strval', array_values(Db::one("SELECT alert_sound, alert_browser FROM admins WHERE username = 'nv'"))));
    $owner = admin_jar('chu');
    ok(str_contains(req('GET', '/admin', ['jar' => $owner])['body'], 'data-sound="1"'), 'tài khoản khác giữ mặc định');
});

test('chi tiết đơn (admin): kênh khách chọn + thông báo đã gửi; dòng đã thoát HTML', function () {
    fresh_db();
    enable_channel('sms');
    $o = make_order(['notify' => ['sms'], 'name' => '<b>Lan</b>']);
    Orders::transition((int) $o['id'], 'paid', 'test');
    $jar = admin_jar('nv', 'staff');
    $p = req('GET', '/admin/don/' . $o['id'], ['jar' => $jar]);
    ok(str_contains($p['body'], 'data-testid="notify-channels">SMS<'));
    ok(str_contains($p['body'], 'Thông báo đã gửi cho khách') && str_contains($p['body'], 'Đã nhận tiền') && str_contains($p['body'], '0905•••456'));
    ok(!str_contains($p['body'], '<b>Lan</b>'));
});
