<?php
namespace App\Controllers;

use App\Models\{Channel, Permissions};
use App\Services\AuditService;

/**
 * Users (all four roles), teams, and the role/permission matrix.
 * Rule: you can only create, edit, deactivate or delete users whose role you are allowed to manage
 * (Super Admin → anyone; Admin → agents). Nobody can lock themselves out or remove the last Super Admin.
 * The configured primary Super Admin is protected from account-management changes.
 */
class AgentController
{
    private const PROTECTED_SUPER_ADMIN_EMAIL = 'admin@maliksolution.com';

    public function index(): void
    {
        $tabs = ['agents', 'teams'] + (can('permissions.manage') ? [2 => 'roles'] : []) + (can('users.manage') ? [3 => 'passwords'] : []);
        $tab = in_array(input('tab'), $tabs, true) ? input('tab') : 'agents';

        $agents = db()->query(
            "SELECT u.id,u.name,u.email,r.name AS role,u.status,u.last_login AS last_login_at,u.last_login_ip,
                    IF(u.last_seen_at > NOW() - INTERVAL 90 SECOND, u.presence, 'offline') AS live_presence,
                    GROUP_CONCAT(DISTINCT ac.channel_id) AS channel_ids,
                    GROUP_CONCAT(DISTINCT tm.team_id) AS team_ids
             FROM users u JOIN roles r ON r.id=u.role_id
             LEFT JOIN agent_channels ac ON ac.user_id=u.id
             LEFT JOIN team_members tm ON tm.user_id=u.id
             GROUP BY u.id ORDER BY FIELD(r.name,'super_admin','admin','manager','agent'), u.name")->fetchAll();

        $teams = db()->query(
            'SELECT t.id,t.name,t.description,GROUP_CONCAT(tm.user_id) AS member_ids,
                    (SELECT COUNT(*) FROM conversations c WHERE c.team_id=t.id AND c.status<>"closed") AS open_chats
             FROM teams t LEFT JOIN team_members tm ON tm.team_id=t.id GROUP BY t.id ORDER BY t.name')->fetchAll();

        view('agents/index', [
            'title' => 'Agents & Teams', 'active' => 'agents', 'agents' => $agents, 'teams' => $teams,
            'channels' => Channel::all(), 'tab' => $tab, 'assignable' => Permissions::MANAGES[auth_user()['role']] ?? [],
            'matrix' => Permissions::matrix(),
            'pwRows' => $tab === 'passwords' ? $this->passwordRows() : [], 'pwReady' => $this->resetColumnsExist(),
        ]);
    }

    // ---- passwords (admin-initiated reset, status table) ----------------------------------------------------
    /** True once migration 038 (password_reset_at / password_reset_by) is applied. Reset is refused and the status table degrades gracefully without it. */
    private function resetColumnsExist(): bool
    {
        static $ok = null;
        if ($ok === null) {
            $n = (int)db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by')")->fetchColumn();
            $ok = $n === 2;
        }
        return $ok;
    }

    /**
     * One row per account the signed-in admin may see (Super Admin: everyone; Admin: roles they may manage + themselves). Flags and timestamps only —
     * the password hash is never selected. first_login: 'pending' = never chose their own password; 'completed' otherwise.
     * reset_required = an administrator reset the password and the user has not chosen a new one yet.
     */
    private function passwordRows(): array
    {
        $me = auth_user();
        $ready = $this->resetColumnsExist();
        $rows = db()->query(
            "SELECT u.id,u.name,u.email,r.name AS role,u.status,u.must_change_password,u.password_changed_at,u.last_login AS last_login_at,"
            . ($ready ? "u.password_reset_at,u.password_reset_by,rb.name AS reset_by_name" : "NULL AS password_reset_at,NULL AS password_reset_by,NULL AS reset_by_name")
            . " FROM users u JOIN roles r ON r.id=u.role_id " . ($ready ? "LEFT JOIN users rb ON rb.id=u.password_reset_by " : '')
            . "ORDER BY FIELD(r.name,'super_admin','admin','manager','agent'), u.name")->fetchAll();
        $out = [];
        foreach ($rows as $u) {
            $isMe = (int)$u['id'] === (int)$me['id'];
            if (!$isMe && !Permissions::canManageRole($me['role'], $u['role'])) continue;
            $must = (int)$u['must_change_password'] === 1;
            $out[] = [
                'id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'status' => $u['status'],
                'password_changed_at' => $u['password_changed_at'], 'last_login_at' => $u['last_login_at'],
                'first_login' => ($u['password_changed_at'] === null && $must) ? 'pending' : 'completed',
                'reset_required' => $must && $u['password_reset_at'] !== null,
                'reset_at' => $u['password_reset_at'], 'reset_by' => $u['reset_by_name'],
                'changed_fmt' => $u['password_changed_at'] ? fmt_datetime($u['password_changed_at']) : null,
                'login_fmt' => $u['last_login_at'] ? fmt_datetime($u['last_login_at']) : null,
                'reset_fmt' => $u['password_reset_at'] ? fmt_datetime($u['password_reset_at']) : null,
                'can_reset' => $ready && !$isMe && !$this->isProtectedAccount($u) && Permissions::canManageRole($me['role'], $u['role']),
            ];
        }
        return $out;
    }

    /** GET /agents/password-status — polled by the Passwords tab. Flags and timestamps only: never a password or a hash. */
    public function passwordStatus(): void
    {
        json_out(['ok' => true, 'ready' => $this->resetColumnsExist(), 'items' => $this->passwordRows()]);
    }

    /** Cryptographically random temporary password: 16 characters, unambiguous alphabet, always contains letters and digits, passes password_problem(). */
    private function generateTempPassword(string $email): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz'; $digits = '23456789'; $all = $letters . $digits;
        for ($try = 0; $try < 20; $try++) {
            $c = [$letters[random_int(0, strlen($letters) - 1)], $digits[random_int(0, strlen($digits) - 1)]];
            while (count($c) < 16) $c[] = $all[random_int(0, strlen($all) - 1)];
            for ($i = count($c) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$c[$i], $c[$j]] = [$c[$j], $c[$i]]; }   // Fisher-Yates with a CSPRNG
            $pw = implode('', $c);
            if (password_problem($pw, $email) === null) return $pw;
        }
        throw new \RuntimeException('Could not generate a temporary password.');
    }

    /**
     * POST /agents/reset-password — an administrator resets another account's password.
     * The temporary password is generated here, only its hash is stored, and it is shown ONCE in this response (no redirect, no flash, no session,
     * no log, no audit text). The account must choose a new password at its next sign-in, its open sessions end, and the reset is recorded.
     */
    public function resetPassword(): void
    {
        $me = auth_user();
        $fail = function (string $msg): never { flash('danger', $msg); redirect('/agents?tab=passwords'); };
        if (!rate_limit('pw-reset:' . $me['id'], 10, 60, $retry)) too_many_requests($retry);
        if (!$this->resetColumnsExist()) $fail('Password reset needs database migration 038, which has not been applied yet.');
        $id = (int)input('id');
        $st = db()->prepare('SELECT u.id,u.name,u.email,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
        $st->execute([$id]);
        $t = $st->fetch();
        if (!$t) $fail('User not found.');
        if ($id === (int)$me['id']) $fail('Use Settings → Change password for your own account.');
        if ($this->isProtectedAccount($t)) $fail('This Super Admin account is protected and its password cannot be reset here.');
        if (!Permissions::canManageRole($me['role'], $t['role'])) abort(403);

        $temp = $this->generateTempPassword($t['email']);
        db_transaction(function () use ($temp, $id, $me, $t) {
            db()->prepare("UPDATE users SET password=?, must_change_password=1, password_reset_at=?, password_reset_by=?, presence='offline' WHERE id=?")
                ->execute([password_hash($temp, PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $me['id'], $id]);
            db()->prepare('DELETE FROM login_attempts WHERE email=?')->execute([$t['email']]);
        });
        AuditService::log('password.reset', 'user', $id, "by user #{$me['id']} for {$t['email']}");   // never the password
        foreach (['Cache-Control: no-store, no-cache, must-revalidate, max-age=0', 'Pragma: no-cache', 'Expires: 0', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex'] as $h) header($h);
        view('agents/password_reset', ['title' => 'Temporary password', 'active' => 'agents', 'target' => $t, 'temp' => $temp]);
    }

    // ---- users ---------------------------------------------------------------
    public function store(): void
    {
        $d = $this->payload();
        $pass = (string)input('password');
        if (!$d) redirect('/agents');
        if (!Permissions::canManageRole(auth_user()['role'], $d['role'])) { flash('danger', 'You cannot create users with that role.'); redirect('/agents'); }
        if ($err = password_problem($pass, $d['email'])) { flash('danger', $err); redirect('/agents'); }
        try {
            // The admin chooses a temporary password, so the user must replace it at first sign-in.
            // User row + number access are written together: either both exist or neither does.
            $id = db_transaction(function () use ($d, $pass) {
                db()->prepare('INSERT INTO users (name,email,password,role_id,status,must_change_password) VALUES (?,?,?,(SELECT id FROM roles WHERE name=?),?,1)')
                    ->execute([$d['name'], $d['email'], password_hash($pass, PASSWORD_DEFAULT), $d['role'], $d['status']]);
                $newId = (int)db()->lastInsertId();
                $this->syncChannels($newId, $d['role']);
                return $newId;
            });
            AuditService::log('user.create', 'user', $id, "{$d['email']} ({$d['role']})");
            flash('success', 'User created. They must choose a new password at first sign-in.');
        } catch (\PDOException $e) {
            flash('danger', $e->getCode() == 23000 ? 'That email is already in use.' : 'Database error.');
        }
        redirect('/agents');
    }

    public function update(): void
    {
        $id = (int)input('id');
        $d = $this->payload();
        if (!$d) redirect('/agents');
        $target = $this->target($id);
        $me = auth_user();
        if ($this->isProtectedAccount($target)) {
            flash('danger', 'This Super Admin account is protected and cannot be edited.');
            redirect('/agents');
        }
        $self = $id === $me['id'];

        if ($self) {
            // Your own role/status cannot be changed here (use My profile for the password).
            $d['role'] = $target['role']; $d['status'] = 'active';
        } else {
            if (!Permissions::canManageRole($me['role'], $target['role']) || !Permissions::canManageRole($me['role'], $d['role'])) {
                flash('danger', 'You are not allowed to manage that user or role.'); redirect('/agents');
            }
            if ($target['role'] === 'super_admin' && ($d['role'] !== 'super_admin' || $d['status'] !== 'active') && $this->otherActiveSupers($id) < 1) {
                flash('danger', 'There must always be at least one active Super Admin.'); redirect('/agents');
            }
        }

        $pass = (string)input('password');
        // Agent passwords are never typed in the Edit form: use Passwords → Reset password (random, shown once, forced change).
        if (!$self && $pass !== '' && $target['role'] === 'agent') { flash('danger', 'Agent passwords cannot be typed here. Use Agents & Teams → Passwords → Reset password.'); redirect('/agents'); }
        if (!$self && $pass !== '' && ($err = password_problem($pass, $d['email']))) { flash('danger', $err); redirect('/agents'); }
        try {
            db_transaction(function () use ($d, $id, $self, $pass) {
                db()->prepare('UPDATE users SET name=?,email=?,role_id=(SELECT id FROM roles WHERE name=?),status=? WHERE id=?')->execute([$d['name'], $d['email'], $d['role'], $d['status'], $id]);
                if (!$self && $pass !== '') {
                    db()->prepare('UPDATE users SET password=?, must_change_password=1 WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
                    if ($this->resetColumnsExist()) db()->prepare('UPDATE users SET password_reset_at=?, password_reset_by=? WHERE id=?')->execute([date('Y-m-d H:i:s'), auth_user()['id'], $id]);
                }
                if ($d['status'] !== 'active') db()->prepare("UPDATE users SET presence='offline' WHERE id=?")->execute([$id]);
                $this->syncChannels($id, $d['role']);
            });
            AuditService::log('user.update', 'user', $id, "{$d['email']} ({$d['role']}, {$d['status']})" . (!$self && $pass !== '' ? ', password reset' : '')
                . ($target['role'] !== $d['role'] ? ", role {$target['role']}→{$d['role']}" : ''));
            flash('success', 'User updated.');
        } catch (\PDOException $e) {
            flash('danger', $e->getCode() == 23000 ? 'That email is already in use.' : 'Database error.');
        }
        redirect('/agents');
    }

    /** One-click activate / deactivate. Deactivated users are signed out on their next request. */
    public function toggle(): void
    {
        $id = (int)input('id');
        $target = $this->target($id);
        $me = auth_user();
        if ($this->isProtectedAccount($target)) {
            flash('danger', 'This Super Admin account is protected and cannot be deactivated.');
            redirect('/agents');
        }
        if ($id === $me['id']) { flash('danger', 'You cannot deactivate your own account.'); redirect('/agents'); }
        if (!Permissions::canManageRole($me['role'], $target['role'])) abort(403);
        $new = $target['status'] === 'active' ? 'disabled' : 'active';
        if ($new === 'disabled' && $target['role'] === 'super_admin' && $this->otherActiveSupers($id) < 1) {
            flash('danger', 'There must always be at least one active Super Admin.'); redirect('/agents');
        }
        db()->prepare("UPDATE users SET status=?, presence=IF(?='disabled','offline',presence) WHERE id=?")->execute([$new, $new, $id]);
        AuditService::log($new === 'active' ? 'user.activate' : 'user.deactivate', 'user', $id, $target['email']);
        flash('success', $new === 'active' ? 'User activated.' : 'User deactivated and signed out.');
        redirect('/agents');
    }

    public function delete(): void
    {
        $id = (int)input('id');
        $target = $this->target($id);
        $me = auth_user();
        if ($this->isProtectedAccount($target)) {
            flash('danger', 'This Super Admin account is protected and cannot be deleted.');
            redirect('/agents');
        }
        if ($id === $me['id']) { flash('danger', 'You cannot delete your own account.'); redirect('/agents'); }
        if (!Permissions::canManageRole($me['role'], $target['role'])) abort(403);
        if ($target['role'] === 'super_admin' && $this->otherActiveSupers($id) < 1) {
            flash('danger', 'There must always be at least one active Super Admin.'); redirect('/agents');
        }
        // conversations.assigned_agent_id is ON DELETE SET NULL, so chats simply become unassigned.
        db()->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
        AuditService::log('user.delete', 'user', $id, $target['email']);
        flash('success', 'User deleted. Their conversations are now unassigned.');
        redirect('/agents');
    }

    // ---- roles & permissions (Super Admin) ----------------------------------------
    public function rolesSave(): void
    {
        Permissions::save((array)($_POST['perm'] ?? []));
        AuditService::log('permissions.update', 'role', null, 'role permission matrix saved');
        flash('success', 'Permissions saved. They apply immediately.');
        redirect('/agents?tab=roles');
    }

    public function rolesReset(): void
    {
        Permissions::reset();
        AuditService::log('permissions.reset', 'role', null, 'restored defaults');
        flash('success', 'Permissions restored to defaults.');
        redirect('/agents?tab=roles');
    }

    // ---- teams -----------------------------------------------------------------
    public function teamStore(): void
    {
        $name = trim((string)input('name'));
        if ($name === '') { flash('danger', 'Team name is required.'); redirect('/agents?tab=teams'); }
        try {
            db()->prepare('INSERT INTO teams (name,description) VALUES (?,?)')->execute([$name, trim((string)input('description')) ?: null]);
            $id = (int)db()->lastInsertId();
            $this->syncMembers($id);
            AuditService::log('team.create', 'team', $id, $name);
            flash('success', 'Team created.');
        } catch (\PDOException $e) {
            flash('danger', $e->getCode() == 23000 ? 'A team with that name already exists.' : 'Database error.');
        }
        redirect('/agents?tab=teams');
    }

    public function teamUpdate(): void
    {
        $id = (int)input('id');
        $name = trim((string)input('name'));
        if ($name === '') { flash('danger', 'Team name is required.'); redirect('/agents?tab=teams'); }
        try {
            db()->prepare('UPDATE teams SET name=?, description=? WHERE id=?')->execute([$name, trim((string)input('description')) ?: null, $id]);
            $this->syncMembers($id);
            AuditService::log('team.update', 'team', $id, $name);
            flash('success', 'Team updated.');
        } catch (\PDOException $e) {
            flash('danger', $e->getCode() == 23000 ? 'A team with that name already exists.' : 'Database error.');
        }
        redirect('/agents?tab=teams');
    }

    public function teamDelete(): void
    {
        $id = (int)input('id');
        db()->prepare('DELETE FROM teams WHERE id=?')->execute([$id]); // conversations.team_id → NULL
        AuditService::log('team.delete', 'team', $id);
        flash('success', 'Team deleted.');
        redirect('/agents?tab=teams');
    }

    // ---- helpers ---------------------------------------------------------------
    private function target(int $id): array
    {
        $st = db()->prepare('SELECT u.id,u.email,r.name AS role,u.status FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
        $st->execute([$id]);
        return $st->fetch() ?: abort(404);
    }

    private function otherActiveSupers(int $exceptId): int
    {
        $st = db()->prepare("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='super_admin' AND u.status='active' AND u.id<>?");
        $st->execute([$exceptId]);
        return (int)$st->fetchColumn();
    }

    private function isProtectedAccount(array $target): bool
    {
        return strcasecmp(trim($target['email']), self::PROTECTED_SUPER_ADMIN_EMAIL) === 0;
    }

    private function payload(): ?array
    {
        $role = (string)input('role');
        $d = [
            'name' => trim((string)input('name')),
            'email' => strtolower(trim((string)input('email'))),
            'role' => array_key_exists($role, Permissions::ROLES) ? $role : 'agent',
            'status' => input('status') === 'disabled' ? 'disabled' : 'active',
        ];
        if ($d['name'] === '' || !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'A name and a valid email are required.');
            return null;
        }
        return $d;
    }

    /** Number access only matters for Managers and Agents; Admins and Super Admins already see every number. */
    private function syncChannels(int $userId, string $role): void
    {
        $pdo = db();
        $pdo->prepare('DELETE FROM agent_channels WHERE user_id=?')->execute([$userId]);
        if (!in_array($role, ['manager', 'agent'], true)) return;
        $ids = array_unique(array_map('intval', (array)($_POST['channels'] ?? [])));
        $ins = $pdo->prepare('INSERT IGNORE INTO agent_channels (user_id,channel_id) SELECT ?, id FROM whatsapp_channels WHERE id=?');
        foreach ($ids as $cid) $ins->execute([$userId, $cid]);
    }

    private function syncMembers(int $teamId): void
    {
        $ids = array_unique(array_map('intval', (array)($_POST['members'] ?? [])));
        $pdo = db();
        $pdo->prepare('DELETE FROM team_members WHERE team_id=?')->execute([$teamId]);
        $ins = $pdo->prepare('INSERT IGNORE INTO team_members (team_id,user_id) SELECT ?, id FROM users WHERE id=?');
        foreach ($ids as $uid) $ins->execute([$teamId, $uid]);
    }
}
