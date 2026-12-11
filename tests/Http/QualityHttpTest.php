<?php
use App\Db;
use App\Settings;

require_once __DIR__ . '/../http_lib.php';

test('tải ảnh kèm khuôn mặt: server kiểm & lưu; tắt cắt thông minh thì bỏ qua', function () {
    [$tr, $tk] = http_draft();
    $r = req('POST', "/api/drafts/$tr/photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => [
        'photo' => new CURLFile(make_jpeg(1800, 700), 'image/jpeg', 'a.jpg'), 'faces' => '[[0.05,0.2,0.1,0.3],[2,0,0.1,0.1]]',
    ]]);
    eq(201, $r['status']);
    eq([[0.05, 0.2, 0.1, 0.3]], $r['json']['photo']['faces']);
    Settings::set('smart_crop', '0');
    $r2 = req('POST', "/api/drafts/$tr/photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => [
        'photo' => new CURLFile(make_jpeg(1800, 700), 'image/jpeg', 'b.jpg'), 'faces' => '[[0.05,0.2,0.1,0.3]]',
    ]]);
    eq([], $r2['json']['photo']['faces']);
});

test('xem bản in: sai khoá 404, dòng sai 422, đúng trả ảnh JPEG theo hướng giấy', function () {
    [$tr, $tk] = http_draft();
    $pid = http_upload($tr, $tk, make_jpeg(1800, 1200))['json']['photo']['id'];
    $line = ['photo_id' => $pid, 'size_id' => 3, 'fit' => 'fill', 'rotate' => 90, 'filter' => 'bw', 'border' => 3];
    eq(404, req('POST', "/api/drafts/$tr/preview", ['headers' => ['X-Draft-Token: ' . str_repeat('0', 32)], 'json' => ['line' => $line]])['status']);
    eq(422, req('POST', "/api/drafts/$tr/preview", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['line' => ['photo_id' => 999999, 'size_id' => 3]]])['status']);
    $r = req('POST', "/api/drafts/$tr/preview", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['line' => $line]]);
    eq(200, $r['status']);
    eq('image/jpeg', $r['headers']['content-type']);
    $im = imagecreatefromstring($r['body']);
    ok(imagesy($im) > imagesx($im), 'ảnh ngang xoay 90° → giấy dọc');
});

test('admin: xem trước từng dòng cần đăng nhập; lưu cài đặt chất lượng ảnh', function () {
    [$tr] = http_order();
    $item = (int) Db::value('SELECT id FROM order_items LIMIT 1');
    eq(303, req('GET', "/admin/dong/$item/xem-truoc")['status']);
    $jar = admin_jar();
    $r = req('GET', "/admin/dong/$item/xem-truoc", ['jar' => $jar]);
    eq(200, $r['status']);
    eq('image/jpeg', $r['headers']['content-type']);
    eq(404, req('GET', '/admin/dong/999999/xem-truoc', ['jar' => $jar])['status']);
    $csrf = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $jar])['body']);
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'quality', 'sharpen' => '1']]);
    Settings::flush();
    eq(['0', '1'], [Settings::get('smart_crop'), Settings::get('sharpen')]);
    ok(str_contains(req('GET', '/admin/cai-dat', ['jar' => $jar])['body'], 'Quản lý màu'), 'Kiểm tra hệ thống báo quản lý màu');
});
