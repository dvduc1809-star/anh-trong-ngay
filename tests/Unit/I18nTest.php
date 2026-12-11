<?php
// Giai đoạn 5 (SPEC 11): 5 ngôn ngữ, định dạng tiền / ngày giờ, SEO, liên hệ, vẽ chữ nhiều thứ tiếng.
declare(strict_types=1);

use App\Catalog;
use App\Contact;
use App\I18n;
use App\Seed;
use App\Seo;
use App\TextRender;

test('Accept-Language: chọn ngôn ngữ có trọng số cao nhất mà web hỗ trợ', function () {
    eq('vi', I18n::fromAcceptLanguage(''));
    eq('vi', I18n::fromAcceptLanguage('vi-VN,vi;q=0.9,en;q=0.8'));
    eq('zh', I18n::fromAcceptLanguage('zh-CN,zh;q=0.9'));
    eq('zh', I18n::fromAcceptLanguage('zh-TW'));
    eq('ko', I18n::fromAcceptLanguage('ko-KR,ko;q=0.9,en-US;q=0.8'));
    eq('ru', I18n::fromAcceptLanguage('ru-RU,ru;q=0.9,en;q=0.5'));
    eq('en', I18n::fromAcceptLanguage('de-DE,de;q=0.9'), 'không hỗ trợ → tiếng Anh');
    eq('en', I18n::fromAcceptLanguage('fr;q=0.9, en;q=0.4'));
    eq('ru', I18n::fromAcceptLanguage('en;q=0.3, ru;q=0.8'), 'theo trọng số, không theo thứ tự');
    eq('ko', I18n::fromAcceptLanguage('ko, zh'), 'cùng trọng số: mục đứng trước');
    eq('en', I18n::fromAcceptLanguage('vi;q=0, en'), 'q=0 nghĩa là không nhận');
    eq('en', I18n::fromAcceptLanguage('*'));
});

test('tiền luôn kiểu Việt Nam ở mọi ngôn ngữ', function () {
    foreach (I18n::LANGS as $l) {
        I18n::use($l);
        eq("1.500.000\u{a0}₫", vnd(1500000), $l);
        eq('12.345', num(12345), $l);
    }
    I18n::use('vi');
});

test('ngày giờ theo ngôn ngữ, ghi "giờ Việt Nam" cho khách nước ngoài', function () {
    $d = new DateTimeImmutable('2026-12-11 14:05:00'); // thứ Sáu
    $want = [
        'vi' => ['T6 11/12', '11/12/2026', '14:05'],
        'en' => ['Fri 11 Dec', '11 Dec 2026', '14:05 (Vietnam time)'],
        'zh' => ['12月11日 周五', '2026年12月11日', '14:05 (越南时间)'],
        'ru' => ['пт, 11 дек.', '11.12.2026', '14:05 (время во Вьетнаме)'],
        'ko' => ['12월 11일 (금)', '2026년 12월 11일', '14:05 (베트남 시간)'],
    ];
    foreach ($want as $l => [$dm, $full, $time]) {
        eq($dm, I18n::date($d, 'daymonth', $l), "$l daymonth");
        eq($full, I18n::date($d, 'date', $l), "$l date");
        eq($time, I18n::time($d, $l), "$l time");
    }
    eq('T2 05/01', I18n::date(new DateTimeImmutable('2026-01-05'), 'daymonth', 'vi'), 'tiếng Việt đệm số 0');
    eq('Sun 3 May', I18n::date(new DateTimeImmutable('2026-05-03'), 'daymonth', 'en'));
});

test('từ điển: đủ 5 ngôn ngữ, cùng bộ khoá, không chuỗi rỗng; check-i18n.php xanh', function () {
    $vi = I18n::dict('vi');
    foreach (I18n::LANGS as $l) {
        $d = I18n::dict($l);
        eq([], array_values(array_diff(array_keys($vi), array_keys($d))), "$l thiếu khoá");
        foreach ($d as $k => $v) {
            ok(trim($v) !== '', "$l.$k rỗng");
        }
    }
    exec(PHP_BINARY . ' ' . escapeshellarg(APP_ROOT . '/scripts/check-i18n.php'), $out, $code);
    eq(0, $code, implode("\n", $out));
    // Bản dịch không phải chép nguyên tiếng Anh (trừ khoá giống nhau một cách tự nhiên)
    $same = 0;
    foreach (['zh', 'ru', 'ko'] as $l) {
        foreach (I18n::dict($l) as $k => $v) {
            if ($v === I18n::dict('en')[$k] && !preg_match('/^(js\.size_count|js\.fmt_|track\.ship|js\.border|js\.ship_from)/', $k) && preg_match('/[a-z]{4}/i', $v)) {
                $same++;
            }
        }
    }
    ok($same <= 3, "có $same chuỗi zh/ru/ko giống hệt tiếng Anh");
});

test('tên sản phẩm / khu vực: thiếu bản dịch thì dùng tiếng Anh rồi tiếng Việt; mô tả loại sản phẩm 5 ngôn ngữ', function () {
    fresh_db();
    $row = ['name' => 'Khổ thử', 'names' => json_encode(['en' => 'Test size'])];
    eq('Khổ thử', Catalog::name($row, 'vi'));
    eq('Test size', Catalog::name($row, 'en'));
    eq('Test size', Catalog::name($row, 'ko'), 'thiếu tiếng Hàn → tiếng Anh');
    eq('Khổ thử', Catalog::name(['name' => 'Khổ thử', 'names' => null], 'zh'));
    $zone = App\Db::one("SELECT * FROM zones WHERE name = 'Trung tâm thành phố'");
    eq('市中心', Catalog::name($zone, 'zh'), 'khu vực mặc định đã có bản dịch');
    eq('Центр города', App\Settings::zoneLabel((int) $zone['id'], 'Trung tâm thành phố', 'ru'));
    eq('Khu cũ', App\Settings::zoneLabel((int) $zone['id'], 'Khu cũ', 'ru'), 'đơn lưu tên khác (khu đã đổi tên) → giữ tên đã lưu');
    foreach (Catalog::productTypes() as $t) {
        foreach (I18n::LANGS as $l) {
            ok(Catalog::desc($t, $l) !== '', "mô tả {$t['code']} / $l");
        }
    }
    eq(Catalog::desc(Catalog::productTypes()[0], 'vi'), Seed::PRODUCT_DESCS[Catalog::productTypes()[0]['code']]['vi']);
});

test('SEO: hreflang 5 ngôn ngữ + x-default, LocalBusiness từ cài đặt, sitemap.xml hợp lệ', function () {
    fresh_db();
    $alt = Seo::alternates('/dat-in');
    eq(['vi', 'en', 'zh-Hans', 'ru', 'ko', 'x-default'], array_keys($alt));
    eq('http://127.0.0.1:8090/dat-in?lang=ko', $alt['ko']);
    eq('http://127.0.0.1:8090/dat-in', $alt['x-default']);
    $s = App\Settings::all();
    $s['shop_phone'] = '0258 123 456';
    $s['map_url'] = 'https://maps.example/abc';
    $lb = Seo::localBusiness($s, 'en');
    eq('LocalBusiness', $lb['@type']);
    eq($s['shop_name'], $lb['name']);
    eq('0258 123 456', $lb['telephone']);
    eq('VN', $lb['address']['addressCountry']);
    eq($s['open_time'], $lb['openingHoursSpecification'][0]['opens']);
    eq(I18n::t('home.lede', [], 'en'), $lb['description']);
    $html = Seo::jsonLd(['name' => 'A</script><script>alert(1)</script>']);
    ok(!str_contains(substr($html, 35, -9), '</script>'), 'chặn </script> trong JSON-LD');
    $xml = simplexml_load_string(Seo::sitemap());
    ok($xml !== false, 'sitemap là XML hợp lệ');
    eq(count(Seo::PAGES) * 5, count($xml->url));
    ok(str_contains(Seo::robots(), 'Sitemap: http://127.0.0.1:8090/sitemap.xml'));
    ok(str_contains(Seo::robots(), 'Disallow: /don/'), 'trang theo dõi đơn không cho lập chỉ mục');
});

test('liên hệ: email, ứng dụng + ID, link mở đúng ứng dụng', function () {
    eq(null, Contact::email(''));
    eq('a.b@example.com', Contact::email(' A.B@Example.com '));
    eq(false, Contact::email('khong-phai-email'));
    eq(false, Contact::email(str_repeat('a', 160) . '@x.vn'));
    eq(['app' => null, 'id' => null, 'error' => null], Contact::app('', 'abc'));
    eq(['app' => 'wechat', 'id' => 'wxid_abc', 'error' => null], Contact::app('wechat', ' wxid_abc '));
    eq('invalid', Contact::app('icq', '1')['error']);
    eq('invalid', Contact::app('line', '<script>')['error']);
    eq(['app' => 'kakao', 'id' => null, 'error' => null], Contact::app('kakao', ''));
    eq('https://zalo.me/0905123456', Contact::link('zalo', null, '0905123456'));
    eq('https://wa.me/84905123456', Contact::link('whatsapp', '', '0905123456'));
    eq('https://wa.me/79161234567', Contact::link('whatsapp', '+7 916 123-45-67', '0905123456'));
    eq('viber://chat?number=%2B84905123456', Contact::link('viber', null, '0905123456'));
    eq('https://t.me/ivan_petrov', Contact::link('telegram', '@ivan_petrov', '+79161234567'));
    eq('https://t.me/+79161234567', Contact::link('telegram', null, '+79161234567'));
    eq('https://line.me/R/ti/p/~kim.lee', Contact::link('line', 'kim.lee', '+821012345678'));
    eq(null, Contact::link('wechat', 'wxid_abc', '0905123456'), 'WeChat: không có link mở theo ID');
    eq(null, Contact::link('kakao', 'kim', '0905123456'));
    eq(null, Contact::link('zalo', 'ten_zalo', '0905123456'), 'Zalo chỉ mở theo số');
});

test('vẽ chữ: chia đoạn theo bảng chữ, ngắt dòng cả chữ CJK, ảnh xám đúng điểm ảnh', function () {
    ok(TextRender::available(), 'có phông tự host + FreeType');
    eq([['sans', 'Ảnh '], ['cjk', '照片'], ['sans', ' Фото '], ['cjk', '사진']], TextRender::runs('Ảnh 照片 Фото 사진'));
    eq([['bold', 'A'], ['cjk', '王']], TextRender::runs('A王', true));
    $px = 30.0;
    ok(TextRender::width('照片照片', $px) > TextRender::width('照片', $px) * 1.8);
    $lines = TextRender::wrap('收据收据收据收据收据收据收据收据收据收据', $px, 200);
    ok(count($lines) > 1, 'chuỗi CJK không có khoảng trắng vẫn ngắt được');
    foreach ($lines as $l) {
        ok(TextRender::width($l, $px) <= 200, 'mỗi dòng vừa bề rộng');
    }
    $lines = TextRender::wrap('Квитанция об оплате, не является счётом-фактурой', $px, 260);
    ok(count($lines) >= 2);
    eq('Квитанция об оплате, не является счётом-фактурой', implode(' ', $lines), 'ngắt ở khoảng trắng, không mất chữ');
    $im = imagecreatetruecolor(9, 3);
    imagefill($im, 0, 0, 0xFFFFFF);
    imagesetpixel($im, 2, 1, 0x000000);
    imagesetpixel($im, 8, 2, 0x808080);
    $g = TextRender::grayBytes($im);
    eq(27, strlen($g));
    near(0, ord($g[1 * 9 + 2]), 4);
    near(128, ord($g[2 * 9 + 8]), 5);
    near(255, ord($g[0]), 4);
    // Chữ thật sự được vẽ ra (không phải ô trống): mỗi thứ tiếng có điểm ảnh tối
    foreach (['Biên nhận', 'Квитанция', '收据', '영수증'] as $s) {
        $im = imagecreatetruecolor(300, 60);
        imagefill($im, 0, 0, 0xFFFFFF);
        TextRender::draw($im, $s, 28, 5, 45, 0x000000);
        $dark = 0;
        for ($y = 0; $y < 60; $y += 2) {
            for ($x = 0; $x < 300; $x += 2) {
                $dark += (imagecolorat($im, $x, $y) & 0xFF) < 100 ? 1 : 0;
            }
        }
        ok($dark > 20, "chữ $s được vẽ");
    }
});
