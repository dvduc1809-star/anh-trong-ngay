<?php
// Giai đoạn 5 qua HTTP: 5 ngôn ngữ, SEO, chính sách, biên nhận, trả tiền mặt, liên hệ, quyền admin.
declare(strict_types=1);

require_once __DIR__ . '/../http_lib.php';

use App\Db;
use App\Orders;
use App\Settings;

function h_cash(bool $on, array $more = []): void
{
    Settings::set('cash_enabled', $on ? '1' : '0');
    foreach ($more as $k => $v) {
        Settings::set($k, (string) $v);
    }
    Settings::flush();
}

test('ngôn ngữ: tự nhận Accept-Language, ?lang= ghi cookie, thẻ html lang đúng', function () {
    fresh_db();
    $zh = req('GET', '/', ['headers' => ['Accept-Language: zh-CN,zh;q=0.9']]);
    eq(200, $zh['status']);
    ok(str_contains($zh['body'], '<html lang="zh-Hans">'));
    ok(str_contains($zh['body'], '手机照片冲印'));
    $ko = req('GET', '/?lang=ko', ['headers' => ['Accept-Language: vi']]);
    ok(str_contains($ko['body'], '<html lang="ko">'));
    ok(str_contains((string) ($ko['headers']['set-cookie'] ?? ''), 'lang=ko'), 'nhớ lựa chọn bằng cookie');
    $ru = req('GET', '/dat-in', ['headers' => ['Cookie: lang=ru', 'Accept-Language: en']]);
    ok(str_contains($ru['body'], '<html lang="ru">'), 'cookie thắng Accept-Language');
    $de = req('GET', '/', ['headers' => ['Accept-Language: de-DE']]);
    ok(str_contains($de['body'], '<html lang="en">'), 'ngôn ngữ không hỗ trợ → tiếng Anh');
    $vi = req('GET', '/');
    ok(str_contains($vi['body'], '<html lang="vi">'));
    // Nút đổi ngôn ngữ có đủ 5 lựa chọn
    foreach (['vi', 'en', 'zh', 'ru', 'ko'] as $l) {
        ok(str_contains($vi['body'], 'data-lang="' . $l . '"'), "nút $l");
    }
});

test('không dùng Google Fonts / dịch vụ Google; phông tự host có trong trang và CSP', function () {
    fresh_db();
    foreach (['/', '/dat-in', '/chinh-sach-rieng-tu', '/admin/login'] as $p) {
        $r = req('GET', $p . '?lang=zh');
        ok(!preg_match('#googleapis|gstatic|google\.com#', $r['body']), "$p không gọi Google");
        ok(str_contains($r['body'], '/assets/css/fonts.css'), "$p có fonts.css");
    }
    $csp = (string) req('GET', '/')['headers']['content-security-policy'];
    ok(!str_contains($csp, 'google'), 'CSP không còn cho phép Google Fonts');
    ok(str_contains($csp, "font-src 'self'"));
    $css = (string) file_get_contents(APP_ROOT . '/public/assets/css/fonts.css');
    preg_match_all('#url\(\.\./fonts/([^)]+)\)#', $css, $m);
    ok(count($m[1]) >= 30, 'đủ các mặt phông');
    foreach (array_unique($m[1]) as $f) {
        ok(is_file(APP_ROOT . '/public/assets/fonts/' . $f), "có tệp $f");
    }
    ok(str_contains($css, 'U+0400-045F'), 'có Cyrillic (tiếng Nga) qua unicode-range');
});

test('SEO: hreflang, canonical, og theo ngôn ngữ, JSON-LD LocalBusiness ở trang chủ; trang đơn không lập chỉ mục', function () {
    fresh_db();
    Settings::set('shop_phone', '0258 111 222');
    Settings::flush();
    $home = req('GET', '/?lang=ru')['body'];
    preg_match_all('#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">#', $home, $m);
    eq(['vi', 'en', 'zh-Hans', 'ru', 'ko', 'x-default'], $m[1]);
    ok(str_contains($home, '<link rel="canonical" href="http://127.0.0.1:8090/?lang=ru">'));
    ok(str_contains($home, '<meta property="og:locale" content="ru_RU">'));
    ok(str_contains($home, 'Печать фото с телефона'), 'og/meta theo ngôn ngữ');
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $home, $j);
    $ld = json_decode($j[1] ?? '', true);
    eq('LocalBusiness', $ld['@type'] ?? null);
    eq('0258 111 222', $ld['telephone'] ?? null);
    [$tr] = http_order();
    $track = req('GET', "/don/$tr")['body'];
    ok(str_contains($track, 'noindex'), 'trang theo dõi đơn: noindex');
    ok(!str_contains($track, '<link rel="alternate"'), 'không quảng bá link riêng của khách');
    $sm = req('GET', '/sitemap.xml');
    eq(200, $sm['status']);
    ok(str_contains($sm['headers']['content-type'], 'xml'));
    ok(simplexml_load_string($sm['body']) !== false);
    ok(str_contains($sm['body'], 'hreflang="zh-Hans"'));
    $rb = req('GET', '/robots.txt');
    eq(200, $rb['status']);
    ok(str_contains($rb['body'], 'Sitemap: '));
});

test('chính sách quyền riêng tư: 5 ngôn ngữ, ghi số ngày giữ ảnh, có link ở chân trang', function () {
    fresh_db();
    foreach (['vi' => 'Chính sách quyền riêng tư', 'en' => 'Privacy policy', 'zh' => '隐私政策', 'ru' => 'Политика конфиденциальности', 'ko' => '개인정보 처리방침'] as $l => $title) {
        $r = req('GET', '/chinh-sach-rieng-tu?lang=' . $l);
        eq(200, $r['status']);
        ok(str_contains($r['body'], $title), $l);
        ok(str_contains($r['body'], '7'), 'số ngày giữ ảnh');
    }
    ok(str_contains(req('GET', '/')['body'], 'href="/chinh-sach-rieng-tu"'));
});

test('trang đặt in: tên khu vực theo ngôn ngữ, cấu hình tiền mặt chỉ có khi bật', function () {
    fresh_db();
    $boot = function (string $q): array {
        preg_match('/data-boot="([^"]+)"/', req('GET', '/dat-in' . $q)['body'], $m);
        return json_decode(html_entity_decode($m[1]), true);
    };
    $b = $boot('?lang=zh');
    eq('市中心', $b['zones'][0]['name']);
    eq(null, $b['cash'], 'tiền mặt mặc định tắt → không gửi cấu hình');
    ok(isset($b['apps']['kakao']), 'danh sách ứng dụng liên lạc');
    eq('周日,周一,周二,周三,周四,周五,周六', $b['i18n']['fmt_wd']);
    h_cash(true, ['cash_max_total' => '150000']);
    eq(['max' => 150000], $boot('?lang=en')['cash']);
});

test('trả tiền mặt qua HTTP: tắt thì từ chối, bật thì trang đơn hiện số tiền mang theo', function () {
    fresh_db();
    [$tr, $tk] = http_draft();
    $u = http_upload($tr, $tk, make_jpeg(1800, 1200));
    $slot = req('GET', '/api/slots?sheets=1')['json']['slots'][0]['value'];
    $body = ['lines' => [['photo_id' => $u['json']['photo']['id'], 'size_id' => 3, 'qty' => 2, 'fit' => 'fill']],
        'method' => 'pickup', 'slot' => $slot, 'name' => 'Ivan', 'phone' => '+7 916 123 45 67', 'pay' => 'cash', 'lang' => 'ru',
        'email' => 'ivan@example.com', 'contact_app' => 'telegram', 'contact_id' => '@ivan_p'];
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body]);
    eq(422, $r['status']);
    eq('disabled', $r['json']['fields']['pay'] ?? null);
    h_cash(true);
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body]);
    eq(200, $r['status'], $r['body']);
    $o = Orders::byTrack($tr);
    eq('pending_cash', $o['status']);
    eq('ru', $o['lang']);
    eq('@ivan_p', $o['contact_id']);
    $page = req('GET', "/don/$tr?lang=ru")['body'];
    ok(str_contains($page, 'data-testid="cash-due"'));
    ok(str_contains($page, "10.000\u{a0}₫"));
    ok(str_contains($page, 'время во Вьетнаме'), 'ghi giờ Việt Nam cho khách nước ngoài');
    ok(!str_contains($page, 'data-payload="000201'), 'không hiện QR chuyển khoản');
    ok(!str_contains($page, 'receipt-link'), 'chưa trả tiền → chưa có biên nhận');
    eq(404, req('GET', "/don/$tr/bien-nhan")['status']);
});

test('admin đơn tiền mặt: nhân viên nhận tiền & giao; "Không tới nhận" chỉ sau giờ hẹn + N giờ; link ứng dụng liên lạc', function () {
    fresh_db();
    h_cash(true);
    $o = make_order(['pay' => 'cash', 'contact_app' => 'whatsapp', 'contact_id' => '']);
    $staff = admin_jar('nv1', 'staff');
    $page = req('GET', '/admin/don/' . $o['id'], ['jar' => $staff]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'https://wa.me/84905123456'), 'link WhatsApp theo số của đơn');
    ok(str_contains($page['body'], 'Tiền mặt khi nhận'));
    ok(str_contains($page['body'], 'data-testid="cash-collect"'));
    ok(!str_contains($page['body'], 'data-testid="no-show"'), 'chưa quá giờ hẹn');
    $csrf = csrf_of($page['body']);
    $post = fn (string $action, int $id, string $from) => req('POST', "/admin/don/$id/trang-thai", ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'action' => $action, 'from' => $from]]);
    eq(303, $post('no_show', (int) $o['id'], 'pending_cash')['status']);
    eq('pending_cash', Orders::find((int) $o['id'])['status'], 'chưa tới hạn thì không huỷ được');
    Db::run('UPDATE orders SET slot_at = ? WHERE id = ?', ['2026-12-10 06:00:00', $o['id']]); // server test cố định giờ 2026-12-10 10:00 (INANH_FAKE_NOW)
    ok(str_contains(req('GET', '/admin/don/' . $o['id'], ['jar' => $staff])['body'], 'data-testid="no-show"'));
    $post('no_show', (int) $o['id'], 'pending_cash');
    eq('cancelled', Orders::find((int) $o['id'])['status']);
    ok(App\Cash::isBlocked('0905123456'));
    $o2 = make_order(['pay' => 'bank']);
    Db::run('DELETE FROM cash_blocks');
    $o3 = make_order(['pay' => 'cash', 'phone' => '0905000111']);
    $post('cash_collect', (int) $o3['id'], 'pending_cash');
    $after = Orders::find((int) $o3['id']);
    eq('done', $after['status']);
    eq((int) $after['total'], (int) $after['paid_amount']);
    $post('cash_collect', (int) $o2['id'], 'pending');
    eq('pending', Orders::find((int) $o2['id'])['status'], 'đơn chuyển khoản không "nhận tiền mặt" được');
});

test('cài đặt tiền mặt: chỉ chủ tiệm; kiểm giá trị; bỏ chặn số điện thoại', function () {
    fresh_db();
    $staff = admin_jar('nv1', 'staff');
    $csrf = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $staff])['body']);
    $form = ['_csrf' => $csrf, 'section' => 'cash', 'cash_enabled' => '1', 'cash_max_total' => '300.000', 'cash_print_policy' => 'print_before_slot',
        'cash_print_before_min' => '45', 'cash_noshow_hours' => '3'];
    eq(403, req('POST', '/admin/cai-dat', ['jar' => $staff, 'form' => $form])['status']);
    ok(!str_contains(req('GET', '/admin/cai-dat', ['jar' => $staff])['body'], 'data-testid="cash-settings"'), 'nhân viên không thấy khối tiền mặt');
    Settings::flush();
    eq('0', Settings::get('cash_enabled'));
    $owner = admin_jar('chu', 'owner');
    $form['_csrf'] = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $owner])['body']);
    eq(303, req('POST', '/admin/cai-dat', ['jar' => $owner, 'form' => $form])['status']);
    Settings::flush();
    eq(['1', '300000', 'print_before_slot', '45', '3'], [Settings::get('cash_enabled'), Settings::get('cash_max_total'), Settings::get('cash_print_policy'),
        Settings::get('cash_print_before_min'), Settings::get('cash_noshow_hours')]);
    req('POST', '/admin/cai-dat', ['jar' => $owner, 'form' => ['cash_print_policy' => 'lung_tung', 'cash_noshow_hours' => '0'] + $form]);
    Settings::flush();
    eq('print_before_slot', Settings::get('cash_print_policy'), 'giá trị sai không được lưu');
    Db::run("INSERT INTO cash_blocks (phone, order_id, reason, created_by, created_at) VALUES ('0905222333', NULL, 'thử', 'x', NOW())");
    ok(str_contains(req('GET', '/admin/cai-dat', ['jar' => $owner])['body'], 'data-testid="cash-block"'));
    req('POST', '/admin/cai-dat', ['jar' => $owner, 'form' => ['_csrf' => $form['_csrf'], 'section' => 'cash', 'unblock' => '0905222333']]);
    ok(!App\Cash::isBlocked('0905222333'));
});

test('biên nhận: sai token 404, chưa trả 404, đã trả thì có trang in được + PDF theo ngôn ngữ', function () {
    fresh_db();
    [$tr] = http_order();
    eq(404, req('GET', '/don/' . str_repeat('0', 32) . '/bien-nhan')['status']);
    eq(404, req('GET', "/don/$tr/bien-nhan")['status'], 'chưa trả tiền');
    eq(404, req('GET', "/don/$tr/bien-nhan.pdf")['status']);
    $o = Orders::byTrack($tr);
    Orders::transition((int) $o['id'], 'paid', 'test', null, ['paid_amount' => (int) $o['total']]);
    $track = req('GET', "/don/$tr?lang=en")['body'];
    ok(str_contains($track, 'data-testid="receipt-link"'));
    $vi = req('GET', "/don/$tr/bien-nhan");
    eq(200, $vi['status']);
    ok(str_contains($vi['body'], 'Biên nhận, không phải hoá đơn GTGT'));
    ok(str_contains($vi['body'], 'noindex'));
    $ko = req('GET', "/don/$tr/bien-nhan?lang=ko")['body'];
    ok(str_contains($ko, '부가가치세(VAT) 계산서가 아닙니다'));
    ok(str_contains($ko, 'Biên nhận, không phải hoá đơn GTGT'), 'kèm câu tiếng Việt cho khách nước ngoài');
    ok(str_contains($ko, '0905•••222'), 'che số điện thoại');
    $pdf = req('GET', "/don/$tr/bien-nhan.pdf?lang=zh");
    eq(200, $pdf['status']);
    eq('application/pdf', $pdf['headers']['content-type']);
    ok(str_starts_with($pdf['body'], '%PDF-'));
    ok(str_contains((string) $pdf['headers']['content-disposition'], 'bien-nhan-IA0001.pdf'));
});
