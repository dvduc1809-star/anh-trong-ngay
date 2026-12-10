<?php
// Hàm dùng chung cho test HTTP (server test chạy ở 127.0.0.1:8090, xem tests/run.php).
use App\Auth;

const BASE = 'http://127.0.0.1:8090';

/** @return array{status:int, headers:array<string,string>, body:string, json:?array} */
function req(string $method, string $path, array $opt = []): array
{
    $ch = curl_init(BASE . $path);
    $headers = $opt['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
    ]);
    if (isset($opt['json'])) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opt['json']));
    } elseif (isset($opt['form'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($opt['form']) && array_filter($opt['form'], fn ($v) => $v instanceof CURLFile) ? $opt['form'] : http_build_query($opt['form']));
    }
    if (isset($opt['jar'])) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $opt['jar']);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $opt['jar']);
    }
    $headers[] = 'User-Agent: test-agent';
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException('curl: ' . curl_error($ch));
    }
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $h = [];
    foreach (explode("\r\n", substr($raw, 0, $hs)) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $h[strtolower(trim($k))] = trim($v);
        }
    }
    $body = substr($raw, $hs);
    return ['status' => $status, 'headers' => $h, 'body' => $body, 'json' => json_decode($body, true)];
}

function http_draft(): array
{
    $r = req('POST', '/api/drafts', ['json' => ['lang' => 'vi']]);
    eq(201, $r['status']);
    return [$r['json']['track'], $r['json']['token']];
}

function http_upload(string $track, string $token, string $file, string $name = 'a.jpg'): array
{
    return req('POST', "/api/drafts/$track/photos", ['headers' => ["X-Draft-Token: $token"], 'form' => ['photo' => new CURLFile($file, 'image/jpeg', $name)]]);
}

function http_order(array $over = []): array
{
    [$tr, $tk] = http_draft();
    $u = http_upload($tr, $tk, make_jpeg(1800, 1200));
    eq(201, $u['status']);
    $slot = req('GET', '/api/slots?qty=1')['json']['slots'][0]['value'];
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => $over + [
        'size_id' => 3, 'fit_mode' => 'fill', 'laminate' => false, 'photos' => [['id' => $u['json']['photo']['id'], 'qty' => 2]],
        'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách HTTP', 'phone' => '0905 111 222',
    ]]);
    eq(200, $r['status'], 'submit ' . $r['body']);
    return [$tr, $tk];
}

/** Đăng nhập admin, trả về file cookie. $role: 'owner' (chủ tiệm) hoặc 'staff' (nhân viên). */
function admin_jar(string $user = 'admin', string $role = 'owner'): string
{
    Auth::createAdmin($user, 'mat-khau-dung-123');
    App\Db::run('UPDATE admins SET role = ? WHERE username = ?', [$role, $user]);
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    $p = req('GET', '/admin/login', ['jar' => $jar]);
    preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
    $r = req('POST', '/admin/login', ['jar' => $jar, 'form' => ['_csrf' => $m[1], 'username' => $user, 'password' => 'mat-khau-dung-123']]);
    eq(303, $r['status']);
    eq('/admin', $r['headers']['location']);
    return $jar;
}

function csrf_of(string $html): string
{
    preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
    return $m[1] ?? '';
}
