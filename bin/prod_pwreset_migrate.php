<?php
/**
 * PRODUCTION runner for exactly ONE migration:  038_password_reset_tracking.php   (users.password_reset_at / users.password_reset_by + fk_users_pwreset_by).
 * NOT the local runner and NOT database/migrate.php. It never runs, lists as "to run" or records any other migration.
 * Run it ON THE SERVER from the application root:   /usr/local/bin/ea-php83 bin/prod_pwreset_migrate.php [options]
 *
 *   (no option)   CHECK, read-only: database identity, users table shape, whether 038 is recorded / already present, other pending migrations, user fingerprint
 *   --verify      VERIFY, read-only: 038 schema + FK + user fingerprint
 *   --apply --confirm-production=maliksol_wainbox --backup-file=/absolute/path/outside/web/root/dump.sql
 *                 APPLY: only when every guard below passes
 *
 * Guards (all must pass, otherwise STOP with exit 1 and NOTHING is changed):
 *  - CLI only; the connected database (SELECT DATABASE()) AND the configured name are exactly "maliksol_wainbox";
 *  - APPLY needs --confirm-production=maliksol_wainbox typed again and --backup-file: an existing, readable, non-empty (> 20 KB) file, younger than 24 h,
 *    OUTSIDE the application folder, ending with "Dump completed", and containing both `maliksol_wainbox` and CREATE TABLE `users`;
 *  - the `migrations` table must exist; `users` must be InnoDB with a signed `id int(11)` primary key (what the foreign key needs); if either column
 *    already exists it must already have the exact 038 shape, otherwise STOP (an unexpected schema is never "repaired" here);
 *  - one run at a time (advisory lock); the migration record is written only AFTER the new schema was verified;
 *  - only ADD COLUMN / ADD CONSTRAINT on `users` plus one INSERT into `migrations`; no UPDATE/DELETE, no password, hash, status or account is read for
 *    change; no audit_logs write; no network call; .env is only read by the application bootstrap for the DB connection and is never printed;
 *  - a fingerprint of ALL users (id, name, email, PASSWORD HASH, role, status, must_change_password, password_changed_at; hashed in memory, never printed)
 *    plus settings, whatsapp_channels, ai_agents, teams and role_permissions is compared before and after; any difference ends with exit 2.
 * DDL is auto-committed by MariaDB/MySQL and cannot be rolled back by a transaction: the migration is additive and idempotent, and the documented rollback is
 * database/rollback/038_password_reset_tracking_down.sql (run it, or restore the backup taken before APPLY).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

const MIGRATION = '038_password_reset_tracking.php';
const PROD_DB = 'maliksol_wainbox';

$args = $argv; array_shift($args);
$opt = function (string $name) use ($args): ?string { foreach ($args as $a) if (str_starts_with($a, "--$name=")) return substr($a, strlen($name) + 3); return null; };
$apply = in_array('--apply', $args, true); $verifyOnly = in_array('--verify', $args, true);
$cfg = require __DIR__ . '/../config/database.php';
$root = realpath(__DIR__ . '/..');
$out = fn(string $s = '') => fwrite(STDOUT, $s . "\n");
$stop = function (string $s): never { fwrite(STDERR, "STOP: $s\n"); exit(1); };

if ($apply && $verifyOnly) $stop('use --apply or --verify, not both.');
if ((string)$cfg['name'] !== PROD_DB) $stop('the configured database name is not exactly ' . PROD_DB . '. This runner is for that database only.');
try { $pdo = db(); } catch (\Throwable $e) { $stop('cannot connect to the database: ' . redact_secrets($e->getMessage())); }
$one = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$all = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); })();
if ((string)$one('SELECT DATABASE()') !== PROD_DB) $stop('the connected database is not exactly ' . PROD_DB . '.');
$out('Database: ' . PROD_DB . ' (identity confirmed by SELECT DATABASE())   server: ' . $one('SELECT VERSION()') . '   mode: ' . ($apply ? 'APPLY' : ($verifyOnly ? 'VERIFY (read-only)' : 'CHECK (read-only)')));
try { $pdo->query('SELECT 1 FROM migrations LIMIT 1'); } catch (\Throwable $e) { $stop('the `migrations` table does not exist: unexpected production state.'); }
$recorded = fn(): bool => (bool)$one('SELECT COUNT(*) FROM migrations WHERE name=?', [MIGRATION]);

// ---- schema inspection (read-only)
$usersEngine = (string)$one("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users'");
$idType = (string)$one("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='id'");
$colInfo = array_column($all("SELECT COLUMN_NAME c, DATA_TYPE t, IS_NULLABLE n, COLUMN_TYPE ct FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by','password_changed_at','must_change_password')"), null, 'c');
$expect = ['password_reset_at' => 'datetime', 'password_reset_by' => 'int'];
$fkOk = (bool)$one("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_users_pwreset_by' AND TABLE_NAME='users' AND REFERENCED_TABLE_NAME='users' AND DELETE_RULE='SET NULL'");
$fkAny = (bool)$one("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='users' AND CONSTRAINT_NAME='fk_users_pwreset_by'");
$problems = []; $present = 0;
foreach ($expect as $c => $type) {
    if (!isset($colInfo[$c])) { $problems[] = "users.$c is missing"; continue; }
    $present++;
    if ($colInfo[$c]['t'] !== $type) $problems[] = "users.$c has type " . $colInfo[$c]['t'] . ", expected $type";
    if ($colInfo[$c]['n'] !== 'YES') $problems[] = "users.$c is not nullable";
}
if (!$fkOk) $problems[] = 'foreign key fk_users_pwreset_by -> users(id) ON DELETE SET NULL is missing' . ($fkAny ? ' (a constraint with that name exists but has another shape)' : '');
$preconditions = [];
if ($usersEngine !== 'InnoDB') $preconditions[] = "users is not InnoDB (it is '$usersEngine')";
if (!preg_match('/^int\(\d+\)$|^int$/', $idType)) $preconditions[] = "users.id is '$idType', not a signed int(11): the foreign key would not be accepted";
foreach (['password_changed_at', 'must_change_password'] as $c) if (!isset($colInfo[$c])) $preconditions[] = "users.$c is missing: the application's password code needs it (earlier migrations are not applied)";

$fp = function () use ($all, $one): array {
    $h = fn(string $sql) => md5(json_encode($all($sql)));
    return [
        'users' => $one('SELECT COUNT(*) FROM users') . ' rows, ' . $h('SELECT id,name,email,password,role_id,status,must_change_password,password_changed_at FROM users ORDER BY id'),
        'teams' => $one('SELECT COUNT(*) FROM teams') . ' rows, ' . $h('SELECT * FROM teams ORDER BY id'),
        'role_permissions' => $one('SELECT COUNT(*) FROM role_permissions') . ' rows, ' . $h('SELECT * FROM role_permissions ORDER BY role_id,permission_id'),
        'settings' => $one('SELECT COUNT(*) FROM settings') . ' rows, ' . $h('SELECT skey,svalue FROM settings ORDER BY skey'),
        'ai_agents' => $one('SELECT COUNT(*) FROM ai_agents') . ' rows, ' . $h('SELECT id,slug,name,role,model,platform,workflow_url,callback_url,status,sort FROM ai_agents ORDER BY id'),
        'whatsapp_channels' => $one('SELECT COUNT(*) FROM whatsapp_channels') . ' rows, ' . $h('SELECT id,channel_name,phone_number_id,is_active,automation_mode FROM whatsapp_channels ORDER BY id'),
    ];
};

$rec = $recorded();
$file = $root . '/database/migrations/' . MIGRATION;
if (!is_file($file)) $stop('migration file ' . MIGRATION . ' is not on the server.');
$out("\nState:");
$out('  users: engine ' . ($usersEngine ?: '?') . ', id ' . ($idType ?: '?') . ', ' . $one('SELECT COUNT(*) FROM users') . ' rows');
$out('  ' . MIGRATION . ': recorded ' . ($rec ? 'yes' : 'no') . '; columns present ' . $present . '/2; foreign key ' . ($fkOk ? 'ok' : ($fkAny ? 'WRONG SHAPE' : 'absent')));
$other = array_diff(array_map('basename', glob($root . '/database/migrations/*.{sql,php}', GLOB_BRACE) ?: []), $pdo->query('SELECT name FROM migrations')->fetchAll(\PDO::FETCH_COLUMN), [MIGRATION]);
sort($other);
$out('  other pending migrations (NOT run, NOT touched by this runner): ' . ($other ? implode(', ', array_map(fn($f) => substr($f, 0, 3), $other)) : 'none'));
foreach ($preconditions as $x) $out("  PRECONDITION FAILED: $x");
if ($rec && $problems) $stop(MIGRATION . ' is recorded but the schema is not as expected: ' . implode('; ', $problems));
$partial = !$rec && $present > 0;       // columns exist without a record: allowed only if what exists has the exact shape (the migration is idempotent)
if ($partial) { $shape = array_filter($problems, fn($x) => !str_contains($x, 'is missing')); if ($shape) $stop('partly present with an unexpected shape: ' . implode('; ', $shape)); $out('  note: some 038 objects already exist with the right shape (an interrupted run?). The idempotent migration will only add what is missing.'); }

if ($verifyOnly) {
    $out("\nVerify " . MIGRATION . ': ' . ($problems || !$rec ? 'FAIL' : 'ok')); foreach ($problems as $x) $out("  - $x"); if (!$rec) $out('  - not recorded in migrations');
    $out("\nFingerprints:"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    exit($problems || !$rec ? 1 : 0);
}
if (!$apply) {
    $out("\nWould run: " . ($rec ? 'nothing (already applied)' : ($preconditions ? 'NOTHING - preconditions failed' : MIGRATION)));
    $out("\nFingerprints (before):"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    $out("\nCHECK only. Nothing was changed. APPLY needs: --apply --confirm-production=" . PROD_DB . ' --backup-file=<absolute path of a fresh dump>');
    exit($preconditions ? 1 : 0);
}

// ---- APPLY guards
if ($preconditions) $stop('preconditions failed: ' . implode('; ', $preconditions));
if ($rec) $stop(MIGRATION . ' is already recorded: nothing to apply.');
if ((string)$opt('confirm-production') !== PROD_DB) $stop('--confirm-production must be exactly ' . PROD_DB . '.');
$bf = (string)$opt('backup-file');
if ($bf === '' || !is_file($bf) || !is_readable($bf)) $stop('--backup-file must point to an existing, readable dump file.');
$realBf = str_replace('\\', '/', (string)realpath($bf)); $appRoot = str_replace('\\', '/', (string)$root);
if (str_starts_with(strtolower($realBf), strtolower($appRoot . '/'))) $stop('the backup file must be OUTSIDE the application folder (and the web root).');
if (filesize($bf) < 20000) $stop('the backup file is too small to be a dump.');
if (time() - filemtime($bf) > 86400) $stop('the backup file is older than 24 hours: take a fresh one.');
if (!str_contains((string)file_get_contents($bf, false, null, max(0, filesize($bf) - 300)), 'Dump completed')) $stop('the backup file does not end with "Dump completed" (incomplete dump).');
$hasDb = false; $hasUsers = false; $h = fopen($bf, 'rb');
while ($h && !feof($h) && !($hasDb && $hasUsers)) { $chunk = (string)fread($h, 1 << 20); if (str_contains($chunk, PROD_DB)) $hasDb = true; if (preg_match('/CREATE TABLE `users`/', $chunk)) $hasUsers = true; }
if ($h) fclose($h);
if (!$hasDb || !$hasUsers) $stop('the backup file does not mention ' . PROD_DB . ' and CREATE TABLE `users`: it is not a dump of this database.');
$out('Backup file accepted: ' . basename($bf) . ' (' . number_format(filesize($bf)) . ' bytes, ' . date('Y-m-d H:i', filemtime($bf)) . ')');
if (!(int)$one("SELECT GET_LOCK('prod_password_reset_migrate', 0)")) $stop('another run holds the migration lock.');

$before = $fp(); $ran = false;
try {
    $out("\nrunning " . MIGRATION . ' ...');
    (require $file)($pdo);                                      // additive + idempotent; DDL is auto-committed
    $colsNow = (int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by') AND IS_NULLABLE='YES'");
    $fkNow = (bool)$one("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_users_pwreset_by' AND REFERENCED_TABLE_NAME='users' AND DELETE_RULE='SET NULL'");
    $reset = (int)$one('SELECT COUNT(*) FROM users WHERE password_reset_at IS NOT NULL OR password_reset_by IS NOT NULL');
    if ($colsNow !== 2 || !$fkNow || $reset !== 0) throw new \RuntimeException('schema is not as expected after the migration (columns ' . $colsNow . '/2, foreign key ' . ($fkNow ? 'ok' : 'missing') . ', reset rows ' . $reset . ').');
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([MIGRATION]);
    $pdo->commit();
    $ran = true; $out('applied ' . MIGRATION . ' (schema verified, then recorded)');
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->query("SELECT RELEASE_LOCK('prod_password_reset_migrate')");
    fwrite(STDERR, "\nFAILED: " . redact_secrets($e->getMessage()) . "\nStopped. The migration was NOT recorded. Do not retry blindly: run --verify, then see database/rollback/038_password_reset_tracking_down.sql or restore the backup.\n");
    exit(1);
}
$pdo->query("SELECT RELEASE_LOCK('prod_password_reset_migrate')");
$after = $fp(); $diff = array_keys(array_filter($after, fn($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
$out("\nUntouched-data check: " . ($diff ? 'DIFFERENCE in ' . implode(', ', $diff) . ' - investigate before continuing' : 'all users (incl. password hashes and flags), teams, role permissions, settings, AI agents and WhatsApp channels are identical to before'));
$out('Done. Applied in this run: ' . ($ran ? MIGRATION : 'nothing') . '. Next: ea-php83 bin/prod_pwreset_migrate.php --verify');
exit($diff ? 2 : 0);
