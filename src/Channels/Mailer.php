<?php
declare(strict_types=1);

namespace App\Channels;

use App\Clock;
use App\Config;
use App\Settings;

/**
 * Email qua SMTP (SPEC 10.1), viết bằng PHP thuần (không cần PHPMailer):
 * - Bảo mật: "ssl" (cổng 465, TLS ngay từ đầu), "tls" (cổng 587, STARTTLS — bắt buộc thành công), "none" (chỉ dùng máy chủ nội bộ).
 * - Đăng nhập AUTH LOGIN; thư văn bản UTF-8 mã base64; tiêu đề mã hoá RFC 2047.
 * - Địa chỉ người nhận đã được kiểm khi đặt đơn (Contact::email); tiêu đề và tên người gửi bị bỏ ký tự xuống dòng (chống chèn header).
 */
final class Mailer
{
    public const SECURITY = ['tls' => 'STARTTLS (thường cổng 587)', 'ssl' => 'SSL/TLS (thường cổng 465)', 'none' => 'Không mã hoá (chỉ máy chủ nội bộ)'];

    /** @var resource|null */
    private $sock = null;
    private string $last = '';

    /** @return array{ok:bool, retry:bool, error:?string, id:?string} */
    public static function send(array $row): array
    {
        $to = (string) $row['recipient'];
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'retry' => false, 'error' => 'Email người nhận không hợp lệ', 'id' => null];
        }
        $m = new self();
        try {
            $id = $m->deliver($to, (string) ($row['subject'] ?? ''), (string) $row['body']);
            return ['ok' => true, 'retry' => false, 'error' => null, 'id' => $id];
        } catch (MailerException $e) {
            return ['ok' => false, 'retry' => $e->retry, 'error' => $e->getMessage(), 'id' => null];
        } finally {
            $m->close();
        }
    }

    public static function encodeHeader(string $s): string
    {
        $s = str_replace(["\r", "\n"], ' ', $s);
        return preg_match('/^[\x20-\x7E]*$/', $s) ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    /** Nội dung thư (header + thân) — hàm thuần, có test. */
    public static function message(string $from, string $fromName, string $to, string $subject, string $body, string $msgId, \DateTimeImmutable $date): string
    {
        $h = [
            'Date: ' . $date->format(DATE_RFC2822),
            'From: ' . ($fromName !== '' ? self::encodeHeader($fromName) . ' ' : '') . '<' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: <' . $msgId . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        $text = str_replace(["\r\n", "\r"], "\n", $body);
        return implode("\r\n", $h) . "\r\n\r\n" . rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $text)), 76, "\r\n")) . "\r\n";
    }

    private function deliver(string $to, string $subject, string $body): string
    {
        $host = Settings::get('smtp_host');
        $port = (int) Settings::get('smtp_port') ?: 587;
        $sec = Settings::get('smtp_security');
        $from = Settings::get('smtp_from');
        if ($host === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new MailerException('Chưa cấu hình máy chủ SMTP / email người gửi', false);
        }
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $addr = ($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $sock = @stream_socket_client($addr, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if ($sock === false) {
            throw new MailerException("Không kết nối được $host:$port ($errstr)", true);
        }
        $this->sock = $sock;
        stream_set_timeout($sock, 15);
        $this->expect([220]);
        $ehlo = parse_url(Config::baseUrl(), PHP_URL_HOST) ?: 'localhost';
        $caps = $this->cmd('EHLO ' . $ehlo, [250]);
        if ($sec === 'tls') {
            if (!str_contains(strtoupper($caps), 'STARTTLS')) {
                throw new MailerException('Máy chủ SMTP không hỗ trợ STARTTLS', false);
            }
            $this->cmd('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new MailerException('Bắt tay TLS thất bại', true);
            }
            $this->cmd('EHLO ' . $ehlo, [250]);
        }
        $user = Settings::get('smtp_user');
        if ($user !== '') {
            $this->cmd('AUTH LOGIN', [334]);
            $this->cmd(base64_encode($user), [334]);
            $this->cmd(base64_encode(Settings::secret('smtp_pass')), [235], 'Sai tài khoản / mật khẩu SMTP', false);
        }
        $this->cmd('MAIL FROM:<' . $from . '>', [250]);
        $this->cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $this->cmd('DATA', [354]);
        $msgId = bin2hex(random_bytes(12)) . '@' . (strstr($from, '@') ? substr((string) strstr($from, '@'), 1) : 'localhost');
        $data = self::message($from, Settings::get('smtp_from_name') ?: Settings::get('shop_name'), $to, $subject, $body, $msgId, Clock::now());
        // Dòng bắt đầu bằng "." phải nhân đôi dấu chấm (RFC 5321 4.5.2)
        $data = preg_replace('/^\./m', '..', $data) ?? $data;
        $this->write($data . ".\r\n");
        $this->expect([250]);
        $this->cmd('QUIT', [221, 250]);
        return $msgId;
    }

    /** @param list<int> $ok */
    private function cmd(string $line, array $ok, ?string $failMsg = null, ?bool $retry = null): string
    {
        $this->write($line . "\r\n");
        return $this->expect($ok, $failMsg, $retry);
    }

    private function write(string $s): void
    {
        if ($this->sock === null || @fwrite($this->sock, $s) === false) {
            throw new MailerException('Mất kết nối SMTP', true);
        }
    }

    /** @param list<int> $ok */
    private function expect(array $ok, ?string $failMsg = null, ?bool $retry = null): string
    {
        $resp = '';
        while ($this->sock !== null && ($line = fgets($this->sock, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $this->last = trim($resp);
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, $ok, true)) {
            // 4xx: lỗi tạm thời (thử lại); 5xx: lỗi hẳn
            throw new MailerException(($failMsg ?? 'SMTP trả lời') . ': ' . mb_substr($this->last, 0, 200), $retry ?? ($code === 0 || ($code >= 400 && $code < 500)));
        }
        return $resp;
    }

    private function close(): void
    {
        if ($this->sock !== null) {
            @fclose($this->sock);
            $this->sock = null;
        }
    }
}
