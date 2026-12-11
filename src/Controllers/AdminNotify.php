<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Channels\Mailer;
use App\Channels\Sms;
use App\Channels\WebPush;
use App\Channels\Zns;
use App\Clock;
use App\Contact;
use App\Csrf;
use App\Db;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Notify;
use App\Phone;
use App\Settings;
use App\Telegram;

/**
 * Admin › Thông báo (SPEC 10, 13.8): kênh cho khách (Web Push, Zalo ZNS, SMS, email), Telegram cho tiệm,
 * giờ im lặng, mẫu tin theo ngôn ngữ, gửi thử, nhật ký gửi. Chỉ chủ tiệm.
 * Bí mật (token, mật khẩu) lưu mã hoá; ô bí mật để trống = giữ giá trị đang lưu.
 */
final class AdminNotify
{
    public const LANG_NAMES = ['vi' => 'Tiếng Việt', 'en' => 'English', 'zh' => '中文', 'ru' => 'Русский', 'ko' => '한국어'];

    public static function page(): never
    {
        Auth::requireOwner();
        $status = (string) ($_GET['st'] ?? '');
        $channel = (string) ($_GET['ch'] ?? '');
        $where = [];
        $params = [];
        if (isset(Notify::STATUS_LABEL[$status])) {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if (isset(Notify::CHANNEL_LABEL[$channel])) {
            $where[] = 'channel = ?';
            $params[] = $channel;
        }
        $logs = Db::all(
            'SELECT n.*, o.code FROM notifications n LEFT JOIN orders o ON o.id = n.order_id' . ($where ? ' WHERE ' . implode(' AND ', array_map(fn ($w) => 'n.' . $w, $where)) : '')
            . ' ORDER BY n.id DESC LIMIT 200',
            $params
        );
        $templates = [];
        foreach (Db::all('SELECT * FROM notify_templates') as $t) {
            $templates[$t['event']][$t['lang']] = $t;
        }
        $counts = [];
        foreach (Db::all("SELECT status, COUNT(*) n FROM notifications WHERE created_at >= ? GROUP BY status", [Clock::sql(Clock::now()->modify('-7 days'))]) as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        Admin::page('admin/notify', [
            'title' => 'Thông báo', 'nav' => 'notify', 's' => Settings::all(),
            'has' => array_combine(Settings::SECRETS, array_map(fn ($k) => Settings::secret($k) !== '', Settings::SECRETS)),
            'configured' => array_combine(['webpush', 'zns', 'sms', 'email', 'telegram'], array_map(fn ($c) => Notify::configured($c), ['webpush', 'zns', 'sms', 'email', 'telegram'])),
            'zns' => Zns::templates(), 'templates' => $templates, 'logs' => $logs, 'st' => $status, 'ch' => $channel, 'counts' => $counts,
            'chatIds' => Telegram::chatIds(),
        ]);
    }

    public static function save(): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $section = (string) ($_POST['section'] ?? '');
        $errors = [];
        $str = fn (string $k, int $max = 200): string => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max);
        $on = fn (string $k): string => ($_POST[$k] ?? '') === '1' ? '1' : '0';
        // Ô bí mật: để trống = giữ; tick "xoá" = xoá
        $secret = function (string $k, int $max = 300) use ($str): void {
            if (($_POST['clear_' . $k] ?? '') === '1') {
                Settings::setSecret($k, '');
                return;
            }
            $v = $str($k, $max);
            if ($v !== '') {
                Settings::setSecret($k, $v);
            }
        };
        $msg = 'Đã lưu.';
        switch ($section) {
            case 'webpush':
                if (($_POST['generate'] ?? '') === '1') {
                    $k = WebPush::generateKeys();
                    Settings::set('vapid_public', $k['public']);
                    Settings::setSecret('vapid_private', $k['private']);
                    Db::run('DELETE FROM push_subscriptions'); // đăng ký cũ gắn với khoá cũ, không dùng được nữa
                    $msg = 'Đã tạo khoá VAPID mới. Khách đã bật thông báo trước đây cần bật lại ở trang theo dõi đơn.';
                    break;
                }
                $subj = $str('vapid_subject', 160);
                if ($subj !== '' && !preg_match('/^(mailto:)?[^\s@]+@[^\s@]+\.[^\s@]+$/', $subj) && !preg_match('#^https://#', $subj)) {
                    $errors[] = 'Liên hệ VAPID phải là email hoặc địa chỉ https://';
                    break;
                }
                Settings::set('vapid_subject', $subj);
                Settings::set('notify_webpush', $on('notify_webpush'));
                break;
            case 'zns':
                $endpoint = $str('zns_endpoint', 300);
                if (!preg_match('#^https://[a-z0-9.\-]+/#i', $endpoint)) {
                    $errors[] = 'Địa chỉ API ZNS phải bắt đầu bằng https://';
                }
                $tpls = [];
                foreach (Notify::EVENTS as $ev) {
                    $id = mb_substr(trim((string) ($_POST['tpl'][$ev]['id'] ?? '')), 0, 20);
                    $params = mb_substr(trim((string) ($_POST['tpl'][$ev]['params'] ?? '')), 0, 1000);
                    if ($id === '') {
                        continue;
                    }
                    if (!ctype_digit($id)) {
                        $errors[] = 'Template ID của "' . Notify::EVENT_LABEL[$ev] . '" chỉ gồm chữ số.';
                        continue;
                    }
                    $why = Zns::checkParams($params);
                    if ($why !== null) {
                        $errors[] = Notify::EVENT_LABEL[$ev] . ': ' . $why;
                        continue;
                    }
                    $tpls[$ev] = ['id' => $id, 'params' => $params !== '' ? $params : Zns::DEFAULT_PARAMS];
                }
                $app = $str('zns_app_id', 40);
                if ($app !== '' && !ctype_digit($app)) {
                    $errors[] = 'App ID chỉ gồm chữ số.';
                }
                if ($errors) {
                    break;
                }
                Settings::set('zns_endpoint', $endpoint);
                Settings::set('zns_app_id', $app);
                Settings::set('zns_templates', $tpls ? (string) json_encode($tpls, JSON_UNESCAPED_UNICODE) : '');
                foreach (['zns_secret', 'zns_access_token', 'zns_refresh_token'] as $k) {
                    $secret($k, 2000);
                }
                if ($str('zns_access_token') !== '') {
                    // Token dán tay: không biết hạn chính xác, hệ thống làm mới khi Zalo báo hết hạn
                    Settings::set('zns_token_expires', '');
                }
                Settings::set('notify_zns', $on('notify_zns'));
                break;
            case 'sms':
                $provider = (string) ($_POST['sms_provider'] ?? '');
                if (!isset(Sms::PROVIDERS[$provider])) {
                    $errors[] = 'Chọn nhà cung cấp SMS.';
                    break;
                }
                $url = $str('sms_url', 300);
                if ($provider === 'http' && !preg_match('#^https://#', $url)) {
                    $errors[] = 'Địa chỉ API SMS phải bắt đầu bằng https://';
                    break;
                }
                $brand = $str('sms_brandname', 11);
                if ($brand !== '' && !preg_match('/^[A-Za-z0-9.\-_ ]{1,11}$/', $brand)) {
                    $errors[] = 'Brandname tối đa 11 ký tự, không dấu.';
                    break;
                }
                Settings::set('sms_provider', $provider);
                Settings::set('sms_url', $url);
                Settings::set('sms_brandname', $brand);
                Settings::set('sms_sandbox', $on('sms_sandbox'));
                foreach (['sms_api_key', 'sms_secret_key', 'sms_auth'] as $k) {
                    $secret($k);
                }
                Settings::set('notify_sms', $on('notify_sms'));
                break;
            case 'email':
                $host = $str('smtp_host', 120);
                $port = (int) ($_POST['smtp_port'] ?? 0);
                $sec = (string) ($_POST['smtp_security'] ?? '');
                $from = $str('smtp_from', 160);
                if ($host !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
                    $errors[] = 'Tên máy chủ SMTP không hợp lệ.';
                }
                if ($port < 1 || $port > 65535) {
                    $errors[] = 'Cổng SMTP không hợp lệ.';
                }
                if (!isset(Mailer::SECURITY[$sec])) {
                    $errors[] = 'Chọn kiểu bảo mật SMTP.';
                }
                if ($from !== '' && Contact::email($from) === false) {
                    $errors[] = 'Email người gửi không hợp lệ.';
                }
                if ($errors) {
                    break;
                }
                Settings::set('smtp_host', $host);
                Settings::set('smtp_port', (string) $port);
                Settings::set('smtp_security', $sec);
                Settings::set('smtp_user', $str('smtp_user', 160));
                Settings::set('smtp_from', $from);
                Settings::set('smtp_from_name', str_replace(["\r", "\n"], ' ', $str('smtp_from_name', 80)));
                $secret('smtp_pass');
                Settings::set('notify_email', $on('notify_email'));
                break;
            case 'telegram':
                $raw = $str('telegram_chat_id', 400);
                $ids = Telegram::chatIds($raw);
                if ($raw !== '' && $ids === []) {
                    $errors[] = 'Chat ID là số (nhóm bắt đầu bằng -100…) hoặc @tên_kênh.';
                    break;
                }
                Settings::set('telegram_chat_id', implode("\n", $ids));
                $secret('telegram_token', 100);
                break;
            case 'quiet':
                $t = function (string $k) use (&$errors): ?string {
                    $v = trim((string) ($_POST[$k] ?? ''));
                    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $v, $m)) {
                        $errors[] = 'Giờ phải có dạng HH:MM';
                        return null;
                    }
                    return sprintf('%02d:%02d', $m[1], $m[2]);
                };
                $a = $t('quiet_start');
                $b = $t('quiet_end');
                if ($a !== null && $b !== null) {
                    Settings::set('quiet_start', $a);
                    Settings::set('quiet_end', $b);
                }
                break;
            case 'template':
                $ev = (string) ($_POST['event'] ?? '');
                $lang = (string) ($_POST['lang'] ?? '');
                if (!in_array($ev, Notify::EVENTS, true) || !I18n::valid($lang)) {
                    throw new HttpException(400, 'bad_template');
                }
                if (($_POST['reset'] ?? '') === '1') {
                    Db::run('DELETE FROM notify_templates WHERE event = ? AND lang = ?', [$ev, $lang]);
                    $msg = 'Đã dùng lại mẫu mặc định.';
                    break;
                }
                $subject = str_replace(["\r", "\n"], ' ', mb_substr(trim((string) ($_POST['subject'] ?? '')), 0, 200));
                $body = mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST['body'] ?? ''))), 0, 1000);
                $unknown = array_diff(self::placeholders($subject . ' ' . $body), array_keys(Notify::VARS));
                if ($unknown) {
                    $errors[] = 'Biến không có: {' . implode('}, {', $unknown) . '}';
                    break;
                }
                Db::run('INSERT INTO notify_templates (event, lang, subject, body, updated_at) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE subject = VALUES(subject), body = VALUES(body), updated_at = VALUES(updated_at)',
                    [$ev, $lang, $subject, $body, Clock::sql()]);
                $msg = $body === '' ? 'Đã lưu: mẫu trống — sự kiện này sẽ không gửi cho khách ' . self::LANG_NAMES[$lang] . '.' : 'Đã lưu mẫu.';
                $section = 'tpl-' . $ev;
                break;
            default:
                throw new HttpException(400, 'bad_section');
        }
        Settings::flush();
        \App\Log::info('notify_settings_saved', ['user' => $user, 'section' => $section, 'ok' => !$errors]);
        Admin::flash($errors ? implode(' ', $errors) : $msg, $errors ? 'err' : 'ok');
        Http::redirect('/admin/thong-bao#' . $section);
    }

    /** @return list<string> tên biến {…} trong chuỗi */
    public static function placeholders(string $s): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $s, $m);
        return array_values(array_unique($m[1]));
    }

    /** Nút "Gửi thử" từng kênh (tới người nhận chủ tiệm nhập). Web Push: trình duyệt đang mở gửi đăng ký của chính nó (JSON). */
    public static function test(): never
    {
        Auth::requireOwner();
        $isJson = str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json');
        Csrf::verify(); // biểu mẫu: ô _csrf; JSON (Web Push): header X-CSRF
        $in = $isJson ? Http::jsonBody() : $_POST;
        $ch = (string) ($in['channel'] ?? '');
        $to = trim((string) ($in['to'] ?? ''));
        $text = 'Tin thử từ ' . Settings::get('shop_name') . ' lúc ' . Clock::now()->format('H:i d/m') . '. Nếu bạn nhận được tin này, kênh đã hoạt động.';
        $res = null;
        switch ($ch) {
            case 'telegram':
                $all = Telegram::test($text);
                if ($all === []) {
                    $res = ['ok' => false, 'error' => 'Chưa có chat ID'];
                    break;
                }
                $bad = array_filter($all, fn ($r) => !$r['ok']);
                $res = ['ok' => $bad === [], 'error' => implode('; ', array_map(fn ($c, $r) => $c . ': ' . $r['error'], array_keys($bad), $bad))];
                break;
            case 'sms':
            case 'zns':
                $phone = Phone::normalize($to);
                if (!Notify::isVnPhone($phone)) {
                    $res = ['ok' => false, 'error' => 'Nhập số điện thoại Việt Nam'];
                    break;
                }
                if ($ch === 'sms') {
                    $res = Notify::sendTest('sms', (string) $phone, Notify::smsText($text));
                    break;
                }
                $ev = (string) ($in['event'] ?? 'paid');
                $tpl = Zns::templateFor($ev);
                if ($tpl === null) {
                    $res = ['ok' => false, 'error' => 'Chưa có template ID cho sự kiện "' . (Notify::EVENT_LABEL[$ev] ?? $ev) . '"'];
                    break;
                }
                $vars = ['code' => 'IA-0000', 'pay_code' => 'IA0000', 'name' => 'Khách thử', 'total' => I18n::vnd(150000), 'total_num' => '150000',
                    'due' => I18n::vnd(20000), 'due_num' => '20000', 'slot' => Clock::now()->format('H:i d/m'), 'slot_time' => Clock::now()->format('H:i d/m/Y'),
                    'minutes' => '5', 'link' => \App\Config::baseUrl() . '/', 'shop' => Settings::get('shop_name'), 'address' => Settings::get('shop_address')];
                $res = Notify::sendTest('zns', (string) $phone, $text, ['template_id' => $tpl['id'], 'template_data' => Zns::templateData($tpl['params'], $vars)]);
                break;
            case 'email':
                $email = Contact::email($to);
                if (!is_string($email)) {
                    $res = ['ok' => false, 'error' => 'Nhập email nhận thử'];
                    break;
                }
                $res = Notify::sendTest('email', $email, $text, null, 'Tin thử — ' . Settings::get('shop_name'));
                break;
            case 'webpush':
                $sub = WebPush::validSubscription($in['subscription'] ?? null);
                if ($sub === null) {
                    $res = ['ok' => false, 'error' => 'Trình duyệt chưa đăng ký nhận thông báo'];
                    break;
                }
                $res = Notify::sendTest('webpush', 'sub:test', $text, ['sub' => ['endpoint' => $sub['endpoint'], 'p256dh' => $sub['p256dh'], 'auth' => $sub['auth']],
                    'title' => Settings::get('shop_name'), 'body' => $text, 'url' => '/admin', 'tag' => 'test']);
                break;
            default:
                throw new HttpException(400, 'bad_channel');
        }
        $label = Notify::CHANNEL_LABEL[$ch];
        if ($isJson) {
            Http::json(['ok' => $res['ok'], 'error' => $res['error']]);
        }
        Admin::flash($res['ok'] ? "Đã gửi tin thử qua $label." : "Gửi thử $label thất bại: " . $res['error'], $res['ok'] ? 'ok' : 'err');
        Http::redirect('/admin/thong-bao#' . $ch);
    }
}
