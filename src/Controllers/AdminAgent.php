<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Agents;
use App\Auth;
use App\Clock;
use App\Config;
use App\Csrf;
use App\Http;
use App\HttpException;
use App\Printers;
use App\Session;

/**
 * Admin › Thiết bị in (SPEC 12.2, 13.1): tạo thiết bị, mã ghép nối (một lần, 10 phút, có mã QR), thu hồi,
 * trạng thái agent, nhật ký, công bố bản agent mới. Chỉ chủ tiệm.
 */
final class AdminAgent
{
    /** Cỡ tối đa tệp .exe tải lên (byte). Tệp lớn hơn giới hạn của hosting thì tải qua FTP vào storage/agent/. */
    public const MAX_EXE = 120 * 1024 * 1024;

    public static function page(): never
    {
        Auth::requireOwner();
        self::render([], null);
    }

    /** @param array<string,string> $errors */
    private static function render(array $errors, ?array $old): never
    {
        Session::start();
        $pair = $_SESSION['agent_pair'] ?? null;
        unset($_SESSION['agent_pair']);
        if (is_array($pair) && (string) ($pair['exp'] ?? '') < Clock::sql()) {
            $pair = null;
        }
        $agents = Agents::all();
        $events = [];
        foreach ($agents as $a) {
            $events[(int) $a['id']] = Agents::events((int) $a['id'], 8);
        }
        Admin::page('admin/agents', [
            'title' => 'Thiết bị in', 'nav' => 'agents', 'agents' => $agents, 'events' => $events, 'printers' => Printers::all(),
            'pair' => $pair, 'baseUrl' => Config::baseUrl(), 'errors' => $errors, 'old' => $old,
            'release' => Agents::releaseInfo(), 'files' => Agents::releaseFiles(), 'waiting' => Agents::waitingByMedia(),
        ]);
    }

    public static function save(): never
    {
        $user = Auth::requireOwner();
        Csrf::verify();
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $a = $id > 0 ? Agents::find($id) : null;
        if ($id > 0 && $a === null) {
            throw new HttpException(404, 'not_found');
        }
        switch ($action) {
            case 'create':
                [$data, $err] = Agents::validate($_POST);
                if ($err) {
                    self::render($err, $_POST);
                }
                $r = Agents::create($data['name'], $data['printer_id'], $user);
                self::showCode($r['id'], $r['code']);
                Admin::flash('Đã tạo thiết bị "' . $data['name'] . '". Nhập mã ghép nối vào agent trong 10 phút.');
                break;
            case 'code':
                self::needActive($a);
                self::showCode($id, Agents::newPairCode($id, $user));
                Admin::flash('Mã ghép nối mới cho "' . $a['name'] . '". Ghép nối xong, token cũ của thiết bị này hết dùng được.');
                break;
            case 'update':
                self::needActive($a);
                [$data, $err] = Agents::validate($_POST);
                if ($err) {
                    self::render($err + ['_id' => (string) $id], $_POST);
                }
                Agents::update($id, $data['name'], $data['printer_id'], !empty($_POST['allow_backup']), $user);
                Admin::flash('Đã lưu thiết bị.');
                break;
            case 'revoke':
                self::needActive($a);
                Agents::revoke($id, $user);
                Admin::flash('Đã thu hồi "' . $a['name'] . '": agent trên máy đó không gọi được server nữa. Tờ đang in dở được trả về hàng đợi với nhãn kiểm tra.');
                break;
            case 'upload':
                self::upload($user);
                break;
            case 'publish':
                self::publish((string) ($_POST['file'] ?? ''), trim((string) ($_POST['version'] ?? '')), $user);
                break;
            case 'unpublish':
                Agents::unpublish();
                Admin::flash('Đã ngừng công bố bản agent. Agent không còn thấy bản cập nhật.');
                break;
            default:
                throw new HttpException(400, 'bad_action');
        }
        Http::redirect('/admin/thiet-bi-in');
    }

    private static function needActive(?array $a): void
    {
        if ($a === null || $a['revoked_at'] !== null) {
            throw new HttpException(404, 'not_found');
        }
    }

    /** Mã chỉ hiện một lần (CSDL lưu băm): giữ trong phiên tới lần mở trang kế tiếp. */
    private static function showCode(int $id, string $code): void
    {
        Session::start();
        $_SESSION['agent_pair'] = ['id' => $id, 'code' => $code, 'exp' => Clock::sql(Clock::now()->modify('+' . Agents::PAIR_TTL . ' seconds'))];
    }

    private static function upload(string $user): void
    {
        $version = trim((string) ($_POST['version'] ?? ''));
        $f = $_FILES['exe'] ?? null;
        if (!Agents::validVersion($version)) {
            Admin::flash('Nhập số phiên bản dạng 1.2.3 (giống "AnhTrongNgayAgent.exe --version").', 'err');
            return;
        }
        if (!is_array($f) || (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            $code = is_array($f) ? (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            Admin::flash(in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Tệp lớn hơn giới hạn tải lên của hosting. Tải tệp .exe bằng FTP / Trình quản lý tệp vào thư mục storage/agent/ rồi chọn nó ở ô "Tệp đã có".'
                : 'Chọn tệp AnhTrongNgayAgent.exe để tải lên.', 'err');
            return;
        }
        if ((int) $f['size'] > self::MAX_EXE) {
            Admin::flash('Tệp quá lớn.', 'err');
            return;
        }
        $name = 'AnhTrongNgayAgent-' . $version . '.exe';
        $dest = Agents::releaseDir() . '/' . $name;
        if (!move_uploaded_file((string) $f['tmp_name'], $dest)) {
            Admin::flash('Không lưu được tệp (thư mục storage/agent không ghi được).', 'err');
            return;
        }
        self::publish($name, $version, $user);
    }

    private static function publish(string $file, string $version, string $user): void
    {
        try {
            $info = Agents::publish($file, $version, $user);
            Admin::flash(sprintf('Đã công bố agent %s (SHA-256 %s…). Agent sẽ hỏi người dùng trước khi cập nhật.', $info['version'], substr($info['sha256'], 0, 12)));
        } catch (HttpException $e) {
            Admin::flash(match ($e->errorCode) {
                'bad_version' => 'Nhập số phiên bản dạng 1.2.3.',
                'not_exe' => 'Tệp này không phải chương trình Windows (.exe).',
                default => 'Không tìm thấy tệp trong storage/agent/.',
            }, 'err');
        }
    }
}
