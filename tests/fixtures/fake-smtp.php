<?php
// Máy chủ SMTP giả cho test (không dùng trên web): php tests/fixtures/fake-smtp.php <cổng> <tệp ghi> [số kết nối] [mã trả lời cho RCPT]
// Ghi toàn bộ hội thoại vào <tệp ghi>. Trả lời như một máy chủ thật đơn giản: EHLO có AUTH LOGIN, nhận DATA tới dòng ".".
declare(strict_types=1);

$port = (int) ($argv[1] ?? 2525);
$out = (string) ($argv[2] ?? '/tmp/fake-smtp.log');
$conns = (int) ($argv[3] ?? 1);
$rcptCode = (string) ($argv[4] ?? '250');
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "listen: $errstr\n");
    exit(1);
}
file_put_contents($out, '');
echo "ready\n";
for ($i = 0; $i < $conns; $i++) {
    $c = @stream_socket_accept($srv, 20);
    if ($c === false) {
        break;
    }
    $say = function (string $s) use ($c, $out): void {
        fwrite($c, $s . "\r\n");
        file_put_contents($out, 'S: ' . $s . "\n", FILE_APPEND);
    };
    $say('220 fake.smtp ESMTP');
    $inData = false;
    while (($line = fgets($c)) !== false) {
        file_put_contents($out, ($inData ? 'D: ' : 'C: ') . rtrim($line, "\r\n") . "\n", FILE_APPEND);
        if ($inData) {
            if (rtrim($line, "\r\n") === '.') {
                $inData = false;
                $say('250 2.0.0 queued');
            }
            continue;
        }
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($cmd === 'EHLO') {
            fwrite($c, "250-fake.smtp\r\n250-AUTH LOGIN PLAIN\r\n250 8BITMIME\r\n");
        } elseif ($cmd === 'AUTH') {
            $say('334 VXNlcm5hbWU6');
            $u = fgets($c);
            file_put_contents($out, 'C: ' . rtrim((string) $u) . "\n", FILE_APPEND);
            $say('334 UGFzc3dvcmQ6');
            $p = fgets($c);
            file_put_contents($out, 'C: ' . rtrim((string) $p) . "\n", FILE_APPEND);
            $say(base64_decode(trim((string) $p)) === 'mat-khau-smtp' ? '235 2.7.0 ok' : '535 5.7.8 bad credentials');
        } elseif ($cmd === 'MAIL') {
            $say('250 2.1.0 ok');
        } elseif ($cmd === 'RCPT') {
            $say($rcptCode . ($rcptCode === '250' ? ' 2.1.5 ok' : ' mailbox unavailable'));
        } elseif ($cmd === 'DATA') {
            $say('354 end with .');
            $inData = true;
        } elseif ($cmd === 'QUIT') {
            $say('221 bye');
            break;
        } else {
            $say('502 unknown');
        }
    }
    fclose($c);
}
