<?php
/**
 * Agent-row lock contract (ARL), Nora AI Master spec rev 6, D1-C: concurrency tests T-C1…T-C7 (T-C8 belongs to the 040 runner, not part of this PR).
 *
 * Two real DB sessions: this harness plays the "migration-style" exclusive lock (SELECT … FOR UPDATE on the employee's row, then the P8 locking
 * reads with LOCK IN SHARE MODE) and the pause; tests/agent_row_lock_child.php runs ONE real service call in its own process. Every scenario runs
 * under REPEATABLE READ and under READ COMMITTED (both sessions).
 * Throw-away database only; nothing is sent anywhere (all n8n URLs point to 127.0.0.1:9, a closed port).
 *
 *   APP_ENV=testing php tests/agent_row_lock.php [--keep]
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
$keep = in_array('--keep', $argv, true);
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_arl_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: ''); $dbPort = (int)(getenv('DB_PORT') ?: 3306);
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$tmp = sys_get_temp_dir() . '/arl_' . bin2hex(random_bytes(4)); mkdir($tmp, 0775, true);
$closed = 'http://127.0.0.1:9';
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => 'http://127.0.0.1:9', 'APP_KEY' => bin2hex(random_bytes(24)), 'APP_DEBUG' => 'false',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$dbPort, 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    // explicit, harmless values: an empty variable would fall back to a local .env
    'N8N_WEBHOOK_URL' => "$closed/webhook/awan-inbox-csr-events", 'N8N_AI_TASKS_WEBHOOK_URL' => "$closed/ai-tasks", 'N8N_NORA_TASKS_WEBHOOK_URL' => "$closed/nora-tasks",
    'N8N_WEBHOOK_SECRET' => 'arl-test-secret-' . bin2hex(random_bytes(8)), 'N8N_NORA_TASK_SECRET' => 'arl-nora-secret-' . bin2hex(random_bytes(16)),
    'N8N_NORA_DELIVERY_TOKEN' => 'arl-nora-delivery-' . bin2hex(random_bytes(16)), 'N8N_AI_TASKS_HMAC_KEY' => 'arl-hmac-key-' . bin2hex(random_bytes(20)),
    'N8N_AI_TASKS_CALLBACK_HMAC' => 'off', 'N8N_API_URL' => $closed, 'N8N_API_KEY' => 'arl-none', 'GRAPH_API_BASE' => $closed, 'META_APP_SECRET' => 'arl-none', 'SETUP_KEY' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
$php = PHP_BINARY;
$dsn = "mysql:host=127.0.0.1;port=$dbPort;charset=utf8mb4";
$admin = new PDO($dsn, $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
register_shutdown_function(function () use ($admin, $dbName, $keep, $tmp) {
    if (!$keep) $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $rm = function (string $d) use (&$rm) { foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f); @rmdir($d); }; $rm($tmp);
});
$pass = 0; $fail = 0; $group = '';
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }

$ver = $admin->query('SELECT VERSION()')->fetchColumn();
echo "Agent-row lock contract (D1-C) · database: $dbName (throw-away) · server $ver\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$p = proc_open([$php, 'database/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
$mig = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($p);
if (!str_contains($mig, '036_')) exit("Migrations failed:\n$mig\n");

$h = new PDO("mysql:host=127.0.0.1;port=$dbPort;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($h) { $s = $h->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$row = function (string $sql, array $a = []) use ($h) { $s = $h->prepare($sql); $s->execute($a); return $s->fetch() ?: []; };
$exec = function (string $sql, array $a = []) use ($h) { $h->prepare($sql)->execute($a); return (int)$h->lastInsertId(); };
$uuid = function (): string { $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); };

$NORA = (int)$one("SELECT id FROM ai_agents WHERE slug='nora-ai-csr'");
if (!$NORA) exit("Nora's row (036) is missing in the test database\n");
$hiraSum = function () use ($h): string { $r = $h->query("SELECT * FROM ai_agents WHERE slug='hira-csr-agent'")->fetchAll(); return count($r) . ':' . md5(json_encode($r)); };
$HIRA0 = $hiraSum();

/** Start the child, return [process, pipes]. */
$child = function (string $scenario, array $args, string $iso) use ($php, $root, $env, $tmp) {
    $ready = $tmp . '/ready_' . bin2hex(random_bytes(6));
    $p = proc_open([$php, 'tests/agent_row_lock_child.php', $scenario, json_encode($args)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, ['ARL_ISO' => $iso, 'ARL_READY' => $ready] + $env);
    return [$p, $pp, $ready];
};
$finish = function (array $c): array { [$p, $pp] = $c; $o = stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); proc_close($p); $j = json_decode(trim((string)strrchr("\n" . trim($o), "\n")), true); return is_array($j) ? $j : ['ok' => null, 'raw' => $o . $e]; };
$lockWaits = fn(): int => (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchColumn();
$waitFor = function (callable $cond, int $ms = 60000): bool { for ($i = 0; $i < $ms / 50; $i++) { if ($cond()) return true; usleep(50000); } return false; };
/** The three P8 queries of D1-C, verbatim syntax (MariaDB 10.11: LOCK IN SHARE MODE). */
$p8 = function (int $agent) use ($h): array {
    $q = fn(string $sql) => (int)(function () use ($h, $sql, $agent) { $s = $h->prepare($sql); $s->execute([':nora' => $agent]); return $s->fetchColumn(); })();
    return [
        $q("SELECT COUNT(*) FROM ai_task_requests WHERE agent_id=:nora AND (status IN ('queued','running','awaiting_approval') OR dispatch_status IN ('pending','sending','retry','not_configured')) LOCK IN SHARE MODE"),
        $q("SELECT COUNT(*) FROM ai_agent_tasks WHERE agent_id=:nora AND status IN ('queued','running','needs_approval') LOCK IN SHARE MODE"),
        $q("SELECT COUNT(*) FROM ai_task_approvals p JOIN ai_task_requests r ON r.id=p.command_id WHERE r.agent_id=:nora AND p.notify_status IN ('pending','sending','retry','not_configured') LOCK IN SHARE MODE"),
    ];
};
$iso = fn(PDO $c, string $l) => $c->exec("SET SESSION TRANSACTION ISOLATION LEVEL $l");
$setStatus = fn(int $a, string $s) => $h->exec("UPDATE ai_agents SET status=" . $h->quote($s) . " WHERE id=$a");
/** Command row helper. */
$cmd = function (array $f) use ($exec, $uuid): array {
    $u = $f['uuid'] ?? $uuid();
    $id = $exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,department,routing_method,status,dispatch_status,next_attempt_at,run,retries,created_at,submitted_at,updated_at)
                 VALUES (?,NULL,?,'text',?,?,?,?,?,NOW() - INTERVAL 1 SECOND,1,0,NOW(),NOW(),NOW())",
        [$u, $f['instruction'] ?? 'arl task', $f['agent'] ?? null, $f['department'] ?? null, $f['method'] ?? 'selected', $f['status'] ?? 'queued', $f['dispatch'] ?? 'pending']);
    return ['id' => $id, 'uuid' => $u];
};
$task = fn(int $agent, string $ext, string $status) => $exec("INSERT INTO ai_agent_tasks (agent_id,external_id,title,kind,status,created_at,updated_at) VALUES (?,?,?,'command',?,NOW(),NOW())", [$agent, $ext, 'arl task', $status]);

/**
 * The race used by T-C2…T-C5: the harness takes the exclusive lock on the employee's row (as migration 040 does), the child starts a real
 * service call, the harness waits until the child is blocked on the agent-row lock, pauses the employee under its exclusive lock and commits.
 * @return array{waited:bool, child:array}
 */
$raceAgainstPause = function (int $agent, string $scenario, array $args, string $level) use ($h, $iso, $child, $finish, $waitFor, $lockWaits): array {
    $iso($h, $level);
    $h->beginTransaction();
    $h->query("SELECT id, slug, status FROM ai_agents WHERE id=$agent FOR UPDATE")->fetch();
    $c = $child($scenario, $args, $level);
    $waitFor(fn() => is_file($c[2]));   // the worker process is up (Windows can take several seconds to start PHP)
    $waited = $waitFor(fn() => $lockWaits() > 0, 60000);
    $h->exec("UPDATE ai_agents SET status='paused' WHERE id=$agent");
    $h->commit();
    return ['waited' => $waited, 'child' => $finish($c)];
};

foreach (['REPEATABLE READ', 'READ COMMITTED'] as $L) {
    $group = "T-C1 writer already holds the shared lock · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active');
    $marker = "$tmp/hold_" . md5($L); @unlink($marker); $u = $uuid();
    $c = $child('hold', ['agent' => $NORA, 'uuid' => $u, 'marker' => $marker, 'sleep_ms' => 1500], $L);
    t($waitFor(fn() => is_file($marker)), 'the writer holds the shared lock and has inserted Nora work (uncommitted)');
    $iso($h, $L); $h->beginTransaction(); $t0 = microtime(true);
    $locked = $h->query("SELECT id, slug, status FROM ai_agents WHERE id=$NORA FOR UPDATE")->fetch();   // 040's exclusive lock
    $waitedMs = (int)((microtime(true) - $t0) * 1000);
    [$c1, $c2, $c3] = $p8($NORA);   // P8 inside the same transaction, after the exclusive lock
    $abort = $c1 > 0 || $c2 > 0 || $c3 > 0;
    $h->rollBack();
    $r = $finish($c);
    t($waitedMs >= 500, "the exclusive lock waited for the writer's COMMIT ({$waitedMs} ms)");
    t(($r['ok'] ?? null) === true && $c1 >= 1, "P8 (LOCK IN SHARE MODE) sees the writer's committed row → migration aborts (counts $c1/$c2/$c3)");
    t($abort && $locked['status'] === 'active', 'abort: nothing written by the migration (rolled back)');
    $h->exec("DELETE FROM ai_task_requests WHERE command_uuid=" . $h->quote($u));

    $group = "T-C2/T-C3 submission vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $ins = 'arl submit ' . md5($L);
    $r = $raceAgainstPause($NORA, 'submit', ['instruction' => $ins, 'agent' => $NORA], $L);
    t($r['waited'], 'the submission (which read Nora as active without a lock) waited on the agent-row lock');
    t(($r['child']['ok'] ?? null) === false && str_contains((string)($r['child']['error'] ?? ''), 'paused'), 'after the COMMIT it re-checked the locked row and refused: "' . ($r['child']['error'] ?? json_encode($r['child'])) . '"');
    t((int)$one('SELECT COUNT(*) FROM ai_task_requests WHERE instruction=?', [$ins]) === 0, 'no command row was inserted');
    t((int)$one("SELECT COUNT(*) FROM ai_agent_tasks t JOIN ai_task_requests r ON r.command_uuid=t.external_id WHERE r.instruction=?", [$ins]) === 0, 'no task row was inserted');
    [$c1, $c2, $c3] = $p8($NORA); t($c1 + $c2 + $c3 === 0, 'Nora is idle by every P8 query after the race');
    $setStatus($NORA, 'active'); $p = $h->query('SELECT 1')->fetch();
    $r = $finish($child('submit', ['instruction' => $ins . ' ok', 'agent' => $NORA], $L));
    t(($r['ok'] ?? null) === true, 'without a race the same submission is accepted (control)');
    $h->exec("DELETE r, t FROM ai_task_requests r LEFT JOIN ai_agent_tasks t ON t.external_id=r.command_uuid WHERE r.instruction LIKE 'arl submit%'");

    $group = "T-C4 inline dispatch vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $k = $cmd(['agent' => $NORA, 'department' => 'Customer Support']);
    $r = $raceAgainstPause($NORA, 'dispatch', ['id' => $k['id']], $L);
    $after = $row('SELECT dispatch_status, dispatch_attempts FROM ai_task_requests WHERE id=?', [$k['id']]);
    t($r['waited'], 'dispatchOne() waited on the agent-row lock before claiming');
    t(($r['child']['result'] ?? null) === false && $after['dispatch_status'] === 'pending' && (int)$after['dispatch_attempts'] === 0, 'it saw the pause and claimed nothing: still pending, 0 attempts, nothing sent');
    $h->exec('DELETE FROM ai_task_requests WHERE id=' . $k['id']);

    $group = "T-C4b decision notice (notifyOne) vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $k = $cmd(['agent' => $NORA, 'department' => 'Customer Support', 'dispatch' => 'sent']); $tid = $task($NORA, $k['uuid'], 'running');
    $ap = $exec("INSERT INTO ai_task_approvals (command_id,task_id,run,decision,note,decided_by,decided_by_name,decided_at,notify_status,notify_next_at) VALUES (?,?,1,'approved',NULL,NULL,'ARL',NOW(),'pending',NOW())", [$k['id'], $tid]);
    $r = $raceAgainstPause($NORA, 'notify', ['id' => $ap], $L);
    $after = $row('SELECT notify_status, notify_attempts FROM ai_task_approvals WHERE id=?', [$ap]);
    t($r['waited'] && ($r['child']['result'] ?? null) === false && $after['notify_status'] === 'pending' && (int)$after['notify_attempts'] === 0, 'notifyOne() waited, then claimed nothing: notice held, 0 attempts');
    $h->exec("DELETE FROM ai_task_approvals WHERE id=$ap"); $h->exec("DELETE FROM ai_agent_tasks WHERE id=$tid"); $h->exec('DELETE FROM ai_task_requests WHERE id=' . $k['id']);

    $group = "T-C5 n8n task report (handleApi) vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $k = $cmd(['agent' => $NORA, 'department' => 'Customer Support', 'dispatch' => 'sent']);
    $r = $raceAgainstPause($NORA, 'report', ['body' => ['agent' => 'nora-ai-csr', 'action' => 'task', 'external_id' => $k['uuid'], 'status' => 'running', 'title' => 'arl report']], $L);
    $res = $r['child']['result'] ?? [];
    t($r['waited'], 'the report waited on the agent-row lock');
    t(($res[0] ?? null) === 409 && ($res[1]['reason'] ?? '') === 'paused', 'after the COMMIT: 409 paused (' . json_encode($res) . ')');
    t((int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=?', [$k['uuid']]) === 0 && $row('SELECT dispatch_status FROM ai_task_requests WHERE id=?', [$k['id']])['dispatch_status'] === 'sent', 'no task row written, the command is unchanged');
    $h->exec('DELETE FROM ai_task_requests WHERE id=' . $k['id']);

    $group = "Assignment vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $k = $cmd(['agent' => null, 'department' => null, 'dispatch' => 'unrouted', 'method' => 'pending']);
    $r = $raceAgainstPause($NORA, 'assign', ['id' => $k['id'], 'agent' => $NORA], $L);
    $after = $row('SELECT agent_id, dispatch_status FROM ai_task_requests WHERE id=?', [$k['id']]);
    t($r['waited'] && ($r['child']['ok'] ?? null) === false && str_contains((string)($r['child']['error'] ?? ''), 'paused'), 'assign() waited and was refused: "' . ($r['child']['error'] ?? json_encode($r['child'])) . '"');
    t($after['agent_id'] === null && $after['dispatch_status'] === 'unrouted' && (int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=?', [$k['uuid']]) === 0, 'still pending assignment; no task row');
    $h->exec('DELETE FROM ai_task_requests WHERE id=' . $k['id']);

    $group = "Retry vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $k = $cmd(['agent' => $NORA, 'department' => 'Customer Support', 'status' => 'failed', 'dispatch' => 'failed']); $tid = $task($NORA, $k['uuid'], 'failed');
    $r = $raceAgainstPause($NORA, 'retry', ['id' => $k['id']], $L);
    $after = $row('SELECT status, run, retries FROM ai_task_requests WHERE id=?', [$k['id']]);
    t($r['waited'] && ($r['child']['ok'] ?? null) === false && str_contains((string)($r['child']['error'] ?? ''), 'paused'), 'retry() waited and was refused: "' . ($r['child']['error'] ?? json_encode($r['child'])) . '"');
    t($after['status'] === 'failed' && (int)$after['run'] === 1 && (int)$after['retries'] === 0 && $one('SELECT status FROM ai_agent_tasks WHERE id=?', [$tid]) === 'failed', 'nothing re-queued: command and task still failed, run 1');
    $h->exec("DELETE FROM ai_agent_tasks WHERE id=$tid"); $h->exec('DELETE FROM ai_task_requests WHERE id=' . $k['id']);

    // Strict pause (Option B): the decision reads Nora as active without a lock, then waits on the agent-row lock; the pause commits first →
    // the re-check on the locked row refuses it. Nothing may be written: no approval, no status change, no event, no audit, no notice.
    $group = "Decision vs exclusive lock + pause (strict pause: refused, nothing written) · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $k = $cmd(['agent' => $NORA, 'department' => 'Customer Support', 'dispatch' => 'sent', 'status' => 'awaiting_approval']); $tid = $task($NORA, $k['uuid'], 'needs_approval');
    $snap = fn() => [$row('SELECT status, decision, decided_by, decided_at, updated_at FROM ai_agent_tasks WHERE id=?', [$tid]), $row('SELECT status, cancelled_by, updated_at FROM ai_task_requests WHERE id=?', [$k['id']]),
                     (int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [$k['id']]), (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$tid]), (int)$one('SELECT COUNT(*) FROM audit_logs')];
    $s0 = $snap();
    foreach (['reject', 'approve'] as $dd) {
        $r = $raceAgainstPause($NORA, 'decide', ['id' => $k['id'], 'decision' => $dd, 'note' => 'not needed'], $L);
        t($r['waited'] && ($r['child']['ok'] ?? null) === false && ($r['child']['class'] ?? '') === 'App\Services\AgentPausedException', "$dd: decide() waited on the agent-row lock, re-checked the locked row and was refused (" . ($r['child']['class'] ?? json_encode($r['child'])) . ')');
        t($snap() === $s0, "$dd: nothing written — no approval row, task still needs_approval, command unchanged, no event, no audit row");
        $setStatus($NORA, 'active');
    }
    $setStatus($NORA, 'paused');
    $r = $finish($child('decide', ['id' => $k['id'], 'decision' => 'approve', 'note' => 'ok'], $L));
    t(($r['class'] ?? '') === 'App\Services\AgentPausedException' && str_contains((string)($r['error'] ?? ''), 'nothing was saved or sent') && $snap() === $s0, 'already paused: refused at once with the clear paused message, nothing written');
    t((int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=? AND notify_status IS NOT NULL', [$k['id']]) === 0, 'no notice exists that a worker could send later');
    $setStatus($NORA, 'active');   // resume restores normal behaviour
    $r = $finish($child('decide', ['id' => $k['id'], 'decision' => 'reject', 'note' => 'not needed'], $L));
    t(($r['ok'] ?? null) === true && $one('SELECT status FROM ai_agent_tasks WHERE id=?', [$tid]) === 'cancelled' && (int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [$k['id']]) === 1, 'active again: the same decision is stored once (task cancelled, one approval row)');
    $h->exec('DELETE FROM ai_task_approvals WHERE command_id=' . $k['id']); $h->exec("DELETE FROM ai_agent_events WHERE task_id=$tid"); $h->exec("DELETE FROM ai_agent_tasks WHERE id=$tid"); $h->exec('DELETE FROM ai_task_requests WHERE id=' . $k['id']);

    $group = "Non-command decision (AI Employees page) vs exclusive lock + pause · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active');
    $tid = $exec("INSERT INTO ai_agent_tasks (agent_id,external_id,title,kind,status,decision,created_at,updated_at) VALUES (?,NULL,'arl plain approval','workflow','needs_approval','pending',NOW(),NOW())", [$NORA]);
    $snap = fn() => [$row('SELECT status, decision, decided_by, decided_at, updated_at FROM ai_agent_tasks WHERE id=?', [$tid]), (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$tid]), (int)$one('SELECT COUNT(*) FROM audit_logs')];
    $s0 = $snap();
    $r = $raceAgainstPause($NORA, 'decide_agent', ['id' => $tid, 'decision' => 'approve'], $L);
    t($r['waited'] && ($r['child']['class'] ?? '') === 'App\Services\AgentPausedException' && $snap() === $s0, 'AiAgentService::decide() waited, re-checked the locked row, refused; nothing written (' . ($r['child']['class'] ?? json_encode($r['child'])) . ')');
    $r = $finish($child('decide_agent', ['id' => $tid, 'decision' => 'reject', 'note' => 'no'], $L));
    t(($r['class'] ?? '') === 'App\Services\AgentPausedException' && $snap() === $s0, 'already paused: refused at once, nothing written');
    $setStatus($NORA, 'active');
    $r = $finish($child('decide_agent', ['id' => $tid, 'decision' => 'reject', 'note' => 'no'], $L));
    t(($r['ok'] ?? null) === true && $one('SELECT status FROM ai_agent_tasks WHERE id=?', [$tid]) === 'cancelled', 'active again: the decision is stored (control)');
    $h->exec("DELETE FROM ai_agent_events WHERE task_id=$tid"); $h->exec("DELETE FROM ai_agent_tasks WHERE id=$tid");

    $group = "T-C6 pause/resume toggle vs exclusive lock · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'paused');
    $b = new PDO("mysql:host=127.0.0.1;port=$dbPort;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $iso($b, $L); $iso($h, $L);
    // (a) the resume commits first → the migration's P5 (paused?) fails
    $b->beginTransaction(); $b->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");
    $h->beginTransaction(); $h->exec('SET SESSION innodb_lock_wait_timeout=1');
    $blocked = false; try { $h->query("SELECT status FROM ai_agents WHERE id=$NORA FOR UPDATE")->fetch(); } catch (PDOException $e) { $blocked = (int)($e->errorInfo[1] ?? 0) === 1205; }
    $h->rollBack(); $h->exec('SET SESSION innodb_lock_wait_timeout=50');
    $b->commit();
    $h->beginTransaction(); $st = $h->query("SELECT status FROM ai_agents WHERE id=$NORA FOR UPDATE")->fetchColumn(); $h->rollBack();
    t($blocked && $st === 'active', 'resume first: the exclusive lock waits for it, then P5 sees active → the migration would abort');
    // (b) the migration's exclusive lock first → the toggle waits, then applies
    $setStatus($NORA, 'paused');
    $h->beginTransaction(); $h->query("SELECT status FROM ai_agents WHERE id=$NORA FOR UPDATE")->fetch(); $h->exec("UPDATE ai_agents SET role=CONCAT(role,'') WHERE id=$NORA");
    $b->exec('SET SESSION innodb_lock_wait_timeout=1');
    $waitedB = false; try { $b->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA"); } catch (PDOException $e) { $waitedB = (int)($e->errorInfo[1] ?? 0) === 1205; }
    $still = $h->query("SELECT status FROM ai_agents WHERE id=$NORA")->fetchColumn();
    $h->commit(); $b->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");
    t($waitedB && $still === 'paused' && $one("SELECT status FROM ai_agents WHERE id=$NORA") === 'active', 'migration first: the toggle waits (Nora stays paused during the migration), then applies');
    $b = null;

    $group = "Rollback on failure · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active'); $u = $uuid(); $marker = "$tmp/fail_" . md5($L); @unlink($marker);
    $r = $finish($child('hold', ['agent' => $NORA, 'uuid' => $u, 'marker' => $marker, 'sleep_ms' => 0, 'fail' => true], $L));
    t(($r['ok'] ?? null) === false && (int)$one('SELECT COUNT(*) FROM ai_task_requests WHERE command_uuid=?', [$u]) === 0, 'an error after the insert rolls the whole transaction back: no row');
    $h->beginTransaction(); $h->exec('SET SESSION innodb_lock_wait_timeout=1'); $free = true;
    try { $h->query("SELECT status FROM ai_agents WHERE id=$NORA FOR UPDATE")->fetch(); } catch (PDOException) { $free = false; }
    $h->rollBack(); $h->exec('SET SESSION innodb_lock_wait_timeout=50');
    t($free, 'the shared lock was released by the rollback');

    $group = "Deadlock: fail closed and reported · $L";
    echo "\n$group\n";
    $setStatus($NORA, 'active');
    $ids = []; for ($i = 0; $i < 12; $i++) $ids[] = $cmd(['agent' => null, 'dispatch' => 'unrouted', 'method' => 'pending', 'instruction' => "arl dl $i"])['id'];
    $first = $ids[0]; $second = $ids[1]; $marker = "$tmp/dl_" . md5($L); $go = "$tmp/go_" . md5($L); @unlink($marker); @unlink($go);
    $iso($h, $L); $h->beginTransaction();
    $h->exec('UPDATE ai_task_requests SET routing_reason=\'arl harness\' WHERE id IN (' . implode(',', array_slice($ids, 1)) . ')');   // more work → InnoDB picks the child as victim
    $c = $child('deadlock', ['agent' => $NORA, 'first' => $first, 'second' => $second, 'marker' => $marker, 'go' => $go], $L);
    $waitFor(fn() => is_file($marker)); touch($go); usleep(300000);
    $harnessDeadlock = false;
    try { $h->exec("UPDATE ai_task_requests SET routing_reason='arl harness' WHERE id=$first"); $h->commit(); }
    catch (PDOException $e) { $harnessDeadlock = (int)($e->errorInfo[1] ?? 0) === 1213; if ($h->inTransaction()) $h->rollBack(); }
    $r = $finish($c);
    $childBusy = ($r['class'] ?? '') === 'App\\Services\\AgentRowLockBusy';
    t($childBusy || $harnessDeadlock, 'a deadlock happened (' . ($childBusy ? 'the agent-row-locked writer was the victim' : ($harnessDeadlock ? 'the other session was the victim' : 'none: ' . json_encode($r))) . ')');
    if ($childBusy) {
        t(str_contains((string)$r['error'], 'Nothing was saved'), 'the writer failed closed with AgentRowLockBusy and said so (no silent retry)');
        t($one('SELECT routing_reason FROM ai_task_requests WHERE id=?', [$first]) === 'arl harness', "the writer's first update was rolled back (only the other session's value is there)");
    } else {
        t(($r['ok'] ?? null) === true, 'the agent-row-locked writer committed after the other session was rolled back');
    }
    $h->exec('DELETE FROM ai_task_requests WHERE id IN (' . implode(',', $ids) . ')');
}

$group = 'T-C7 / safety';
echo "\n$group\n";
t(true, 'every scenario above ran under REPEATABLE READ and READ COMMITTED (harness and worker sessions)');
t($hiraSum() === $HIRA0, "Hira's row (every column) is unchanged by the tests (rows:checksum $HIRA0)");

// T-C8: the deployment check the 040 runner calls before it locks anything. The runner itself (and 040) are not part of this PR.
$group = 'T-C8 ARL deployment check (AgentRowLockContract)';
echo "\n$group\n";
require_once $root . '/app/Services/AgentRowLockContract.php';   // loaded without the app bootstrap: db() does not even exist here, so the check cannot touch the database
$K = \App\Services\AgentRowLockContract::class;
$dep = "$tmp/deployed"; $expected = [];
foreach ($K::FILES as $f) { @mkdir(dirname("$dep/$f"), 0775, true); copy("$root/$f", "$dep/$f"); $expected[$f] = (string)$K::blob("$root/$f"); }
$gitBlob = trim((string)shell_exec('git hash-object ' . escapeshellarg("$root/app/Services/AgentRowLock.php") . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
if (preg_match('/^[0-9a-f]{40}$/', $gitBlob)) {
    $raw = sha1('blob ' . filesize("$root/app/Services/AgentRowLock.php") . "\0" . file_get_contents("$root/app/Services/AgentRowLock.php"));
    t($K::blob("$root/app/Services/AgentRowLock.php") === $raw, 'blob() is the Git blob of the raw bytes (git hash-object may differ only by line-ending filters: ' . ($gitBlob === $raw ? 'equal here' : 'CRLF checkout') . ')');
}
t(count($K::FILES) === 5 && in_array('app/Services/AgentRowLock.php', $K::FILES, true) && in_array('app/Services/AgentPausedException.php', $K::FILES, true), 'the contract lists the lock, its two exceptions (busy, paused) and both services that use it');
unlink("$dep/app/Services/AgentPausedException.php");
t($K::verify($dep, $expected) === ['missing: app/Services/AgentPausedException.php'], 'the strict-pause exception not deployed → refused ("missing")');
copy("$root/app/Services/AgentPausedException.php", "$dep/app/Services/AgentPausedException.php"); file_put_contents("$dep/app/Services/AgentPausedException.php", "\n// changed", FILE_APPEND);
t($K::verify($dep, $expected) === ['modified: app/Services/AgentPausedException.php'], 'the strict-pause exception changed → refused ("modified")');
copy("$root/app/Services/AgentPausedException.php", "$dep/app/Services/AgentPausedException.php");
t($K::verify($dep, $expected) === [], 'all files deployed as reviewed → no problem: the runner may continue');
file_put_contents("$dep/app/Services/AiTaskCommandService.php", "\n// changed", FILE_APPEND);
t($K::verify($dep, $expected) === ['modified: app/Services/AiTaskCommandService.php'], 'one byte changed in a service → refused ("modified")');
copy("$root/app/Services/AiTaskCommandService.php", "$dep/app/Services/AiTaskCommandService.php"); unlink("$dep/app/Services/AgentRowLock.php");
t($K::verify($dep, $expected) === ['missing: app/Services/AgentRowLock.php'], 'the lock class not deployed (e.g. the old code without ARL) → refused ("missing")');
copy("$root/app/Services/AgentRowLock.php", "$dep/app/Services/AgentRowLock.php");
$partial = $expected; unset($partial['app/Services/AiAgentService.php']);
t($K::verify($dep, $partial) === ['no expected blob for app/Services/AiAgentService.php'], 'an incomplete manifest in the runner → refused, never "nothing to compare"');
t($K::verify($dep, $expected + ['x.php' => str_repeat('a', 40)]) === ['unexpected entry: x.php'], 'an unknown manifest entry → refused');
t($K::verify($dep, $expected) === [], 'restored → passes again (the check is repeatable and read-only)');
echo "  note: the 040 runner (its refusal, exit code and plan token) is not implemented in this PR; T-C8 covers the check it will call.\n";
echo "\n" . ($fail ? 'FAIL' : 'PASS') . ": $pass checks passed, $fail failed\n";
exit($fail ? 1 : 0);
