<?php
/**
 * PRODUCTION - creates the "Customer Support - Human CSR" team and its three Human CSR accounts. Run ON THE SERVER from the application root:
 *
 *   /usr/local/bin/ea-php83 bin/prod_human_csr_setup.php \
 *       --hira-email=<e-mail> --amina-email=<e-mail> --hammad-email=<e-mail>                       CHECK (default, read-only)
 *   ... same options plus  --apply --confirm-production=maliksol_wainbox --backup-file=/absolute/path/fresh.sql      APPLY
 *
 * What APPLY does (one transaction, all or nothing): inserts the team (only if the name is absent), inserts three users (role Agent, active,
 * must_change_password=1) and links them to the team. NOTHING else: no number/channel access (agent_channels untouched), no settings (so no
 * "preferred agent"), no AI agent, channel, webhook, n8n, role or permission change, no existing user is read for change or modified.
 *
 * Passwords: each account gets a random password that is generated here, hashed and thrown away: nobody knows it and it is never printed or stored in
 * readable form. To hand a person a usable temporary password, an administrator uses  Agents & Teams -> Passwords -> Reset password  (migration 038 must
 * be applied first: this script refuses to run without it). That page shows the temporary password once and forces a change at the first sign-in.
 *
 * Guards (all must pass, otherwise STOP with exit 1 and nothing is changed): CLI only; configured AND connected database are exactly maliksol_wainbox;
 * migration 038 is applied (reset columns exist); APPLY needs --confirm-production=maliksol_wainbox and a fresh (< 24 h), complete, non-trivial dump
 * OUTSIDE the application folder that mentions the database and CREATE TABLE `users`; the Agent role exists and holds conversations.reply; none of the three
 * e-mails exists yet (if one does, nothing is created - decide by hand); one run at a time (advisory lock).
 * Before/after fingerprints of every pre-existing user (incl. password hashes), settings, channels, AI agents, role permissions and agent_channels are
 * compared; any difference ends with exit 2. No credentials, hashes or tokens are printed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

use App\Models\Permissions;

const PROD_DB = 'maliksol_wainbox';
const TEAM = 'Customer Support - Human CSR';
const MEMBERS = ['hira' => 'Hira Anwar', 'amina' => 'Amina Sajjad', 'hammad' => 'Hammad Alam'];

$args = $argv; array_shift($args);
$opt = function (string $name) use ($args): ?string { foreach ($args as $a) if (str_starts_with($a, "--$name=")) return substr($a, strlen($name) + 3); return null; };
$apply = in_array('--apply', $args, true);
$cfg = require __DIR__ . '/../config/database.php';
$root = realpath(__DIR__ . '/..');
$out = fn(string $s = '') => fwrite(STDOUT, $s . "\n");
$stop = function (string $s): never { fwrite(STDERR, "STOP: $s\n"); exit(1); };

if ((string)$cfg['name'] !== PROD_DB) $stop('the configured database name is not exactly ' . PROD_DB . '.');
try { $pdo = db(); } catch (\Throwable $e) { $stop('cannot connect to the database: ' . redact_secrets($e->getMessage())); }
$one = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$all = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); })();
if ((string)$one('SELECT DATABASE()') !== PROD_DB) $stop('the connected database is not exactly ' . PROD_DB . '.');
$out('Database: ' . PROD_DB . ' (identity confirmed by SELECT DATABASE())   mode: ' . ($apply ? 'APPLY' : 'CHECK (read-only)'));
foreach (['users', 'roles', 'teams', 'team_members', 'migrations', 'agent_channels', 'settings', 'whatsapp_channels', 'ai_agents', 'role_permissions'] as $t) {
    try { $pdo->query("SELECT 1 FROM `$t` LIMIT 1"); } catch (\Throwable $e) { $stop("table $t is missing: unexpected production state."); }
}

// ---- prerequisites
$resetCols = (int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by')");
if ($resetCols !== 2 || !(int)$one("SELECT COUNT(*) FROM migrations WHERE name='038_password_reset_tracking.php'")) $stop('migration 038 (Password Management) is not applied. Deploy and apply it first: without it nobody can be given a temporary password.');
$out('Migration 038: applied (the Passwords tab can issue temporary passwords).');
$roleId = (int)$one("SELECT id FROM roles WHERE name='agent'");
if (!$roleId) $stop('the Agent role does not exist.');
if (!Permissions::can('agent', 'conversations.reply')) $stop('the Agent role does not hold conversations.reply on this database; this script never changes roles or permissions.');
$out('Agent role: present, holds conversations.reply (unchanged).');

// ---- inputs: e-mails are given explicitly, never guessed
$people = [];
foreach (MEMBERS as $k => $name) {
    $email = strtolower(trim((string)$opt("$k-email")));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $stop("--$k-email=<valid e-mail> is required for $name.");
    $people[$k] = ['name' => $name, 'email' => $email];
}
if (count(array_unique(array_column($people, 'email'))) !== count($people)) $stop('the three e-mail addresses must be different.');

// ---- current state (read-only)
$teamId = (int)$one('SELECT id FROM teams WHERE name=?', [TEAM]);
$out("\nTeam \"" . TEAM . '": ' . ($teamId ? "exists (id $teamId, " . $one('SELECT COUNT(*) FROM team_members WHERE team_id=?', [$teamId]) . ' members) - will be reused' : 'not created yet - will be created'));
$exists = [];
foreach ($people as $k => $p) {
    $u = $all('SELECT u.id, u.status, r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=?', [$p['email']])[0] ?? null;
    $same = $all('SELECT id FROM users WHERE LOWER(name)=LOWER(?)', [$p['name']]);
    $out("\n{$p['name']}  <{$p['email']}>");
    if ($u) { $exists[$k] = $u; $out("  account ALREADY EXISTS (id {$u['id']}, role {$u['role']}, {$u['status']}) - will NOT be touched"); }
    else $out('  will be created: role Agent, active, must change password, random unknown password (issue one with Passwords -> Reset password)');
    foreach ($same as $o) $out("  note: an account with this NAME exists (id {$o['id']}) - not touched");
}
$out("\nExisting numbers/channels (no access is granted by this script):");
foreach ($all('SELECT id, channel_name, is_active FROM whatsapp_channels ORDER BY id') as $c) $out(sprintf('  id %-4d %-30s %s', $c['id'], $c['channel_name'], $c['is_active'] ? 'active' : 'inactive'));

$newEmails = array_column($people, 'email');
$fp = function () use ($all, $one, $newEmails): array {
    $h = fn(string $sql, array $a = []) => md5(json_encode($all($sql, $a)));
    $ph = implode(',', array_fill(0, count($newEmails), '?'));
    $cols = $one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='password_changed_at'") ? ',password_changed_at' : '';
    return [
        'existing users' => $one("SELECT COUNT(*) FROM users WHERE email NOT IN ($ph)", $newEmails) . ' rows, ' . $h("SELECT id,name,email,password,role_id,status,must_change_password$cols FROM users WHERE email NOT IN ($ph) ORDER BY id", $newEmails),
        'existing teams' => $h('SELECT id,name,description FROM teams WHERE name<>? ORDER BY id', [TEAM]),
        'agent_channels' => $one('SELECT COUNT(*) FROM agent_channels') . ' rows, ' . $h('SELECT * FROM agent_channels ORDER BY user_id,channel_id'),
        'role_permissions' => $one('SELECT COUNT(*) FROM role_permissions') . ' rows, ' . $h('SELECT * FROM role_permissions ORDER BY role_id,permission_id'),
        'settings' => $one('SELECT COUNT(*) FROM settings') . ' rows, ' . $h('SELECT skey,svalue FROM settings ORDER BY skey'),
        'ai_agents' => $one('SELECT COUNT(*) FROM ai_agents') . ' rows, ' . $h('SELECT id,slug,name,role,model,platform,workflow_url,callback_url,status,sort FROM ai_agents ORDER BY id'),
        'whatsapp_channels' => $one('SELECT COUNT(*) FROM whatsapp_channels') . ' rows, ' . $h('SELECT id,channel_name,phone_number_id,is_active,automation_mode FROM whatsapp_channels ORDER BY id'),
    ];
};
if (!$apply) {
    $out("\nFingerprints (before):"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    $out("\nCHECK only. Nothing was changed." . ($exists ? ' APPLY will refuse while any of these e-mails already exists.' : ' APPLY needs: --apply --confirm-production=' . PROD_DB . ' --backup-file=<absolute path of a fresh dump>'));
    exit(0);
}

// ---- APPLY guards
if ($exists) $stop('at least one of the accounts already exists: nothing was created. Decide by hand (this script never links or edits existing accounts).');
if ((string)$opt('confirm-production') !== PROD_DB) $stop('--confirm-production must be exactly ' . PROD_DB . '.');
$bf = (string)$opt('backup-file');
if ($bf === '' || !is_file($bf) || !is_readable($bf)) $stop('--backup-file must point to an existing, readable dump file.');
$realBf = strtolower(str_replace('\\', '/', (string)realpath($bf))); $appRoot = strtolower(str_replace('\\', '/', (string)$root));
if (str_starts_with($realBf, $appRoot . '/')) $stop('the backup file must be OUTSIDE the application folder (and the web root).');
if (filesize($bf) < 20000) $stop('the backup file is too small to be a dump.');
if (time() - filemtime($bf) > 86400) $stop('the backup file is older than 24 hours: take a fresh one.');
if (!str_contains((string)file_get_contents($bf, false, null, max(0, filesize($bf) - 300)), 'Dump completed')) $stop('the backup file does not end with "Dump completed".');
$hasDb = false; $hasUsers = false; $h = fopen($bf, 'rb');
while ($h && !feof($h) && !($hasDb && $hasUsers)) { $chunk = (string)fread($h, 1 << 20); if (str_contains($chunk, PROD_DB)) $hasDb = true; if (str_contains($chunk, 'CREATE TABLE `users`')) $hasUsers = true; }
if ($h) fclose($h);
if (!$hasDb || !$hasUsers) $stop('the backup file does not mention ' . PROD_DB . ' and CREATE TABLE `users`.');
$out("\nBackup file accepted: " . basename($bf) . ' (' . number_format(filesize($bf)) . ' bytes, ' . date('Y-m-d H:i', filemtime($bf)) . ')');
if (!(int)$one("SELECT GET_LOCK('prod_human_csr_setup', 0)")) $stop('another run holds the lock.');

$before = $fp(); $created = [];
try {
    db_transaction(function () use ($pdo, &$teamId, $people, $roleId, &$created, $out) {
        if (!$teamId) {
            $pdo->prepare('INSERT INTO teams (name, description) VALUES (?, ?)')->execute([TEAM, 'Human customer support agents']);
            $teamId = (int)$pdo->lastInsertId(); $out("Team created (id $teamId).");
        }
        $link = $pdo->prepare('INSERT IGNORE INTO team_members (team_id, user_id) VALUES (?, ?)');
        foreach ($people as $k => $p) {
            $unknown = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);          // generated, hashed, discarded: nobody knows it
            $pdo->prepare('INSERT INTO users (name,email,password,role_id,status,must_change_password) VALUES (?,?,?,?,?,1)')->execute([$p['name'], $p['email'], $unknown, $roleId, 'active']);
            $id = (int)$pdo->lastInsertId(); $link->execute([$teamId, $id]); $created[$k] = $id;
            $out("created {$p['name']} (id $id) and added to the team.");
        }
    });
} catch (\Throwable $e) {
    $pdo->query("SELECT RELEASE_LOCK('prod_human_csr_setup')");
    fwrite(STDERR, "\nFAILED: " . redact_secrets($e->getMessage()) . "\nThe transaction was rolled back: nothing was created.\n"); exit(1);
}
foreach ($created as $k => $id) {          // audit entry is best-effort (the setup must not fail because of it) and never contains a password
    try { $pdo->prepare('INSERT INTO audit_logs (user_id,user_name,action,entity_type,entity_id,details,ip_address) VALUES (NULL,?,?,?,?,?,NULL)')->execute(['production setup script', 'user.create', 'user', $id, $people[$k]['email'] . ' (agent) via bin/prod_human_csr_setup.php']); }
    catch (\Throwable $e) { $out('warning: audit log entry not written for user id ' . $id . '.'); }
}
$pdo->query("SELECT RELEASE_LOCK('prod_human_csr_setup')");
$after = $fp(); $diff = array_keys(array_filter($after, fn($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
$out("\nUntouched-data check: " . ($diff ? 'DIFFERENCE in ' . implode(', ', $diff) . ' - investigate before continuing' : 'every pre-existing user (incl. password hashes), team, number access, setting, role permission, AI agent and channel is identical to before'));
$out('Done. Next: sign in as an administrator, open Agents & Teams -> Passwords and use "Reset password" for each of the three accounts (the temporary password is shown once); then grant number access yourself if needed.');
exit($diff ? 2 : 0);
