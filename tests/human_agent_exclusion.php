<?php
/**
 * S1: human employees (Hira, hira-csr-agent) never receive AI workforce tasks: automatic routing, orchestrator candidates, explicit choice,
 * manual assignment, orchestrator adoption and dispatch all refuse them, without writing anything. Eligible AI employees keep receiving tasks,
 * paused ones do not, and Hira's own CSR reports keep working. Throw-away database only (<DB_NAME>_human_excl_test); nothing is sent anywhere
 * (every n8n URL points to 127.0.0.1:9, a closed port). Hira's row is compared byte for byte before and after.
 *
 *   APP_ENV=testing php tests/human_agent_exclusion.php [--keep]
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
$keep = in_array('--keep', $argv, true);
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_human_excl_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: ''); $dbPort = (int)(getenv('DB_PORT') ?: 3306);
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$closed = 'http://127.0.0.1:9';
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => $closed, 'APP_KEY' => bin2hex(random_bytes(24)), 'APP_DEBUG' => 'false',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$dbPort, 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    'N8N_WEBHOOK_URL' => "$closed/webhook/awan-inbox-csr-events", 'N8N_AI_TASKS_WEBHOOK_URL' => "$closed/ai-tasks", 'N8N_NORA_TASKS_WEBHOOK_URL' => "$closed/nora-tasks",
    'N8N_WEBHOOK_SECRET' => 'hx-shared-secret-' . bin2hex(random_bytes(8)), 'N8N_NORA_TASK_SECRET' => 'hx-nora-secret-' . bin2hex(random_bytes(16)),
    'N8N_NORA_DELIVERY_TOKEN' => 'hx-nora-delivery-' . bin2hex(random_bytes(16)), 'N8N_AI_TASKS_HMAC_KEY' => 'hx-hmac-key-' . bin2hex(random_bytes(20)),
    'N8N_AI_TASKS_CALLBACK_HMAC' => 'off', 'N8N_API_URL' => $closed, 'N8N_API_KEY' => 'hx-none', 'GRAPH_API_BASE' => $closed, 'META_APP_SECRET' => 'hx-none', 'SETUP_KEY' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
$admin = new PDO("mysql:host=127.0.0.1;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
register_shutdown_function(function () use ($admin, $dbName, $keep) { if (!$keep) $admin->exec("DROP DATABASE IF EXISTS `$dbName`"); });
$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }

echo "Human-agent exclusion (S1) · database: $dbName (throw-away) · server " . $admin->query('SELECT VERSION()')->fetchColumn() . "\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$p = proc_open([PHP_BINARY, 'database/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
$mig = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($p);
if (!str_contains($mig, '036_')) exit("Migrations failed:\n$mig\n");

require $root . '/app/bootstrap.php';
use App\Services\AiAgentService as Agents;
use App\Services\AiTaskCommandService as Cmd;
$pdo = db();
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

// ---------------------------------------------------------------- fixtures
$NORA = (int)$one("SELECT id FROM ai_agents WHERE slug IN ('nora-ai-csr','nora-ai-master')");
// Production has this record (created outside migrations): a human CSR agent, n8n platform, no source, active, Customer Support.
$exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('hira-csr-agent','Hira CSR Agent','Customer Support Representative','Customer Support','n8n','active',100,NOW())");
$HIRA = (int)$one("SELECT id FROM ai_agents WHERE slug='hira-csr-agent'");
$exec("INSERT INTO ai_agents (slug,name,role,department,description,responsibilities,platform,status,sort,created_at) VALUES ('hx-sales','Sales Agent','Sales Executive','Sales','Turns enquiries into admissions','quotes, pricing, leads, follow up','n8n','active',101,NOW())");
$SALES = (int)$one("SELECT id FROM ai_agents WHERE slug='hx-sales'");
// every other seeded employee is parked so routing is deterministic (Hira's row is never written)
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id NOT IN ($NORA,$HIRA,$SALES) AND status='active'");
// Hira's own heartbeat / task reports (from the existing Hira workflow, unchanged by S1) update last_seen_at; every other column must stay byte-identical
$hiraRow = fn() => hash('sha256', json_encode(array_map(fn($r) => array_diff_key($r, ['last_seen_at' => 1]), $all("SELECT * FROM ai_agents WHERE id=$HIRA"))));
$HIRA0 = $hiraRow();
$state = fn() => md5(json_encode([$all('SELECT * FROM ai_task_requests ORDER BY id'), $all('SELECT * FROM ai_agent_tasks ORDER BY id'), (int)$one('SELECT COUNT(*) FROM audit_logs'),
    $all('SELECT * FROM ai_agent_events ORDER BY id'), $all("SELECT * FROM ai_agents ORDER BY id")]));
$setStatus = fn(int $id, string $s) => $pdo->exec("UPDATE ai_agents SET status=" . $pdo->quote($s) . " WHERE id=$id");
$submit = function (string $instruction, int $agentId = 0, string $dept = '') {
    try { $r = Cmd::submit(array_filter(['instruction' => $instruction, 'agent_id' => $agentId ?: null, 'department' => $dept !== '' ? $dept : null]), 0); return ['row' => Cmd::row((int)$r['command']['id'])]; }
    catch (\InvalidArgumentException $e) { return ['error' => $e->getMessage()]; }
};
$hiraTasks = fn() => (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE agent_id=$HIRA");
$hiraCmds = fn() => (int)$one("SELECT COUNT(*) FROM ai_task_requests WHERE agent_id=$HIRA");
t($NORA > 0 && $HIRA > 0 && $SALES > 0 && (int)$one("SELECT COUNT(*) FROM ai_departments WHERE name IN ('Customer Support','Sales')") === 2, 'fixtures: Nora, Hira (human), a Sales AI agent; Customer Support and Sales departments exist');

// ---------------------------------------------------------------- 1–3
g('Hira is never a candidate or an automatic target (Customer Support / refund / customer tasks)');
t(Cmd::isHumanAgent(['slug' => 'hira-csr-agent']) && Cmd::isHumanAgent(['slug' => ' HIRA-CSR-AGENT ']) && !Cmd::isHumanAgent(['slug' => 'nora-ai-csr']) && !Cmd::isHumanAgent(null), 'isHumanAgent(): Hira (any case / spacing) yes; Nora and null no');
t(!in_array('hira-csr-agent', array_column(Cmd::candidates(), 'slug'), true) && in_array('hx-sales', array_column(Cmd::candidates(), 'slug'), true), 'candidates() (Command Center list, routing pool) excludes Hira, keeps the AI agents');
$cases = ['Customer Support' => 'Handle this customer support ticket and escalate if needed', 'refund' => 'Process the refund for order 1182 and reply', 'customer' => 'Answer the customer complaint about late delivery'];
$scenarios = ['Nora active in Customer Support' => function () {}, 'Nora paused (Hira is the only active Customer Support employee)' => fn() => $setStatus($NORA, 'paused'),
              'Nora moved to AI Operations (as after 040)' => fn() => $pdo->exec("UPDATE ai_agents SET department='AI Operations' WHERE id=$NORA")];
foreach ($scenarios as $label => $prep) {
    $setStatus($NORA, 'active'); $pdo->exec("UPDATE ai_agents SET department='Customer Support' WHERE id=$NORA"); $prep();
    foreach ($cases as $kind => $instr) {
        $r = Cmd::route($instr); $s = $submit($instr); $row = $s['row'] ?? null;
        t(($r['agent']['id'] ?? 0) !== $HIRA && !in_array('hira-csr-agent', $r['tied'] ?? [], true) && $row && (int)$row['agent_id'] !== $HIRA,
            "$label · $kind task: not routed to Hira (" . ($row ? ($row['routing_method'] . ' → ' . ($row['agent_id'] ? (int)$row['agent_id'] : 'pending')) : ($s['error'] ?? '?')) . ')');
    }
    foreach (['Customer Support'] as $d) { $s = $submit('Please look into this', 0, $d); t(isset($s['row']) && (int)$s['row']['agent_id'] !== $HIRA, "$label · department Customer Support chosen explicitly: not routed to Hira"); }
}
$setStatus($NORA, 'active'); $pdo->exec("UPDATE ai_agents SET department='Customer Support' WHERE id=$NORA");
$r = Cmd::route($cases['refund']); t(($r['agent']['id'] ?? 0) === $NORA, 'with Nora active in Customer Support, a refund task still goes to Nora (AI routing preserved)');
$setStatus($NORA, 'paused'); $sR = $submit($cases['customer']);
$pl = Cmd::payload($sR['row']); t(isset($pl['routing']['candidates']) && !in_array('hira-csr-agent', array_column($pl['routing']['candidates'], 'slug'), true), 'an unassigned task\'s orchestrator payload never lists Hira as a candidate');
t($hiraTasks() === 0 && $hiraCmds() === 0, 'after every routing case: no command and no task row for Hira');
$setStatus($NORA, 'active');

// ---------------------------------------------------------------- 4–5
g('Eligible AI agents still receive tasks; paused ones do not');
$s = $submit('Prepare a pricing quote for this admission lead and follow up');
t(isset($s['row']) && (int)$s['row']['agent_id'] === $SALES && in_array($s['row']['routing_method'], ['department', 'keyword'], true), 'a sales task is routed automatically to the active Sales AI agent');
$s = $submit('Summarise this', $SALES); t(isset($s['row']) && (int)$s['row']['agent_id'] === $SALES && $s['row']['routing_method'] === 'selected', 'an AI agent can still be chosen explicitly');
$s = $submit('Summarise the complaint', $NORA); t(isset($s['row']) && (int)$s['row']['agent_id'] === $NORA, 'Nora can still be chosen explicitly');
$setStatus($SALES, 'paused');
$s = $submit('Prepare a pricing quote for this admission lead and follow up'); t(isset($s['row']) && (int)$s['row']['agent_id'] !== $SALES, 'Sales agent paused: the sales task is not routed to it');
$S = $state(); $s = $submit('Summarise this', $SALES); t(str_contains($s['error'] ?? '', 'paused') && $state() === $S, 'explicitly choosing the paused Sales agent is refused, nothing written');
$setStatus($SALES, 'active');

// ---------------------------------------------------------------- 7: refusals write nothing
g('Refusing Hira writes nothing (no command, task, status, event or audit change)');
$S = $state(); $s = $submit('Answer this customer', $HIRA);
t(str_contains($s['error'] ?? '', 'human employee') && $state() === $S, 'explicit choice of Hira → refused with a clear message; no row, no audit entry');
$setStatus($NORA, 'paused'); $pend = $submit('Answer the customer complaint about late delivery')['row']; $setStatus($NORA, 'active');
t($pend && $pend['agent_id'] === null && $pend['dispatch_status'] === 'unrouted', 'setup: a task waiting in Pending assignment');
$S = $state(); $err = ''; try { Cmd::assign((int)$pend['id'], $HIRA, 0); } catch (\InvalidArgumentException $e) { $err = $e->getMessage(); }
t(str_contains($err, 'human employee') && $state() === $S, 'manual assignment of a pending task to Hira → refused; task, status and audit unchanged');
$S = $state(); $res = Agents::handleApi(['agent' => 'hira-csr-agent', 'external_id' => $pend['command_uuid'], 'status' => 'running', 'title' => 'x']);
t(($res[0] ?? 0) === 409 && $state() === $S, 'a report as Hira for a task still pending assignment → 409 (' . ($res[1]['reason'] ?? '?') . '), nothing written');
// an orchestrator task (no employee yet, sent to the shared webhook with its candidates): n8n must not be able to hand it to Hira
$b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); $orchU = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));   // a real command uuid (byUuid() only recognises this format)
$exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,department,routing_method,routing_reason,status,dispatch_status,next_attempt_at,run,retries,created_at,submitted_at,dispatched_at,updated_at)
       VALUES (?,NULL,'Answer the customer','text',NULL,NULL,'orchestrator','tied','queued','sent',NOW(),1,0,NOW(),NOW(),NOW(),NOW())", [$orchU]);
$S = $state(); $res = Agents::handleApi(['agent' => 'hira-csr-agent', 'external_id' => $orchU, 'status' => 'running', 'title' => 'x']);
t(($res[0] ?? 0) === 409 && ($res[1]['reason'] ?? '') === 'agent_not_allowed' && $state() === $S && $one('SELECT agent_id FROM ai_task_requests WHERE command_uuid=?', [$orchU]) === null,
    'orchestrator adoption by Hira (report for a sent, unassigned task) → 409 agent_not_allowed; not adopted, nothing written');
$res = Agents::handleApi(['agent' => 'hx-sales', 'external_id' => $orchU, 'status' => 'running', 'title' => 'x']);
t(($res[0] ?? 0) === 200 && (int)$one('SELECT agent_id FROM ai_task_requests WHERE command_uuid=?', [$orchU]) === $SALES, 'the same task can still be adopted by an eligible AI agent');
// a task that was routed to Hira before S1 (e.g. still queued in production) is never sent
$legacy = $exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,department,routing_method,status,dispatch_status,next_attempt_at,run,retries,created_at,submitted_at,updated_at)
                 VALUES (?,NULL,'old customer task','text',?,'Customer Support','department','queued','pending',NOW() - INTERVAL 1 MINUTE,1,0,NOW(),NOW(),NOW())", ['hx-legacy-' . bin2hex(random_bytes(6)), $HIRA]);
$before = $all("SELECT dispatch_status, dispatch_attempts, status FROM ai_task_requests WHERE id=$legacy")[0];
$sent1 = Cmd::dispatchOne($legacy); Cmd::dispatchDue(50);
t($sent1 === false && $all("SELECT dispatch_status, dispatch_attempts, status FROM ai_task_requests WHERE id=$legacy")[0] === $before, 'a task already routed to Hira before S1 is never claimed or sent (status, attempts unchanged)');

// ---------------------------------------------------------------- 6: Hira's own CSR work
g("Hira's own CSR reports keep working");
$hb = Agents::handleApi(['agent' => 'hira-csr-agent', 'action' => 'heartbeat']);
t(($hb[0] ?? 0) === 200 && ($hb[1]['agent'] ?? '') === 'hira-csr-agent', 'heartbeat from Hira\'s workflow: 200');
$cr = Agents::handleApi(['agent' => 'hira-csr-agent', 'external_id' => 'hira-conv-' . bin2hex(random_bytes(4)), 'title' => 'Answer a customer', 'status' => 'running']);
t(($cr[0] ?? 0) === 200 && $hiraTasks() === 1, 'a CSR conversation task reported by Hira\'s workflow (not a Command Center task) is accepted as before');
t(!str_contains(file_get_contents("$root/app/Services/HandoverService.php"), 'isHumanAgent') && !str_contains(file_get_contents("$root/app/Services/HandoverService.php"), 'HUMAN_AGENT_SLUGS'), 'the human CSR handover (conversation assignment) code is not touched by S1 (covered by tests/handover_phase1.php)');

// ---------------------------------------------------------------- invariants
g('Invariants');
t($hiraRow() === $HIRA0 && $HIRA0 !== hash('sha256', '[]'), "Hira's row is byte-identical to the start (every column except last_seen_at, which the Hira workflow heartbeat updates)");
t($one("SELECT slug FROM ai_agents WHERE id=$HIRA") === 'hira-csr-agent' && $one("SELECT name FROM ai_agents WHERE id=$HIRA") === 'Hira CSR Agent' && $one("SELECT status FROM ai_agents WHERE id=$HIRA") === 'active' && $one("SELECT department FROM ai_agents WHERE id=$HIRA") === 'Customer Support',
    'Hira is not renamed, paused or moved');
t($hiraCmds() === 1, 'the only command owned by Hira is the pre-S1 fixture (no new AI task reached Hira)');
$src = file_get_contents("$root/app/Services/AiTaskCommandService.php");
t(!preg_match("/UPDATE ai_agents[^\"]*hira/i", $src) && str_contains($src, "HUMAN_AGENT_SLUGS = ['hira-csr-agent']"), 'S1 code never writes ai_agents for Hira; the human list is code-defined');

echo "\n" . ($fail ? 'FAIL' : 'PASS') . ": $pass checks passed, $fail failed\n";
exit($fail ? 1 : 0);
