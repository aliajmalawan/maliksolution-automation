<?php
/**
 * Nora identity transition (spec rev 6, C1 / D1-A / D1-C / D1-R / D1-P / E6): migration 040, R040, the runner bin/prod_nora_master_040.php and the
 * legacy-slug alias. Throw-away database only (<DB_NAME>_nora040_test); nothing is sent anywhere (all n8n URLs point to 127.0.0.1:9, a closed port).
 * Callback HMAC is forced to "required" only inside this test process for T-H1…T-H8; no .env or production setting is read or changed.
 *
 *   APP_ENV=testing php tests/nora_master_transition.php [--keep]
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
$keep = in_array('--keep', $argv, true);
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_nora040_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: ''); $dbPort = (int)(getenv('DB_PORT') ?: 3306);
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$tmp = sys_get_temp_dir() . '/nora040_' . bin2hex(random_bytes(4)); mkdir($tmp, 0775, true);
$closed = 'http://127.0.0.1:9';
$SHARED = 'n040-shared-secret-' . bin2hex(random_bytes(8)); $NORASEC = 'n040-nora-secret-' . bin2hex(random_bytes(16)); $HKEY = 'n040-hmac-key-' . bin2hex(random_bytes(20));
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => 'http://127.0.0.1:9', 'APP_KEY' => bin2hex(random_bytes(24)), 'APP_DEBUG' => 'false',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$dbPort, 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    'N8N_WEBHOOK_URL' => "$closed/webhook/awan-inbox-csr-events", 'N8N_AI_TASKS_WEBHOOK_URL' => "$closed/ai-tasks", 'N8N_NORA_TASKS_WEBHOOK_URL' => "$closed/nora-tasks",
    'N8N_WEBHOOK_SECRET' => $SHARED, 'N8N_NORA_TASK_SECRET' => $NORASEC, 'N8N_NORA_DELIVERY_TOKEN' => 'n040-nora-delivery-' . bin2hex(random_bytes(16)), 'N8N_AI_TASKS_HMAC_KEY' => $HKEY,
    'N8N_AI_TASKS_CALLBACK_HMAC' => 'off', 'N8N_API_URL' => $closed, 'N8N_API_KEY' => 'n040-none', 'GRAPH_API_BASE' => $closed, 'META_APP_SECRET' => 'n040-none', 'SETUP_KEY' => '',
    'NORA040_QUIESCE_SECONDS' => '2',
]);
foreach ($env as $k => $v) putenv("$k=$v");
$php = PHP_BINARY;
$admin = new PDO("mysql:host=127.0.0.1;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
register_shutdown_function(function () use ($admin, $dbName, $keep, $tmp) {
    if (!$keep) $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $rm = function (string $d) use (&$rm) { foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f); @rmdir($d); }; $rm($tmp);
});
$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }

echo "Nora identity transition (040 / R040 / alias) · database: $dbName (throw-away) · server " . $admin->query('SELECT VERSION()')->fetchColumn() . "\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$run = function (array $cmd, array $extraEnv = []) use ($root, $env): array {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $extraEnv + $env);
    $o = stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); $code = proc_close($p);
    return [$code, $o . $e];
};
[, $mig] = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '036_')) exit("Migrations failed:\n$mig\n");

require $root . '/app/bootstrap.php';
use App\Services\AiAgentService as Agents;
use App\Services\AiTaskCallbackAuth as CB;
use App\Services\AiTaskSignature as SIG;
use App\Services\AiTaskCommandService as Cmd;
use App\Services\NoraMasterMigration as M;
use App\Services\NoraMasterRefused;
use App\Services\NoraTaskAuth;
$pdo = db();
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

// ---------------------------------------------------------------- fixtures
g('Fresh install: 040 waits for a paused, idle Nora');
t(str_contains($mig, 'defer   040_nora_ai_master.php') && str_contains($mig, 'P5') && !preg_match('/error|exception/i', $mig), 'migrate.php defers 040 while Nora is active (nothing written, not recorded)');
t((int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 0 && $one("SELECT slug FROM ai_agents WHERE slug='nora-ai-csr'") === 'nora-ai-csr', '040 not recorded; Nora keeps her old slug');
$NORA = (int)$one("SELECT id FROM ai_agents WHERE slug='nora-ai-csr'");
$noraStatus0 = $one("SELECT status FROM ai_agents WHERE id=$NORA");
t($NORA > 0 && $noraStatus0 === 'active', "036 created Nora (#$NORA, $noraStatus0) on this fresh database");
$exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('hira-csr-agent','Hira','Human CSR','Customer Support','n8n','active',1,NOW())");
$exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('fx-sales','Fx Sales','Sales','Sales','n8n','active',50,NOW())");
$SALES = (int)$one("SELECT id FROM ai_agents WHERE slug='fx-sales'");
$HIRA0 = M::hiraChecksum($pdo);
// Nora's finished history: a command, its task, an approval and events (must survive 040 and R040 byte for byte)
$hu = 'n040-hist-' . bin2hex(random_bytes(4));
$hc = $exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,department,routing_method,status,dispatch_status,next_attempt_at,run,retries,created_at,submitted_at,updated_at)
             VALUES (?,NULL,'history','text',?,'Customer Support','selected','completed','sent',NOW(),1,0,NOW(),NOW(),NOW())", [$hu, $NORA]);
$ht = $exec("INSERT INTO ai_agent_tasks (agent_id,external_id,title,kind,status,output,created_at,updated_at) VALUES (?,?,'history','command','completed','done',NOW(),NOW())", [$NORA, $hu]);
$exec("INSERT INTO ai_task_approvals (command_id,task_id,run,decision,note,decided_by,decided_by_name,decided_at,notify_status,notify_next_at) VALUES (?,?,1,'approved',NULL,NULL,'N040',NOW(),'sent',NOW())", [$hc, $ht]);
Agents::event($NORA, $ht, 'history event', 'log');
$history = fn() => md5(json_encode([$all('SELECT * FROM ai_task_requests WHERE agent_id=? ORDER BY id', [$NORA]), $all('SELECT * FROM ai_agent_tasks WHERE agent_id=? ORDER BY id', [$NORA]),
    $all('SELECT p.* FROM ai_task_approvals p JOIN ai_task_requests r ON r.id=p.command_id WHERE r.agent_id=? ORDER BY p.id', [$NORA]), $all('SELECT * FROM ai_agent_events WHERE agent_id=? ORDER BY id', [$NORA])]));
$HIST0 = $history();
/** Everything 040/R040 may touch: must be identical when a run is refused. */
$snap = fn() => md5(json_encode([$all("SELECT * FROM ai_agents ORDER BY id"), $all('SELECT * FROM ai_departments ORDER BY id'), $all("SELECT skey,svalue FROM settings WHERE skey IN ('nora_master_040_backup','ai_command_routing')"),
    $all("SELECT name FROM migrations WHERE name='040_nora_ai_master.php'")]));
$setStatus = fn(string $s) => $pdo->exec("UPDATE ai_agents SET status=" . $pdo->quote($s) . " WHERE id=$NORA");

g('Pre-040 identity resolution (row still nora-ai-csr)');
t((int)(Agents::findBySlug('nora-ai-csr')['id'] ?? 0) === $NORA && Agents::findBySlug('nora-ai-master') === null, 'old slug resolves to Nora; the new slug is not resolved before 040 (alias works one way only)');
t(CB::isNoraSlug('nora-ai-csr') && CB::isNoraSlug('NORA-AI-MASTER') && CB::isNoraSlug(' nora-ai-master ') && !CB::isNoraSlug('nora-ai') && !CB::isNoraSlug('hira-csr-agent') && !CB::isNoraSlug(null), 'isNoraSlug(): both slugs, case-insensitive, nothing else');
t(CB::isNora(['agent' => 'nora-ai-csr']) && CB::isNora(['agent' => 'nora-ai-master']) && !CB::isNora(['agent' => 'fx-sales']) && !CB::isNora(['agent' => 'hira-csr-agent']), 'isNora(): either slug is Nora; Sales and Hira are not');
t(CB::AGENT_SLUG === 'nora-ai-master' && CB::NORA_SLUGS === ['nora-ai-master', 'nora-ai-csr'], 'canonical slug constant; AGENT_SLUG is a deprecated alias of it');
t(Agents::slugFor('Nora AI Master') === 'nora-ai-master-2' && Agents::slugFor('Nora AI CSR') === 'nora-ai-csr-2', 'S11: a new employee can never get a reserved Nora slug');

// ---------------------------------------------------------------- P1–P9: every failed precondition → refused, rolled back, nothing written
g('040 preconditions P1–P9 (each refused under lock; nothing written)');
$refused = function (callable $setup, callable $undo, string $want, string $label, ?string $hira = null, ?string $db = null) use ($pdo, $snap) {
    $setup(); $before = $snap(); $why = '';
    try { M::apply($pdo, true, $hira, $db); $why = 'NOT REFUSED'; } catch (NoraMasterRefused $e) { $why = implode('; ', $e->problems); }
    $same = $snap() === $before; $undo();
    t(str_contains($why, $want) && $same, "$label → refused ($why)");
};
$setStatus('paused');
$refused(fn() => null, fn() => null, 'P1', 'P1 connected database ≠ configured database', null, 'some_other_db');
$refused(fn() => $pdo->exec("DELETE FROM migrations WHERE name='036_nora_ai_agent.php'"), fn() => $pdo->exec("INSERT INTO migrations (name) VALUES ('036_nora_ai_agent.php')"), 'P2', 'P2 036 not recorded');
$refused(fn() => $pdo->exec('ALTER TABLE settings ENGINE=MyISAM'), fn() => $pdo->exec('ALTER TABLE settings ENGINE=InnoDB'), 'P3', 'P3 a table is not InnoDB (settings MyISAM)');
$refused(fn() => $pdo->exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('nora-ai-master','Impostor','x','Sales','n8n','paused',99,NOW())"),
    fn() => $pdo->exec("DELETE FROM ai_agents WHERE slug='nora-ai-master'"), 'P4', 'P4 the target slug already exists (no duplicate Nora)');
$refused(fn() => $setStatus('active'), fn() => $setStatus('paused'), 'P5', 'P5 Nora active (040 never changes the status)');
$refused(fn() => $pdo->exec("INSERT INTO ai_departments (slug,name,description,icon,color,requires,sort,created_at) VALUES ('ai-ops','AI Operations','x','fa-x','#000',NULL,9,NOW())"),
    fn() => $pdo->exec("DELETE FROM ai_departments WHERE slug='ai-ops'"), 'P6', 'P6 the AI Operations department conflicts (slug mismatch)');
$refused(fn() => $pdo->exec("INSERT INTO ai_departments (slug,name,description,icon,color,requires,sort,created_at) VALUES ('ai-operations','AI Operations','x','fa-x','#000','x',9,NOW())"),
    fn() => $pdo->exec("DELETE FROM ai_departments WHERE slug='ai-operations'"), 'P6', 'P6 the AI Operations department is locked by a requirement');
$refused(fn() => $pdo->exec("INSERT INTO settings (skey,svalue) VALUES ('nora_master_040_backup','{}')"), fn() => $pdo->exec("DELETE FROM settings WHERE skey='nora_master_040_backup'"), 'P7', 'P7 a backup row already exists');
$cu = 'n040-q-' . bin2hex(random_bytes(3));
$refused(fn() => $exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,status,dispatch_status,next_attempt_at,created_at,updated_at) VALUES (?,NULL,'q','text',?,'queued','pending',NOW(),NOW(),NOW())", [$cu, $NORA]),
    fn() => $pdo->exec("DELETE FROM ai_task_requests WHERE command_uuid=" . $pdo->quote($cu)), 'P8', 'P8 a queued command of Nora');
$refused(fn() => $exec("INSERT INTO ai_agent_tasks (agent_id,external_id,title,kind,status,created_at,updated_at) VALUES (?,'n040-appr','a','command','needs_approval',NOW(),NOW())", [$NORA]),
    fn() => $pdo->exec("DELETE FROM ai_agent_tasks WHERE external_id='n040-appr'"), 'P8', 'P8 a task of Nora waiting for approval');
$refused(fn() => $pdo->exec("UPDATE ai_task_approvals SET notify_status='retry' WHERE command_id=$hc"), fn() => $pdo->exec("UPDATE ai_task_approvals SET notify_status='sent' WHERE command_id=$hc"), 'P8', 'P8 a pending decision notice of Nora');
$refused(fn() => null, fn() => null, 'P9', 'P9 Hira changed between the dry-run and Phase 1', str_repeat('0', 64));
t($history() === $HIST0 && M::hiraChecksum($pdo) === $HIRA0 && $one("SELECT status FROM ai_agents WHERE id=$NORA") === 'paused', 'after all refusals: Nora\'s history and Hira are unchanged, Nora still paused');

// ---------------------------------------------------------------- runner: dry-run, manifest, plan token
g('Runner: dry-run, deployment manifest (T-C8), plan token');
$IDFILES = ['app/Services/AiTaskCallbackAuth.php', 'app/Services/NoraMasterMigration.php', 'app/Services/NoraMasterRefused.php', 'bin/prod_nora_master_040.php'];
$mkManifest = function (string $name, ?callable $edit = null, bool $blob = false) use ($tmp, $root, $IDFILES): string {
    $lines = [];
    foreach (array_merge(\App\Services\AgentRowLockContract::FILES, $IDFILES) as $f) $lines[$f] = ($blob ? \App\Services\AgentRowLockContract::blob("$root/$f") : hash_file('sha256', "$root/$f")) . "  $f";
    if ($edit) $lines = $edit($lines);
    file_put_contents("$tmp/$name", implode("\n", $lines) . "\n"); return "$tmp/$name";
};
$runner = fn(array $a, array $e = []) => $run(array_merge([$php, 'bin/prod_nora_master_040.php'], $a), $e);
$good = $mkManifest('good.sha256'); $goodBlob = $mkManifest('good.blob', null, true);
$S0 = $snap();
[$c, $o] = $runner([]); t($c === 1 && str_contains($o, 'no --manifest given') && str_contains($o, 'BLOCKED'), 'dry-run without a manifest: BLOCKED');
[$c, $o] = $runner(["--manifest=$good"]); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m); $TOKEN = $m[1] ?? '';
t($c === 0 && $TOKEN !== '' && str_contains($o, 'state: ready') && str_contains($o, 'deployment manifest: OK'), 'dry-run (SHA-256 manifest): ready, plan token printed');
[$c, $o] = $runner(["--manifest=$goodBlob"]); t($c === 0 && str_contains($o, 'deployment manifest: OK'), 'dry-run (Git-blob manifest of the deployed bytes): ready');
t($snap() === $S0 && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr', 'the dry-runs wrote nothing');
$mod = $mkManifest('mod.sha256', function ($l) { $l['app/Services/AgentRowLock.php'] = str_repeat('a', 64) . '  app/Services/AgentRowLock.php'; return $l; });
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", "--manifest=$mod"]); t($c === 1 && str_contains($o, 'modified: app/Services/AgentRowLock.php') && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr', 'T-C8 a modified ARL file → refused, nothing written');
$miss = $mkManifest('miss.sha256', function ($l) { unset($l['app/Services/AgentPausedException.php']); return $l; });
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", "--manifest=$miss"]); t($c === 1 && str_contains($o, 'not in the manifest: app/Services/AgentPausedException.php'), 'T-C8 an incomplete manifest → refused');
$gone = $mkManifest('gone.sha256', function ($l) { $l['app/Services/NoSuchFile.php'] = str_repeat('b', 64) . '  app/Services/NoSuchFile.php'; return $l; });
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", "--manifest=$gone"]); t($c === 1 && str_contains($o, 'missing: app/Services/NoSuchFile.php'), 'T-C8 a listed file that is not deployed → refused ("missing")');
copy($good, "$root/storage/n040_manifest_tmp.sha256");
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", "--manifest=$root/storage/n040_manifest_tmp.sha256"]); @unlink("$root/storage/n040_manifest_tmp.sha256");
t($c === 1 && str_contains($o, 'outside the application folder'), 'a manifest inside the application folder → refused');
[$c, $o] = $runner(['--apply', "--manifest=$good"]); t($c === 1 && str_contains($o, 'needs --plan'), '--apply without --plan → refused');
[$c, $o] = $runner(['--apply', '--plan=' . str_repeat('c', 64), "--manifest=$good"]); t($c === 1 && str_contains($o, 'plan token differs'), 'a wrong or stale plan token → refused');
$pdo->exec("INSERT INTO settings (skey,svalue) VALUES ('ai_command_routing','nora')");
[$c, $o] = $runner(["--manifest=$good"]); t($c === 1 && str_contains($o, 'ai_command_routing is not direct'), 'routing other than direct → BLOCKED');
$pdo->exec("UPDATE settings SET svalue='direct' WHERE skey='ai_command_routing'");
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", "--manifest=$good"]); t($c === 1 && str_contains($o, 'plan token differs'), 'the state changed after the dry-run (routing row added) → the old token is refused');
[$c, $o] = $runner(['--bogus']); t($c === 1 && str_contains($o, 'unknown or malformed option'), 'unknown options are refused');
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", '--quiesced']); t($c === 1 && str_contains($o, '--confirm-maintenance'), 'quiesced mode needs --confirm-maintenance');

// ---------------------------------------------------------------- apply
g('040 applied by the runner');
[$c, $o] = $runner(["--manifest=$good"]); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m); $TOKEN = $m[1] ?? '';
[$c, $o] = $runner(['--apply', "--plan=$TOKEN", "--manifest=$good"]);
t($c === 0 && str_contains($o, '040 result: renamed') && str_contains($o, 'post-check: PASS'), 'apply: renamed, post-check PASS');
$n = $all("SELECT * FROM ai_agents WHERE id=$NORA")[0];
t($n['slug'] === 'nora-ai-master' && $n['name'] === 'Nora AI Master' && $n['role'] === 'Central AI Workforce Manager' && $n['department'] === 'AI Operations', 'same row id, new slug, name, role and department');
t($n['status'] === 'paused', 'Nora is still paused (status never assigned)');
t((int)$one("SELECT COUNT(*) FROM ai_agents WHERE slug IN ('nora-ai-csr','nora-ai-master')") === 1, 'no duplicate Nora');
t($history() === $HIST0, 'task history, external ids, ownership, approvals and events are unchanged');
t(M::hiraChecksum($pdo) === $HIRA0, 'Hira\'s row is byte-for-byte unchanged');
$bk = json_decode((string)$one("SELECT svalue FROM settings WHERE skey='nora_master_040_backup'"), true);
t(($bk['agent_id'] ?? 0) === $NORA && ($bk['old_slug'] ?? '') === 'nora-ai-csr' && ($bk['old_department'] ?? '') === 'Customer Support' && ($bk['status_at_rename'] ?? '') === 'paused' && ($bk['dept_created'] ?? -1) === 1 && ($bk['hira_checksum'] ?? '') === $HIRA0, 'backup row holds the previous values');
t((int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 1 && (int)$one("SELECT COUNT(*) FROM ai_departments WHERE slug='ai-operations' AND name='AI Operations' AND requires IS NULL") === 1, '040 recorded; AI Operations department added');
[$c, $o] = $runner(["--manifest=$good"]); t($c === 0 && str_contains($o, 'already applied'), 'idempotent: a second run says "already applied" and writes nothing');
[, $again] = $run([$php, 'database/migrate.php']); t(str_contains($again, 'skip    040_nora_ai_master.php') && !preg_match('/error|exception/i', $again), 'migrate.php afterwards: 040 skipped');

// ---------------------------------------------------------------- identity after 040
g('Identity after 040: canonical slug + legacy alias');
t((int)(Agents::findBySlug('nora-ai-master')['id'] ?? 0) === $NORA && (int)(Agents::findBySlug('nora-ai-csr')['id'] ?? 0) === $NORA && (int)(Agents::findBySlug('NORA-AI-CSR')['id'] ?? 0) === $NORA, 'both slugs resolve to the same row');
t((Agents::findBySlug('nora-ai-csr')['slug'] ?? '') === 'nora-ai-master', 'the alias returns the canonical row (canonical slug)');
t(CB::isNora(['agent' => 'nora-ai-csr']) && CB::isNora(['agent' => 'nora-ai-master']), 'both slugs are Nora');
$hb = Agents::handleApi(['agent' => 'nora-ai-csr', 'action' => 'heartbeat']); t($hb[0] === 200 && $hb[1]['agent'] === 'nora-ai-master', 'heartbeat with the old slug answers with the canonical slug');
$gt = Agents::handleApi(['agent' => 'nora-ai-csr', 'action' => 'get', 'external_id' => $hu]); $gn = Agents::handleApi(['agent' => 'nora-ai-master', 'action' => 'get', 'external_id' => $hu]);
t($gt[0] === 200 && $gn[0] === 200 && $gt[1]['task']['id'] === $ht && $gn[1]['task']['id'] === $ht, 'old task lookup works with either slug (same task, same external id)');
foreach (['nora-ai-csr', 'nora-ai-master'] as $sl) { $r = Agents::handleApi(['agent' => $sl, 'external_id' => 'n040-new', 'status' => 'running', 'title' => 'x']); t($r[0] === 409 && ($r[1]['reason'] ?? '') === 'paused', "paused Nora: a task report as $sl → 409 paused, nothing written"); }
t((int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id='n040-new'") === 0, 'no task row created by the refused reports');
t(Agents::slugFor('Nora AI Master') === 'nora-ai-master-2' && Agents::slugFor('Nora AI CSR') === 'nora-ai-csr-2', 'S11: both Nora slugs stay reserved after 040');

g('Credentials and cross-agent rules with either slug');
foreach (['nora-ai-csr', 'nora-ai-master'] as $sl) {
    t(NoraTaskAuth::refusal(['agent' => $sl], $NORASEC) === null, "Nora secret + $sl → allowed");
    $r = NoraTaskAuth::refusal(['agent' => $sl], $SHARED); t(($r[0] ?? 0) === 401 && ($r[1]['reason'] ?? '') === 'nora_auth_required', "shared secret + $sl → 401 nora_auth_required (the old slug cannot dodge Nora's credential)");
}
$r = NoraTaskAuth::refusal(['agent' => 'fx-sales'], $NORASEC); t(($r[0] ?? 0) === 403 && ($r[1]['reason'] ?? '') === 'agent_not_allowed_for_credential', 'Nora secret + another agent → 403 (no impersonation)');
$r = NoraTaskAuth::refusal(['agent' => 'hira-csr-agent'], $NORASEC); t(($r[0] ?? 0) === 403, 'Nora secret + Hira → 403');
t(NoraTaskAuth::verify('wrong-secret') === false && NoraTaskAuth::verify(null) === false, 'invalid credentials are rejected');
$setStatus('active');
$pt = 'n040-sales-parent'; $exec("INSERT INTO ai_agent_tasks (agent_id,external_id,title,kind,status,created_at,updated_at) VALUES (?,?,'p','x','running',NOW(),NOW())", [$SALES, $pt]);
foreach (['nora-ai-csr', 'nora-ai-master'] as $sl) {
    $r = Agents::handleApi(['agent' => $sl, 'external_id' => 'n040-child', 'status' => 'running', 'title' => 'c', 'parent' => ['agent' => 'fx-sales', 'external_id' => $pt]]);
    t($r[0] === 403 && ($r[1]['reason'] ?? '') === 'cross_agent', "$sl under another agent's parent → 403 cross_agent");
    $r = Agents::handleApi(['agent' => $sl, 'action' => 'log', 'message' => 'x', 'to_agent' => 'fx-sales']); t($r[0] === 403, "$sl hand-off line into another agent's feed → 403");
}
$setStatus('paused');
$pdo->exec("DELETE FROM ai_agent_tasks WHERE external_id IN ('$pt','n040-child')");

g('Outgoing contract after 040 (T-H8)');
$pl = Cmd::payload(['agent_id' => $NORA, 'user_id' => null, 'audio_path' => null, 'command_uuid' => 'n040-out', 'instruction' => 'x', 'input_type' => 'text', 'run' => 1, 'created_at' => date('Y-m-d H:i:s'),
    'audio_mime' => null, 'routing_method' => 'selected', 'routing_reason' => null, 'department' => 'AI Operations', 'requested_department' => null]);
$f = SIG::fieldsFromBody($pl, (string)$pl['event_id'], (string)$pl['report']['url']);
t(($pl['agent']['slug'] ?? '') === 'nora-ai-master' && $f['agent_slug'] === 'nora-ai-master' && str_contains(SIG::signingString('1700000000', $f), "\nnora-ai-master\n"), 'dispatched body and its signed string carry the canonical slug');

// ---------------------------------------------------------------- HMAC transition T-H1…T-H7 (mode forced to required in THIS process only)
g('Callback HMAC transition T-H1…T-H7 (test process only; mode OFF everywhere else)');
$gate = function (array $in, ?string $signedAgent = null, string $eid = 'n040-evt-0001', ?string $ts = null) use ($HKEY) {
    $ts ??= (string)time(); $sIn = $signedAgent === null ? $in : ['agent' => $signedAgent] + $in;
    $sig = SIG::signCallback($HKEY, $ts, SIG::callbackFields($sIn, $eid));
    return CB::gate($in, ['HTTP_X_AWAN_CALLBACK_SIGNATURE' => $sig, 'HTTP_X_AWAN_TIMESTAMP' => $ts, 'HTTP_X_AWAN_EVENT_ID' => $eid]);
};
$off = CB::gate(['agent' => 'nora-ai-csr', 'external_id' => 'x', 'status' => 'running'], []); t($off['respond'] === null && $off['claim'] === null && CB::mode() === 'off', 'mode OFF (the setting of this environment): the gate does nothing, for either slug');
putenv('N8N_AI_TASKS_CALLBACK_HMAC=required');
$r = $gate(['agent' => 'nora-ai-csr', 'external_id' => 'n040-h2', 'status' => 'running'], null, 'n040-evt-h2'); t($r['respond'] === null && $r['claim'] !== null, 'T-H2 old slug, signed over the old slug → valid, treated as Nora');
$r = $gate(['agent' => 'nora-ai-master', 'external_id' => 'n040-h3', 'status' => 'running'], null, 'n040-evt-h3'); t($r['respond'] === null && $r['claim'] !== null, 'T-H3 new slug, signed over the new slug → valid');
$r = $gate(['agent' => 'nora-ai-master', 'external_id' => 'n040-h4', 'status' => 'running'], 'nora-ai-csr', 'n040-evt-h4'); t(($r['respond'][0] ?? 0) === 401 && ($r['respond'][1]['reason'] ?? '') === 'invalid_signature', 'T-H4 body slug ≠ signed slug → 401 invalid_signature (nothing is normalised or re-signed)');
$r = $gate(['agent' => 'nora-ai-csr', 'external_id' => 'n040-h4b', 'status' => 'running'], 'nora-ai-master', 'n040-evt-h4b'); t(($r['respond'][0] ?? 0) === 401, 'T-H4 the reverse → 401');
$ts = (string)time(); $in6 = ['agent' => 'nora-ai-master', 'external_id' => 'n040-h6', 'status' => 'running']; $sig6 = SIG::signCallback($HKEY, $ts, SIG::callbackFields($in6, 'n040-evt-h6'));
$srv = ['HTTP_X_AWAN_CALLBACK_SIGNATURE' => $sig6, 'HTTP_X_AWAN_TIMESTAMP' => $ts, 'HTTP_X_AWAN_EVENT_ID' => 'n040-evt-h6'];
$a1 = CB::gate($in6, $srv); $a2 = CB::gate($in6, $srv); t($a1['claim'] !== null && ($a2['respond'][0] ?? 0) === 200 && ($a2['respond'][1]['duplicate'] ?? false) === true, 'T-H6 the same signed callback twice → second is 200 duplicate');
$a3 = CB::gate(['agent' => 'nora-ai-csr'] + $in6, $srv); t(($a3['respond'][0] ?? 0) === 401, 'T-H7 the same signature re-sent with the other slug → 401');
$r = $gate(['agent' => 'nora-ai-master', 'external_id' => 'n040-h0', 'status' => 'running'], null, 'n040-evt-h0', (string)(time() - 3600)); t(($r['respond'][1]['reason'] ?? '') === 'expired_timestamp', 'an expired timestamp is still refused');
$ts = (string)time(); $in5 = ['agent' => 'nora-ai-csr', 'external_id' => 'n040-h5', 'status' => 'failed', 'error' => 'stuck'];
$sig5 = SIG::signCallback($HKEY, $ts, SIG::callbackFields($in5, '', 'n040-run-h5'));
$r = CB::gate($in5, ['HTTP_X_AWAN_CALLBACK_SIGNATURE' => $sig5, 'HTTP_X_AWAN_TIMESTAMP' => $ts, 'HTTP_X_AWAN_EVENT_ID' => '', 'HTTP_X_AWAN_CALLBACK_VERSION' => '2', 'HTTP_X_AWAN_RUN_EVENT_ID' => 'n040-run-h5']);
t($r['respond'] === null && $r['claim'] !== null, 'T-H5 v2 recovery callback with the old slug, signed over it → valid');
putenv('N8N_AI_TASKS_CALLBACK_HMAC=off');
t(CB::mode() === 'off', 'mode back to OFF; no migration or runner reads or writes the HMAC mode');

// ---------------------------------------------------------------- concurrency vs 040 (RR and RC)
$child = function (string $scenario, array $args, string $iso) use ($php, $root, $env, $tmp) {
    $ready = $tmp . '/ready_' . bin2hex(random_bytes(6));
    $p = proc_open([$php, 'tests/agent_row_lock_child.php', $scenario, json_encode($args)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, ['ARL_ISO' => $iso, 'ARL_READY' => $ready] + $env);
    return [$p, $pp, $ready];
};
$finish = function (array $c): array { [$p, $pp] = $c; $o = stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); proc_close($p); $j = json_decode(trim((string)strrchr("\n" . trim($o), "\n")), true); return is_array($j) ? $j : ['ok' => null, 'raw' => $o . $e]; };
$lockWaits = fn(): int => (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchColumn();
$waitFor = function (callable $cond, int $ms = 60000): bool { for ($i = 0; $i < $ms / 50; $i++) { if ($cond()) return true; usleep(50000); } return false; };
$rollbackNow = function () use ($pdo) { M::rollback($pdo); };
$rb = M::rollback($pdo); t($rb === 'R-1' && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr', 'reset for the concurrency tests: R040 (library) restored the old identity');
foreach (['REPEATABLE READ', 'READ COMMITTED'] as $L) {
    $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL $L");
    g("Concurrency vs 040 · $L");
    // T-C1: a writer already holds the shared lock on Nora's row and inserts Nora work → 040 waits, then P8 sees it → refused
    $setStatus('paused'); $u = 'n040-hold-' . bin2hex(random_bytes(3)); $marker = "$tmp/hold_" . md5($L . 'c1');
    $c = $child('hold', ['agent' => $NORA, 'uuid' => $u, 'marker' => $marker, 'sleep_ms' => 1500], $L);
    $waitFor(fn() => is_file($marker)); $t0 = microtime(true); $why = '';
    try { M::apply($pdo, true); $why = 'NOT REFUSED'; } catch (NoraMasterRefused $e) { $why = implode('; ', $e->problems); }
    $ms = (int)((microtime(true) - $t0) * 1000); $finish($c);
    t($ms >= 500 && str_contains($why, 'P8') && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr', "T-C1 040 waited {$ms} ms for the writer's COMMIT, then P8 refused; nothing renamed");
    $pdo->exec("DELETE FROM ai_task_requests WHERE command_uuid=" . $pdo->quote($u));
    // T-C2 / T-C5 / T-C6: 040 holds its locks (hook before COMMIT) while a submission, a report and a resume start
    $setStatus('paused'); $res = [];
    $r = M::apply($pdo, true, null, null, function () use (&$res, $child, $finish, $waitFor, $lockWaits, $NORA, $L) {
        $c3 = $child('resume', ['agent' => $NORA], $L); $waitFor(fn() => is_file($c3[2]));
        $res['waited_resume'] = $waitFor(fn() => $lockWaits() > 0, 60000);   // the toggle's exclusive lock waits for 040's FOR UPDATE
        $res['c1'] = $finish($child('submit', ['instruction' => 'n040 race submit', 'agent' => $NORA], $L));   // while 040 holds its locks
        $res['c3'] = $c3;
    });
    $s1 = $res['c1']; $s3 = $finish($res['c3']);
    t($r === 'renamed' && ($s1['ok'] ?? null) === false && str_contains((string)($s1['error'] ?? ''), 'paused') && (int)$one("SELECT COUNT(*) FROM ai_task_requests WHERE instruction='n040 race submit'") === 0, 'T-C2 a submission while 040 holds its locks is refused (Nora paused); no command row');
    $after = $all("SELECT slug, status FROM ai_agents WHERE id=$NORA")[0];
    t($res['waited_resume'] && ($s3['result'] ?? 0) === 1 && $after['slug'] === 'nora-ai-master' && $after['status'] === 'active', 'T-C6 a resume during 040 waited; 040 renamed Nora while paused, then the resume applied to the renamed row');
    t((int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 1 && M::hiraChecksum($pdo) === $HIRA0 && $history() === $HIST0, '…040 committed once; Hira and the history unchanged');
    $setStatus('paused');
    $rep = $finish($child('report', ['body' => ['agent' => 'nora-ai-csr', 'external_id' => 'n040-race-rep', 'status' => 'running', 'title' => 'x']], $L));
    t(($rep['result'][0] ?? 0) === 409 && ($rep['result'][1]['reason'] ?? '') === 'paused' && (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id='n040-race-rep'") === 0, 'T-C5 a report after 040 with the old slug → 409 paused, nothing written');
    // T-C4: a queued Nora command makes 040 refuse (P8) and a paused Nora is never dispatched
    $rollbackNow(); $q = $exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,status,dispatch_status,next_attempt_at,created_at,updated_at) VALUES (?,NULL,'q','text',?,'queued','pending',NOW(),NOW(),NOW())", ['n040-c4-' . substr(md5($L), 0, 28), $NORA]);
    $d = $finish($child('dispatch', ['id' => $q], $L)); $why = '';
    try { M::apply($pdo, true); } catch (NoraMasterRefused $e) { $why = implode('; ', $e->problems); }
    t(($d['result'] ?? null) === false && str_contains($why, 'P8') && $one('SELECT dispatch_status FROM ai_task_requests WHERE id=?', [$q]) === 'pending', 'T-C4 paused Nora\'s queued command: not dispatched, and 040 refuses (not idle)');
    $pdo->exec("DELETE FROM ai_task_requests WHERE id=$q");
}
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

// ---------------------------------------------------------------- R040 through the runner
g('R040 through the runner (D1-R)');
$setStatus('paused');
[$c, $o] = $runner(["--manifest=$good"]); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m); [$c, $o] = $runner(['--apply', '--plan=' . ($m[1] ?? ''), "--manifest=$good"]);
t($c === 0 && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-master', 'setup: 040 applied again (the runner is repeatable after a rollback)');
$setStatus('active'); [$c, $o] = $runner(['--rollback']); t($c === 1 && str_contains($o, 'P5') && str_contains($o, 'state: R-1'), 'R-1 with Nora active → BLOCKED (never changes the status)');
$setStatus('paused');
$pdo->exec("UPDATE settings SET svalue='nora' WHERE skey='ai_command_routing'"); [$c, $o] = $runner(['--rollback']); t($c === 1 && str_contains($o, 'not direct'), 'R-1 with routing nora → BLOCKED');
$pdo->exec("UPDATE settings SET svalue='direct' WHERE skey='ai_command_routing'");
$before = $snap(); try { M::rollback($pdo, str_repeat('0', 64)); $w = 'NOT REFUSED'; } catch (NoraMasterRefused $e) { $w = implode(';', $e->problems); }
t(str_contains($w, 'Hira') && $snap() === $before, 'R-1 refused when Hira changed since the dry-run; nothing written');
[$c, $o] = $runner(['--rollback']); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m); $RT = $m[1] ?? '';
t($c === 0 && str_contains($o, 'state: R-1') && $RT !== '', 'rollback dry-run: R-1, plan token');
[$c, $o] = $runner(['--rollback', "--plan=$RT"]);
t($c === 0 && str_contains($o, 'R040 result: R-1') && str_contains($o, 'post-check: PASS'), 'R040: restored, post-check PASS');
$n = $all("SELECT * FROM ai_agents WHERE id=$NORA")[0];
t($n['slug'] === 'nora-ai-csr' && $n['department'] === 'Customer Support' && $n['name'] === $bk['old_name'] && $n['role'] === $bk['old_role'] && $n['status'] === 'paused', 'exact previous values restored; still paused');
t((int)$one("SELECT COUNT(*) FROM ai_departments WHERE slug='ai-operations'") === 0 && $one("SELECT COUNT(*) FROM settings WHERE skey='nora_master_040_backup'") == 0 && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 0, 'department (created by 040, unused) removed; backup and 040 record removed');
t($history() === $HIST0 && M::hiraChecksum($pdo) === $HIRA0, 'history and Hira unchanged by R040');
[$c, $o] = $runner(['--rollback']); t($c === 0 && str_contains($o, 'already rolled back'), 'R-3: a second rollback is a no-op');
$pdo->exec("INSERT INTO migrations (name) VALUES ('040_nora_ai_master.php')");
[$c, $o] = $runner(['--rollback']); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m); [$c2, $o2] = $runner(['--rollback', '--plan=' . ($m[1] ?? '')]);
t(str_contains($o, 'state: R-2') && $c2 === 0 && str_contains($o2, 'R040 result: R-2') && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 0, 'R-2: record left behind → record-only cleanup');
$pdo->exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('nora-ai-master','Second','x','AI Operations','n8n','paused',99,NOW())");
$before = $snap(); [$c, $o] = $runner(['--rollback']); t($c === 1 && str_contains($o, 'state: R-4') && $snap() === $before, 'R-4: both slugs present → refused, nothing written');
$pdo->exec("DELETE FROM ai_agents WHERE slug='nora-ai-master' AND name='Second'");

g('R1: migrate.php never applies 040 outside development (production = the runner only)');
// Two temporary probe migrations around 040 (removed below and at shutdown) prove that deferring 040 never blocks or reorders the others.
$probes = ["$root/database/migrations/039_zz_r1_probe_before.php" => 'r1_probe_before', "$root/database/migrations/041_zz_r1_probe_after.php" => 'r1_probe_after'];
register_shutdown_function(function () use ($probes) { foreach ($probes as $f => $k) @unlink($f); });
foreach ($probes as $f => $k) file_put_contents($f, "<?php\n// temporary probe written by tests/nora_master_transition.php (R1); deleted when the test ends\nreturn static function (PDO \$pdo) { \$pdo->exec(\"INSERT INTO settings (skey,svalue) VALUES ('$k','ran')\"); };\n");
$resetProbes = function () use ($probes, $pdo) { foreach ($probes as $f => $k) { $pdo->exec("DELETE FROM settings WHERE skey='$k'"); $pdo->exec("DELETE FROM migrations WHERE name='" . basename($f) . "'"); } };
$probesRan = fn() => (int)$one("SELECT COUNT(*) FROM settings WHERE skey IN ('r1_probe_before','r1_probe_after') AND svalue='ran'") === 2
    && (int)$one("SELECT COUNT(*) FROM migrations WHERE name IN ('039_zz_r1_probe_before.php','041_zz_r1_probe_after.php')") === 2;
$inOrder = fn(string $o, string $mid) => ($a = strpos($o, 'applied 039_zz_r1_probe_before.php')) !== false && ($b = strpos($o, $mid)) !== false && ($c = strpos($o, 'applied 041_zz_r1_probe_after.php')) !== false && $a < $b && $b < $c;
t(M::classify(M::observe($pdo))['state'] === 'ready', 'Nora is paused and idle: 040 would be ready, so only the environment decides');
$envCases = ['production', 'Production', 'PROD', ' live ', 'staging'];
if (!is_file("$root/.env")) $envCases[] = '';   // APP_ENV not set at all (production .env files carry none); only checkable without a local .env
foreach ($envCases as $ae) {
    $label = $ae === '' ? 'APP_ENV not set' : "APP_ENV='$ae'";
    $resetProbes(); $S = $snap();
    [$c, $o] = $run([$php, 'database/migrate.php'], ['APP_ENV' => $ae]);
    t($c === 0 && str_contains($o, 'defer   040_nora_ai_master.php') && str_contains($o, 'automatic 040 is disabled outside development') && !str_contains($o, 'applied 040_') && !preg_match('/error|exception/i', $o),
        "$label: migrate.php defers 040 although Nora is paused and idle");
    t($snap() === $S && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr' && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 0, "$label: nothing of 040 written or recorded");
    t($probesRan() && $inOrder($o, 'defer   040_nora_ai_master.php'), "$label: the migrations before and after 040 still ran, in order");
}
$prev = getenv('APP_ENV'); putenv('APP_ENV=production'); $S = $snap(); $r = M::forMigrate($pdo); putenv("APP_ENV=$prev");
t(is_string($r) && str_starts_with($r, 'deferred') && $snap() === $S, 'forMigrate() itself returns "deferred" in production before touching the database');
t(M::autoApplyAllowed() === true && M::AUTO_APPLY_ENVS === ['testing', 'local', 'development', 'dev'], 'autoApplyAllowed(): true only for the explicit development allow-list (APP_ENV=testing in this process)');
// The dedicated runner keeps every guard and still works in production
$PROD = ['APP_ENV' => 'production'];
[$c, $o] = $runner([], $PROD); t($c === 1 && str_contains($o, 'no --manifest given'), 'runner (APP_ENV=production) dry-run without a manifest: BLOCKED');
[$c, $o] = $runner(["--manifest=$good"], $PROD); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m); $PT = $m[1] ?? '';
t($c === 0 && $PT !== '' && str_contains($o, 'state: ready'), 'runner (APP_ENV=production) dry-run: ready, plan token printed, nothing written');
[$c, $o] = $runner(['--apply', "--manifest=$good"], $PROD); t($c === 1 && str_contains($o, 'needs --plan'), 'runner (production) --apply without --plan → refused');
[$c, $o] = $runner(['--apply', '--plan=' . str_repeat('d', 64), "--manifest=$good"], $PROD); t($c === 1 && str_contains($o, 'plan token differs') && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr', 'runner (production) wrong plan token → refused, nothing written');
[$c, $o] = $runner(['--apply', "--plan=$PT", "--manifest=$mod"], $PROD); t($c === 1 && str_contains($o, 'modified: app/Services/AgentRowLock.php'), 'runner (production) modified ARL file in the manifest → refused');
$setStatus('active'); [$c, $o] = $runner(['--apply', "--plan=$PT", "--manifest=$good"], $PROD); $setStatus('paused');
t($c === 1 && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-csr', 'runner (production) Nora resumed after the dry-run → refused (P5 / token), nothing written');
[$c, $o] = $runner(["--manifest=$good"], $PROD); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m);
[$c, $o] = $runner(['--apply', '--plan=' . ($m[1] ?? ''), "--manifest=$good"], $PROD);
t($c === 0 && str_contains($o, '040 result: renamed') && str_contains($o, 'post-check: PASS') && $one("SELECT status FROM ai_agents WHERE id=$NORA") === 'paused', 'runner (production) with manifest + fresh plan token: 040 applied, Nora still paused');
[, $o] = $run([$php, 'database/migrate.php'], $PROD); t(str_contains($o, 'skip    040_nora_ai_master.php'), 'after the runner, migrate.php (production) just skips 040');
M::rollback($pdo);
// Non-production keeps the approved design: an explicit development environment applies 040 once Nora is paused and idle
$resetProbes(); [$c, $o] = $run([$php, 'database/migrate.php'], ['APP_ENV' => 'local']);
t(str_contains($o, 'applied 040_nora_ai_master.php') && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-master' && $one("SELECT status FROM ai_agents WHERE id=$NORA") === 'paused' && $probesRan() && $inOrder($o, 'applied 040_nora_ai_master.php'),
    'APP_ENV=local: migrate.php applies 040 (paused, idle) between the other migrations');
M::rollback($pdo); $setStatus('active'); $resetProbes(); $S = $snap();
[$c, $o] = $run([$php, 'database/migrate.php'], ['APP_ENV' => 'local']);
t(str_contains($o, 'defer   040_nora_ai_master.php') && str_contains($o, 'P5') && $snap() === $S && $probesRan(), 'APP_ENV=local with Nora active: 040 deferred by P5 (as approved), other migrations ran');
$setStatus('paused');
foreach ($probes as $f => $k) @unlink($f); $resetProbes();
t(!glob("$root/database/migrations/*_r1_probe_*.php"), 'probe migrations removed');

g('Record-only recovery (D1-A) and the local migrate.php path');
M::apply($pdo, true); $pdo->exec("DELETE FROM migrations WHERE name='040_nora_ai_master.php'");
[$c, $o] = $runner(["--manifest=$good"]); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m);
t(str_contains($o, 'state: record_only'), 'renamed + backup but not recorded → state record_only');
[$c, $o] = $runner(['--apply', '--plan=' . ($m[1] ?? ''), "--manifest=$good"]);
t($c === 0 && str_contains($o, '040 result: recorded') && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'") === 1 && $one("SELECT status FROM ai_agents WHERE id=$NORA") === 'paused', 'record-only: only the migrations row is written');
M::rollback($pdo);
[, $mm] = $run([$php, 'database/migrate.php']);
t(str_contains($mm, 'applied 040_nora_ai_master.php') && $one("SELECT slug FROM ai_agents WHERE id=$NORA") === 'nora-ai-master' && $one("SELECT status FROM ai_agents WHERE id=$NORA") === 'paused', 'migrate.php applies 040 once Nora is paused and idle (and records it)');
M::rollback($pdo);
[$c, $o] = $runner(['--quiesced', '--confirm-maintenance']); preg_match('/plan token: ([0-9a-f]{64})/', $o, $m);
[$c, $o] = $runner(['--apply', '--plan=' . ($m[1] ?? ''), '--quiesced', '--confirm-maintenance']);
t($c === 0 && str_contains($o, 'NOT CHECKED — quiesced') && str_contains($o, 'post-check: PASS'), 'quiesced mode (owner choice): two idle checks, then 040 (manifest not checked, reported)');
M::rollback($pdo);

g('Safety');
t(M::hiraChecksum($pdo) === $HIRA0, "Hira's row (every column) unchanged across 040, R040 and the whole run");
t($one("SELECT status FROM ai_agents WHERE id=$NORA") === 'paused' && (int)$one("SELECT COUNT(*) FROM ai_agents WHERE id<>$NORA AND slug IN ('nora-ai-csr','nora-ai-master')") === 0, 'Nora paused at the end; never duplicated');
$src = file_get_contents("$root/app/Services/NoraMasterMigration.php") . file_get_contents("$root/bin/prod_nora_master_040.php") . file_get_contents("$root/database/migrations/040_nora_ai_master.php");
t(!preg_match('/\bSET\s+(?:(?!\bWHERE\b)[^;"])*\bstatus\s*=/i', $src) && !preg_match('/\b(ALTER|CREATE|DROP|TRUNCATE)\s+TABLE\b/i', $src), '040/R040/runner never assign status and contain no DDL');
t(!preg_match('/N8N_AI_TASKS_CALLBACK_HMAC|\.env\b.*(write|put)/i', file_get_contents("$root/app/Services/NoraMasterMigration.php") . file_get_contents("$root/bin/prod_nora_master_040.php")), 'no migration or runner code touches the HMAC mode or .env');

echo "\n" . ($fail ? 'FAIL' : 'PASS') . ": $pass checks passed, $fail failed\n";
exit($fail ? 1 : 0);
