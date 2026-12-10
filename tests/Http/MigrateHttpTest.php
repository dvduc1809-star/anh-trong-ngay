<?php
use App\Db;
use App\Migrator;
use App\Payments;

require_once __DIR__ . '/../http_lib.php';

/** Giả lập "vừa tải code mới lên": bỏ ghi nhận bước migration mới nhất. */
function make_db_behind(): string
{
    $last = Db::value('SELECT MAX(version) FROM schema_migrations');
    Db::run('DELETE FROM schema_migrations WHERE version = ?', [$last]);
    return (string) $last;
}

test('CSDL chưa cập nhật: trang khách báo bảo trì 503, API trả lỗi maintenance', function () {
    make_db_behind();
    $r = req('GET', '/');
    eq(503, $r['status']);
    ok(str_contains($r['body'], 'data-testid="maintenance"'));
    eq('300', $r['headers']['retry-after'] ?? '');
    $en = req('GET', '/dat-in?lang=en');
    eq(503, $en['status']);
    ok(str_contains($en['body'], 'upgrading'), 'thông báo theo ngôn ngữ khách');
    $api = req('GET', '/api/slots');
    eq(503, $api['status']);
    eq('maintenance', $api['json']['error']);
    eq(503, req('POST', '/api/drafts', ['json' => ['lang' => 'vi']])['status']);
});

test('CSDL chưa cập nhật: admin bị dẫn tới trang Cập nhật CSDL; chưa đăng nhập thì phải đăng nhập', function () {
    make_db_behind();
    $r = req('GET', '/admin');
    eq(303, $r['status']);
    eq('/admin/cap-nhat-csdl', $r['headers']['location']);
    $r2 = req('GET', '/admin/cap-nhat-csdl');
    eq(303, $r2['status']);
    eq('/admin/login', $r2['headers']['location']);
    eq(200, req('GET', '/admin/login')['status'], 'trang đăng nhập vẫn mở');
    eq(303, req('POST', '/admin/cap-nhat-csdl')['status'], 'chưa đăng nhập không chạy được');
});

test('chủ tiệm bấm Cập nhật CSDL: chạy bước đang chờ, web khách mở lại, tiền về trong lúc chờ được xử lý', function () {
    [$tr] = http_order();
    $jar = admin_jar();
    $version = make_db_behind();
    // tiền về đúng lúc đang chờ cập nhật
    $hook = req('POST', '/api/webhook/sepay', ['headers' => ['Authorization: Apikey k-test-123'], 'json' => [
        'id' => 501, 'transferType' => 'in', 'accountNumber' => '1234567890', 'transferAmount' => 10000, 'content' => 'IA0001',
    ]]);
    eq(200, $hook['status']);
    eq('queued', $hook['json']['result']);

    eq('/admin/cap-nhat-csdl', req('GET', '/admin', ['jar' => $jar])['headers']['location'] ?? '');
    $page = req('GET', '/admin/cap-nhat-csdl', ['jar' => $jar]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'data-testid="migrate-run"'), 'chủ tiệm thấy nút cập nhật');
    ok(str_contains($page['body'], $version . '_'), 'liệt kê bước đang chờ');

    $noCsrf = req('POST', '/admin/cap-nhat-csdl', ['jar' => $jar, 'form' => []]);
    eq(303, $noCsrf['status'], 'thiếu CSRF bị từ chối');
    ok(Migrator::default()->pending() !== [], 'thiếu CSRF thì chưa chạy');

    $run = req('POST', '/admin/cap-nhat-csdl', ['jar' => $jar, 'form' => ['_csrf' => csrf_of($page['body'])]]);
    eq(200, $run['status'], $run['body']);
    ok(str_contains($run['body'], 'Cập nhật xong'));
    eq([], Migrator::default()->pending());
    eq(200, req('GET', '/')['status'], 'web khách mở lại');
    eq(200, req('GET', '/admin', ['jar' => $jar])['status']);

    eq(1, Payments::processQueue(), 'cron xử lý tin tiền về đã cất');
    eq('paid', req('GET', "/api/orders/$tr")['json']['status']);
});

test('nhân viên không chạy được Cập nhật CSDL (chỉ chủ tiệm)', function () {
    $jar = admin_jar('nhanvien', 'staff');
    make_db_behind();
    $page = req('GET', '/admin/cap-nhat-csdl', ['jar' => $jar]);
    eq(200, $page['status']);
    ok(!str_contains($page['body'], 'data-testid="migrate-run"'), 'nhân viên không thấy nút');
    ok(str_contains($page['body'], 'data-testid="migrate-owner-only"'));
    $r = req('POST', '/admin/cap-nhat-csdl', ['jar' => $jar, 'form' => ['_csrf' => csrf_of($page['body'])]]);
    eq(403, $r['status']);
    ok(str_contains($r['body'], 'data-testid="forbidden"'));
    ok(Migrator::default()->pending() !== [], 'vẫn còn bước chờ');
});

test('CSDL đã mới nhất: trang Cập nhật CSDL báo không cần làm gì; Kiểm tra hệ thống có dòng CSDL và Imagick', function () {
    $jar = admin_jar();
    $page = req('GET', '/admin/cap-nhat-csdl', ['jar' => $jar]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'data-testid="migrate-uptodate"'));
    $set = req('GET', '/admin/cai-dat', ['jar' => $jar]);
    ok(str_contains($set['body'], 'Cấu trúc CSDL'));
    ok(str_contains($set['body'], 'Imagick'));
});
