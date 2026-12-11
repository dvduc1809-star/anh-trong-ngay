<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Clock;
use App\Csrf;
use App\Db;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Images;
use App\Migrator;
use App\Orders;
use App\Payments;
use App\PrintPack;
use App\RateLimit;
use App\Session;
use App\Settings;
use App\Telegram;
use App\View;

final class Admin
{
    public const TABS = [
        'active' => ['label' => 'Đang xử lý', 'st' => ['pending', 'pending_cash', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping']],
        'pending' => ['label' => 'Chờ tiền', 'st' => ['pending', 'pending_cash']],
        'review' => ['label' => 'Cần kiểm', 'st' => ['review']],
        'paid' => ['label' => 'Cần in', 'st' => ['paid']],
        'printing' => ['label' => 'Đang in', 'st' => ['printing']],
        'printed' => ['label' => 'Cắt & đóng gói', 'st' => ['printed']],
        'ready' => ['label' => 'Sẵn sàng', 'st' => ['ready']],
        'shipping' => ['label' => 'Đang giao', 'st' => ['shipping']],
        'done' => ['label' => 'Hoàn tất', 'st' => ['done']],
        'expired' => ['label' => 'Hết hạn', 'st' => ['expired']],
        'cancelled' => ['label' => 'Đã huỷ', 'st' => ['cancelled']],
    ];

    public const STATUS_LABEL = [
        'pending' => 'Chờ tiền', 'pending_cash' => 'Chờ tiền mặt', 'expired' => 'Hết hạn', 'review' => 'Cần kiểm', 'paid' => 'Cần in',
        'printing' => 'Đang in', 'printed' => 'Cắt & đóng gói', 'ready' => 'Sẵn sàng', 'shipping' => 'Đang giao', 'done' => 'Hoàn tất',
        'cancelled' => 'Đã huỷ', 'draft' => 'Nháp',
    ];

    public const NEXT_LABEL = [
        'pending' => 'Đã nhận tiền', 'pending_cash' => 'Khách đã trả tiền mặt', 'expired' => 'Đã nhận tiền', 'review' => 'Xác nhận đủ tiền',
        'paid' => 'Bắt đầu in', 'printing' => 'In xong', 'printed' => 'Đã đóng gói', 'ready' => 'Khách đã nhận', 'shipping' => 'Đã giao xong',
    ];

    /** Nhãn nút bước kế tiếp (đơn giao: "Bắt đầu giao" ở bước sẵn sàng). */
    public static function nextLabel(array $o): string
    {
        return $o['status'] === 'ready' && $o['method'] === 'ship' ? 'Bắt đầu giao' : (self::NEXT_LABEL[$o['status']] ?? '');
    }

    public static function flashMsg(string $msg, string $kind = 'ok'): void
    {
        self::flash($msg, $kind);
    }

    private static function flash(?string $msg = null, string $kind = 'ok'): ?array
    {
        Session::start();
        if ($msg !== null) {
            $_SESSION['flash'] = ['msg' => $msg, 'kind' => $kind];
            return null;
        }
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $f;
    }

    public static function page(string $tpl, array $vars): never
    {
        I18n::use('vi');
        header('Cache-Control: no-store');
        View::send($tpl, $vars + ['flash' => self::flash(), 'user' => Auth::user()], 200, 'admin/layout');
    }

    public static function loginForm(): never
    {
        if (Auth::user() !== null) {
            Http::redirect('/admin');
        }
        I18n::use('vi');
        View::send('admin/login', ['title' => 'Đăng nhập', 'error' => self::flash()], 200, null);
    }

    public static function login(): never
    {
        Csrf::verify();
        if (!RateLimit::hit('login:' . Http::ip(), 20, 900)) {
            self::flash('Đăng nhập sai quá nhiều lần từ máy này. Thử lại sau 15 phút.', 'err');
            Http::redirect('/admin/login');
        }
        $r = Auth::attempt(trim((string) ($_POST['username'] ?? '')), (string) ($_POST['password'] ?? ''));
        if ($r === 'ok') {
            Http::redirect('/admin');
        }
        self::flash($r === 'locked'
            ? 'Tài khoản tạm khoá ' . Auth::LOCK_MINUTES . ' phút vì nhập sai mật khẩu ' . Auth::MAX_FAILS . ' lần.'
            : 'Sai tên đăng nhập hoặc mật khẩu.', 'err');
        Http::redirect('/admin/login');
    }

    public static function logout(): never
    {
        Csrf::verify();
        Auth::logout();
        Http::redirect('/admin/login');
    }

    public static function orders(): never
    {
        Auth::require();
        Orders::expireStale();
        $tab = (string) ($_GET['tab'] ?? 'active');
        if (!isset(self::TABS[$tab])) {
            $tab = 'active';
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        $where = "status <> 'draft'";
        $params = [];
        if ($q !== '') {
            $digits = preg_replace('/\D/', '', $q);
            $where .= ' AND (code LIKE ? OR name LIKE ? OR phone LIKE ?)';
            $params = ['%' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q)) . '%', '%' . $q . '%', '%' . ($digits !== '' ? $digits : $q) . '%'];
        } else {
            $in = implode(',', array_map(fn ($s) => "'$s'", self::TABS[$tab]['st']));
            $where .= " AND status IN ($in)";
        }
        $order = in_array($tab, ['done', 'cancelled', 'expired'], true) && $q === '' ? 'updated_at DESC' : 'slot_at ASC, id ASC';
        $rows = Db::all("SELECT * FROM orders WHERE $where ORDER BY $order LIMIT 300", $params);

        $counts = [];
        foreach (Db::all("SELECT status, COUNT(*) n FROM orders WHERE status <> 'draft' GROUP BY status") as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $tabCounts = [];
        foreach (self::TABS as $k => $t) {
            $tabCounts[$k] = array_sum(array_map(fn ($s) => $counts[$s] ?? 0, $t['st']));
        }
        $today = Clock::now()->format('Y-m-d');
        $stats = [
            'pending' => $counts['pending'] ?? 0,
            'toPrint' => ($counts['paid'] ?? 0) + ($counts['printing'] ?? 0) + ($counts['printed'] ?? 0),
            'review' => $counts['review'] ?? 0,
            'ready' => $counts['ready'] ?? 0,
            'revenue' => (int) Db::value(
                "SELECT COALESCE(SUM(total),0) FROM orders WHERE paid_at >= ? AND paid_at < ? AND status IN ('paid','printing','printed','ready','shipping','done')",
                [$today . ' 00:00:00', Clock::now()->modify('+1 day')->format('Y-m-d') . ' 00:00:00']
            ),
            'queue' => (int) Db::value("SELECT COALESCE(SUM(sheets_est),0) FROM orders WHERE status IN ('paid','printing')"),
        ];
        self::page('admin/orders', [
            'title' => 'Đơn hàng', 'nav' => 'orders', 'rows' => $rows, 'tab' => $tab, 'q' => $q,
            'tabCounts' => $tabCounts, 'stats' => $stats, 'unmatched' => Payments::unmatched(10), 'now' => Clock::now(),
        ]);
    }

    public static function order(string $id): never
    {
        Auth::require();
        $o = Orders::find((int) $id);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        self::page('admin/order', [
            'title' => 'Đơn ' . Orders::displayCode($o['code']), 'nav' => 'orders', 'o' => $o,
            'items' => Orders::items((int) $o['id']),
            'adjustments' => Orders::adjustments((int) $o['id']),
            'netPaid' => Orders::netPaid($o),
            'sizes' => \App\Catalog::sizes(false, 'print'),
            'isOwner' => Auth::role() === 'owner',
            'events' => Orders::events((int) $o['id']),
            'payments' => Db::all('SELECT * FROM payments WHERE order_id = ? ORDER BY id', [$o['id']]),
        ]);
    }

    /** Chủ tiệm sửa một dòng của đơn trước khi in (đổi khổ, số lượng). */
    public static function editItem(string $id): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        try {
            $o = Orders::editItem((int) $id, (int) ($_POST['item'] ?? 0), (int) ($_POST['size_id'] ?? 0), (int) ($_POST['qty'] ?? -1), $user, (string) ($_POST['reason'] ?? ''));
            $due = Orders::amountDue($o);
            $refund = (int) Db::value("SELECT COALESCE(SUM(amount),0) FROM order_adjustments WHERE order_id = ? AND kind = 'refund' AND status = 'open'", [$o['id']]);
            self::flash('Đã sửa đơn. Tổng mới ' . num((int) $o['total']) . 'đ' . ($due ? ' · cần thu thêm ' . num($due) . 'đ' : '') . ($refund ? ' · cần hoàn ' . num($refund) . 'đ' : '') . '.');
            if ($due || $refund) {
                Telegram::send('Đơn ' . Orders::displayCode($o['code']) . ' được sửa: ' . ($due ? 'cần thu thêm ' . num($due) . 'đ' : 'cần hoàn ' . num($refund) . 'đ'));
            }
        } catch (HttpException $e) {
            $msg = [
                'reason_required' => 'Nhập lý do sửa đơn.', 'not_editable' => 'Đơn đã bắt đầu in hoặc đã xong, không sửa được.',
                'last_line' => 'Không bỏ được dòng cuối cùng — huỷ đơn nếu khách không lấy nữa.', 'invalid_size' => 'Khổ không hợp lệ.', 'qty' => 'Số lượng không hợp lệ.',
            ][$e->errorCode] ?? 'Không sửa được (' . $e->errorCode . ').';
            self::flash($msg, 'err');
        }
        Http::redirect('/admin/don/' . (int) $id . '#items');
    }

    /** Ghi nhận hoàn tiền / đã thu khoản thu thêm. Chỉ chủ tiệm. */
    public static function money(string $id): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'refund') {
                $amount = (int) (preg_replace('/\D/', '', (string) ($_POST['amount'] ?? '')) ?: 0);
                Orders::recordRefund((int) $id, $amount, (string) ($_POST['reason'] ?? ''), mb_substr(trim((string) ($_POST['ref'] ?? '')), 0, 64), $user);
                self::flash('Đã ghi nhận hoàn ' . num($amount) . 'đ.');
            } elseif ($action === 'settle') {
                Orders::settleCharge((int) $id, (int) ($_POST['adj'] ?? 0), $user, mb_substr(trim((string) ($_POST['ref'] ?? '')), 0, 64));
                self::flash('Đã ghi nhận khoản thu thêm.');
            } else {
                throw new HttpException(400, 'bad_action');
            }
        } catch (HttpException $e) {
            $msg = ['reason_required' => 'Nhập lý do hoàn tiền.', 'amount' => 'Số tiền hoàn không hợp lệ.', 'more_than_paid' => 'Số tiền hoàn lớn hơn số khách đã trả.'][$e->errorCode] ?? 'Không lưu được (' . $e->errorCode . ').';
            self::flash($msg, 'err');
        }
        Http::redirect('/admin/don/' . (int) $id . '#money');
    }

    public static function setStatus(string $id): never
    {
        $user = Auth::require();
        Csrf::verify();
        $o = Orders::find((int) $id);
        if ($o === null) {
            throw new HttpException(404, 'not_found');
        }
        $back = (string) ($_POST['back'] ?? '');
        $back = preg_match('#^/admin(/[a-z0-9/\-]*)?(\?[a-z0-9=&\-_%]*)?$#i', $back) ? $back : '/admin/don/' . (int) $id;
        $from = (string) ($_POST['from'] ?? '');
        if ($from !== $o['status']) {
            self::flash('Đơn ' . Orders::displayCode($o['code']) . ' vừa được cập nhật ở nơi khác. Kiểm tra lại trước khi thao tác.', 'err');
            Http::redirect($back);
        }
        $action = (string) ($_POST['action'] ?? '');
        try {
            $to = Orders::nextStatus($o);
            if ($action === 'next' && $to !== null) {
                $note = $to === 'paid' ? 'Admin xác nhận đã nhận tiền' : null;
                Orders::transition((int) $id, $to, $user, $note, $to === 'paid' ? ['review_note' => null] : []);
                self::flash('Đơn ' . Orders::displayCode($o['code']) . ': ' . self::STATUS_LABEL[$to]);
            } elseif ($action === 'cancel') {
                $reason = trim((string) ($_POST['reason'] ?? ''));
                if ($reason === '') {
                    self::flash('Nhập lý do huỷ đơn.', 'err');
                    Http::redirect($back);
                }
                Orders::transition((int) $id, 'cancelled', $user, $reason);
                self::flash('Đã huỷ đơn ' . Orders::displayCode($o['code']));
            } else {
                throw new HttpException(400, 'bad_action');
            }
        } catch (HttpException $e) {
            self::flash('Không đổi được trạng thái (' . $e->errorCode . ').', 'err');
        }
        Http::redirect($back);
    }

    public static function zip(string $id): never
    {
        Auth::require();
        $o = Orders::find((int) $id);
        if ($o === null || !in_array($o['status'], ['paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'review'], true)) {
            throw new HttpException(404, 'not_found');
        }
        try {
            $pack = PrintPack::build($o, ($_GET['copies'] ?? '1') !== '0');
        } catch (HttpException $e) {
            self::flash($e->errorCode === 'photos_deleted' ? 'Ảnh của đơn này đã được tự xoá (quá 7 ngày).' : 'Không tạo được file zip.', 'err');
            Http::redirect('/admin/don/' . (int) $id);
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $pack['name'] . '"');
        header('Content-Length: ' . filesize($pack['path']));
        header('Cache-Control: no-store');
        readfile($pack['path']);
        @unlink($pack['path']);
        exit;
    }

    public static function photo(string $id): never
    {
        Auth::require();
        $p = Db::one('SELECT file FROM order_photos WHERE id = ?', [(int) $id]);
        $path = $p ? Images::path(($_GET['full'] ?? '') === '1' ? 'uploads' : 'thumbs', $p['file']) : null;
        if ($path === null) {
            throw new HttpException(404, 'not_found');
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    public static function settings(): never
    {
        Auth::require();
        self::page('admin/settings', [
            'title' => 'Bảng giá & cài đặt', 'nav' => 'settings', 's' => Settings::all(),
            'zones' => Settings::zones(false), 'sizes' => \App\Catalog::sizes(false, 'print'),
            'specials' => Db::all('SELECT * FROM special_days WHERE day >= ? ORDER BY day', [Clock::now()->format('Y-m-d')]),
            'webhookUrl' => \App\Config::baseUrl() . '/api/webhook/sepay',
            'checks' => \App\SystemCheck::run(),
        ]);
    }

    public static function saveSettings(): never
    {
        $user = Auth::require();
        Csrf::verify();
        $section = (string) ($_POST['section'] ?? '');
        $errors = [];
        $str = fn (string $k, int $max = 200) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max);
        $money = function (string $raw) use (&$errors): ?int {
            $d = preg_replace('/[.,\s₫đ]/u', '', trim($raw));
            if ($d === '' || !ctype_digit($d) || strlen($d) > 9) {
                $errors[] = 'Số tiền không hợp lệ: ' . $raw;
                return null;
            }
            return (int) $d;
        };
        $time = function (string $k, string $label) use (&$errors): ?string {
            $v = trim((string) ($_POST[$k] ?? ''));
            if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $v, $m)) {
                $errors[] = $label . ' phải có dạng HH:MM';
                return null;
            }
            return sprintf('%02d:%02d', $m[1], $m[2]);
        };

        switch ($section) {
            case 'status':
                Settings::set('accepting', ($_POST['accepting'] ?? '') === '1' ? '1' : '0');
                break;
            case 'zones':
                $updates = [];
                foreach ((array) ($_POST['zone'] ?? []) as $zid => $row) {
                    $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 120);
                    $fee = $money((string) ($row['fee'] ?? ''));
                    if ($name === '') {
                        $errors[] = 'Tên khu vực không được trống.';
                    }
                    if ($fee !== null) {
                        $updates[(int) $zid] = [$name, $fee, !empty($row['enabled']) ? 1 : 0];
                    }
                }
                $free = $money((string) ($_POST['free_ship_from'] ?? '0'));
                $newName = $str('new_zone', 120);
                $newFee = trim((string) ($_POST['new_fee'] ?? ''));
                $nf = $newName !== '' ? $money($newFee) : null;
                if (!$errors) {
                    foreach ($updates as $zid => [$n, $f, $en]) {
                        Db::run('UPDATE zones SET name = ?, fee = ?, enabled = ? WHERE id = ?', [$n, $f, $en, $zid]);
                    }
                    Settings::set('free_ship_from', (string) $free);
                    if ($newName !== '' && $nf !== null) {
                        $sort = (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM zones');
                        Db::insert('zones', ['name' => $newName, 'fee' => $nf, 'enabled' => 1, 'sort' => $sort]);
                    }
                }
                break;
            case 'hours':
                $open = $time('open_time', 'Giờ mở cửa');
                $close = $time('close_time', 'Giờ đóng cửa');
                $cut = $time('cutoff_time', 'Giờ chốt đơn');
                $cap = (int) ($_POST['daily_cap_sheets'] ?? 0);
                $lead = (int) ($_POST['lead_minutes'] ?? 60);
                $perSheet = (int) ($_POST['lead_per_sheet'] ?? 0);
                $hold = (int) ($_POST['hold_minutes'] ?? 15);
                $days = (int) ($_POST['days_ahead'] ?? 2);
                $maxPhotos = (int) ($_POST['max_photos'] ?? 200);
                $weekdays = array_values(array_filter(array_map('intval', array_keys(array_filter((array) ($_POST['closed_weekdays'] ?? [])))), fn ($d) => $d >= 1 && $d <= 7));
                if ($open && $close && $open >= $close) {
                    $errors[] = 'Giờ đóng cửa phải sau giờ mở cửa.';
                }
                if ($cap < 0 || $cap > 10000) {
                    $errors[] = 'Công suất (tờ A4 mỗi ngày) không hợp lệ.';
                }
                if ($lead < 0 || $lead > 600 || $perSheet < 0 || $perSheet > 60) {
                    $errors[] = 'Thời gian chuẩn bị: cơ bản 0–600 phút, mỗi tờ 0–60 phút.';
                }
                if ($hold < 5 || $hold > 120) {
                    $errors[] = 'Thời gian giữ đơn phải từ 5 đến 120 phút.';
                }
                if ($days < 0 || $days > 14) {
                    $errors[] = 'Số ngày nhận đặt trước phải từ 0 đến 14.';
                }
                if ($maxPhotos < 1 || $maxPhotos > 500) {
                    $errors[] = 'Số ảnh tối đa mỗi đơn phải từ 1 đến 500.';
                }
                if (count($weekdays) === 7) {
                    $errors[] = 'Không thể nghỉ cả 7 ngày trong tuần.';
                }
                if (!$errors) {
                    foreach (['open_time' => $open, 'close_time' => $close, 'cutoff_time' => $cut] as $k => $v) {
                        Settings::set($k, (string) $v);
                    }
                    Settings::set('daily_cap_sheets', (string) $cap);
                    Settings::set('lead_minutes', (string) $lead);
                    Settings::set('lead_per_sheet', (string) $perSheet);
                    Settings::set('hold_minutes', (string) $hold);
                    Settings::set('days_ahead', (string) $days);
                    Settings::set('max_photos', (string) $maxPhotos);
                    Settings::set('closed_weekdays', implode(',', $weekdays));
                }
                break;
            case 'special':
                $del = (string) ($_POST['delete'] ?? '');
                if ($del !== '') {
                    Db::run('DELETE FROM special_days WHERE day = ?', [$del]);
                    break;
                }
                $day = \DateTimeImmutable::createFromFormat('!Y-m-d', trim((string) ($_POST['day'] ?? '')));
                if ($day === false) {
                    $errors[] = 'Chọn ngày.';
                    break;
                }
                $closed = ($_POST['closed'] ?? '') === '1';
                $sp = [];
                foreach (['open_time' => 'Giờ mở', 'close_time' => 'Giờ đóng', 'cutoff_time' => 'Giờ chốt'] as $k => $label) {
                    $sp[$k] = trim((string) ($_POST[$k] ?? '')) === '' ? null : $time($k, $label);
                }
                if (!$closed && $sp['open_time'] === null && $sp['close_time'] === null && $sp['cutoff_time'] === null) {
                    $errors[] = 'Chọn "Nghỉ cả ngày" hoặc nhập giờ đặc biệt.';
                }
                if (!$errors) {
                    Db::run(
                        'INSERT INTO special_days (day, closed, open_time, close_time, cutoff_time, note) VALUES (?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE closed = VALUES(closed), open_time = VALUES(open_time), close_time = VALUES(close_time), cutoff_time = VALUES(cutoff_time), note = VALUES(note)',
                        [$day->format('Y-m-d'), $closed ? 1 : 0, $closed ? null : $sp['open_time'], $closed ? null : $sp['close_time'], $closed ? null : $sp['cutoff_time'], $str('note', 200) ?: null]
                    );
                }
                break;
            case 'shop':
                foreach (['shop_name' => 80, 'shop_address' => 200, 'shop_phone' => 20, 'shop_zalo' => 20, 'map_url' => 300] as $k => $max) {
                    $v = $str($k, $max);
                    if ($k === 'map_url' && $v !== '' && !preg_match('#^https://#', $v)) {
                        $errors[] = 'Link bản đồ phải bắt đầu bằng https://';
                        continue;
                    }
                    if ($k === 'shop_name' && $v === '') {
                        $errors[] = 'Tên tiệm không được trống.';
                        continue;
                    }
                    Settings::set($k, $v);
                }
                break;
            case 'bank':
                $bin = $str('bank_bin', 6);
                $acct = preg_replace('/\s/', '', $str('bank_account', 19));
                if ($bin !== '' && !preg_match('/^\d{6}$/', $bin)) {
                    $errors[] = 'Mã BIN ngân hàng gồm đúng 6 chữ số.';
                }
                if ($acct !== '' && !preg_match('/^[0-9A-Za-z]{4,19}$/', $acct)) {
                    $errors[] = 'Số tài khoản chỉ gồm chữ và số (4–19 ký tự).';
                }
                if (!$errors) {
                    Settings::set('bank_bin', $bin);
                    Settings::set('bank_account', $acct);
                    Settings::set('bank_name', $str('bank_name', 80));
                    Settings::set('bank_holder', mb_strtoupper($str('bank_holder', 80)));
                    $key = $str('webhook_key', 100);
                    if (($_POST['regen_key'] ?? '') === '1') {
                        $key = bin2hex(random_bytes(20));
                    }
                    Settings::set('webhook_key', $key);
                }
                break;
            case 'notify':
                Settings::set('telegram_token', $str('telegram_token', 100));
                Settings::set('telegram_chat_id', $str('telegram_chat_id', 40));
                break;
            case 'password':
                $cur = (string) ($_POST['current'] ?? '');
                $new = (string) ($_POST['new'] ?? '');
                $row = Db::one('SELECT * FROM admins WHERE username = ?', [$user]);
                if (!$row || !password_verify($cur, $row['password_hash'])) {
                    $errors[] = 'Mật khẩu hiện tại không đúng.';
                } elseif (mb_strlen($new) < 10) {
                    $errors[] = 'Mật khẩu mới cần ít nhất 10 ký tự.';
                } elseif ($new !== (string) ($_POST['confirm'] ?? '')) {
                    $errors[] = 'Hai lần nhập mật khẩu mới không khớp.';
                } else {
                    Auth::createAdmin($user, $new);
                }
                break;
            default:
                throw new HttpException(400, 'bad_section');
        }
        Settings::flush();
        self::flash($errors ? implode(' ', $errors) : 'Đã lưu.', $errors ? 'err' : 'ok');
        Http::redirect('/admin/cai-dat#' . $section);
    }

    public static function migrateForm(): never
    {
        Auth::require();
        self::migratePage(null, []);
    }

    /** Nút "Cập nhật CSDL": chỉ chủ tiệm. */
    public static function migrate(): never
    {
        Auth::requireOwner();
        Csrf::verify();
        @set_time_limit(300);
        $lines = [];
        $result = Migrator::default()->run(function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        self::migratePage($result, $lines, $result['ok'] ? 200 : 500);
    }

    /** @param null|array{ok:bool,ran:list<string>,error:?string,locked:bool} $result  @param list<string> $lines */
    private static function migratePage(?array $result, array $lines, int $status = 200): never
    {
        $m = Migrator::default();
        I18n::use('vi');
        header('Cache-Control: no-store');
        View::send('admin/migrate', [
            'title' => 'Cập nhật CSDL', 'nav' => 'migrate', 'pending' => $m->pending(), 'applied' => $m->applied(),
            'changed' => $m->changed(), 'isOwner' => Auth::role() === 'owner', 'result' => $result, 'logLines' => $lines,
            'flash' => self::flash(), 'user' => Auth::user(),
        ], $status, 'admin/layout');
    }

    public static function telegramTest(): never
    {
        Auth::require();
        Csrf::verify();
        $ok = Telegram::send('Thử kết nối từ trang quản lý ' . Settings::get('shop_name') . ' — ' . Clock::now()->format('H:i d/m'));
        self::flash($ok ? 'Đã gửi tin thử qua Telegram.' : 'Không gửi được. Kiểm tra bot token và chat ID.', $ok ? 'ok' : 'err');
        Http::redirect('/admin/cai-dat#notify');
    }
}
