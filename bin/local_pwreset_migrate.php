<?php
/**
 * LOCAL ONLY - dedicated runner for exactly ONE migration:  038_password_reset_tracking.php
 * (adds users.password_reset_at / users.password_reset_by; no password, hash or flag is read-modified or written).
 * It never uses database/migrate.php and never touches any other pending migration.
 *
 *   php bin/local_pwreset_migrate.php                     CHECK (default, read-only): what is applied, what would run, fingerprints
 *   php bin/local_pwreset_migrate.php --verify            VERIFY (read-only): schema check of the finished state + untouched-data fingerprints
 *   php bin/local_pwreset_migrate.php --apply --confirm-db=<database name> --backup-file=<path to the .sql dump>
 *                                                          APPLY: only with a fresh backup file and the database name typed again
 *
 * Safety: same rules as bin/local_handover_migrate.php - local host only, not production, APPLY needs --confirm-db equal to the configured database
 * and a fresh (< 24 h), complete, non-trivial dump OUTSIDE the repository; one run at a time (advisory lock); the migration record is written only
 * AFTER the schema was verified; the users fingerprint (id, name, email, PASSWORD HASH, role, status, must_change_password, password_changed_at,
 * hashed in memory, never printed) plus the team / role / settings / AI agent / channel fingerprints are compared before and after and any difference
 * is reported. Nothing is printed except host, port, database name and counts/fingerprints. It does not write to audit_logs.
 * Rollback: database/rollback/038_password_reset_tracking_down.sql (docs/AGENT_PASSWORD_MANAGEMENT.md).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

const MIGRATION = '038_password_reset_tracking.php';

$args = $argv; array_shift($args);
$opt = function (string $name) use ($args): ?string { foreach ($args as $a) if (str_starts_with($a, "--$name=")) return substr($a, strlen($name) + 3); return null; };
$apply = in_array('--apply', $args, true); $verifyOnly = in_array('--verify', $args, true);
$cfg = require __DIR__ . '/../config/database.php';
$root = realpath(__DIR__ . '/..');
$out = fn(string $s = '') => fwrite(STDOUT, $s . "\n");
$stop = function (string $s): never { fwrite(STDERR, "STOP: $s\n"); exit(1); };

if (!in_array(strtolower((string)$cfg['host']), ['127.0.0.1', 'localhost', '::1'], true)) $stop('DB_HOST is not this machine. This runner is local-only.');
if (in_array(strtolower((string)env('APP_ENV', '')), ['production', 'prod', 'live'], true)) $stop('APP_ENV says production.');
if ($apply && $verifyOnly) $stop('use --apply or --verify, not both.');
$out('Database: ' . $cfg['name'] . ' on ' . $cfg['host'] . ':' . $cfg['port'] . ' (local)   mode: ' . ($apply ? 'APPLY' : ($verifyOnly ? 'VERIFY (read-only)' : 'CHECK (read-only)')));
try { $pdo = db(); } catch (\Throwable $e) { $stop('cannot connect to the local database: ' . redact_secrets($e->getMessage())); }
$one = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$all = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); })();
try { $pdo->query('SELECT 1 FROM migrations LIMIT 1'); } catch (\Throwable $e) { $stop('the `migrations` table does not exist: this is not an initialised database.'); }
$recorded = fn(): bool => (bool)$one('SELECT COUNT(*) FROM migrations WHERE name=?', [MIGRATION]);

$verify = function () use ($one, $all): array {
    $p = [];
    $cols = array_column($all("SELECT COLUMN_NAME c, IS_NULLABLE n, DATA_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by')"), null, 'c');
    foreach (['password_reset_at' => 'datetime', 'password_reset_by' => 'int'] as $c => $type) {
        if (!isset($cols[$c])) { $p[] = "users.$c is missing"; continue; }
        if ($cols[$c]['t'] !== $type) $p[] = "users.$c is not $type";
        if ($cols[$c]['n'] !== 'YES') $p[] = "users.$c is not nullable";
    }
    $fk = $one("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_users_pwreset_by' AND REFERENCED_TABLE_NAME='users' AND DELETE_RULE='SET NULL'");
    if (!$fk) $p[] = 'foreign key fk_users_pwreset_by -> users(id) ON DELETE SET NULL is missing';
    if ($cols && (int)$one('SELECT COUNT(*) FROM users WHERE password_reset_at IS NOT NULL OR password_reset_by IS NOT NULL') !== 0 && !$GLOBALS['allowResetRows']) $p[] = 'some accounts already carry a reset record (expected none right after the migration)';
    return $p;
};
$GLOBALS['allowResetRows'] = true;   // VERIFY after real use is fine; only the immediate post-APPLY check below insists on zero reset rows

$fp = function () use ($all, $one): array {
    $h = fn(string $sql) => md5(json_encode($all($sql)));
    $real = $one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='password_changed_at'") ? ',password_changed_at' : '';
    return [
        'users (all)' => $one('SELECT COUNT(*) FROM users') . ' rows, ' . $h("SELECT id,name,email,password,role_id,status,must_change_password$real FROM users ORDER BY id"),
        'users 25/26/27' => $one('SELECT COUNT(*) FROM users WHERE id IN (25,26,27)') . ' rows, ' . $h("SELECT id,email,password,role_id,status,must_change_password$real,last_login FROM users WHERE id IN (25,26,27) ORDER BY id"),
        'teams' => $one('SELECT COUNT(*) FROM teams') . ' rows, ' . $h('SELECT * FROM teams ORDER BY id'),
        'team_members' => $one('SELECT COUNT(*) FROM team_members') . ' rows, ' . $h('SELECT * FROM team_members ORDER BY team_id,user_id'),
        'role_permissions' => $one('SELECT COUNT(*) FROM role_permissions') . ' rows, ' . $h('SELECT * FROM role_permissions ORDER BY role_id,permission_id'),
        'agent_channels' => $one('SELECT COUNT(*) FROM agent_channels') . ' rows, ' . $h('SELECT * FROM agent_channels ORDER BY user_id,channel_id'),
        'settings' => $one('SELECT COUNT(*) FROM settings') . ' rows, ' . $h('SELECT skey,svalue FROM settings ORDER BY skey'),
        'ai_agents' => $one('SELECT COUNT(*) FROM ai_agents') . ' rows, ' . $h('SELECT id,slug,name,role,model,platform,workflow_url,callback_url,status,sort FROM ai_agents ORDER BY id'),
        'whatsapp_channels' => $one('SELECT COUNT(*) FROM whatsapp_channels') . ' rows, ' . $h('SELECT id,channel_name,phone_number_id,is_active,automation_mode FROM whatsapp_channels ORDER BY id'),
    ];
};

$file = $root . '/database/migrations/' . MIGRATION;
if (!is_file($file)) $stop('migration file ' . MIGRATION . ' is missing from the repository.');
$rec = $recorded(); $problems = $verify();
$out("\nState:\n  " . sprintf('%-34s recorded: %-3s schema: %s', MIGRATION, $rec ? 'yes' : 'no', $problems ? 'incomplete (' . count($problems) . ' missing)' : 'complete'));
$other = array_diff(array_map('basename', glob($root . '/database/migrations/*.{sql,php}', GLOB_BRACE) ?: []), $pdo->query('SELECT name FROM migrations')->fetchAll(\PDO::FETCH_COLUMN), [MIGRATION]);
sort($other);
$out('  other pending migrations (NOT touched by this runner): ' . ($other ? implode(', ', array_map(fn($f) => substr($f, 0, 3), $other)) : 'none'));
if ($rec && $problems) $stop(MIGRATION . ' is recorded as applied but its schema is incomplete: ' . implode('; ', $problems));

if ($verifyOnly) {
    $out("\nVerify " . MIGRATION . ': ' . ($problems ? 'FAIL' : 'ok')); foreach ($problems as $x) $out("  - $x"); if (!$rec) $out('  - not recorded in migrations');
    $out("\nUntouched-data fingerprints (compare with the CHECK run taken before APPLY):"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    exit($problems || !$rec ? 1 : 0);
}
if (!$apply) {
    $out("\nWould run: " . ($rec ? 'nothing (already applied)' : MIGRATION));
    $out("\nUntouched-data fingerprints (before):"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    $out("\nCHECK only. Nothing was changed. APPLY needs: --apply --confirm-db=" . $cfg['name'] . ' --backup-file=<path>');
    exit(0);
}

if ((string)$opt('confirm-db') !== (string)$cfg['name']) $stop('--confirm-db must equal the configured database name (' . $cfg['name'] . ').');
$bf = (string)$opt('backup-file');
if ($bf === '' || !is_file($bf)) $stop('--backup-file must point to an existing dump file.');
$realBf = str_replace('\\', '/', (string)realpath($bf)); $repo = str_replace('\\', '/', (string)$root);
if (str_starts_with(strtolower($realBf), strtolower($repo . '/'))) $stop('the backup file must be OUTSIDE the repository.');
if (filesize($bf) < 20000) $stop('the backup file is too small to be a dump.');
if (time() - filemtime($bf) > 86400) $stop('the backup file is older than 24 hours: take a fresh one.');
if (!str_contains((string)file_get_contents($bf, false, null, max(0, filesize($bf) - 300)), 'Dump completed')) $stop('the backup file does not end with "Dump completed" (incomplete dump).');
$out('Backup file accepted: ' . basename($bf) . ' (' . number_format(filesize($bf)) . ' bytes, ' . date('Y-m-d H:i', filemtime($bf)) . ')');
if (!(int)$one("SELECT GET_LOCK('password_reset_local_migrate', 0)")) $stop('another run holds the migration lock.');

$before = $fp(); $ran = [];
try {
    if ($recorded()) { $out("\nskip    " . MIGRATION . ' (already recorded; schema verified)'); }
    else {
        $out("\nrunning " . MIGRATION . ' ...');
        (require $file)($pdo);                                  // additive + idempotent; DDL is auto-committed by MariaDB
        $GLOBALS['allowResetRows'] = false;
        $p = $verify();
        if ($p) throw new \RuntimeException(MIGRATION . ' ran but the schema is not as expected: ' . implode('; ', $p));
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([MIGRATION]);
        $pdo->commit();
        $ran[] = MIGRATION; $out('applied ' . MIGRATION . ' (schema verified, then recorded)');
    }
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->query("SELECT RELEASE_LOCK('password_reset_local_migrate')");
    fwrite(STDERR, "\nFAILED: " . redact_secrets($e->getMessage()) . "\nStopped immediately; the migration was NOT recorded. See docs/AGENT_PASSWORD_MANAGEMENT.md (rollback).\n");
    exit(1);
}
$pdo->query("SELECT RELEASE_LOCK('password_reset_local_migrate')");
$after = $fp(); $diff = array_keys(array_filter($after, fn($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
$out("\nUntouched-data check: " . ($diff ? 'DIFFERENCE in ' . implode(', ', $diff) . ' - investigate before continuing' : 'every account (incl. users 25/26/27 password hashes and flags), teams, roles, settings, AI agents and channels are identical to before'));
$out('Done. Applied in this run: ' . ($ran ? implode(', ', $ran) : 'nothing') . '. Next: php bin/local_pwreset_migrate.php --verify');
exit($diff ? 2 : 0);
