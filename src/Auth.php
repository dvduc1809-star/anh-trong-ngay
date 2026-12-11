<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    public const MAX_FAILS = 5;
    public const LOCK_MINUTES = 15;
    public const ROLES = ['owner', 'staff'];

    /** @return 'ok'|'bad'|'locked' */
    public static function attempt(string $username, string $password): string
    {
        $u = Db::one('SELECT * FROM admins WHERE username = ?', [$username]);
        $now = Clock::now();
        if ($u === null) {
            // Vẫn băm mật khẩu để thời gian trả lời giống khi tài khoản có thật (không lộ tên đăng nhập nào tồn tại).
            // @phpstan-ignore function.resultUnused
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            return 'bad';
        }
        if ($u['locked_until'] !== null && new \DateTimeImmutable($u['locked_until']) > $now) {
            return 'locked';
        }
        if (!password_verify($password, $u['password_hash'])) {
            $fails = (int) $u['failed_logins'] + 1;
            $lock = $fails >= self::MAX_FAILS ? Clock::sql($now->modify('+' . self::LOCK_MINUTES . ' minutes')) : null;
            Db::run('UPDATE admins SET failed_logins = ?, locked_until = ? WHERE id = ?', [$lock ? 0 : $fails, $lock, $u['id']]);
            return $lock ? 'locked' : 'bad';
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            Db::run('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        Db::run('UPDATE admins SET failed_logins = 0, locked_until = NULL, last_login = ? WHERE id = ?', [Clock::sql(), $u['id']]);
        Session::start();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['admin_id'] = (int) $u['id'];
        $_SESSION['admin_name'] = $u['username'];
        // CSDL v1 chưa có cột role (trước migration 0003): mọi tài khoản v1 là chủ tiệm.
        $_SESSION['admin_role'] = in_array($u['role'] ?? 'owner', self::ROLES, true) ? ($u['role'] ?? 'owner') : 'staff';
        return 'ok';
    }

    public static function user(): ?string
    {
        Session::start();
        return isset($_SESSION['admin_id']) ? (string) $_SESSION['admin_name'] : null;
    }

    /** Id tài khoản đang đăng nhập (0 nếu chưa đăng nhập). */
    public static function id(): int
    {
        Session::start();
        return (int) ($_SESSION['admin_id'] ?? 0);
    }

    public static function require(): string
    {
        $u = self::user();
        if ($u === null) {
            Http::redirect('/admin/login');
        }
        return $u;
    }

    /** Vai trò của người đang đăng nhập: 'owner' | 'staff' | null. */
    public static function role(): ?string
    {
        Session::start();
        if (!isset($_SESSION['admin_id'])) {
            return null;
        }
        if (!isset($_SESSION['admin_role'])) {
            // Phiên đăng nhập từ trước khi có vai trò: đọc lại từ CSDL (CSDL chưa có cột role thì là chủ tiệm).
            $row = Db::one('SELECT * FROM admins WHERE id = ?', [(int) $_SESSION['admin_id']]);
            $_SESSION['admin_role'] = $row === null ? 'staff' : (string) ($row['role'] ?? 'owner');
        }
        $r = (string) $_SESSION['admin_role'];
        return in_array($r, self::ROLES, true) ? $r : 'staff';
    }

    /** Chỉ chủ tiệm. Nhân viên nhận lỗi 403. */
    public static function requireOwner(): string
    {
        $u = self::require();
        if (self::role() !== 'owner') {
            throw new HttpException(403, 'forbidden');
        }
        return $u;
    }

    public static function logout(): void
    {
        Session::start();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function createAdmin(string $username, string $password): void
    {
        if (mb_strlen($password) < 10) {
            throw new \InvalidArgumentException('Mật khẩu cần ít nhất 10 ký tự.');
        }
        Db::run(
            'INSERT INTO admins (username, password_hash) VALUES (?, ?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), failed_logins = 0, locked_until = NULL',
            [$username, password_hash($password, PASSWORD_DEFAULT)]
        );
    }
}
