<?php
/**
 * LOCAL ONLY - dedicated runner for exactly two migrations, in this order:
 *     033_handover_events.php   then   037_handover_phase1.php
 * It never uses database/migrate.php and never touches any other pending migration.
 *
 *   php bin/local_handover_migrate.php                     CHECK (default, read-only): what is applied, what exists, what would run
 *   php bin/local_handover_migrate.php --verify            VERIFY (read-only): full schema check of the finished state + untouched-data check
 *   php bin/local_handover_migrate.php --apply --confirm-db=<database name> --backup-file=<path to the .sql dump>
 *                                                          APPLY: only with a fresh backup file and the database name typed again
 *
 * Safety:
 *  - refuses unless DB_HOST is this machine and APP_ENV is not production;
 *  - APPLY needs --confirm-db equal to the configured database name and a backup file that exists, is not empty, is younger than 24 h and is OUTSIDE the repository;
 *  - one run at a time (database advisory lock);
 *  - order is fixed (033, then 037); the run stops at the first failure and 037 never starts if 033 is not verified;
 *  - a migration already recorded in `migrations` is not run again (its schema is only re-verified); recorded but schema missing = STOP;
 *  - the migration record is written only AFTER the schema changes were verified, in its own transaction;
 *  - it does not write to audit_logs, users, teams, roles, permissions, settings, channels or AI agents, and does not create the `migrations` table;
 *  - before/after fingerprints of users, teams, team_members, role_permissions and ai_agents are compared and any difference is reported;
 *  - no credentials, tokens or password hashes are printed (only host, port and database name).
 * Note: MariaDB commits DDL (CREATE/ALTER TABLE) implicitly, so a DDL step cannot be rolled back by a transaction. That is why the migrations are
 * additive and idempotent, the order is fixed, verification comes before the record, and a reverse-order rollback is documented
 * (docs/HUMAN_CSR_LOCAL_MIGRATION_RUNBOOK.md, database/rollback/037_handover_phase1_down.sql then 033_handover_events_down.sql).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

const MIGRATIONS = ['033_handover_events.php', '037_handover_phase1.php'];

$args = $argv; array_shift($args);
$opt = function (string $name) use ($args): ?string { foreach ($args as $a) if (str_starts_with($a, "--$name=")) return substr($a, strlen($name) + 3); return null; };
$apply = in_array('--apply', $args, true); $verifyOnly = in_array('--verify', $args, true);
$cfg = require __DIR__ . '/../config/database.php';
$root = realpath(__DIR__ . '/..');
$out = fn(string $s = '') => fwrite(STDOUT, $s . "\n");
$stop = function (string $s): never { fwrite(STDERR, "STOP: $s\n"); exit(1); };

// ---- guards
if (!in_array(strtolower((string)$cfg['host']), ['127.0.0.1', 'localhost', '::1'], true)) $stop('DB_HOST is not this machine. This runner is local-only.');
if (in_array(strtolower((string)env('APP_ENV', '')), ['production', 'prod', 'live'], true)) $stop('APP_ENV says production.');
if ($apply && $verifyOnly) $stop('use --apply or --verify, not both.');
$out('Database: ' . $cfg['name'] . ' on ' . $cfg['host'] . ':' . $cfg['port'] . ' (local)   mode: ' . ($apply ? 'APPLY' : ($verifyOnly ? 'VERIFY (read-only)' : 'CHECK (read-only)')));
try { $pdo = db(); } catch (\Throwable $e) { $stop('cannot connect to the local database: ' . redact_secrets($e->getMessage())); }
$one = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$all = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); })();

// ---- the migrations table must already exist (this runner does not create it)
try { $pdo->query('SELECT 1 FROM migrations LIMIT 1'); } catch (\Throwable $e) { $stop('the `migrations` table does not exist: this is not an initialised database.'); }
$recorded = fn(string $n): bool => (bool)$one('SELECT COUNT(*) FROM migrations WHERE name=?', [$n]);

// ---- schema verifiers (read-only). Each returns a list of problems; empty = verified.
$hasTable = fn(string $t): bool => (bool)$one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]);
$cols = fn(string $t): array => array_column($all('SELECT COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$t]), 'c');
$idx = fn(string $t): array => array_values(array_unique(array_column($all('SELECT INDEX_NAME i FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]), 'i')));
$uniq = fn(string $t, string $i): bool => (bool)$one('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0', [$t, $i]);
$engine = fn(string $t): string => (string)$one('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]);
$verify033 = function () use ($hasTable, $cols, $idx, $uniq, $engine): array {
    $p = [];
    if (!$hasTable('handover_events')) return ['table handover_events is missing'];
    foreach (['id', 'conversation_id', 'channel_id', 'source', 'reason_code', 'reason_detail', 'summary', 'status', 'assignment', 'responsible_agent_id', 'open_key', 'handover_at', 'claimed_by', 'claimed_at', 'closed_by', 'closed_at', 'close_note'] as $c)
        if (!in_array($c, $cols('handover_events'), true)) $p[] = "handover_events.$c is missing";
    foreach (['PRIMARY', 'uq_handover_open', 'idx_handover_conv', 'idx_handover_status'] as $i) if (!in_array($i, $idx('handover_events'), true)) $p[] = "index $i is missing";
    if (!$uniq('handover_events', 'uq_handover_open')) $p[] = 'uq_handover_open is not UNIQUE';
    if ($engine('handover_events') !== 'InnoDB') $p[] = 'handover_events is not InnoDB';
    return $p;
};
$verify037 = function () use ($hasTable, $cols, $idx, $uniq, $engine, $one, $verify033): array {
    $p = $verify033();
    if ($p) return array_map(fn($x) => "033 prerequisite: $x", $p);
    foreach (['priority', 'sla_due_at', 'acknowledged_at'] as $c) if (!in_array($c, $cols('handover_events'), true)) $p[] = "handover_events.$c is missing";
    if (!in_array('idx_handover_sla', $idx('handover_events'), true)) $p[] = 'index idx_handover_sla is missing';
    $def = $one("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events' AND COLUMN_NAME='priority'");
    if ($def !== null && trim((string)$def, "'") !== 'normal') $p[] = "handover_events.priority default is not 'normal'";
    if (!$hasTable('handover_notifications')) return array_merge($p, ['table handover_notifications is missing']);
    foreach (['id', 'handover_id', 'kind', 'channel', 'recipient_user_id', 'status', 'created_at', 'seen_at', 'resolved_at'] as $c)
        if (!in_array($c, $cols('handover_notifications'), true)) $p[] = "handover_notifications.$c is missing";
    foreach (['PRIMARY', 'uq_handover_notify', 'idx_hn_recipient'] as $i) if (!in_array($i, $idx('handover_notifications'), true)) $p[] = "index $i is missing";
    if (!$uniq('handover_notifications', 'uq_handover_notify')) $p[] = 'uq_handover_notify is not UNIQUE';
    if ($engine('handover_notifications') !== 'InnoDB') $p[] = 'handover_notifications is not InnoDB';
    $fk = $one("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_notifications' AND CONSTRAINT_NAME='fk_hn_handover' AND REFERENCED_TABLE_NAME='handover_events' AND REFERENCED_COLUMN_NAME='id'");
    if (!$fk) $p[] = 'foreign key fk_hn_handover -> handover_events(id) is missing';
    return $p;
};
$verifiers = ['033_handover_events.php' => $verify033, '037_handover_phase1.php' => $verify037];

// ---- fingerprints of data that must not change (hashes are computed in memory, never printed)
$fp = function () use ($all, $one): array {
    $h = fn(string $sql) => md5(json_encode($all($sql)));
    return [
        'users' => $one('SELECT COUNT(*) FROM users') . ' rows, ' . $h('SELECT id,name,email,password,role_id,status,must_change_password FROM users ORDER BY id'),
        'teams' => $one('SELECT COUNT(*) FROM teams') . ' rows, ' . $h('SELECT * FROM teams ORDER BY id'),
        'team_members' => $one('SELECT COUNT(*) FROM team_members') . ' rows, ' . $h('SELECT * FROM team_members ORDER BY team_id,user_id'),
        'role_permissions' => $one('SELECT COUNT(*) FROM role_permissions') . ' rows, ' . $h('SELECT * FROM role_permissions ORDER BY role_id,permission_id'),
        'agent_channels' => $one('SELECT COUNT(*) FROM agent_channels') . ' rows, ' . $h('SELECT * FROM agent_channels ORDER BY user_id,channel_id'),
        'settings' => $one('SELECT COUNT(*) FROM settings') . ' rows, ' . $h('SELECT skey,svalue FROM settings ORDER BY skey'),
        'ai_agents' => $one('SELECT COUNT(*) FROM ai_agents') . ' rows, ' . $h('SELECT id,slug,name,role,model,platform,workflow_url,callback_url,status,sort FROM ai_agents ORDER BY id'),
        'whatsapp_channels' => $one('SELECT COUNT(*) FROM whatsapp_channels') . ' rows, ' . $h('SELECT id,channel_name,phone_number_id,is_active,automation_mode FROM whatsapp_channels ORDER BY id'),
    ];
};

// ---- state report
$out("\nState:");
$state = [];
foreach (MIGRATIONS as $m) {
    $file = $root . '/database/migrations/' . $m;
    if (!is_file($file)) $stop("migration file $m is missing from the repository.");
    $rec = $recorded($m); $problems = $verifiers[$m](); $state[$m] = ['recorded' => $rec, 'problems' => $problems];
    $out(sprintf('  %-28s recorded: %-3s schema: %s', $m, $rec ? 'yes' : 'no', $problems ? 'incomplete (' . count($problems) . ' missing)' : 'complete'));
}
$other = array_diff(array_map('basename', glob($root . '/database/migrations/*.{sql,php}', GLOB_BRACE) ?: []), $pdo->query('SELECT name FROM migrations')->fetchAll(\PDO::FETCH_COLUMN), MIGRATIONS);
sort($other);
$out('  other pending migrations (NOT touched by this runner): ' . ($other ? implode(', ', array_map(fn($f) => substr($f, 0, 3), $other)) : 'none'));
foreach (MIGRATIONS as $m) if ($state[$m]['recorded'] && $state[$m]['problems']) $stop("$m is recorded as applied but its schema is incomplete: " . implode('; ', $state[$m]['problems']));
if ($state['037_handover_phase1.php']['recorded'] && !$state['033_handover_events.php']['recorded']) $stop('037 is recorded but 033 is not: inconsistent migration history, nothing was changed.');

if ($verifyOnly) {
    $bad = false;
    foreach (MIGRATIONS as $m) { $p = $state[$m]['problems']; $out("\nVerify $m: " . ($p ? 'FAIL' : 'ok')); foreach ($p as $x) { $out("  - $x"); $bad = true; } if (!$state[$m]['recorded']) { $out('  - not recorded in migrations'); $bad = true; } }
    $out("\nUntouched-data fingerprints (compare with the CHECK run taken before APPLY):"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    exit($bad ? 1 : 0);
}
if (!$apply) {
    $todo = array_keys(array_filter($state, fn($s) => !$s['recorded']));
    $out("\nWould run, in this order: " . ($todo ? implode(' -> ', $todo) : 'nothing (both already applied)'));
    $out("\nUntouched-data fingerprints (before):"); foreach ($fp() as $k => $v) $out(sprintf('  %-18s %s', $k, $v));
    $out("\nCHECK only. Nothing was changed. APPLY needs: --apply --confirm-db=" . $cfg['name'] . ' --backup-file=<path>');
    exit(0);
}

// ---- APPLY guards
if ((string)$opt('confirm-db') !== (string)$cfg['name']) $stop('--confirm-db must equal the configured database name (' . $cfg['name'] . ').');
$bf = (string)$opt('backup-file');
if ($bf === '' || !is_file($bf)) $stop('--backup-file must point to an existing dump file.');
$real = str_replace('\\', '/', (string)realpath($bf)); $repo = str_replace('\\', '/', (string)$root);
if (str_starts_with(strtolower($real), strtolower($repo . '/'))) $stop('the backup file must be OUTSIDE the repository.');
if (filesize($bf) < 20000) $stop('the backup file is too small to be a dump.');
if (time() - filemtime($bf) > 86400) $stop('the backup file is older than 24 hours: take a fresh one.');
$tail = (string)file_get_contents($bf, false, null, max(0, filesize($bf) - 300));
if (!str_contains($tail, 'Dump completed')) $stop('the backup file does not end with "Dump completed" (incomplete dump).');
$out('Backup file accepted: ' . basename($bf) . ' (' . number_format(filesize($bf)) . ' bytes, ' . date('Y-m-d H:i', filemtime($bf)) . ')');
if (!(int)$one("SELECT GET_LOCK('human_handover_local_migrate', 0)")) $stop('another run holds the migration lock.');

$before = $fp();
$ran = [];
try {
    foreach (MIGRATIONS as $m) {
        if ($recorded($m)) { $out("\nskip    $m (already recorded; schema verified)"); continue; }
        $out("\nrunning $m ...");
        $fn = require $root . '/database/migrations/' . $m;
        $fn($pdo);                                              // additive + idempotent; DDL is auto-committed by MariaDB
        $p = $verifiers[$m]();
        if ($p) throw new \RuntimeException("$m ran but the schema is not as expected: " . implode('; ', $p));
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([$m]);
        $pdo->commit();
        $ran[] = $m; $out("applied $m (schema verified, then recorded)");
    }
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->query("SELECT RELEASE_LOCK('human_handover_local_migrate')");
    fwrite(STDERR, "\nFAILED: " . redact_secrets($e->getMessage()) . "\nStopped immediately. Applied in this run: " . ($ran ? implode(', ', $ran) : 'none') . ". Nothing after the failing step was run, and the failing step was NOT recorded.\nSee the rollback section of docs/HUMAN_CSR_LOCAL_MIGRATION_RUNBOOK.md.\n");
    exit(1);
}
$pdo->query("SELECT RELEASE_LOCK('human_handover_local_migrate')");
$after = $fp(); $diff = array_keys(array_filter($after, fn($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
$out("\nUntouched-data check: " . ($diff ? 'DIFFERENCE in ' . implode(', ', $diff) . ' - investigate before continuing' : 'users, teams, team_members, role_permissions, agent_channels, settings, ai_agents, whatsapp_channels are identical to before'));
$out('Done. Applied in this run: ' . ($ran ? implode(', ', $ran) : 'nothing') . '. Next: php bin/local_handover_migrate.php --verify');
exit($diff ? 2 : 0);
