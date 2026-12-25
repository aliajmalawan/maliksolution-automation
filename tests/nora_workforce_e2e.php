<?php
/**
 * S2: Nora-first routing (D-S2-1/3), the dedicated webhook path (D-S2-2) and the end-to-end contract between the Inbox and the
 * "Nora AI Workforce Tasks" workflow (docs/n8n/nora_ai_workforce_tasks.json). Test matrix E1–E18 of the S2 audit, Inbox side.
 *
 * Throw-away database only (<DB_NAME>_nora_wf_test); migration 040 is applied in that database only. Two local servers are started:
 * tests/mock_n8n.php (records what the Inbox delivers) and the Inbox itself (tests/router.php). n8n is SIMULATED by
 * tests/nora_workforce_workflow.js --e2e, which runs the export's own nodes and sends its callbacks to the local Inbox over HTTP
 * (the production callback URL is mapped to 127.0.0.1). Nothing else is contacted. Hira's row is compared byte for byte.
 *
 *   APP_ENV=testing php tests/nora_workforce_e2e.php [--keep]
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
$keep = in_array('--keep', $argv, true);
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_nora_wf_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: ''); $dbPort = (int)(getenv('DB_PORT') ?: 3306);
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$PA = 8325; $PN = 8326;
$php = PHP_BINARY;
$tmp = sys_get_temp_dir() . '/nora_wf_' . getmypid(); @mkdir($tmp);
$K = ['hmac' => 'wf-hmac-key-' . bin2hex(random_bytes(20)), 'delivery' => 'wf-delivery-' . bin2hex(random_bytes(20)), 'callback' => 'wf-nora-secret-' . bin2hex(random_bytes(20)),
      'shared' => 'wf-shared-secret-' . bin2hex(random_bytes(10))];
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => 'https://inbox.maliksolution.com', 'FORCE_HTTPS' => 'false',   // the local test server has no TLS; the report URL stays the production https URL 'APP_KEY' => bin2hex(random_bytes(24)), 'APP_DEBUG' => 'false',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$dbPort, 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    'N8N_WEBHOOK_URL' => "http://127.0.0.1:$PN/hook", 'N8N_AI_TASKS_WEBHOOK_URL' => "http://127.0.0.1:$PN/ai-tasks", 'N8N_NORA_TASKS_WEBHOOK_URL' => "http://127.0.0.1:$PN/nora-tasks",
    'N8N_WEBHOOK_SECRET' => $K['shared'], 'N8N_NORA_TASK_SECRET' => $K['callback'], 'N8N_NORA_DELIVERY_TOKEN' => $K['delivery'], 'N8N_AI_TASKS_HMAC_KEY' => $K['hmac'],
    'N8N_AI_TASKS_CALLBACK_HMAC' => 'required', 'N8N_API_URL' => 'http://127.0.0.1:9', 'N8N_API_KEY' => 'wf-none', 'GRAPH_API_BASE' => 'http://127.0.0.1:9', 'META_APP_SECRET' => 'wf-none',
    'SETUP_KEY' => '', 'MOCK_STATE' => $tmp,
]);
foreach ($env as $k => $v) if (is_string($v)) putenv("$k=$v");
$admin = new PDO("mysql:host=127.0.0.1;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$procs = [];
register_shutdown_function(function () use ($admin, $dbName, $keep, &$procs, $tmp) {
    foreach ($procs as $p) { $s = proc_get_status($p); if ($s['running']) { if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int)$s['pid'] . ' >NUL 2>&1'); else proc_terminate($p); } }
    if (!$keep) $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    foreach (glob("$tmp/*") ?: [] as $f) @unlink($f); @rmdir($tmp);
});
$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }

echo "Nora AI Workforce Tasks (S2) · database: $dbName (throw-away) · server " . $admin->query('SELECT VERSION()')->fetchColumn() . "\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$p = proc_open([$php, 'database/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
$mig = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($p);
if (!str_contains($mig, '036_')) exit("Migrations failed:\n$mig\n");

require $root . '/app/bootstrap.php';
use App\Services\AiAgentService as Agents;
use App\Services\AiTaskCommandService as Cmd;
use App\Services\NoraMasterMigration as M;
$pdo = db();
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

// ---------------------------------------------------------------- servers
$start = function (array $cmd, string $log) use ($root, $env, &$procs) { $procs[] = proc_open($cmd, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', "$log.err", 'w']], $x, $root, $env); };
$start([$php, '-S', "127.0.0.1:$PN", $root . '/tests/mock_n8n.php'], "$tmp/n8n.out");
$start([$php, '-S', "127.0.0.1:$PA", $root . '/tests/router.php'], "$tmp/app.out");
function http(string $method, string $url, ?string $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return ['code' => $code, 'json' => json_decode((string)$r, true), 'raw' => (string)$r];
}
foreach ([$PN, $PA] as $port) { for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $up = http('GET', "http://127.0.0.1:$port/__control/log")['code'] > 0; if (!$up) usleep(250000); } if (!$up) exit("server on $port did not start\n"); }
$n8n = fn(string $act, array $q = []) => http('GET', "http://127.0.0.1:$PN/__control/$act" . ($q ? '?' . http_build_query($q) : ''))['json'];
$noraLog = fn() => array_values(array_filter($n8n('log') ?? [], fn($e) => ($e['path'] ?? '') === '/nora-tasks'));
$state = "$tmp/n8n_tables.json";
/** One simulated n8n execution of the workflow export against the local Inbox. */
$sim = function (?array $delivery, array $over = []) use ($root, $PA, $K, $state): array {
    $job = ['request' => $delivery ? ['headers' => $delivery['headers'], 'raw' => $delivery['raw']] : null, 'recovery' => $delivery === null, 'inbox' => "http://127.0.0.1:$PA",
            'creds' => ['delivery' => $K['delivery'], 'callback' => $K['callback'], 'hmac' => $K['hmac']], 'ai' => ['output' => 'NORA_E2E_RESULT'], 'state' => $state] ;
    $job = array_replace_recursive($job, $over);
    $p = proc_open(['node', $root . '/tests/nora_workforce_workflow.js', '--e2e'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root);
    fwrite($pp[0], json_encode($job)); fclose($pp[0]);
    $out = stream_get_contents($pp[1]); $err = stream_get_contents($pp[2]); proc_close($p);
    $log = json_decode($out, true);
    if (!is_array($log)) { echo "     simulator error: " . substr($err . $out, 0, 400) . "\n"; return ['response' => null, 'sent' => [], 'aiRuns' => -1, 'alerts' => [], 'error' => 'crash']; }
    if (!empty($log['crash'])) echo "     simulator crash: " . substr($log['crash'], 0, 300) . "\n";
    return $log;
};
$codes = fn(array $log, string $status) => array_map(fn($s) => $s['code'], array_values(array_filter($log['sent'], fn($s) => ($s['body']['status'] ?? '') === $status)));

// ---------------------------------------------------------------- fixtures
$NORA = (int)$one("SELECT id FROM ai_agents WHERE slug IN ('nora-ai-csr','nora-ai-master')");
$exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('hira-csr-agent','Hira CSR Agent','Customer Support Representative','Customer Support','n8n','active',100,NOW())");
$HIRA = (int)$one("SELECT id FROM ai_agents WHERE slug='hira-csr-agent'");
$exec("INSERT INTO ai_agents (slug,name,role,department,description,responsibilities,platform,status,sort,created_at) VALUES ('wf-sales','Sales Agent','Sales Executive','Sales','Turns enquiries into admissions','quotes, pricing, leads, follow up','n8n','active',100,NOW())");
$SALES = (int)$one("SELECT id FROM ai_agents WHERE slug='wf-sales'");
$exec("INSERT INTO ai_agents (slug,name,role,department,description,responsibilities,platform,status,sort,created_at) VALUES ('wf-analyst','Data Analyst','Analyst','Sales','Reporting','kpi, dashboard, spreadsheet','n8n','active',100,NOW())");
$ANALYST = (int)$one("SELECT id FROM ai_agents WHERE slug='wf-analyst'");
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id NOT IN ($NORA,$HIRA,$SALES,$ANALYST) AND status='active'");
$USER = (int)$one('SELECT id FROM users ORDER BY id LIMIT 1') ?: $exec("INSERT INTO users (name,email,password,role_id,status,created_at) VALUES ('WF Admin','wf-admin@example.test',?,(SELECT id FROM roles WHERE name='super_admin'),'active',NOW())", [password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);
$USER2 = $exec("INSERT INTO users (name,email,password,role_id,status,created_at) VALUES ('WF Approver','wf-approver@example.test',?,(SELECT id FROM roles WHERE name='super_admin'),'active',NOW())", [password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);   // approvals need a second administrator
$hiraRow = fn() => hash('sha256', json_encode(array_map(fn($r) => array_diff_key($r, ['last_seen_at' => 1]), $all("SELECT * FROM ai_agents WHERE id=$HIRA"))));
$HIRA0 = $hiraRow();
$METHODS = ['selected', 'department', 'keyword', 'manual'];

// ================================================================ before 040: nothing changes
g('Before migration 040 (legacy slug): routing is unchanged');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");
t(Cmd::noraFirst() === null, 'Nora-first is off while only the legacy slug exists');
$r = Cmd::route('Write a refund reply for this customer');
t(($r['agent']['id'] ?? 0) === $NORA && $r['method'] !== 'selected', 'a Customer Support task routes to Nora by department/keyword, as before');
$r = Cmd::route('Prepare a quote', $SALES);
t(($r['agent']['id'] ?? 0) === $SALES && $r['method'] === 'selected', 'an explicit Sales choice still goes to Sales');
t(Cmd::route('build the kpi dashboard spreadsheet')['agent']['id'] === $ANALYST, 'a capability match still goes to that employee');

// ================================================================ 040 in the test database only
g('Migration 040 (test database only)');
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA");
M::apply($pdo, true);
$nora = Agents::find($NORA);
t($nora['slug'] === 'nora-ai-master' && $nora['department'] === 'AI Operations' && $nora['status'] === 'paused', 'Nora is nora-ai-master / AI Operations, still paused');
t(($n = Cmd::noraFirst()) !== null && (int)$n['id'] === $NORA, 'Nora-first is on (exactly one canonical row)');

// ================================================================ E17 / no bypass while Nora is paused
g('E17: Nora paused after 040 — nothing bypasses her, nothing is sent');
$n8n('reset');
$c1 = Cmd::submit(['instruction' => 'Write a refund reply for this customer'], $USER)['command'];
$c2 = Cmd::submit(['instruction' => 'Prepare a quote for the school', 'agent_id' => $SALES], $USER)['command'];
$c3 = Cmd::submit(['instruction' => 'Summarise yesterday', 'department' => 'Sales'], $USER)['command'];
$rows = $all("SELECT id, agent_id, dispatch_status, routing_method, routing_reason, requested_agent_id FROM ai_task_requests WHERE id IN ({$c1['id']},{$c2['id']},{$c3['id']}) ORDER BY id");
t(count($rows) === 3 && !array_filter($rows, fn($x) => $x['agent_id'] !== null || $x['dispatch_status'] !== 'unrouted'), 'auto, explicit-Sales and department tasks all wait in Pending assignment (no employee, nothing sent)');
t(str_contains($rows[0]['routing_reason'], 'Nora-first') && str_contains($rows[0]['routing_reason'], 'paused') && (int)$rows[1]['requested_agent_id'] === $SALES, 'the reason says Nora-first / paused; the requested employee is kept');
try { Cmd::assign((int)$c1['id'], $SALES, $USER); $ok = false; } catch (\InvalidArgumentException $e) { $ok = str_contains($e->getMessage(), 'paused'); }
t($ok && $one("SELECT dispatch_status FROM ai_task_requests WHERE id=?", [$c1['id']]) === 'unrouted', 'manual assignment to Sales is refused while Nora is paused (no bypass), nothing written');
t(Cmd::dispatchDue(50) === 0 && Cmd::rerouteDue(50) === 0 && $n8n('log') === [], 'dispatchDue / rerouteDue send nothing to any webhook');
try { Cmd::submit(['instruction' => 'x', 'agent_id' => $HIRA], $USER); $ok = false; } catch (\InvalidArgumentException $e) { $ok = str_contains($e->getMessage(), 'human employee'); }
t($ok, 'Hira is still refused as an explicit choice (S1)');

// ================================================================ D-S2-1 / D-S2-3: Nora-first with Nora active
g('Nora-first (D-S2-1) with all four routing methods (D-S2-3)');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");   // test database only
$m1 = Cmd::submit(['instruction' => 'Write a refund reply for this customer'], $USER)['command'];
$m2 = Cmd::submit(['instruction' => 'Prepare a quote for the school', 'agent_id' => $SALES], $USER)['command'];
$m3 = Cmd::submit(['instruction' => 'build the kpi dashboard spreadsheet'], $USER)['command'];
$m4 = Cmd::submit(['instruction' => 'Summarise yesterday', 'department' => 'Sales'], $USER)['command'];
$m5 = Cmd::submit(['instruction' => 'Zzqx unrelated words only'], $USER)['command'];
$m6 = Cmd::submit(['instruction' => 'Plan the quarter', 'agent_id' => $NORA], $USER)['command'];
Cmd::assign((int)$c1['id'], $SALES, $USER);
$R = fn($id) => $all('SELECT agent_id, routing_method, requested_agent_id, routing_reason, department FROM ai_task_requests WHERE id=?', [$id])[0];
$cases = ['auto (Customer Support words)' => [$m1, 'department', null], 'explicit Sales' => [$m2, 'selected', $SALES], 'capability match' => [$m3, 'keyword', null],
          'chosen department' => [$m4, 'department', null], 'nothing matches' => [$m5, 'department', null], 'Nora chosen' => [$m6, 'selected', $NORA], 'manual assignment to Sales' => [$c1, 'manual', $SALES]];
foreach ($cases as $what => [$c, $method, $req]) {
    $x = $R((int)$c['id']);
    t((int)$x['agent_id'] === $NORA && $x['routing_method'] === $method && ($req === null || (int)$x['requested_agent_id'] === $req) && $x['department'] === 'AI Operations', "$what → Nora AI Master, method $method" . ($req ? ', requested employee kept' : ''));
}
t(str_contains($R((int)$m3['id'])['routing_reason'], 'wf-analyst') && str_contains($R((int)$m2['id'])['routing_reason'], 'wf-sales'), 'the routing reason names the suggested / requested employee');
t(Cmd::rerouteDue(50) === 2 && (int)$R((int)$c2['id'])['agent_id'] === $NORA && $R((int)$c2['id'])['routing_method'] === 'selected' && (int)$R((int)$c3['id'])['agent_id'] === $NORA, 'the tasks that waited while Nora was paused now go to Nora too');
$methods = array_column($all('SELECT DISTINCT routing_method FROM ai_task_requests WHERE agent_id IS NOT NULL'), 'routing_method');
t(!array_diff($methods, $METHODS), 'every routed task uses one of selected / department / keyword / manual');
t((int)$one('SELECT COUNT(*) FROM ai_task_requests WHERE agent_id IS NOT NULL AND agent_id<>?', [$NORA]) === 0, 'no new task went to any other AI employee (no bypass)');
t((int)$one('SELECT COUNT(*) FROM ai_task_requests WHERE agent_id=?', [$HIRA]) === 0 && !in_array($HIRA, array_map(fn($a) => (int)$a['id'], Cmd::candidates()), true), 'Hira never receives a task and is never a candidate');

// ================================================================ D-S2-2: webhook paths
g('D-S2-2: dedicated webhook path');
$cfg = function (string $nora, string $shared) { putenv("N8N_NORA_TASKS_WEBHOOK_URL=$nora"); putenv("N8N_AI_TASKS_WEBHOOK_URL=$shared"); return [Cmd::config(true)[0], Cmd::config(false)[0]]; };
[$a, $b] = $cfg('https://n8n.example/webhook/awan-ai-tasks-nora', 'https://n8n.example/webhook/awan-ai-tasks');
t($a === 'unsafe' && str_contains(Cmd::config(true)[1], 'retired'), 'Nora on the retired awan-ai-tasks-nora path: refused (tasks wait, nothing sent)');
[$a, $b] = $cfg('https://n8n.example/webhook/awan-ai-tasks-nora-master', 'https://n8n.example/webhook/awan-ai-tasks-nora-master/');
t($b === 'unsafe', 'the shared webhook can never be Nora\'s awan-ai-tasks-nora-master');
[$a, $b] = $cfg('https://n8n.example/webhook/awan-ai-tasks-nora', 'https://n8n.example/webhook/awan-ai-tasks-nora');
t($a === 'unsafe' && $b === 'unsafe', 'the retired path is refused for the shared webhook as well');
[$a, $b] = $cfg('https://n8n.example/webhook/awan-ai-tasks-nora-master', 'https://n8n.example/webhook/awan-ai-tasks');
t($a === 'ok' && $b === 'ok', 'awan-ai-tasks-nora-master for Nora + a separate shared webhook: accepted');
$cfg("http://127.0.0.1:$PN/nora-tasks", "http://127.0.0.1:$PN/ai-tasks");

// ================================================================ delivery (Inbox → n8n)
g('E1 / E2: delivery to Nora AI Master');
Cmd::dispatchDue(50);   // submit / assign / rerouteDue already delivered inline
$log = $noraLog(); $sent = count($log);
$byUuid = []; foreach ($log as $e) $byUuid[$e['body']['task']['external_id']] = $e;
t($sent >= 9 && !array_filter($n8n('log'), fn($e) => ($e['path'] ?? '') !== '/nora-tasks'), "all $sent new tasks went to Nora's webhook only (nothing to the shared webhook)");
t(!array_filter($log, fn($e) => !$e['valid'] || $e['hmac_ok'] !== true), 'each delivery: valid X-Awan-Delivery-Token and a valid X-Awan-Task-Signature');
t(!array_filter($log, fn($e) => ($e['body']['agent']['slug'] ?? '') !== 'nora-ai-master' || ($e['body']['agent']['department'] ?? '') !== 'AI Operations'), 'each delivery carries the canonical identity nora-ai-master / AI Operations');
t(!array_filter($log, fn($e) => isset(array_change_key_case($e['headers'])['x-awan-signature'])), 'the shared secret is never sent to Nora\'s webhook');
$dq = $byUuid[$m2['uuid']] ?? null;
t($dq && ($dq['body']['routing']['requested_agent']['slug'] ?? '') === 'wf-sales' && $dq['body']['routing']['method'] === 'selected', 'the explicit Sales choice reaches Nora as routing.requested_agent');

// ================================================================ the whole loop through the simulated workflow
g('E1: received → validated → executed → authenticated callback → output → completed');
$deliv = fn(array $cmd) => ['headers' => $byUuid[$cmd['uuid']]['headers'], 'raw' => $byUuid[$cmd['uuid']]['raw']];
$L = $sim($deliv($m1));
t(($L['response']['code'] ?? 0) === 200 && $L['aiRuns'] === 1 && $codes($L, 'running') === [200] && $codes($L, 'completed') === [200], 'n8n accepts (200), Nora runs once, running and completed callbacks are accepted (200)');
$v = Cmd::get((int)$m1['id']);
t($v['status'] === 'completed' && $v['output'] === 'NORA_E2E_RESULT', 'the Inbox shows the task completed with the real output');
t((int)$one("SELECT COUNT(*) FROM ai_agent_task_refs r JOIN ai_agent_tasks t ON t.id=r.task_id WHERE t.external_id=? AND r.system='n8n_execution'", [$m1['uuid']]) === 1, 'the n8n execution id is stored with the result');
$cb = array_values(array_filter($L['sent'], fn($s) => ($s['body']['status'] ?? '') === 'completed'))[0];
t($cb['body']['agent'] === 'nora-ai-master' && $cb['headers']['X-Awan-Signature'] === $K['callback'] && str_starts_with($cb['headers']['X-Awan-Callback-Signature'], 'v1='), 'the callback is authenticated with Nora\'s own secret and a callback HMAC, as nora-ai-master');

g('E8 / E11: idempotency and replay');
$L2 = $sim($deliv($m1));
t(($L2['response']['body']['duplicate'] ?? false) === true && $L2['aiRuns'] === 0 && $L2['sent'] === [], 'the same delivery again: 200 duplicate in n8n, Nora does not run, nothing reported');
$rp = http('POST', "http://127.0.0.1:$PA/api/n8n/agent-task", json_encode($cb['body']), array_map(fn($k, $v) => "$k: $v", array_keys($cb['headers']), $cb['headers']));
t($rp['code'] === 200 && ($rp['json']['duplicate'] ?? false) === true && Cmd::get((int)$m1['id'])['output'] === 'NORA_E2E_RESULT', 'a replayed completed callback (same signature): 200 duplicate, not processed again');
$bad = $cb['headers']; $bad['X-Awan-Callback-Signature'] = 'v1=' . str_repeat('0', 64);
$body = $cb['body']; $body['output'] = 'FORGED';
$rp = http('POST', "http://127.0.0.1:$PA/api/n8n/agent-task", json_encode($body), array_map(fn($k, $v) => "$k: $v", array_keys($bad), $bad));
t($rp['code'] === 401 && Cmd::get((int)$m1['id'])['output'] === 'NORA_E2E_RESULT', 'a callback with a wrong HMAC: 401, the stored result is unchanged');

g('E10: callback credentials');
$L = $sim($deliv($m4), ['creds' => ['callback' => $K['shared']]]);
t($codes($L, 'running') === [401] && $L['aiRuns'] === 0 && Cmd::get((int)$m4['id'])['status'] === 'queued', 'callback with the SHARED secret instead of Nora\'s: 401 nora_auth_required, Nora does not run, task unchanged');
t(str_contains((string)($L['alerts'][0] ?? ''), 'Nora Callback Secret'), 'n8n raises an alert naming the "Nora Callback Secret" credential');

g('E3 / E4 / E6 / E7: refused deliveries change nothing');
$S0 = $one('SELECT MD5(GROUP_CONCAT(id, status, dispatch_status ORDER BY id)) FROM ai_task_requests');
$d = $deliv($m5);
$L = $sim(['headers' => array_merge($d['headers'], ['X-Awan-Delivery-Token' => 'wrong-' . str_repeat('x', 40)]), 'raw' => $d['raw']]);
t(($L['response']['code'] ?? 0) === 403 && $L['sent'] === [], 'wrong delivery token: 403 at the webhook');
$L = $sim($d, ['creds' => ['hmac' => 'another-key-' . str_repeat('y', 30)]]);
t(($L['response']['code'] ?? 0) === 400 && ($L['response']['body']['reason'] ?? '') === 'invalid signature' && $L['sent'] === [], 'a key mismatch between Inbox and n8n: 400 invalid signature, nothing reported');
$tam = json_decode($d['raw'], true); $tam['agent']['department'] = 'Customer Support';
$L = $sim(['headers' => $d['headers'], 'raw' => json_encode($tam)]);
t(($L['response']['code'] ?? 0) === 400 && $L['aiRuns'] === 0, 'canonical slug with the legacy department: 400');
$tam = json_decode($d['raw'], true); $tam['routing']['method'] = 'orchestrator';
$L = $sim(['headers' => $d['headers'], 'raw' => json_encode($tam)]);
t(($L['response']['code'] ?? 0) === 400 && $L['aiRuns'] === 0, 'orchestrator routing: 400');
t($one('SELECT MD5(GROUP_CONCAT(id, status, dispatch_status ORDER BY id)) FROM ai_task_requests') === $S0, 'none of these changed any task in the Inbox');

g('E12 / E9: no completion without output; Retry starts a new run');
$L = $sim($deliv($m5), ['ai' => ['output' => '  ']]);
$v = Cmd::get((int)$m5['id']);
t($codes($L, 'completed') === [] && $codes($L, 'failed') === [200] && $v['status'] === 'failed' && str_contains((string)$v['error'], 'empty result'), 'empty AI output: reported failed (never completed), the Inbox shows failed with the reason');
$n8n('reset'); Cmd::retry((int)$m5['id'], $USER); Cmd::dispatchDue(50);
$r2 = array_values(array_filter($noraLog(), fn($e) => $e['body']['task']['external_id'] === $m5['uuid']))[0] ?? null;
t($r2 && $r2['body']['task']['run'] === 2 && $r2['body']['event_id'] !== json_decode($d['raw'], true)['event_id'], 'Retry: run 2 is delivered with a new event id');
$L = $sim(['headers' => $r2['headers'], 'raw' => $r2['raw']]);
t($L['aiRuns'] === 1 && Cmd::get((int)$m5['id'])['status'] === 'completed', 'run 2 is accepted by n8n (not a duplicate) and completes');

g('E16: cancelled in the Inbox');
Cmd::cancel((int)$m3['id'], $USER);
$L = $sim($deliv($m3));
t($codes($L, 'running') === [409] && $L['aiRuns'] === 0 && $L['alerts'] === [] && Cmd::get((int)$m3['id'])['status'] === 'cancelled', 'running callback → 409 cancelled: Nora does not run, the task stays cancelled');

g('E15: approval decision (Inbox → Nora → completed)');
$n8n('reset');
$ap = Cmd::submit(['instruction' => 'Draft the new refund policy, needs approval'], $USER)['command'];
Cmd::dispatchDue(50);
$e = array_values(array_filter($noraLog(), fn($x) => $x['body']['task']['external_id'] === $ap['uuid']))[0];
$L = $sim(['headers' => $e['headers'], 'raw' => $e['raw']], ['ai' => ['output' => 'POLICY_DRAFT_V1']]);
t($codes($L, 'needs_approval') === [200] && Cmd::get((int)$ap['id'])['status'] === 'awaiting_approval', 'the draft waits for approval in the Inbox');
$n8n('reset'); Cmd::decide((int)$ap['id'], 'approve', 'ok', $USER2, 'WF Approver'); Cmd::notifyDue(20);
$dec = array_values(array_filter($noraLog(), fn($x) => ($x['body']['event_type'] ?? '') === 'ai.task.decision'))[0] ?? null;
t($dec && $dec['valid'] && $dec['hmac_ok'] === true && $dec['body']['agent']['slug'] === 'nora-ai-master', 'the decision goes to Nora\'s webhook only, signed, as nora-ai-master');
$L = $sim(['headers' => $dec['headers'], 'raw' => $dec['raw']]);
$v = Cmd::get((int)$ap['id']);
t($codes($L, 'completed') === [200] && $L['aiRuns'] === 0 && $v['status'] === 'completed' && $v['output'] === 'POLICY_DRAFT_V1', 'approved → completed with exactly the approved draft');

g('E14: delivery failures (Inbox side)');
$n8n('reset'); $n8n('fail', ['n' => 1, 'code' => 503]);
$f1 = Cmd::submit(['instruction' => 'Delivery retry check'], $USER)['command'];   // delivered inline
$x = $all('SELECT dispatch_status, dispatch_attempts, next_attempt_at > NOW() AS later FROM ai_task_requests WHERE id=?', [$f1['id']])[0];
t($x['dispatch_status'] === 'retry' && (int)$x['dispatch_attempts'] === 1 && (int)$x['later'] === 1, 'n8n 503: retry later with backoff');
$n8n('fail', ['n' => 1, 'code' => 403]);
$f2 = Cmd::submit(['instruction' => 'Delivery refusal check'], $USER)['command'];
t(Cmd::get((int)$f2['id'])['status'] === 'failed', 'n8n 403 (e.g. delivery token mismatch): failed at once, visible to the administrator');

g('Recovery: a lost run is reported failed under its identity');
$n8n('reset');
$lost = Cmd::submit(['instruction' => 'Run that will be lost'], $USER)['command'];
Cmd::dispatchDue(50);
$e = array_values(array_filter($noraLog(), fn($x) => $x['body']['task']['external_id'] === $lost['uuid']))[0];
$L = $sim(['headers' => $e['headers'], 'raw' => $e['raw']], ['ai' => ['error' => 'ECONNRESET']]);   // a failed run, then: simulate a run that died before reporting
$pdo->prepare("UPDATE ai_agent_tasks SET status='running', error=NULL WHERE external_id=?")->execute([$lost['uuid']]);
$pdo->prepare("UPDATE ai_task_requests SET status='queued' WHERE id=?")->execute([$lost['id']]);
$tb = json_decode(file_get_contents($state), true); foreach ($tb['rows'] as &$row) if ($row['external_id'] === $lost['uuid']) $row['state'] = 'accepted'; unset($row); file_put_contents($state, json_encode($tb));
$L = $sim(null, ['age_rows_ms' => 3600000]);
$stuck = array_values(array_filter($L['sent'], fn($s) => ($s['body']['external_id'] ?? '') === $lost['uuid'] && ($s['body']['status'] ?? '') === 'failed'));
t($stuck && $stuck[0]['code'] === 200 && $stuck[0]['body']['agent'] === 'nora-ai-master', 'recovery reports the lost run failed as nora-ai-master, accepted by the Inbox');

g('E18: invariants');
t($hiraRow() === $HIRA0, "Hira's row is byte-identical (except last_seen_at)");
t(Agents::find($NORA)['slug'] === 'nora-ai-master' && (int)$one("SELECT COUNT(*) FROM ai_agents WHERE slug IN ('nora-ai-csr','nora-ai-master')") === 1, 'exactly one Nora row');
t((int)$one('SELECT COUNT(*) FROM ai_task_requests WHERE agent_id=?', [$HIRA]) === 0, 'no task was ever routed to Hira');

echo "\n" . ($fail ? 'FAIL' : 'PASS') . ": $pass checks passed, $fail failed\n";
exit($fail ? 1 : 0);
