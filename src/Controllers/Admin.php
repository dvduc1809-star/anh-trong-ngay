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
use App\Pricing;
use App\PrintPack;
use App\RateLimit;
use App\Session;
use App\Settings;
use App\View;

final class Admin
{
    public const TABS = [
        'active' => ['label' => 'Đang xử lý', 'st' => ['pending', 'pending_cash', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping']],
        'pending' => ['label' => 'Chờ tiền', 'st' => ['pending']],
        'pending_cash' => ['label' => 'Trả tiền mặt', 'st' => ['pending_cash']],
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
        'pending' => 'Chờ tiền', 'pending_cash' => 'Chờ trả tiền mặt', 'expired' => 'Hết hạn', 'review' => 'Cần kiểm', 'paid' => 'Cần in',
        'printing' => 'Đang in', 'printed' => 'Đã in, chờ cắt', 'ready' => 'Sẵn sàng', 'shipping' => 'Đang giao', 'done' => 'Hoàn tất',
        'cancelled' => 'Đã huỷ', 'draft' => 'Nháp',
    ];

    /** Nhãn nút "việc tiếp theo" theo trạng thái đích. */
    public static function nextLabel(array $o): string
    {
        $to = Orders::nextStatus($o);
        return match (true) {
            $to === 'paid' && $o['status'] === 'review' => 'Xác nhận đủ tiền',
            $to === 'paid' && $o['status'] === 'pending_cash' => 'Khách đã trả tiền mặt',
            $to === 'paid' => 'Đã nhận tiền',
            $to === 'printing' => 'Bắt đầu in',
            $to === 'printed' => 'In xong',
            $to === 'ready' => 'Đã đóng gói',
            $to === 'shipping' => 'Bắt đầu giao',
            $to === 'done' && $o['status'] === 'shipping' => 'Đã giao xong',
            $to === 'done' => 'Khách đã nhận',
            default => '',
        };
    }

    /** Trạng thái được tải file in. */
    public const PRINTABLE = ['pending_cash', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'review'];

    public static function flash(?string $msg = null, string $kind = 'ok'): ?array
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
        \App\ShopAlerts::checkCron();
        $vars = self::ordersData((string) ($_GET['tab'] ?? 'active'), trim((string) ($_GET['q'] ?? '')));
        self::page('admin/orders', $vars + ['title' => 'Đơn hàng', 'nav' => 'orders', 'prefs' => self::alertPrefs()]);
    }

    /**
     * Tự làm mới danh sách đơn (SPEC 10.2): trang gọi mỗi 15 giây, nhận lại phần danh sách đã dựng sẵn
     * và các đơn vừa được thanh toán sau mốc `since` (để kêu "ting" / hiện thông báo trình duyệt).
     */
    public static function ordersLive(): never
    {
        Auth::require();
        \App\ShopAlerts::checkCron();
        $vars = self::ordersData((string) ($_GET['tab'] ?? 'active'), trim((string) ($_GET['q'] ?? '')));
        // Có mốc thì báo các đơn trả tiền sau mốc (mốc 0 = lúc mở trang chưa có đơn nào trả tiền)
        $since = isset($_GET['since']) ? max(0, (int) $_GET['since']) : null;
        $new = $since !== null ? Db::all(
            "SELECT e.id, o.code, o.name, o.total, o.pay_method FROM order_events e JOIN orders o ON o.id = e.order_id
             WHERE e.id > ? AND e.to_status = 'paid' AND e.from_status <> 'paid' ORDER BY e.id LIMIT 10",
            [$since]
        ) : [];
        I18n::use('vi');
        Http::json([
            'ok' => true,
            'html' => View::partial('admin/orders_list', $vars),
            'seq' => $vars['paidSeq'],
            'time' => Clock::now()->format('H:i:s'),
            'newPaid' => array_map(fn ($r) => ['code' => Orders::displayCode($r['code']), 'name' => (string) $r['name'], 'total' => Pricing::vnd((int) $r['total'])], $new),
        ]);
    }

    /** Dữ liệu danh sách đơn theo tab / từ khoá (dùng chung cho trang và cho tự làm mới). */
    public static function ordersData(string $tab, string $q): array
    {
        Orders::expireStale();
        if (!isset(self::TABS[$tab])) {
            $tab = 'active';
        }
        $q = mb_substr($q, 0, 80);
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
            'toPrint' => ($counts['paid'] ?? 0) + ($counts['printing'] ?? 0),
            'printed' => $counts['printed'] ?? 0,
            'review' => $counts['review'] ?? 0,
            'ready' => $counts['ready'] ?? 0,
            'revenue' => (int) Db::value(
                "SELECT COALESCE(SUM(total),0) FROM orders WHERE paid_at >= ? AND paid_at < ? AND status IN ('paid','printing','printed','ready','shipping','done')",
                [$today . ' 00:00:00', Clock::now()->modify('+1 day')->format('Y-m-d') . ' 00:00:00']
            ),
            'queue' => (int) Db::value("SELECT COALESCE(SUM(sheets),0) FROM orders WHERE status IN ('paid','printing')"),
        ];
        return [
            'rows' => $rows, 'tab' => $tab, 'q' => $q, 'tabCounts' => $tabCounts, 'stats' => $stats,
            'unmatched' => Payments::unmatched(10), 'now' => Clock::now(),
            'paidSeq' => (int) Db::value("SELECT COALESCE(MAX(id), 0) FROM order_events WHERE to_status = 'paid'"),
        ];
    }

    /** Tiếng "ting" / thông báo trình duyệt khi có đơn mới đã thanh toán — theo từng tài khoản (SPEC 10.2). */
    public static function alertPrefs(): array
    {
        $row = Db::one('SELECT alert_sound, alert_browser FROM admins WHERE id = ?', [Auth::id()]);
        return ['sound' => (int) ($row['alert_sound'] ?? 1) === 1, 'browser' => (int) ($row['alert_browser'] ?? 0) === 1];
    }

    public static function saveAlertPrefs(): never
    {
        Auth::require();
        Csrf::verify();
        $in = Http::jsonBody();
        $cur = self::alertPrefs();
        $sound = array_key_exists('sound', $in) ? (bool) $in['sound'] : $cur['sound'];
        $browser = array_key_exists('browser', $in) ? (bool) $in['browser'] : $cur['browser'];
        Db::run('UPDATE admins SET alert_sound = ?, alert_browser = ? WHERE id = ?', [$sound ? 1 : 0, $browser ? 1 : 0, Auth::id()]);
        Http::json(['ok' => true, 'sound' => $sound, 'browser' => $browser]);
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
            'photos' => Orders::photosById((int) $o['id']),
            'events' => Orders::events((int) $o['id']),
            'payments' => Db::all('SELECT * FROM payments WHERE order_id = ? ORDER BY id', [$o['id']]),
            'refunds' => Orders::refunds((int) $o['id']),
            'sizes' => \App\Catalog::sizes(null, false),
            'addons' => \App\Catalog::addons(),
            'isOwner' => Auth::role() === 'owner',
            'sheets' => \App\PrintFiles::sheets((int) $o['id']),
            'mediaNames' => \App\PrintFiles::mediaNames(),
            'agentNames' => array_column(\App\Db::all('SELECT id, name FROM agents'), 'name', 'id'),
            'printJob' => \App\Jobs::pending('print_file', (int) $o['id']),
            'notifications' => \App\Notify::forOrderLog((int) $o['id']),
            'pushSubs' => (int) Db::value('SELECT COUNT(*) FROM push_subscriptions WHERE order_id = ?', [$o['id']]),
        ]);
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
            if ($action === 'next' && Orders::nextStatus($o) !== null) {
                $to = (string) Orders::nextStatus($o);
                $note = $to === 'paid' ? 'Admin xác nhận đã nhận tiền' : null;
                Orders::transition((int) $id, $to, $user, $note, $to === 'paid' ? ['review_note' => null] : []);
                self::flash('Đơn ' . Orders::displayCode($o['code']) . ': ' . self::STATUS_LABEL[$to]);
            } elseif ($action === 'cash_collect') {
                \App\Cash::collect((int) $id, $user);
                self::flash('Đơn ' . Orders::displayCode($o['code']) . ': đã nhận tiền mặt, hoàn tất.');
            } elseif ($action === 'cash_release') {
                if ($o['status'] !== 'pending_cash') {
                    throw new HttpException(409, 'bad_transition');
                }
                \App\Cash::release((int) $id);
                self::flash('Đơn ' . Orders::displayCode($o['code']) . ': đã xếp tạo file in.');
            } elseif ($action === 'no_show') {
                if (!\App\Cash::noShowDue($o, Clock::now(), Settings::int('cash_noshow_hours'))) {
                    self::flash('Chưa quá ' . Settings::int('cash_noshow_hours') . ' giờ sau giờ hẹn, chưa đánh dấu "Không tới nhận" được.', 'err');
                    Http::redirect($back);
                }
                \App\Cash::noShow((int) $id, $user);
                self::flash('Đơn ' . Orders::displayCode($o['code']) . ': khách không tới nhận — đã huỷ và tắt trả tiền mặt cho số này.');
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
        if ($o === null || !in_array($o['status'], self::PRINTABLE, true)) {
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

    /** Chủ tiệm sửa đơn trước khi in (SPEC 2). */
    public static function editOrder(string $id): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $o = Orders::find((int) $id);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        $old = [];
        foreach (Orders::items((int) $o['id']) as $it) {
            $old[(int) $it['id']] = $it;
        }
        $lines = [];
        foreach ((array) ($_POST['line'] ?? []) as $row) {
            if (!is_array($row) || (int) ($row['qty'] ?? 0) <= 0) {
                continue;
            }
            $prev = $old[(int) ($row['item_id'] ?? 0)] ?? null;
            $sizeId = (int) ($row['size_id'] ?? 0);
            $fit = ($row['fit'] ?? 'fill') === 'fit' ? 'fit' : 'fill';
            if ($prev && \App\Design::is((string) $prev['product_type'])) {
                // polaroid / collage / sticker: chỉ đổi số lượng và tuỳ chọn thêm, giữ kiểu, ảnh, khung cắt, chú thích
                $sizeId = (int) $prev['size_id'];
                $fit = 'fill';
            }
            // Giữ khung cắt khách đã chọn nếu không đổi khổ và chế độ in
            $crop = $prev && (int) $prev['size_id'] === $sizeId && $prev['fit_mode'] === $fit
                ? ['x' => $prev['crop_x'], 'y' => $prev['crop_y'], 'w' => $prev['crop_w'], 'h' => $prev['crop_h']] : null;
            $lines[] = [
                'photo_id' => $prev ? (int) $prev['photo_id'] : (int) ($row['photo_id'] ?? 0), 'size_id' => $sizeId,
                'qty' => (int) $row['qty'], 'addons' => array_map('intval', (array) ($row['addons'] ?? [])), 'fit' => $fit, 'crop' => $crop,
                // giữ chỉnh ảnh của khách (xoay, hướng giấy, lọc, viền, ngày chụp)
                'params' => $prev ? Orders::lineParams($prev) : [],
            ];
        }
        try {
            $r = Orders::edit((int) $o['id'], $lines, $user, (string) ($_POST['reason'] ?? ''));
            if ($r['errors']) {
                $msg = isset($r['errors']['reason']) ? 'Nhập lý do sửa đơn.' : (isset($r['errors']['photos']) ? 'Đơn phải còn ít nhất 1 tấm.' : 'Dòng không hợp lệ (khổ đã tắt hoặc số lượng sai).');
                self::flash($msg, 'err');
            } else {
                $due = Orders::amountDue($r['order']);
                self::flash('Đã sửa đơn. ' . ($r['order']['status'] === 'pending' ? 'Tổng mới ' . Pricing::vnd((int) $r['order']['total']) . '.'
                    : ($due > 0 ? 'Khách cần trả thêm ' . Pricing::vnd($due) . ' (trang theo dõi đơn hiện mã QR).' : ($due < 0 ? 'Cần hoàn cho khách ' . Pricing::vnd(-$due) . '.' : 'Không chênh lệch tiền.'))));
            }
        } catch (HttpException $e) {
            self::flash($e->errorCode === 'not_editable' ? 'Đơn đã vào in, không sửa được nữa.' : 'Không sửa được đơn (' . $e->errorCode . ').', 'err');
        }
        Http::redirect('/admin/don/' . (int) $o['id']);
    }

    /** Ghi nhận khoản hoàn tiền (chủ tiệm). */
    public static function refund(string $id): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $amount = (int) preg_replace('/[.,\s₫đ]/u', '', (string) ($_POST['amount'] ?? ''));
        try {
            Orders::refund((int) $id, $amount, (string) ($_POST['reason'] ?? ''), (string) ($_POST['txn_ref'] ?? ''), $user);
            self::flash('Đã ghi nhận hoàn ' . Pricing::vnd($amount) . '.');
        } catch (HttpException $e) {
            if ($e->status === 404) {
                throw $e;
            }
            self::flash($e->errorCode === 'more_than_paid' ? 'Số tiền hoàn lớn hơn số khách đã trả.' : 'Nhập số tiền và lý do hoàn.', 'err');
        }
        Http::redirect('/admin/don/' . (int) $id);
    }

    /** Ảnh xem trước một dòng đơn (dựng bằng chính code file in, có xoay / lọc / viền / ngày chụp). */
    public static function linePreview(string $id): never
    {
        Auth::require();
        $it = Db::one('SELECT * FROM order_items WHERE id = ?', [(int) $id]);
        $p = $it ? Db::one('SELECT * FROM order_photos WHERE id = ?', [(int) $it['photo_id']]) : null;
        if ($it === null || $p === null || Images::path('uploads', (string) $p['file']) === null) {
            throw new HttpException(404, 'not_found');
        }
        $design = \App\Design::is((string) $it['product_type']);
        $photos = $design ? Orders::photosById((int) $it['order_id']) : [(int) $p['id'] => $p];
        $path = Images::preview([
            'photo' => $p, 'fit' => $it['fit_mode'], 'size' => ['w_mm' => $it['w_mm'], 'h_mm' => $it['h_mm'], 'product_type' => $it['product_type']],
            'params' => $design ? \App\Design::params($it['params']) : Images::params($it['params']),
            'crop' => ['x' => (float) $it['crop_x'], 'y' => (float) $it['crop_y'], 'w' => (float) $it['crop_w'], 'h' => (float) $it['crop_h']],
            'photos' => $photos,
        ]);
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=600');
        readfile($path);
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
            'title' => 'Cài đặt', 'nav' => 'settings', 's' => Settings::all(),
            'zones' => Settings::zones(false), 'special' => Db::all('SELECT * FROM special_days WHERE day >= ? ORDER BY day', [Clock::now()->format('Y-m-d')]),
            'webhookUrl' => \App\Config::baseUrl() . '/api/webhook/sepay',
            'cashBlocks' => \App\Cash::blocks(),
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
                        $names = [];
                        foreach (AdminCatalog::LANGS as $l => $_) {
                            $v = mb_substr(trim((string) ($row['names'][$l] ?? '')), 0, 120);
                            if ($v !== '') {
                                $names[$l] = $v;
                            }
                        }
                        $updates[(int) $zid] = [$name, $fee, !empty($row['enabled']) ? 1 : 0, $names ? json_encode($names, JSON_UNESCAPED_UNICODE) : null];
                    }
                }
                $free = $money((string) ($_POST['free_ship_from'] ?? '0'));
                $newName = $str('new_zone', 120);
                $newFee = trim((string) ($_POST['new_fee'] ?? ''));
                $nf = $newName !== '' ? $money($newFee) : null;
                if (!$errors) {
                    foreach ($updates as $zid => [$n, $f, $en, $nm]) {
                        Db::run('UPDATE zones SET name = ?, names = ?, fee = ?, enabled = ? WHERE id = ?', [$n, $nm, $f, $en, $zid]);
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
                $perSheet = (int) ($_POST['lead_per_sheet'] ?? 0);
                $lead = (int) ($_POST['lead_minutes'] ?? 60);
                $hold = (int) ($_POST['hold_minutes'] ?? 15);
                $days = (int) ($_POST['days_ahead'] ?? 2);
                if ($open && $close && $open >= $close) {
                    $errors[] = 'Giờ đóng cửa phải sau giờ mở cửa.';
                }
                if ($cap < 0 || $cap > 10000) {
                    $errors[] = 'Công suất mỗi ngày (số tờ A4) không hợp lệ.';
                }
                if ($perSheet < 0 || $perSheet > 60) {
                    $errors[] = 'Số phút cho mỗi tờ phải từ 0 đến 60.';
                }
                if ($lead < 0 || $lead > 600) {
                    $errors[] = 'Thời gian chuẩn bị phải từ 0 đến 600 phút.';
                }
                if ($hold < 5 || $hold > 120) {
                    $errors[] = 'Thời gian giữ đơn phải từ 5 đến 120 phút.';
                }
                if ($days < 0 || $days > 14) {
                    $errors[] = 'Số ngày nhận đặt trước phải từ 0 đến 14.';
                }
                if (!$errors) {
                    foreach (['open_time' => $open, 'close_time' => $close, 'cutoff_time' => $cut] as $k => $v) {
                        Settings::set($k, $v);
                    }
                    Settings::set('daily_cap_sheets', (string) $cap);
                    Settings::set('lead_per_sheet', (string) $perSheet);
                    Settings::set('lead_minutes', (string) $lead);
                    Settings::set('hold_minutes', (string) $hold);
                    Settings::set('days_ahead', (string) $days);
                }
                break;
            case 'shop':
                foreach (['shop_name' => 80, 'shop_address' => 200, 'shop_phone' => 20, 'shop_zalo' => 20, 'map_url' => 300, 'review_url' => 300] as $k => $max) {
                    $v = $str($k, $max);
                    if (in_array($k, ['map_url', 'review_url'], true) && $v !== '' && !preg_match('#^https://#', $v)) {
                        $errors[] = ($k === 'map_url' ? 'Link bản đồ' : 'Link đánh giá') . ' phải bắt đầu bằng https://';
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
            case 'special':
                $day = trim((string) ($_POST['day'] ?? ''));
                if (($_POST['delete'] ?? '') !== '') {
                    Db::run('DELETE FROM special_days WHERE day = ?', [(string) $_POST['delete']]);
                    break;
                }
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
                if ($d === false || $d->format('Y-m-d') !== $day) {
                    $errors[] = 'Ngày không hợp lệ (dạng NĂM-THÁNG-NGÀY).';
                    break;
                }
                $closed = ($_POST['closed'] ?? '') === '1';
                $times = [];
                foreach (['open_time' => 'Giờ mở cửa', 'close_time' => 'Giờ đóng cửa', 'cutoff_time' => 'Giờ chốt đơn'] as $k => $label) {
                    $v = trim((string) ($_POST[$k] ?? ''));
                    $times[$k] = $v === '' || $closed ? null : $time($k, $label);
                }
                if (!$closed && $times['open_time'] && $times['close_time'] && $times['open_time'] >= $times['close_time']) {
                    $errors[] = 'Giờ đóng cửa phải sau giờ mở cửa.';
                }
                if (!$closed && !array_filter($times)) {
                    $errors[] = 'Chọn "Nghỉ cả ngày" hoặc nhập giờ đặc biệt.';
                }
                if (!$errors) {
                    Db::run(
                        'INSERT INTO special_days (day, closed, open_time, close_time, cutoff_time, note) VALUES (?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE closed = VALUES(closed), open_time = VALUES(open_time), close_time = VALUES(close_time),
                         cutoff_time = VALUES(cutoff_time), note = VALUES(note)',
                        [$day, $closed ? 1 : 0, $times['open_time'], $times['close_time'], $times['cutoff_time'], $str('note', 120) ?: null]
                    );
                }
                break;
            case 'quality':
                Settings::set('smart_crop', ($_POST['smart_crop'] ?? '') === '1' ? '1' : '0');
                Settings::set('sharpen', ($_POST['sharpen'] ?? '') === '1' ? '1' : '0');
                $keep = trim((string) ($_POST['id_keep_days'] ?? '3'));
                if (ctype_digit($keep) && (int) $keep <= 7) {
                    Settings::set('id_keep_days', (string) (int) $keep);
                } else {
                    $errors[] = 'Số ngày giữ ảnh thẻ phải từ 0 đến 7.';
                }
                break;
            case 'cash':
                // Trả tiền mặt (SPEC 3.8): chỉ chủ tiệm
                Auth::requireOwner();
                if (($_POST['unblock'] ?? '') !== '') {
                    \App\Cash::unblock((string) $_POST['unblock']);
                    break;
                }
                $max = $money((string) ($_POST['cash_max_total'] ?? ''));
                $policy = (string) ($_POST['cash_print_policy'] ?? '');
                $before = (int) ($_POST['cash_print_before_min'] ?? -1);
                $noshow = (int) ($_POST['cash_noshow_hours'] ?? -1);
                if (!in_array($policy, \App\Cash::POLICIES, true)) {
                    $errors[] = 'Chọn cách in đơn tiền mặt.';
                }
                if ($before < 0 || $before > 1440) {
                    $errors[] = 'Số phút in trước giờ hẹn phải từ 0 đến 1440.';
                }
                if ($noshow < 1 || $noshow > 72) {
                    $errors[] = 'Số giờ chờ khách tới nhận phải từ 1 đến 72.';
                }
                if (!$errors && $max !== null) {
                    Settings::set('cash_enabled', ($_POST['cash_enabled'] ?? '') === '1' ? '1' : '0');
                    Settings::set('cash_max_total', (string) $max);
                    Settings::set('cash_print_policy', $policy);
                    Settings::set('cash_print_before_min', (string) $before);
                    Settings::set('cash_noshow_hours', (string) $noshow);
                }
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
}
