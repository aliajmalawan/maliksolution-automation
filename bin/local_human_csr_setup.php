<?php
/**
 * LOCAL DEVELOPMENT ONLY - sets up the "Customer Support - Human CSR" team and its three Human CSR accounts.
 *
 *   php bin/local_human_csr_setup.php            report only (read-only): what exists, what is missing, local channels
 *   php bin/local_human_csr_setup.php --apply    create what is missing (never changes anything that already exists)
 *   --link-existing                              (with --apply) also put EXISTING accounts of this list into the team, after you approved it
 *
 * Inputs (never stored in code, SQL, Git or docs): per member, the e-mail and a temporary password.
 *   environment:  CSR_HIRA_EMAIL / CSR_HIRA_PASSWORD, CSR_AMINA_EMAIL / CSR_AMINA_PASSWORD, CSR_HAMMAD_EMAIL / CSR_HAMMAD_PASSWORD
 *   or, when run in a terminal, typed in at the prompt (a typed password is visible on screen: prefer the environment variables).
 * Passwords are never printed or logged.
 *
 * Guarantees: refuses to run unless the database is on this machine and APP_ENV is not production; creates the team only if the name is
 * absent; creates a user only if the e-mail is absent (role Agent, active, must change the password at first sign-in); never resets a password,
 * never edits an existing user, role or permission; grants NO number access (agent_channels is not touched); does not touch settings
 * (choose the preferred agent on the /handover screen), AI agents, channels, webhooks or n8n.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

use App\Models\Permissions;

const TEAM = 'Customer Support - Human CSR';
const MEMBERS = ['HIRA' => 'Hira Anwar', 'AMINA' => 'Amina Sajjad', 'HAMMAD' => 'Hammad Alam'];

$apply = in_array('--apply', $argv, true);
$linkExisting = in_array('--link-existing', $argv, true);
$cfg = require __DIR__ . '/../config/database.php';
$out = fn(string $s) => fwrite(STDOUT, $s . "\n");
$stop = function (string $s): never { fwrite(STDERR, "STOP: $s\n"); exit(1); };

// ---- safety: local database only
if (!in_array(strtolower((string)$cfg['host']), ['127.0.0.1', 'localhost', '::1'], true)) $stop('DB_HOST is not this machine (' . $cfg['host'] . '). This script is local-only.');
if (in_array(strtolower((string)env('APP_ENV', '')), ['production', 'prod', 'live'], true)) $stop('APP_ENV says production.');
$out('Database: ' . $cfg['name'] . ' on ' . $cfg['host'] . ':' . $cfg['port'] . ' (local)  mode: ' . ($apply ? 'APPLY' : 'REPORT ONLY'));

$pdo = db();
foreach (['users', 'roles', 'teams', 'team_members', 'agent_channels', 'whatsapp_channels'] as $t) {
    try { $pdo->query("SELECT 1 FROM `$t` LIMIT 1"); } catch (\Throwable $e) { $stop("table $t is missing - run php database/migrate.php on the LOCAL database first."); }
}

// ---- the existing Agent role must already carry conversations.reply (never changed here)
$roleId = $pdo->query("SELECT id FROM roles WHERE name='agent'")->fetchColumn();
if (!$roleId) $stop('the Agent role does not exist.');
if (!Permissions::can('agent', 'conversations.reply')) $stop('the Agent role does not hold conversations.reply on this database. Fix it on the Roles tab first; this script will not change roles or permissions.');
$out('Agent role: present, holds conversations.reply (unchanged).');

// ---- inputs
$ask = function (string $label, string $env): string {
    $v = trim((string)(getenv($env) ?: ''));
    if ($v !== '' || !function_exists('stream_isatty') || !stream_isatty(STDIN)) return $v;
    fwrite(STDOUT, "$label: "); return trim((string)fgets(STDIN));
};
$people = [];
foreach (MEMBERS as $k => $name) {
    $email = strtolower($ask("$name - e-mail", "CSR_{$k}_EMAIL"));
    $people[$k] = ['name' => $name, 'email' => $email, 'password' => null];
}

// ---- current state (read only)
$team = $pdo->prepare('SELECT id FROM teams WHERE name=?'); $team->execute([TEAM]); $teamId = (int)$team->fetchColumn();
$out("\nTeam \"" . TEAM . '": ' . ($teamId ? "exists (id $teamId)" : 'not created yet'));
$find = $pdo->prepare('SELECT u.id, u.name, u.status, r.name AS role, u.must_change_password FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=?');
$inTeam = $pdo->prepare('SELECT 1 FROM team_members WHERE team_id=? AND user_id=?');
$byName = $pdo->prepare('SELECT id, email, status FROM users WHERE LOWER(name)=LOWER(?)');
$plan = [];
foreach ($people as $k => $p) {
    $out("\n{$p['name']}");
    if ($p['email'] === '') { $out('  e-mail: MISSING (set CSR_' . $k . '_EMAIL)'); $plan[$k] = 'missing-email'; continue; }
    if (!filter_var($p['email'], FILTER_VALIDATE_EMAIL)) { $out('  e-mail: INVALID'); $plan[$k] = 'bad-email'; continue; }
    $find->execute([$p['email']]); $u = $find->fetch();
    if ($u) {
        $linked = $teamId && ($inTeam->execute([$teamId, $u['id']]) && $inTeam->fetchColumn());
        $out("  account EXISTS (id {$u['id']}, role {$u['role']}, {$u['status']}, must change password: " . ($u['must_change_password'] ? 'yes' : 'no') . ', in team: ' . ($linked ? 'yes' : 'no') . ') - not modified');
        $plan[$k] = $linked ? 'exists-linked' : 'exists-unlinked';
        continue;
    }
    $byName->execute([$p['name']]);
    foreach ($byName->fetchAll() as $o) $out("  note: another account with this NAME exists (id {$o['id']}, {$o['email']}, {$o['status']}) - not touched");
    $out('  account: will be created (Agent, active, must change password)');
    $plan[$k] = 'create';
}

$out("\nLocal WhatsApp numbers (no access is granted by this script):");
foreach ($pdo->query('SELECT id, channel_name AS name, display_phone_number AS display_phone, is_active FROM whatsapp_channels ORDER BY id') as $c) $out(sprintf('  id %-4d %-28s %-18s %s', $c['id'], $c['name'], $c['display_phone'], $c['is_active'] ? 'active' : 'inactive'));

if (!$apply) { $out("\nReport only. Nothing was changed. Re-run with --apply to create what is missing."); exit(0); }

// ---- apply
foreach ($people as $k => $p) {
    if ($plan[$k] !== 'create') continue;
    $pw = $ask("{$p['name']} - temporary password", "CSR_{$k}_PASSWORD");
    if ($err = password_problem($pw, $p['email'])) $stop("{$p['name']}: " . ($pw === '' ? 'no temporary password supplied (set CSR_' . $k . '_PASSWORD)' : $err));
    $people[$k]['password'] = $pw;
}
foreach ($plan as $k => $v) if (in_array($v, ['missing-email', 'bad-email'], true)) $stop("{$people[$k]['name']}: a valid e-mail is required. Nothing was changed.");

db_transaction(function () use ($pdo, &$teamId, $people, $plan, $roleId, $linkExisting, $out) {
    if (!$teamId) {
        $pdo->prepare('INSERT INTO teams (name, description) VALUES (?, ?)')->execute([TEAM, 'Human customer support agents (local setup)']);
        $teamId = (int)$pdo->lastInsertId(); $out("\nTeam created (id $teamId).");
    }
    $link = $pdo->prepare('INSERT IGNORE INTO team_members (team_id, user_id) VALUES (?, ?)');
    foreach ($people as $k => $p) {
        if ($plan[$k] === 'create') {
            $pdo->prepare('INSERT INTO users (name,email,password,role_id,status,must_change_password) VALUES (?,?,?,?,?,1)')
                ->execute([$p['name'], $p['email'], password_hash($p['password'], PASSWORD_DEFAULT), $roleId, 'active']);
            $id = (int)$pdo->lastInsertId(); $link->execute([$teamId, $id]);
            try {   // like AuditService: auditing must never break the action (a damaged audit table only produces a warning)
                $pdo->prepare('INSERT INTO audit_logs (user_id,user_name,action,entity_type,entity_id,details,ip_address) VALUES (NULL,?,?,?,?,?,NULL)')
                    ->execute(['local setup script', 'user.create', 'user', $id, $p['email'] . ' (agent) via bin/local_human_csr_setup.php']);
            } catch (\Throwable $e) { $out('  warning: audit log entry not written (audit_logs table is not usable in this database).'); }
            $out("  created {$p['name']} (id $id), added to the team.");
        } elseif ($plan[$k] === 'exists-unlinked') {
            if ($linkExisting) {
                $u = $pdo->prepare('SELECT id FROM users WHERE email=?'); $u->execute([$p['email']]); $link->execute([$teamId, (int)$u->fetchColumn()]);
                $out("  {$p['name']}: existing account added to the team (nothing else changed).");
            } else $out("  {$p['name']}: existing account NOT added to the team - approve, then re-run with --link-existing.");
        } else $out("  {$p['name']}: already complete, unchanged.");
    }
});
$out("\nDone. Next: sign in as an Admin, open /handover and choose Hira Anwar as the preferred Human CSR agent. Number access is still to be granted by you (Agents & Teams, Edit user).");
