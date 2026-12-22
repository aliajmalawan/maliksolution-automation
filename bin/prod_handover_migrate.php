<?php
/**
 * PRODUCTION runner for exactly TWO migrations, in this order:   033_handover_events.php   then   037_handover_phase1.php
 * Not the local runner and not database/migrate.php: it never runs, lists as "to run" or records any other migration (013-016, 028-032, 034-036, 038 ... are never touched).
 * Run ON THE SERVER from the application root:   /usr/local/bin/ea-php83 bin/prod_handover_migrate.php [options]
 *
 *   (no option)   CHECK, read-only: database identity, what is recorded, whether the schema is complete, what would run, fingerprints
 *   --verify      VERIFY, read-only: full schema check of 033 + 037, both recorded, fingerprints
 *   --apply --confirm-production=maliksol_wainbox --backup-file=/absolute/path/outside/app/fresh.sql
 *
 * Why a dedicated runner: 037 silently does NOTHING when 033 is missing, and a generic runner would then record 037 as applied. Here 037 never starts unless
 * 033 is recorded AND its schema is verified, and a record is written only AFTER its schema was verified.
 *
 * Guards (all must pass, otherwise STOP with exit 1 and nothing is changed): CLI only; configured AND connected database exactly maliksol_wainbox; `migrations`,
 * `users`, `conversations`, `internal_notes`, `conversation_assignments` exist and are InnoDB (the handover code needs them); APPLY needs --confirm-production=maliksol_wainbox
 * and a fresh (< 24 h), complete, non-trivial dump OUTSIDE the application folder that mentions the database and CREATE TABLE `conversations`; one run at a time (lock).
 * Refused states (never "repaired" here): 037 recorded without 033; a migration recorded with an incomplete schema; 037 objects present without a record (partial run).
 * It only runs CREATE TABLE IF NOT EXISTS / ALTER TABLE ... ADD of the two migration files plus INSERT INTO migrations. No UPDATE/DELETE of data, no setting, no user, no password,
 * no channel, no AI agent, no n8n/Meta call, no audit_logs write. Fingerprints of users (incl. password hashes), role_permissions, settings, whatsapp_channels and ai_agents are compared
 * before/after (conversations/messages are deliberately NOT fingerprinted: they change continuously on a live system); any difference ends with exit 2.
 * Rollback (not automatic): database/rollback/037_handover_phase1_down.sql, THEN 033_handover_events_down.sql. 033's rollback deletes the handover history.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

const PROD_DB = 'maliksol_wainbox';
const MIGRATIONS = ['033_handover_events.php', '037_handover_phase1.php'];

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

// ---- schema helpers (read-only; information_schema needs only the privileges the application user already has)
$hasTable = fn(string $t): bool => (bool)$one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]);
$engine = fn(string $t): string => (string)$one('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]);
$cols = fn(string $t): array => array_column($all('SELECT COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$t]), 'c');
$idx = fn(string $t): array => array_values(array_unique(array_column($all('SELECT INDEX_NAME i FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]), 'i')));
$uniq = fn(string $t, string $i): bool => (bool)$one('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0', [$t, $i]);

$pre = [];
try { $pdo->query('SELECT 1 FROM migrations LIMIT 1'); } catch (\Throwable $e) { $stop('the `migrations` table does not exist: unexpected production state.'); }
foreach (['users', 'conversations', 'internal_notes', 'conversation_assignments', 'agent_channels', 'team_members', 'whatsapp_channels', 'settings', 'roles', 'ai_agents', 'role_permissions'] as $t) {
    if (!$hasTable($t)) $pre[] = "table $t is missing (earlier migrations are not applied)";
    elseif (in_array($t, ['users', 'conversations', 'internal_notes', 'conversation_assignments'], true) && $engine($t) !== 'InnoDB') $pre[] = "table $t is not InnoDB";
}
if ($hasTable('conversations') && !in_array('ai_paused', $cols('conversations'), true)) $pre[] = 'conversations.ai_paused is missing (migration 012 n8n integration is not applied)';
if ($hasTable('conversations') && !in_array('ai_paused_reason', $cols('conversations'), true)) $pre[] = 'conversations.ai_paused_reason is missing (migration 012)';

$verify033 = function () use ($hasTable, $cols, $idx, $uniq, $engine): array {
    if (!$hasTable('handover_events')) return ['table handover_events is missing'];
    $p = [];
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
    foreach (['id', 'handover_id', 'kind', 'channel', 'recipient_user_id', 'status', 'created_at', 'seen_at', 'resolved_at'] as $c) if (!in_array($c, $cols('handover_notifications'), true)) $p[] = "handover_notifications.$c is missing";
    foreach (['PRIMARY', 'uq_handover_notify', 'idx_hn_recipient'] as $i) if (!in_array($i, $idx('handover_notifications'), true)) $p[] = "index $i is missing";
    if (!$uniq('handover_notifications', 'uq_handover_notify')) $p[] = 'uq_handover_notify is not UNIQUE';
    if ($engine('handover_notifications') !== 'InnoDB') $p[] = 'handover_notifications is not InnoDB';
    if (!$one("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_hn_handover' AND TABLE_NAME='handover_notifications' AND REFERENCED_TABLE_NAME='handover_events'")) $p[] = 'foreign key fk_hn_handover -> handover_events(id) is missing';
    return $p;
};
$verifiers = ['033_handover_events.php' => $verify033, '037_handover_phase1.php' => $verify037];
$recorded = fn(string $n): bool => (bool)$one('SELECT COUNT(*) FROM migrations WHERE name=?', [$n]);

$fp = function () use ($all, $one): array {
    $h = fn(string $sql) => md5(json_encode($all($sql)));
    $pc = $one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='password_changed_at'") ? ',password_changed_at' : '';
    return [
        'users' => $one('SELECT COUNT(*) FROM users') . ' rows, ' . $h("SELECT id,name,email,password,role_id,status,must_change_password$pc FROM users ORDER BY id"),
        'role_permissions' => $one('SELECT COUNT(*) FROM role_permissions') . ' rows, ' . $h('SELECT * FROM role_permissions ORDER BY role_id,permission_id'),
        'settings' => $one('SELECT COUNT(*) FROM settings') . ' rows, ' . $h('SELECT skey,svalue FROM settings ORDER BY skey'),
        'ai_agents' => $one('SELECT COUNT(*) FROM ai_agents') . ' rows, ' . $h('SELECT id,slug,name,role,model,platform,workflow_url,callback_url,status,sort FROM ai_agents ORDER BY id'),
        'whatsapp_channels' => $one('SELECT COUNT(*) FROM whatsapp_channels') . ' rows, ' . $h('SELECT id,channel_name,phone_number_id,is_active,automation_mode FROM whatsapp_channels ORDER BY id'),
        'conversations (count only)' => (string)$one('SELECT COUNT(*) FROM conversations'),
    ];
};

// ---- state
$out("\nState:");
$state = [];
foreach (MIGRATIONS as $m) {
    if (!is_file($root . '/database/migrations/' . $m)) $stop("migration file $m is not on the server.");
    $rec = $recorded($m); $problems = $verifiers[$m]();
    $state[$m] = ['recorded' => $rec, 'problems' => $problems, 'exists' => null];
    $out(sprintf('  %-28s recorded: %-3s schema: %s', $m, $rec ? 'yes' : 'no', $problems ? 'incomplete (' . count($problems) . ' item(s) missing)' : 'complete'));
}
$other = array_diff(array_map('basename', glob($root . '/database/migrations/*.{sql,php}', GLOB_BRACE) ?: []), $pdo->query('SELECT name FROM migrations')->fetchAll(\PDO::FETCH_COLUMN), MIGRATIONS);
sort($other);
$out('  other pending migrations (NOT run, NOT touched by this runner): ' . ($other ? implode(', ', array_map(fn($f) => substr($f, 0, 3), $other)) : 'none'));
foreach ($pre as $x) $out("  PRECONDITION FAILED: $x");
[$m33, $m37] = MIGRATIONS;
if ($state[$m33]['recorded'] && $state[$m33]['problems']) $stop("$m33 is recorded but its schema is incomplete: " . implode('; ', $state[$m33]['problems']));
if ($state[$m37]['recorded'] && $state[$m37]['problems']) $stop("$m37 is recorded but its schema is incomplete: " . implode('; ', $state[$m37]['problems']));
if ($state[$m37]['recorded'] && !$state[$m33]['recorded']) $stop('037 is recorded but 033 is not: inconsistent migration history. Nothing was changed.');
// 037 objects without a record, i.e. a partial or hand-made state: never guessed
if (!$state[$m37]['recorded'] && $hasTable('handover_events')) {
    $have037 = array_intersect(['priority', 'sla_due_at', 'acknowledged_at'], $cols('handover_events')); $tbl = $hasTable('handover_notifications');
    if ($have037 || $tbl) $stop('037 objects already exist without a migration record (' . ($have037 ? implode(',', $have037) : '') . ($tbl ? ' handover_notifications' : '') . '): partial or manual state, nothing was changed. Report this output.');
}

if ($verifyOnly) {
    $bad = false;
    foreach (MIGRATIONS as $m) { $p = $state[$m]['problems']; $out("\nVerify $m: " . ($p ? 'FAIL' : 'ok')); foreach ($p as $x) { $out("  - $x"); $bad = true; } if (!$state[$m]['recorded']) { $out('  - not recorded in migrations'); $bad = true; } }
    $out("\nFingerprints:"); foreach ($fp() as $k => $v) $out(sprintf('  %-26s %s', $k, $v));
    exit($bad ? 1 : 0);
}
if (!$apply) {
    $todo = array_keys(array_filter($state, fn($s) => !$s['recorded']));
    $out("\nWould run, in this order: " . ($pre ? 'NOTHING - preconditions failed' : ($todo ? implode(' -> ', $todo) : 'nothing (both already applied)')));
    $out("\nFingerprints (before):"); foreach ($fp() as $k => $v) $out(sprintf('  %-26s %s', $k, $v));
    $out("\nCHECK only. Nothing was changed. APPLY needs: --apply --confirm-production=" . PROD_DB . ' --backup-file=<absolute path of a fresh dump>');
    exit($pre ? 1 : 0);
}

// ---- APPLY guards
if ($pre) $stop('preconditions failed: ' . implode('; ', $pre));
if (!array_filter($state, fn($s) => !$s['recorded'])) $stop('both migrations are already recorded: nothing to apply.');
if ((string)$opt('confirm-production') !== PROD_DB) $stop('--confirm-production must be exactly ' . PROD_DB . '.');
$bf = (string)$opt('backup-file');
if ($bf === '' || !is_file($bf) || !is_readable($bf)) $stop('--backup-file must point to an existing, readable dump file.');
$realBf = strtolower(str_replace('\\', '/', (string)realpath($bf))); $appRoot = strtolower(str_replace('\\', '/', (string)$root));
if (str_starts_with($realBf, $appRoot . '/')) $stop('the backup file must be OUTSIDE the application folder (and the web root).');
if (filesize($bf) < 20000) $stop('the backup file is too small to be a dump.');
if (time() - filemtime($bf) > 86400) $stop('the backup file is older than 24 hours: take a fresh one.');
if (!str_contains((string)file_get_contents($bf, false, null, max(0, filesize($bf) - 300)), 'Dump completed')) $stop('the backup file does not end with "Dump completed" (incomplete dump).');
$hasDb = false; $hasConv = false; $h = fopen($bf, 'rb');
while ($h && !feof($h) && !($hasDb && $hasConv)) { $chunk = (string)fread($h, 1 << 20); if (str_contains($chunk, PROD_DB)) $hasDb = true; if (str_contains($chunk, 'CREATE TABLE `conversations`')) $hasConv = true; }
if ($h) fclose($h);
if (!$hasDb || !$hasConv) $stop('the backup file does not mention ' . PROD_DB . ' and CREATE TABLE `conversations`: it is not a dump of this database.');
$out("\nBackup file accepted: " . basename($bf) . ' (' . number_format(filesize($bf)) . ' bytes, ' . date('Y-m-d H:i', filemtime($bf)) . ')');
if (!(int)$one("SELECT GET_LOCK('prod_handover_migrate', 0)")) $stop('another run holds the migration lock.');

$before = $fp(); $ran = [];
try {
    foreach (MIGRATIONS as $m) {
        if ($recorded($m)) { $out("\nskip    $m (already recorded; schema verified)"); continue; }
        $out("\nrunning $m ...");
        (require $root . '/database/migrations/' . $m)($pdo);          // additive + idempotent; DDL is auto-committed
        $p = $verifiers[$m]();
        if ($p) throw new \RuntimeException("$m ran but the schema is not as expected: " . implode('; ', $p));
        $pdo->beginTransaction(); $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([$m]); $pdo->commit();
        $ran[] = $m; $out("applied $m (schema verified, then recorded)");
    }
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->query("SELECT RELEASE_LOCK('prod_handover_migrate')");
    fwrite(STDERR, "\nFAILED: " . redact_secrets($e->getMessage()) . "\nStopped immediately. Applied in this run: " . ($ran ? implode(', ', $ran) : 'none') . ". The failing step was NOT recorded and nothing after it ran.\nDo not retry blindly: run --verify, then follow the rollback section of the plan (037 down first, then 033 down) or restore the backup.\n");
    exit(1);
}
$pdo->query("SELECT RELEASE_LOCK('prod_handover_migrate')");
$after = $fp(); $diff = array_keys(array_filter($after, fn($v, $k) => $v !== $before[$k] && !str_contains($k, 'count only'), ARRAY_FILTER_USE_BOTH));   // live conversation count may move: informational only
$out("\nUntouched-data check: " . ($diff ? 'DIFFERENCE in ' . implode(', ', $diff) . ' - investigate' : 'users (incl. password hashes), role permissions, settings, AI agents and WhatsApp channels are identical to before'));
$out('Done. Applied in this run: ' . ($ran ? implode(', ', $ran) : 'nothing') . '. Next: ea-php83 bin/prod_handover_migrate.php --verify');
exit($diff ? 2 : 0);
