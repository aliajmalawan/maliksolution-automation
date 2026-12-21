<?php
namespace App\Middleware;

class AuthMiddleware
{
    private const IDLE_SECONDS = 2 * 3600;      // sign out after 2h without a request
    private const ABSOLUTE_SECONDS = 12 * 3600; // and never keep a session longer than 12h

    public function handle(): void
    {
        if (empty($_SESSION['user_id'])) $this->deny('Not authenticated');

        $now = time();
        if ($now - ($_SESSION['last_activity'] ?? $now) > self::IDLE_SECONDS || $now - ($_SESSION['login_at'] ?? $now) > self::ABSOLUTE_SECONDS) {
            $this->kill('Your session expired. Please sign in again.');
        }
        // A stolen session cookie used from a different browser is rejected.
        if (($_SESSION['ua'] ?? '') !== hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '')) $this->kill('Please sign in again.');
        $_SESSION['last_activity'] = $now;

        // Re-check the account on every request so deactivation, demotion and role changes apply immediately.
        try {
            $st = db()->prepare('SELECT u.status, r.name AS role, u.name, u.must_change_password, u.password_reset_at FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
            $st->execute([$_SESSION['user_id']]);
        } catch (\PDOException $e) {
            // Migration 038 (password_reset_at) not applied yet: behave exactly as before.
            $st = db()->prepare('SELECT u.status, r.name AS role, u.name, u.must_change_password, NULL AS password_reset_at FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
            $st->execute([$_SESSION['user_id']]);
        }
        $u = $st->fetch();
        if (!$u || $u['status'] !== 'active') $this->kill('Your account is deactivated.');
        // An administrator reset this account's password after this session was created: the old session must not outlive the reset.
        // (>= : a sign-in in the same second as the reset is also ended; the user simply signs in again with the new temporary password.)
        if ($u['password_reset_at'] !== null && ($ts = strtotime((string)$u['password_reset_at'])) !== false && $ts >= (int)($_SESSION['login_at'] ?? 0)) {
            $this->kill('Your password was reset by an administrator. Please sign in again.');
        }
        $_SESSION['role'] = $u['role'];
        $_SESSION['name'] = $u['name'];

        if ((int)$u['must_change_password'] === 1) {
            $path = $GLOBALS['route_path'] ?? '';
            if (!in_array($path, ['/settings', '/settings/password', '/logout'], true)) {
                if (is_ajax()) json_out(['ok' => false, 'error' => 'You must change your password first.'], 403);
                flash('warning', 'For security, choose a new password before continuing.');
                redirect('/settings');
            }
        }
    }

    private function kill(string $why): never
    {
        if (!empty($_SESSION['user_id'])) {
            try { db()->prepare("UPDATE users SET presence='offline' WHERE id=?")->execute([$_SESSION['user_id']]); } catch (\Throwable $e) {}
        }
        $_SESSION = [];
        session_destroy();
        session_start();
        flash('warning', $why);
        $this->deny($why);
    }

    private function deny(string $msg): never
    {
        if (is_ajax()) json_out(['ok' => false, 'error' => $msg], 401);
        redirect('/login');
    }
}
