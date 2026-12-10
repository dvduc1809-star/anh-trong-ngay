<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    public const MAX_FAILS = 5;
    public const LOCK_MINUTES = 15;

    /** @return 'ok'|'bad'|'locked' */
    public static function attempt(string $username, string $password): string
    {
        $u = Db::one('SELECT * FROM admins WHERE username = ?', [$username]);
        $now = Clock::now();
        if ($u === null) {
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG'); // cân thời gian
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
        return 'ok';
    }

    public static function user(): ?string
    {
        Session::start();
        return isset($_SESSION['admin_id']) ? (string) $_SESSION['admin_name'] : null;
    }

    public static function require(): string
    {
        $u = self::user();
        if ($u === null) {
            Http::redirect('/admin/login');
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
