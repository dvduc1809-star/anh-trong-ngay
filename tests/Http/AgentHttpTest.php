<?php
// Giai đoạn 9 (SPEC 12, 17): API agent /api/agent/* và trang Thiết bị in — qua HTTP thật,
// theo vai trò (khách, sai token, agent, agent đã thu hồi, nhân viên, chủ tiệm).
use App\Agents;
use App\Db;
use App\Jobs;
use App\Orders;
use App\PrintFiles;

require_once __DIR__ . '/../http_lib.php';

/** Đơn đã trả tiền qua HTTP, đã có file in; trả về [đơn, id các tờ]. */
function agent_http_order(): array
{
    [$tr] = http_order();
    $o = Orders::byTrack($tr);
    Orders::transition((int) $o['id'], 'paid', 'test');
    Jobs::run(microtime(true) + 60);
    $ids = array_map('intval', array_column(Db::all("SELECT id FROM print_sheets WHERE order_id = ? ORDER BY seq", [$o['id']]), 'id'));
    return [(array) Orders::find((int) $o['id']), $ids];
}

function agent_req(string $tok, string $method, string $path, ?array $json = null): array
{
    return req($method, $path, ['headers' => ['Authorization: Bearer ' . $tok]] + ($json !== null ? ['json' => $json] : []));
}

/** Ghép nối qua HTTP; trả về [id thiết bị, token]. */
function agent_http_pair(string $name = 'Máy quầy'): array
{
    $c = Agents::create($name, null, 'admin');
    $r = req('POST', '/api/agent/pair', ['json' => ['code' => $c['code'], 'version' => '1.0.0', 'hostname' => 'QUAY']]);
    eq(200, $r['status'], $r['body']);
    return [$c['id'], (string) $r['json']['token']];
}

test('API agent: thiếu / sai / thu hồi token bị từ chối ở mọi route', function () {
    [$id, $tok] = agent_http_pair();
    $routes = [['GET', '/api/agent/config'], ['POST', '/api/agent/poll'], ['POST', '/api/agent/claim'], ['GET', '/api/agent/sheets/1.pdf'],
        ['POST', '/api/agent/sheets/1/result'], ['POST', '/api/agent/sheets/1/release'], ['GET', '/api/agent/calibration.pdf'],
        ['GET', '/api/agent/backup'], ['GET', '/api/agent/backup/db-20261210-020000.sql.gz'], ['GET', '/api/agent/release'], ['GET', '/api/agent/release/file']];
    foreach ($routes as [$m, $p]) {
        $r = req($m, $p, ['json' => []]);
        eq([401, 'no_token'], [$r['status'], $r['json']['error'] ?? null], "$m $p không token");
        eq('Bearer', $r['headers']['www-authenticate'] ?? '');
        $r = agent_req('atn_' . str_repeat('a', 64), $m, $p, []);
        eq([401, 'bad_token'], [$r['status'], $r['json']['error'] ?? null], "$m $p sai token");
    }
    eq(200, agent_req($tok, 'GET', '/api/agent/config')['status']);
    // dự phòng khi hosting bỏ header Authorization
    eq(200, req('GET', '/api/agent/config', ['headers' => ['X-Agent-Token: ' . $tok]])['status']);
    Agents::revoke($id, 'admin');
    foreach ($routes as [$m, $p]) {
        eq(401, agent_req($tok, $m, $p, [])['status'], "$m $p đã thu hồi");
    }
});

test('API agent: ghép nối sai mã / mã đã dùng / quá nhiều lần thử', function () {
    $c = Agents::create('Máy quầy', null, 'admin');
    eq([400, 'bad_code'], [($r = req('POST', '/api/agent/pair', ['json' => ['code' => 'AAAA-AAAA']]))['status'], $r['json']['error']]);
    $ok = req('POST', '/api/agent/pair', ['json' => ['code' => $c['code']]]);
    eq(200, $ok['status']);
    ok(!isset($ok['json']['config']['agent']['token_hash']), 'không trả băm');
    eq('Máy quầy', $ok['json']['config']['agent']['name']);
    eq(400, req('POST', '/api/agent/pair', ['json' => ['code' => $c['code']]])['status'], 'mã dùng một lần');
    for ($i = 0; $i < 10; $i++) {
        $last = req('POST', '/api/agent/pair', ['json' => ['code' => 'BBBB-BBB' . $i]]);
    }
    eq([429, 'rate_limited'], [$last['status'], $last['json']['error']]);
});

test('API agent: hỏi việc → nhận tờ → tải PDF (chỉ khi đang giữ) → báo đã in; agent khác không lấy được', function () {
    [$o, $ids] = agent_http_order();
    [, $tok] = agent_http_pair('Máy A');
    [, $tok2] = agent_http_pair('Máy B');
    $p = agent_req($tok, 'POST', '/api/agent/poll', ['mode' => 'ask', 'media_id' => 1, 'printer' => ['state' => 'ok'], 'version' => '1.0.0']);
    eq(200, $p['status'], $p['body']);
    eq($ids, array_column($p['json']['sheets'], 'id'));
    ok(!str_contains($p['body'], '0905') && !str_contains($p['body'], 'Khách HTTP'), 'không lộ thông tin khách');
    eq(409, agent_req($tok, 'GET', '/api/agent/sheets/' . $ids[0] . '.pdf')['status'], 'chưa nhận thì không tải được');
    $c = agent_req($tok, 'POST', '/api/agent/claim', ['sheet_ids' => [$ids[0]], 'media_id' => 1, 'mode' => 'ask']);
    eq(200, $c['status'], $c['body']);
    eq($ids[0], $c['json']['sheets'][0]['id']);
    eq('printing', Orders::find((int) $o['id'])['status']);
    $pdf = agent_req($tok, 'GET', $c['json']['sheets'][0]['pdf']);
    eq(200, $pdf['status']);
    eq('application/pdf', $pdf['headers']['content-type']);
    ok(str_starts_with($pdf['body'], '%PDF'));
    // agent B (IDOR): không tải, không báo, không trả lại được tờ của A
    agent_req($tok2, 'POST', '/api/agent/poll', ['mode' => 'ask', 'media_id' => 1]);
    eq(409, agent_req($tok2, 'GET', '/api/agent/sheets/' . $ids[0] . '.pdf')['status']);
    eq(409, agent_req($tok2, 'POST', '/api/agent/sheets/' . $ids[0] . '/result', ['status' => 'printed'])['status']);
    eq(409, agent_req($tok2, 'POST', '/api/agent/sheets/' . $ids[0] . '/release', [])['status']);
    eq(['taken'], array_values(agent_req($tok2, 'POST', '/api/agent/claim', ['sheet_ids' => [$ids[0]], 'media_id' => 1, 'mode' => 'ask'])['json']['rejected']));
    eq(404, agent_req($tok, 'GET', '/api/agent/sheets/999999.pdf')['status']);
    // sai dữ liệu
    eq(422, agent_req($tok, 'POST', '/api/agent/sheets/' . $ids[0] . '/result', ['status' => 'xong'])['status']);
    eq(409, agent_req($tok, 'POST', '/api/agent/claim', ['sheet_ids' => [$ids[0]], 'media_id' => 2, 'mode' => 'ask'])['status'], 'sai chất liệu');
    eq(409, agent_req($tok, 'POST', '/api/agent/claim', ['sheet_ids' => [$ids[0]], 'media_id' => 1, 'mode' => 'auto'])['status'], 'chưa canh chỉnh');
    // trả lại tờ chưa in, rồi nhận lại
    eq(200, agent_req($tok, 'POST', '/api/agent/sheets/' . $ids[0] . '/release', ['reason' => 'người vận hành bỏ chọn'])['status']);
    eq('queued', PrintFiles::sheet($ids[0])['status']);
    eq(0, (int) PrintFiles::sheet($ids[0])['needs_check']);
    eq(200, agent_req($tok, 'POST', '/api/agent/claim', ['sheet_ids' => [$ids[0]], 'media_id' => 1, 'mode' => 'ask'])['status']);
    $r = agent_req($tok, 'POST', '/api/agent/sheets/' . $ids[0] . '/result', ['status' => 'printed']);
    eq(200, $r['status'], $r['body']);
    eq('printed', PrintFiles::sheet($ids[0])['status']);
    eq(409, agent_req($tok, 'GET', '/api/agent/sheets/' . $ids[0] . '.pdf')['status'], 'đã báo xong thì hết quyền tải');
    eq('printed', Orders::find((int) $o['id'])['status'], 'in xong mọi tờ → đơn Đã in');
});

test('API agent: trang canh chỉnh, sao lưu (tắt được), bản cập nhật', function () {
    [$id, $tok] = agent_http_pair();
    $cal = agent_req($tok, 'GET', '/api/agent/calibration.pdf');
    eq(200, $cal['status']);
    ok(str_starts_with($cal['body'], '%PDF'));
    $f = App\Backup::dir() . '/db-29991231-235959.sql.gz';
    file_put_contents($f, gzencode('-- backup thử'));
    try {
        $b = agent_req($tok, 'GET', '/api/agent/backup');
        eq('db-29991231-235959.sql.gz', $b['json']['backup']['name']);
        $dl = agent_req($tok, 'GET', '/api/agent/backup/db-29991231-235959.sql.gz');
        eq(200, $dl['status']);
        eq(hash_file('sha256', $f), $dl['headers']['x-checksum-sha256']);
        eq(hash_file('sha256', $f), hash('sha256', $dl['body']));
        eq(404, agent_req($tok, 'GET', '/api/agent/backup/db-20000101-000000.sql.gz')['status']);
        Db::run('UPDATE agents SET allow_backup = 0 WHERE id = ?', [$id]);
        eq(403, agent_req($tok, 'GET', '/api/agent/backup')['status']);
        eq(403, agent_req($tok, 'GET', '/api/agent/backup/db-29991231-235959.sql.gz')['status']);
    } finally {
        @unlink($f);
    }
    eq(null, agent_req($tok, 'GET', '/api/agent/release')['json']['release']);
    eq(404, agent_req($tok, 'GET', '/api/agent/release/file')['status']);
    $exe = Agents::releaseDir() . '/AnhTrongNgayAgent-9.9.9.exe';
    file_put_contents($exe, 'MZ' . random_bytes(64));
    try {
        Agents::publish(basename($exe), '9.9.9', 'test');
        $info = agent_req($tok, 'GET', '/api/agent/release')['json']['release'];
        eq('9.9.9', $info['version']);
        $dl = agent_req($tok, 'GET', '/api/agent/release/file');
        eq(200, $dl['status']);
        eq($info['sha256'], hash('sha256', $dl['body']));
        eq('9.9.9', agent_req($tok, 'POST', '/api/agent/poll', ['mode' => 'ask'])['json']['release']['version']);
    } finally {
        @unlink($exe);
    }
});

test('Thiết bị in (admin): khách / nhân viên không vào được; chủ tiệm tạo, thấy mã + QR, sửa, thu hồi; CSRF', function () {
    $r = req('GET', '/admin/thiet-bi-in');
    eq('/admin/login', $r['headers']['location'] ?? '');
    $staff = admin_jar('nv', 'staff');
    eq(403, req('GET', '/admin/thiet-bi-in', ['jar' => $staff])['status']);
    $csrfS = csrf_of(req('GET', '/admin', ['jar' => $staff])['body']);
    eq(403, req('POST', '/admin/thiet-bi-in', ['jar' => $staff, 'form' => ['_csrf' => $csrfS, 'action' => 'create', 'name' => 'X']])['status']);
    ok(!str_contains(req('GET', '/admin', ['jar' => $staff])['body'], '/admin/thiet-bi-in'), 'nhân viên không thấy menu');

    $jar = admin_jar();
    $page = req('GET', '/admin/thiet-bi-in', ['jar' => $jar]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'data-testid="no-agents"'));
    $csrf = csrf_of($page['body']);
    $r = req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['action' => 'create', 'name' => 'Máy quầy']]);
    eq('/admin', $r['headers']['location'] ?? '', 'thiếu CSRF');
    eq(0, (int) Db::value('SELECT COUNT(*) FROM agents'));
    $r = req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'create', 'name' => '']]);
    eq(200, $r['status']);
    ok(str_contains($r['body'], 'Nhập tên thiết bị'));
    $r = req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'create', 'name' => '<b>Máy quầy</b>', 'printer_id' => '0']]);
    eq(303, $r['status']);
    $page = req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body'];
    ok(preg_match('#data-testid="pair-value">([A-Z0-9]{4}-[A-Z0-9]{4})<#', $page, $m) === 1, 'hiện mã ghép nối');
    ok(str_contains($page, 'data-qr="ATN-PAIR|'), 'có mã QR');
    ok(str_contains($page, '&lt;b&gt;Máy quầy&lt;/b&gt;') && !str_contains($page, '<b>Máy quầy</b>'), 'tên được thoát HTML');
    ok(!str_contains(req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body'], $m[1]), 'mã chỉ hiện một lần');
    // agent dùng mã vừa hiện
    $p = req('POST', '/api/agent/pair', ['json' => ['code' => $m[1], 'version' => '1.0.0']]);
    eq(200, $p['status']);
    $id = (int) Db::value('SELECT id FROM agents');
    $page = req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body'];
    ok(str_contains($page, 'Đang kết nối') && str_contains($page, 'Ghép nối thành công'));
    $r = req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'update', 'id' => $id, 'name' => 'Máy 2', 'printer_id' => '0']]);
    eq(303, $r['status']);
    eq(['Máy 2', 0], [Agents::find($id)['name'], (int) Agents::find($id)['allow_backup']]);
    eq(404, req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'revoke', 'id' => 999]])['status']);
    eq(303, req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'revoke', 'id' => $id]])['status']);
    eq(401, agent_req((string) $p['json']['token'], 'GET', '/api/agent/config')['status'], 'thu hồi có hiệu lực ngay');
    ok(str_contains(req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body'], 'data-testid="revoked"'));
    eq(404, req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'code', 'id' => $id]])['status'], 'thiết bị đã thu hồi');
});

test('Thiết bị in (admin): tải lên bản agent — kiểm phiên bản, tệp .exe', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body']);
    $tmp = tempnam(sys_get_temp_dir(), 'exe');
    file_put_contents($tmp, 'MZ' . random_bytes(200));
    $bad = tempnam(sys_get_temp_dir(), 'exe');
    file_put_contents($bad, '<?php echo 1;');
    try {
        req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'upload', 'version' => 'abc', 'exe' => new CURLFile($tmp, 'application/octet-stream', 'a.exe')]]);
        eq(null, Agents::releaseInfo());
        req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'upload', 'version' => '2.0.0', 'exe' => new CURLFile($bad, 'application/octet-stream', 'a.exe')]]);
        App\Settings::flush();
        eq(null, Agents::releaseInfo(), 'tệp không phải .exe');
        $r = req('POST', '/admin/thiet-bi-in', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'upload', 'version' => '2.0.1', 'exe' => new CURLFile($tmp, 'application/octet-stream', 'a.exe')]]);
        $flash = req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body'];
        preg_match('#data-testid="flash">([^<]*)#', $flash, $fm);
        App\Settings::flush();
        ok(Agents::releaseInfo() !== null, 'công bố: ' . ($fm[1] ?? $r['status']));
        eq('2.0.1', Agents::releaseInfo()['version']);
        eq(hash_file('sha256', $tmp), Agents::releaseInfo()['sha256']);
        ok(str_contains(req('GET', '/admin/thiet-bi-in', ['jar' => $jar])['body'], hash_file('sha256', $tmp)));
    } finally {
        @unlink($tmp);
        @unlink($bad);
        foreach (glob(Agents::releaseDir() . '/AnhTrongNgayAgent-2.0.*.exe') ?: [] as $f) {
            @unlink($f);
        }
    }
});

test('Trang đơn: tờ agent đang in, tờ cần kiểm tra + nút xác nhận (nhân viên dùng được)', function () {
    [$o, $ids] = agent_http_order();
    [$id, $tok] = agent_http_pair('Máy quầy');
    agent_req($tok, 'POST', '/api/agent/poll', ['mode' => 'ask', 'media_id' => 1]);
    agent_req($tok, 'POST', '/api/agent/claim', ['sheet_ids' => [$ids[0]], 'media_id' => 1, 'mode' => 'ask']);
    $jar = admin_jar('nv', 'staff');
    $page = req('GET', "/admin/don/{$o['id']}", ['jar' => $jar])['body'];
    ok(str_contains($page, 'Agent Máy quầy đang in'), 'hiện agent đang giữ tờ');
    Db::run("UPDATE print_sheets SET status = 'queued', needs_check = 1 WHERE id = ?", [$ids[0]]);
    $page = req('GET', "/admin/don/{$o['id']}", ['jar' => $jar])['body'];
    ok(str_contains($page, 'data-testid="needs-check"'));
    $r = req('POST', "/admin/to/{$ids[0]}", ['jar' => $jar, 'form' => ['_csrf' => csrf_of($page), 'action' => 'clear_check']]);
    eq(303, $r['status']);
    eq(0, (int) PrintFiles::sheet($ids[0])['needs_check']);
});
