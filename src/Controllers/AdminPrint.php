<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Calibration;
use App\Config;
use App\Csrf;
use App\Db;
use App\Http;
use App\HttpException;
use App\Orders;
use App\PrintFiles;
use App\Printers;

/**
 * Admin: file in và tờ in của đơn (SPEC 8.4, 13.2), máy in và canh chỉnh (SPEC 8.1, 8.4).
 * Tờ in: chủ tiệm và nhân viên (xử lý đơn, in). Máy in / canh chỉnh: chỉ chủ tiệm.
 */
final class AdminPrint
{
    /** Tải PDF cả đơn; chưa có thì tạo ngay (có khoá theo đơn). */
    public static function orderPdf(string $id): never
    {
        Auth::require();
        $o = self::printableOrder((int) $id);
        if (!PrintFiles::ready($o)) {
            $r = self::buildNow($o);
            if ($r !== true) {
                Http::redirect('/admin/don/' . (int) $o['id'] . '#to-in');
            }
            $o = (array) Orders::find((int) $o['id']);
        }
        self::sendFile(PrintFiles::pdfPath($o), 'application/pdf', basename(PrintFiles::pdfPath($o)));
    }

    /** "Tạo file in ngay" (mọi tài khoản) hoặc "Ghép lại" (chủ tiệm, khi chưa tờ nào đã in). */
    public static function buildOrder(string $id): never
    {
        $user = Auth::require();
        Csrf::verify();
        $o = self::printableOrder((int) $id);
        $back = '/admin/don/' . (int) $o['id'] . '#to-in';
        if (($_POST['action'] ?? '') === 'rebuild') {
            Auth::requireOwner();
            $c = PrintFiles::counts((int) $o['id']);
            if ($c['printed'] + $c['printing'] > 0) {
                Admin::flash('Đơn đã có tờ được in: không ghép lại được. Dùng "In lại" cho từng tờ.', 'err');
                Http::redirect($back);
            }
            PrintFiles::invalidate((int) $o['id'], $user, 'ghép lại theo thông số máy in hiện tại');
        }
        if (self::buildNow($o) === true) {
            Admin::flash('Đã tạo file in.');
        }
        Http::redirect($back);
    }

    /** @return true|null true khi xong; null khi lỗi / đang tạo (đã đặt thông báo) */
    private static function buildNow(array $o): ?bool
    {
        try {
            $r = PrintFiles::withLock((int) $o['id'], fn () => PrintFiles::build((int) $o['id'], microtime(true) + 240));
        } catch (HttpException $e) {
            Admin::flash($e->errorCode === 'photos_deleted' ? 'Ảnh của đơn này đã được tự xoá (quá 7 ngày) nên không tạo được file in.' : 'Không tạo được file in (' . $e->errorCode . ').', 'err');
            return null;
        } catch (\Throwable $e) {
            PrintFiles::markError((int) $o['id'], $e->getMessage());
            \App\Log::error('print build failed', ['order' => $o['id'], 'error' => $e->getMessage()]);
            Admin::flash('Không tạo được file in. Xem Kiểm tra hệ thống hoặc thử lại sau.', 'err');
            return null;
        }
        if ($r === null) {
            Admin::flash('File in của đơn này đang được tạo (cron hoặc người khác). Đợi ít giây rồi tải lại trang.', 'err');
            return null;
        }
        if ($r === false) {
            PrintFiles::enqueue((int) $o['id']);
            Admin::flash('Đơn lớn: đã tạo được một phần, phần còn lại cron sẽ làm tiếp trong vài phút.', 'err');
            return null;
        }
        return true;
    }

    public static function sheetPdf(string $id): never
    {
        Auth::require();
        $s = self::sheetOf((int) $id);
        try {
            $path = PrintFiles::withLock((int) $s['order_id'], fn () => PrintFiles::sheetPdf($s));
        } catch (HttpException $e) {
            throw new HttpException($e->errorCode === 'photos_deleted' ? 410 : $e->status, $e->errorCode);
        }
        if ($path === null) {
            Admin::flash('File in của đơn này đang được tạo. Đợi ít giây rồi thử lại.', 'err');
            Http::redirect('/admin/don/' . (int) $s['order_id'] . '#to-in');
        }
        $o = (array) Orders::find((int) $s['order_id']);
        self::sendFile($path, 'application/pdf', preg_replace('/[^A-Za-z0-9\-]/', '', Orders::displayCode((string) $o['code'])) . '_to-' . ($s['kind'] === 'reprint' ? 'inlai' . (int) $s['seq'] : (int) $s['seq']) . '.pdf');
    }

    public static function sheetPreview(string $id): never
    {
        Auth::require();
        $s = self::sheetOf((int) $id);
        try {
            $path = PrintFiles::withLock((int) $s['order_id'], fn () => PrintFiles::preview($s));
        } catch (HttpException $e) {
            throw new HttpException(404, 'not_found');
        }
        if ($path === null) {
            throw new HttpException(503, 'busy');
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=600');
        readfile($path);
        exit;
    }

    /** Đổi trạng thái tờ / in lại tờ. */
    public static function sheetAction(string $id): never
    {
        $user = Auth::require();
        Csrf::verify();
        $s = self::sheetOf((int) $id);
        $back = '/admin/don/' . (int) $s['order_id'] . '#to-in';
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'reprint') {
                PrintFiles::reprintSheet((int) $s['id'], (string) ($_POST['reason'] ?? ''), $user);
                Admin::flash('Đã thêm tờ in lại.');
            } elseif ($action === 'clear_check') {
                \App\Agents::clearCheck((int) $s['id'], $user);
                Admin::flash('Tờ ' . PrintFiles::sheetName($s) . ': đã kiểm tra, agent được in lại tờ này.');
            } elseif (in_array($action, PrintFiles::SHEET_STATUSES, true)) {
                PrintFiles::setStatus((int) $s['id'], $action, $user, isset($_POST['error']) ? (string) $_POST['error'] : null);
                Admin::flash('Tờ ' . PrintFiles::sheetName($s) . ': ' . PrintFiles::STATUS_LABEL[$action]);
            } else {
                throw new HttpException(400, 'bad_action');
            }
        } catch (HttpException $e) {
            Admin::flash($e->errorCode === 'reason_required' ? 'Nhập lý do in lại.' : 'Không thực hiện được (' . $e->errorCode . ').', 'err');
        }
        Http::redirect($back);
    }

    /** In lại một số tấm của một dòng. */
    public static function reprintItem(string $id): never
    {
        $user = Auth::require();
        Csrf::verify();
        $o = self::printableOrder((int) $id);
        try {
            $ids = PrintFiles::reprintItem((int) $o['id'], (int) ($_POST['item_id'] ?? 0), (int) ($_POST['qty'] ?? 0), (string) ($_POST['reason'] ?? ''), $user);
            Admin::flash('Đã thêm ' . count($ids) . ' tờ in lại.');
        } catch (HttpException $e) {
            Admin::flash(match ($e->errorCode) {
                'reason_required' => 'Nhập lý do in lại.',
                'bad_qty' => 'Số tấm in lại không hợp lệ.',
                default => 'Không thực hiện được (' . $e->errorCode . ').',
            }, 'err');
        }
        Http::redirect('/admin/don/' . (int) $o['id'] . '#to-in');
    }

    // ------------------------------------------------------------------ máy in

    public static function printers(): never
    {
        Auth::requireOwner();
        $edit = isset($_GET['id']) ? Printers::find((int) $_GET['id']) : null;
        Admin::page('admin/printers', [
            'title' => 'Máy in', 'nav' => 'printers', 'printers' => Printers::all(),
            'edit' => $edit, 'old' => null, 'errors' => [], 'calErrors' => [], 'calOld' => null,
        ]);
    }

    public static function savePrinter(): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0 && Printers::find($id) === null) {
            throw new HttpException(404, 'not_found');
        }
        if (($_POST['action'] ?? '') === 'default' && $id > 0) {
            Printers::makeDefault($id);
            Admin::flash('Đã đặt làm máy in mặc định. Đơn mới sẽ ghép khổ theo thông số máy này.');
            Http::redirect('/admin/may-in');
        }
        [$data, $errors] = Printers::validate($_POST);
        if ($errors) {
            Admin::page('admin/printers', [
                'title' => 'Máy in', 'nav' => 'printers', 'printers' => Printers::all(),
                'edit' => $id > 0 ? Printers::find($id) : null, 'old' => $_POST, 'errors' => $errors, 'calErrors' => [], 'calOld' => null,
            ]);
        }
        Printers::save($id > 0 ? $id : null, $data, $user);
        Admin::flash('Đã lưu máy in. Thông số mới áp dụng cho đơn được ghép từ bây giờ; đơn đã ghép giữ nguyên (bấm "Ghép lại" trong đơn nếu cần).');
        Http::redirect('/admin/may-in');
    }

    public static function calibrationPdf(string $id): never
    {
        Auth::requireOwner();
        $p = Printers::find((int) $id);
        if ($p === null) {
            throw new HttpException(404, 'not_found');
        }
        $path = tempnam(sys_get_temp_dir(), 'cal');
        Calibration::writePdf($path, (string) $p['name']);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="canh-chinh-may-in-' . (int) $p['id'] . '.pdf"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        @unlink($path);
        exit;
    }

    public static function saveCalibration(string $id): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $p = Printers::find((int) $id);
        if ($p === null) {
            throw new HttpException(404, 'not_found');
        }
        if (($_POST['action'] ?? '') === 'reset') {
            Printers::resetCalibration((int) $p['id']);
            Admin::flash('Đã xoá số đo canh chỉnh của ' . $p['name'] . '.');
            Http::redirect('/admin/may-in');
        }
        [$m, $err] = Calibration::parse($_POST);
        if ($err) {
            Admin::page('admin/printers', [
                'title' => 'Máy in', 'nav' => 'printers', 'printers' => Printers::all(), 'edit' => null, 'old' => null, 'errors' => [],
                'calErrors' => [(int) $p['id'] => $err], 'calOld' => [(int) $p['id'] => $_POST],
            ]);
        }
        Printers::saveCalibration((int) $p['id'], $m, Calibration::compute($m), $user);
        Admin::flash('Đã lưu canh chỉnh: ' . Calibration::describe((array) Printers::find((int) $p['id'])));
        Http::redirect('/admin/may-in');
    }

    // ------------------------------------------------------------------ chung

    private static function printableOrder(int $id): array
    {
        $o = Orders::find($id);
        if ($o === null || !in_array($o['status'], PrintFiles::BUILDABLE, true)) {
            throw new HttpException(404, 'not_found');
        }
        return $o;
    }

    private static function sheetOf(int $id): array
    {
        $s = PrintFiles::sheet($id);
        if ($s === null) {
            throw new HttpException(404, 'not_found');
        }
        return $s;
    }

    private static function sendFile(string $path, string $type, string $name): never
    {
        if (!is_file($path) || !str_starts_with((string) realpath($path), (string) realpath(Config::storage('print')))) {
            throw new HttpException(404, 'not_found');
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /**

     * Số tờ đang chờ in theo chất liệu (cho trang đơn hàng).

     * @return list<array{name:string, n:int}>

     */
    public static function waitingByMedia(): array
    {
        return Db::all(
            "SELECT m.name, COUNT(*) n FROM print_sheets s JOIN orders o ON o.id = s.order_id JOIN media m ON m.id = s.media_id
             WHERE s.status IN ('queued','failed') AND o.status IN ('paid','printing') GROUP BY m.id, m.name ORDER BY m.sort, m.id"
        );
    }
}
