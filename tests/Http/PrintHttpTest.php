<?php
// Giai đoạn 3: file in, tờ in, máy in, canh chỉnh — qua HTTP thật, theo vai trò (khách, nhân viên, chủ tiệm).
use App\Db;
use App\Orders;
use App\PrintFiles;
use App\Printers;

require_once __DIR__ . '/../http_lib.php';

/** Đơn đã trả tiền qua HTTP; trả về đơn (đã có tờ ghép). */
function http_paid_order(): array
{
    [$tr] = http_order();
    $o = Orders::byTrack($tr);
    $o = Orders::transition((int) $o['id'], 'paid', 'test');
    PrintFiles::plan($o);
    return $o;
}

test('khách chưa đăng nhập: mọi trang in / máy in chuyển về trang đăng nhập', function () {
    $o = http_paid_order();
    $sid = (int) PrintFiles::sheets((int) $o['id'])[0]['id'];
    foreach ([
        ['GET', "/admin/don/{$o['id']}/file-in.pdf"], ['POST', "/admin/don/{$o['id']}/file-in"], ['POST', "/admin/don/{$o['id']}/in-lai"],
        ['GET', "/admin/to/$sid.pdf"], ['GET', "/admin/to/$sid.png"], ['POST', "/admin/to/$sid"],
        ['GET', '/admin/may-in'], ['POST', '/admin/may-in'], ['GET', '/admin/may-in/1/canh-chinh.pdf'], ['POST', '/admin/may-in/1/canh-chinh'],
    ] as [$m, $path]) {
        $r = req($m, $path, $m === 'POST' ? ['form' => ['action' => 'printed']] : []);
        ok(in_array($r['status'], [302, 303], true) && ($r['headers']['location'] ?? '') === '/admin/login', "$m $path → " . $r['status']);
    }
});

test('nhân viên: tải PDF đơn / tờ, xem trước, đổi trạng thái tờ, in lại có lý do; không vào được máy in', function () {
    $o = http_paid_order();
    $jar = admin_jar('nv', 'staff');
    $page = req('GET', "/admin/don/{$o['id']}", ['jar' => $jar]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'data-testid="sheets"'), 'có khu tờ in');
    ok(!str_contains($page['body'], 'data-testid="rebuild"'), 'nhân viên không có nút Ghép lại');
    $csrf = csrf_of($page['body']);

    $pdf = req('GET', "/admin/don/{$o['id']}/file-in.pdf", ['jar' => $jar]);
    eq(200, $pdf['status']);
    eq('application/pdf', $pdf['headers']['content-type']);
    ok(str_starts_with($pdf['body'], '%PDF-1.4'));
    eq('ready', Orders::find((int) $o['id'])['print_state'], 'tải PDF thì tạo luôn file in');

    $sid = (int) PrintFiles::sheets((int) $o['id'])[0]['id'];
    ok(str_starts_with(req('GET', "/admin/to/$sid.pdf", ['jar' => $jar])['body'], '%PDF'));
    $png = req('GET', "/admin/to/$sid.png", ['jar' => $jar]);
    eq(200, $png['status']);
    eq('image/png', $png['headers']['content-type']);
    [$w, $h] = getimagesizefromstring($png['body']);
    eq([630, 891], [$w, $h], 'xem trước 3 px/mm');

    $r = req('POST', "/admin/to/$sid", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'printed']]);
    eq(303, $r['status']);
    eq('printed', PrintFiles::sheet($sid)['status']);
    $r = req('POST', "/admin/to/$sid", ['jar' => $jar, 'form' => ['action' => 'failed']]);
    eq([303, '/admin'], [$r['status'], $r['headers']['location'] ?? ''], 'thiếu CSRF: bị từ chối');
    eq('printed', PrintFiles::sheet($sid)['status'], 'thiếu CSRF: không đổi');
    req('POST', "/admin/to/$sid", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'reprint', 'reason' => '']]);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM print_sheets WHERE order_id = ?', [$o['id']]), 'không lý do → không in lại');
    req('POST', "/admin/to/$sid", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'reprint', 'reason' => 'kẹt giấy']]);
    eq(1, (int) Db::value("SELECT COUNT(*) FROM print_sheets WHERE order_id = ? AND kind = 'reprint' AND reason = 'kẹt giấy'", [$o['id']]));
    $item = Orders::items((int) $o['id'])[0];
    eq(303, req('POST', "/admin/don/{$o['id']}/in-lai", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'item_id' => $item['id'], 'qty' => 1, 'reason' => 'trầy']])['status']);
    eq(2, (int) Db::value("SELECT COUNT(*) FROM print_sheets WHERE order_id = ? AND kind = 'reprint'", [$o['id']]));
    $after = req('GET', "/admin/don/{$o['id']}", ['jar' => $jar])['body'];
    ok(str_contains($after, 'Lý do in lại: kẹt giấy') && str_contains($after, 'In lại #2'), 'hiện tờ in lại + lý do');

    foreach ([['GET', '/admin/may-in'], ['GET', '/admin/may-in/1/canh-chinh.pdf']] as [$m, $p]) {
        eq(403, req($m, $p, ['jar' => $jar])['status'], "nhân viên $m $p");
    }
    eq(403, req('POST', '/admin/may-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'name' => 'X']])['status']);
    eq(403, req('POST', '/admin/may-in/1/canh-chinh', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'a' => 100, 'b' => 100, 'c' => 15, 'd' => 15]])['status']);
    eq(403, req('POST', "/admin/don/{$o['id']}/file-in", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'rebuild']])['status'], 'nhân viên không ghép lại được');
});

test('đơn chưa trả tiền / tờ không tồn tại → 404; ảnh đã xoá → báo lỗi rõ', function () {
    [$tr] = http_order();
    $o = Orders::byTrack($tr);
    $jar = admin_jar();
    eq(404, req('GET', "/admin/don/{$o['id']}/file-in.pdf", ['jar' => $jar])['status'], 'đơn chờ tiền');
    eq(404, req('GET', '/admin/to/99999.pdf', ['jar' => $jar])['status']);
    eq(404, req('GET', '/admin/to/99999.png', ['jar' => $jar])['status']);
    $o = Orders::transition((int) $o['id'], 'paid', 'test');
    foreach (Orders::photos((int) $o['id']) as $p) {
        App\Images::delete($p['file']);
    }
    $r = req('GET', "/admin/don/{$o['id']}/file-in.pdf", ['jar' => $jar]);
    eq(303, $r['status']);
    $page = req('GET', "/admin/don/{$o['id']}", ['jar' => $jar])['body'];
    ok(str_contains($page, 'đã được tự xoá'), 'báo ảnh đã xoá');
});

test('chủ tiệm: ghép lại đơn chưa in; không ghép lại khi đã có tờ in', function () {
    $o = http_paid_order();
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', "/admin/don/{$o['id']}", ['jar' => $jar])['body']);
    $before = array_column(PrintFiles::sheets((int) $o['id']), 'id');
    eq(303, req('POST', "/admin/don/{$o['id']}/file-in", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'rebuild']])['status']);
    $after = array_column(PrintFiles::sheets((int) $o['id']), 'id');
    ok($after && !array_intersect($before, $after), 'tờ mới');
    eq('ready', Orders::find((int) $o['id'])['print_state']);
    PrintFiles::setStatus((int) $after[0], 'printed', 'test');
    req('POST', "/admin/don/{$o['id']}/file-in", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'rebuild']]);
    eq($after, array_column(PrintFiles::sheets((int) $o['id']), 'id'), 'đã in thì giữ nguyên');
});

test('chủ tiệm: máy in — sửa thông số (kiểm lỗi), trang canh chỉnh PDF, lưu số đo, xoá số đo', function () {
    $jar = admin_jar();
    $page = req('GET', '/admin/may-in', ['jar' => $jar]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'Epson L8050') && str_contains($page['body'], '10×15 (100×150)') && str_contains($page['body'], '3 tấm/tờ'), 'máy mặc định + số tấm mỗi tờ');
    $csrf = csrf_of($page['body']);
    $p = Printers::default();

    $bad = req('POST', '/admin/may-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'id' => $p['id'], 'name' => 'Epson', 'margin_mm' => '3', 'label_mm' => '5', 'gap_mm' => '2', 'bleed_mm' => '1,5']]);
    eq(200, $bad['status']);
    ok(str_contains($bad['body'], 'Phần tràn tối đa bằng nửa khe cắt'), 'báo lỗi phần tràn');
    $ok = req('POST', '/admin/may-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'id' => $p['id'], 'name' => 'Epson L8050', 'margin_mm' => '3,5', 'label_mm' => '5', 'gap_mm' => '2', 'bleed_mm' => '1']]);
    eq(303, $ok['status']);
    Printers::flush();
    eq('3.5', rtrim(rtrim((string) Printers::default()['margin_mm'], '0'), '.'));
    eq(0, (int) Printers::default()['borderless'], 'bỏ chọn ô không lề → tắt');

    $pdf = req('GET', "/admin/may-in/{$p['id']}/canh-chinh.pdf", ['jar' => $jar]);
    eq(200, $pdf['status']);
    ok(str_starts_with($pdf['body'], '%PDF'));
    $bad = req('POST', "/admin/may-in/{$p['id']}/canh-chinh", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'a' => '130', 'b' => '100', 'c' => '15', 'd' => '15']]);
    eq(200, $bad['status']);
    ok(str_contains($bad['body'], 'in sai tỉ lệ'), 'báo số đo vô lý');
    eq(303, req('POST', "/admin/may-in/{$p['id']}/canh-chinh", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'a' => '100,4', 'b' => '99,8', 'c' => '15,5', 'd' => '14,8']])['status']);
    $p2 = Printers::find((int) $p['id']);
    near(100 / 100.4, (float) $p2['scale_x'], 1e-6);
    ok($p2['calibrated_at'] !== null);
    ok(str_contains(req('GET', '/admin/may-in', ['jar' => $jar])['body'], 'In to hơn 0,4% theo chiều ngang'));
    req('POST', "/admin/may-in/{$p['id']}/canh-chinh", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'reset']]);
    eq(null, Printers::find((int) $p['id'])['calibrated_at']);
    eq(404, req('GET', '/admin/may-in/999/canh-chinh.pdf', ['jar' => $jar])['status']);
});

test('tắt in không lề: trang đặt in báo khách khổ A4 in thu nhỏ; bật lại thì không', function () {
    $sizes = fn () => (function () {
        preg_match('/data-boot="([^"]+)"/', req('GET', '/dat-in')['body'], $m);
        return array_column(json_decode(html_entity_decode($m[1] ?? ''), true)['sizes'] ?? [], 'shrink', 'name');
    })();
    eq(false, $sizes()['A4'] ?? null);
    Db::run('UPDATE printers SET borderless = 0');
    eq(true, $sizes()['A4'] ?? null);
    eq(false, $sizes()['10×15'] ?? null);
    ok(str_contains(req('GET', '/dat-in')['body'], 'id="shrinkNote"'));
});
