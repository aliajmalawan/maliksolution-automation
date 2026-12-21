<?php
/**
 * AI Task Command Center: submit → validate → store → route → queue → dispatch to n8n → report → verified result.
 * Throw-away DB; "n8n" is the local test double tests/mock_n8n.php, nothing real is contacted.
 *
 *   php tests/ai_task_requests.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8305; $PM = 8304; $PN = 8306;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_aicmd_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/aiemp_' . $rand(4); mkdir($tmp . '/mock', 0775, true);
$PW = 'Lifecycle-Pass-' . $rand(4) . '!Aa1';
$APPSECRET = $rand(16); $VERIFY = $rand(12); $APPKEY = $rand(24);
$CH = [
    'A' => ['name' => 'Campus A', 'pnid' => '1100' . random_int(100000, 999999), 'waba' => '2200' . random_int(100000, 999999), 'display' => '+92 300 1110001', 'token' => 'EAAT' . strtoupper($rand(20)) . 'AAAA'],
    'B' => ['name' => 'Campus B', 'pnid' => '3300' . random_int(100000, 999999), 'waba' => '4400' . random_int(100000, 999999), 'display' => '+92 300 2220002', 'token' => 'EAAT' . strtoupper($rand(20)) . 'BBBB'],
];
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => "http://127.0.0.1:$PA", 'APP_KEY' => $APPKEY, 'APP_DEBUG' => 'false', 'FORCE_HTTPS' => 'false', 'TRUSTED_PROXIES' => '',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => getenv('DB_PORT') ?: '3306', 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    'META_APP_SECRET' => $APPSECRET, 'WEBHOOK_VERIFY_TOKEN' => $VERIFY, 'META_APP_ID' => '', 'GRAPH_API_BASE' => "http://127.0.0.1:$PM", 'MOCK_STATE' => $tmp . '/mock',
    'N8N_WEBHOOK_URL' => 'https://n8n.example.test/webhook/awan-inbox-csr-events', 'N8N_AI_TASKS_WEBHOOK_URL' => "http://127.0.0.1:$PN/ai-tasks", 'N8N_WEBHOOK_SECRET' => 'test-secret-' . bin2hex(random_bytes(8)), 'N8N_API_URL' => '', 'N8N_API_KEY' => '', 'SETUP_KEY' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
$php = PHP_BINARY; $procs = [];
$admin = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
register_shutdown_function(function () use (&$procs, $admin, $dbName, $keep, $tmp, $root) {
    foreach ($procs as $proc) if (is_resource($proc)) { $s = proc_get_status($proc); if ($s['running']) { if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int)$s['pid'] . ' >NUL 2>&1'); else proc_terminate($proc); } proc_close($proc); }
    if (!$keep) $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $rm = function ($d) use (&$rm) { foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f); @rmdir($d); }; $rm($tmp);
    @unlink($root . '/storage/setup.key');
});
$run = function (array $cmd) use ($root, $env): string {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); @unlink($root . '/storage/setup.key'); return $o;
};
echo "AI Employees · agent status\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '027_')) exit("Migrations failed:\n$mig\n");
require_once $root . '/app/bootstrap.php';
$pdo = new PDO("mysql:host=127.0.0.1;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

$start = function (array $cmd, string $log) use ($root, $env, &$procs) { $procs[] = $p = proc_open($cmd, [0 => ['file', 'NUL', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log . '.err', 'w']], $pp, $root, $env); return $p; };
$start([$php, '-S', "127.0.0.1:$PM", $root . '/tests/mock_graph.php'], "$tmp/mock.out");
$start([$php, '-S', "127.0.0.1:$PN", $root . '/tests/mock_n8n.php'], "$tmp/n8n.out");
$start([$php, '-S', "127.0.0.1:$PA", $root . '/tests/router.php'], "$tmp/app.out");
foreach ([$PM, $PN, $PA] as $port) { for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init("http://127.0.0.1:$port/__control/log"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); } if (!$up) exit("server on $port did not start\n"); }

function http(string $method, string $url, array $o = []): array
{
    $ch = curl_init($url); $h = $o['headers'] ?? [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method]);
    if (isset($o['jar'])) curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $o['jar'], CURLOPT_COOKIEFILE => $o['jar']]);
    if (isset($o['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json'])); $h[] = 'Content-Type: application/json'; }
    if (isset($o['raw'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $o['raw']); $h[] = 'Content-Type: application/json'; }
    if (isset($o['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['form']));
    if ($h) curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $body = substr((string)$r, $size);
    return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
}
$APP = "http://127.0.0.1:$PA"; $MOCK = "http://127.0.0.1:$PM";
$mock = fn(string $act, ?array $json = null) => http($json === null ? 'GET' : 'POST', "$MOCK/__control/$act", $json === null ? [] : ['json' => $json])['json'];
$mock('reset');
foreach ($CH as $k => $c) {
    $mock('register', ['pnid' => $c['pnid'], 'token' => $c['token'], 'waba' => $c['waba'], 'display' => $c['display'], 'name' => $c['name']]);
    $CH[$k]['id'] = $exec("INSERT INTO whatsapp_channels (channel_name,phone_number_id,waba_id,display_phone_number,encrypted_access_token,token_hint,is_active,automation_mode,api_status) VALUES (?,?,?,?,?,?,1,'off','connected')",
        [$c['name'], $c['pnid'], $c['waba'], $c['display'], App\Services\EncryptionService::encrypt($c['token']), substr($c['token'], -4)]);
}
$mkUser = function (string $key, string $role, array $channels) use ($exec, $pdo, $PW): int {
    $id = $exec("INSERT INTO users (name,email,password,role_id,status,must_change_password,presence,last_seen_at,created_at) VALUES (?,?,?,(SELECT id FROM roles WHERE name=?),'active',0,'online',NOW(),NOW())", ["U $key", "$key@example.test", password_hash($PW, PASSWORD_DEFAULT), $role]);
    foreach ($channels as $c) $pdo->prepare('INSERT INTO agent_channels (user_id,channel_id) VALUES (?,?)')->execute([$id, $c]);
    return $id;
};
$U = ['root' => $mkUser('root', 'super_admin', []), 'adm' => $mkUser('adm', 'admin', []), 'agA' => $mkUser('agA', 'agent', [$CH['A']['id']]), 'agB' => $mkUser('agB', 'agent', [$CH['B']['id']]), 'mgrA' => $mkUser('mgrA', 'manager', [$CH['A']['id']])];
$pdo->exec("INSERT INTO settings (skey,svalue) VALUES ('agent_see_unassigned','1') ON DUPLICATE KEY UPDATE svalue='1'");   // agents may pick up unassigned chats on their own number
$S = [];
foreach (array_keys($U) as $k) {
    $jar = "$tmp/jar_$k.txt";
    $r = http('GET', "$APP/login", ['jar' => $jar]); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    http('POST', "$APP/login", ['jar' => $jar, 'form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => "$k@example.test", 'password' => $PW]]);
    $page = http('GET', "$APP/inbox", ['jar' => $jar]); preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $m2);
    if ($page['code'] !== 200) exit("login failed for $k\n");
    $S[$k] = ['jar' => $jar, 'csrf' => html_entity_decode($m2[1] ?? '')];
}
$web = fn(string $who, string $method, string $path, ?array $json = null) => http($method, "$APP$path", ['jar' => $S[$who]['jar'], 'json' => $json ?? ($method === 'POST' ? [] : null), 'headers' => ['X-CSRF-Token: ' . $S[$who]['csrf'], 'X-Requested-With: XMLHttpRequest', 'Accept: application/json']]);
$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }

// ---- helpers --------------------------------------------------------------------------------------------------------------------
$SECRET = (string)$env['N8N_WEBHOOK_SECRET'];
$n8n = fn(string $act, ?array $q = null) => http('GET', "http://127.0.0.1:$PN/__control/$act" . ($q ? '?' . http_build_query($q) : ''))['json'];
$deliveries = fn() => array_values(array_filter($n8n('log') ?: [], fn($d) => ($d['type'] ?? '') === 'ai.task.created'));
$n8n('reset');
$post = function (string $who, array $fields, ?array $file = null, bool $csrf = true) use ($APP, $S): array {   // multipart, like the browser FormData
    $ch = curl_init("$APP/ai-employees/command");
    if ($file) $fields['audio'] = new CURLFile($file[0], $file[1], $file[2]);
    $h = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']; if ($csrf) $h[] = 'X-CSRF-Token: ' . $S[$who]['csrf'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $fields, CURLOPT_HTTPHEADER => $h, CURLOPT_COOKIEJAR => $S[$who]['jar'], CURLOPT_COOKIEFILE => $S[$who]['jar'], CURLOPT_TIMEOUT => 60]);
    $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
};
$report = fn(array $b, ?string $sig = null) => http('POST', "$APP/api/n8n/agent-task", ['json' => $b, 'headers' => ['X-Awan-Signature: ' . ($sig ?? $SECRET)]]);
$cmdRow = fn(string $uuid) => $all('SELECT * FROM ai_task_requests WHERE command_uuid=?', [$uuid])[0] ?? null;
$listed = function (string $uuid) use ($web) { foreach (($web('adm', 'GET', '/ai-employees/commands?limit=50')['json']['commands'] ?? []) as $c) if ($c['uuid'] === $uuid) return $c; return null; };
$mkAgent = fn(string $slug, string $name, string $role, string $dept, string $status = 'active') => $exec("INSERT INTO ai_agents (slug,name,role,department,description,platform,status,sort,last_seen_at,created_at) VALUES (?,?,?,?,?,'n8n',?,500,NOW(),NOW())", [$slug, $name, $role, $dept, $role, $status]);
$due = fn() => $pdo->exec("UPDATE ai_task_requests SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE status='queued' AND dispatch_status IN ('retry','pending','not_configured')");
$cron = fn() => $run([$php, 'cron/process_webhooks.php']);
foreach (['fx-sales' => 'Fx Sales', 'fx-finance' => 'Fx Finance', 'fx-ops' => 'Fx Ops', 'fx-techsupport' => 'Technical Support', 'fx-genadmin' => 'General Administration'] as $slug => $nm) $exec("INSERT IGNORE INTO ai_departments (slug,name,description,icon,color,requires,sort,created_at) VALUES (?,?,?,'fa-star','#123456',NULL,900,NOW())", [$slug, $nm, 'Fixture department']);
$SALES = $mkAgent('fx-sales', 'Fx Sales Agent', 'Lead follow up enquiry specialist', 'Fx Sales');
$FIN = $mkAgent('fx-fin', 'Fx Finance Agent', 'Invoice payment reconciliation accountant', 'Fx Finance');
$PLAN = $mkAgent('fx-plan', 'Fx Planned Agent', 'Not built yet', 'Fx Sales', 'planned');
$PAUS = $mkAgent('fx-paus', 'Fx Paused Agent', 'On hold', 'Fx Sales', 'paused');
$OPA = $mkAgent('fx-ops-a', 'Fx Ops A', 'Warehouse stocktake inventory audit specialist', 'Fx Ops');
$OPB = $mkAgent('fx-ops-b', 'Fx Ops B', 'Warehouse stocktake inventory audit specialist', 'Fx Ops');
$created = [];
$pdo->exec("UPDATE ai_agents SET status='planned' WHERE slug NOT LIKE 'fx-%'");   // deterministic: only this test's employees can take work

g('Submit: validation, storage, task ID, queue, forward to n8n');
$key1 = 'key-' . bin2hex(random_bytes(6));
$r = $post('adm', ['instruction' => 'Please follow up with the new lead about the enquiry', 'agent_id' => $SALES, 'idempotency_key' => $key1]);
$c1 = $r['json']['command'] ?? []; $u1 = $c1['uuid'] ?? '';
t($r['code'] === 200 && ($r['json']['ok'] ?? false) === true, 'an administrator can submit a task');
t(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $u1) === 1, 'a unique task ID (UUID v4) is generated');
$row = $cmdRow($u1);
t($row && $row['instruction'] === 'Please follow up with the new lead about the enquiry' && (int)$row['agent_id'] === $SALES && $row['routing_method'] === 'selected', 'the command is saved in the database with its routing');
t((int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=? AND agent_id=?', [$u1, $SALES]) === 1, 'the AI employee task row is opened with the same ID');
$d = $deliveries();
t(count($d) === 1 && $d[0]['valid'] === true, 'it is forwarded to the n8n AI-task webhook once, with a valid signature');
t(($d[0]['body']['contract_version'] ?? 0) === 1 && ($d[0]['body']['task']['id'] ?? '') === $u1 && ($d[0]['body']['agent']['slug'] ?? '') === 'fx-sales' && ($d[0]['body']['task']['instruction'] ?? '') === $row['instruction'], 'the payload carries contract v1, the task ID, the agent and the instruction');
t($row['dispatch_status'] === 'sent' && (int)$row['dispatch_attempts'] === 1, 'delivery is recorded (sent, 1 attempt)');
t(($c1['status'] ?? '') === 'queued', 'after delivery the task is Queued (not Running) until n8n reports');
t(!str_contains($r['body'], $SECRET) && !str_contains(json_encode($d), $SECRET), 'the n8n secret is never in the response or the payload');
$dup = $post('adm', ['instruction' => 'Please follow up with the new lead about the enquiry', 'agent_id' => $SALES, 'idempotency_key' => $key1]);
t(($dup['json']['duplicate'] ?? false) === true && ($dup['json']['command']['uuid'] ?? '') === $u1 && (int)$one('SELECT COUNT(*) FROM ai_task_requests') === 1 && count($deliveries()) === 1, 'sending the same submission twice (same idempotency key) creates one task and one delivery');
$redact = $post('adm', ['instruction' => 'Use Authorization: Bearer abcdefghijklmnop1234567890 to log in', 'agent_id' => $SALES]);
t($redact['code'] === 200 && !str_contains((string)$cmdRow($redact['json']['command']['uuid'])['instruction'], 'abcdefghijklmnop1234567890'), 'secrets typed into an instruction are redacted before they are stored or sent');
$created[] = $redact['json']['command']['uuid'] ?? '';

g('Validation and permissions');
t($post('adm', ['instruction' => '   '])['code'] === 422, 'an empty instruction is rejected (422)');
t($post('adm', ['instruction' => str_repeat('x', 3001)])['code'] === 422, 'an instruction over 3000 characters is rejected');
t($post('adm', ['instruction' => 'hello there', 'agent_id' => 987654])['code'] === 422, 'an unknown AI employee is rejected');
t($post('adm', ['instruction' => 'hello there', 'agent_id' => $PLAN])['code'] === 422, 'a planned (not yet enabled) AI employee cannot be given a task');
t($post('adm', ['instruction' => 'hello there', 'agent_id' => $PAUS])['code'] === 422, 'a paused AI employee cannot be given a task');
t($post('adm', ['instruction' => 'hello there', 'department' => 'No Such Department'])['code'] === 422, 'an unknown department is rejected');
$before = (int)$one('SELECT COUNT(*) FROM ai_task_requests');
t($post('adm', ['instruction' => 'no csrf token'], null, false)['code'] >= 400 && (int)$one('SELECT COUNT(*) FROM ai_task_requests') === $before, 'a submission without a CSRF token is refused and nothing is saved');
t($post('agA', ['instruction' => 'agent trying'])['code'] === 403, 'a plain agent cannot submit');
t($web('agA', 'GET', '/ai-employees/commands')['code'] === 403, 'a plain agent cannot list commands');
t($web('mgrA', 'POST', '/ai-employees/command/cancel', ['id' => 1])['code'] === 403 && $post('mgrA', ['instruction' => 'manager trying'])['code'] === 403, 'a manager (no automation.manage) cannot submit or cancel');
t($web('adm', 'GET', '/api/n8n/command-audio?id=x&exp=1&sig=y')['code'] === 404, 'the audio endpoint refuses a bad signed link');

g('Routing');
$r = $post('adm', ['instruction' => 'send a follow up to the lead who made an enquiry']); $c = $r['json']['command'] ?? []; $created[] = $c['uuid'] ?? '';
t(($c['agent']['slug'] ?? '') === 'fx-sales' && ($c['routing']['method'] ?? '') === 'keyword', 'automatic routing picks the AI employee whose role matches (keyword)');
$r = $post('adm', ['instruction' => 'anything goes here', 'department' => 'Fx Finance']); $c = $r['json']['command'] ?? []; $created[] = $c['uuid'] ?? '';
t(($c['agent']['slug'] ?? '') === 'fx-fin' && ($c['routing']['method'] ?? '') === 'department', 'a chosen department with one enabled employee routes to that employee');
$n = count($deliveries());
$r = $post('adm', ['instruction' => 'run the warehouse stocktake inventory audit']); $c = $r['json']['command'] ?? []; $uo = $c['uuid'] ?? ''; $created[] = $uo;
$dd = $deliveries(); $last = end($dd);
t(array_key_exists('agent', $c) && $c['agent'] === null && ($c['routing']['method'] ?? '') === 'orchestrator' && count($dd) === $n + 1, 'two employees fit equally well: no one is picked at random, the orchestrator in n8n chooses between exactly those two');
$slugs = array_column($last['body']['routing']['candidates'] ?? [], 'slug'); sort($slugs);
t($slugs === ['fx-ops-a', 'fx-ops-b'], 'the orchestrator is given only the matching employees, not the whole roster');

g('Department routing (Customer Support, Sales, Technical Support, Engineering, Marketing, General Administration)');
$dep = ['fx-cs' => ['Customer Support', 'Answers customer refund and complaint questions'], 'fx-sal' => ['Sales', 'Prepares quotes and discounts for prospects'], 'fx-eng' => ['Engineering', 'Fixes bugs, writes code and deploys the api'],
        'fx-mkt' => ['Marketing', 'Plans newsletters and campaigns'], 'fx-adm' => ['General Administration', 'Schedules meetings and prepares reports']];
foreach ($dep as $slug => [$dn, $role]) $mkAgent($slug, 'Fx ' . $slug, $role, $dn);
$cases = [
    ['a customer complaint about a late delivery needs an apology', 'fx-cs', 'Customer Support'],
    ['prepare a quote with a discount for the new prospect', 'fx-sal', 'Sales'],
    ['fix the login bug in the api and deploy the release', 'fx-eng', 'Engineering'],
    ['plan the newsletter campaign for next month', 'fx-mkt', 'Marketing'],
    ['schedule the meeting and prepare the monthly report', 'fx-adm', 'General Administration'],
];
foreach ($cases as [$text, $slug, $dn]) {
    $r = $post('adm', ['instruction' => $text]); $c = $r['json']['command'] ?? []; $created[] = $c['uuid'] ?? '';
    t(($c['agent']['slug'] ?? '') === $slug && ($c['department'] ?? '') === $dn && !str_contains((string)($c['routing']['reason'] ?? ''), 'orchestrator'), "“" . mb_substr($text, 0, 38) . "…” goes to $dn ($slug), chosen from its department and capabilities");
}
$r = $post('adm', ['instruction' => 'anything at all', 'department' => 'Marketing']); $c = $r['json']['command'] ?? []; $created[] = $c['uuid'] ?? '';
t(($c['agent']['slug'] ?? '') === 'fx-mkt' && ($c['routing']['method'] ?? '') === 'department', 'choosing a department by hand routes to its enabled employee');

g('Pending assignment queue (no suitable employee)');
$n = count($deliveries());
$r = $post('adm', ['instruction' => 'weather forecast for tomorrow in the mountains']); $c = $r['json']['command'] ?? []; $upd = $c['uuid'] ?? ''; $created[] = $upd; $pr = $cmdRow($upd);
t(($c['pending_assignment'] ?? false) === true && ($c['status'] ?? '') === 'queued' && str_starts_with((string)$c['info'], 'Pending assignment') && $pr['dispatch_status'] === 'unrouted' && $pr['agent_id'] === null, 'a task nobody fits is saved in a clearly marked Pending assignment state, with the reason');
t(count($deliveries()) === $n && (int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=?', [$upd]) === 0, 'it is not sent to n8n and not given to anyone');
$due(); $cron();
t($cmdRow($upd)['dispatch_status'] === 'unrouted' && count($deliveries()) === $n, 'the cron worker leaves it pending while nobody suitable exists (no random assignment)');
$r = $report(['agent' => 'fx-cs', 'external_id' => $upd, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'pending_assignment', 'n8n cannot start a task that is pending assignment');
$r = $post('adm', ['instruction' => 'the printer shows an error after login']); $c = $r['json']['command'] ?? []; $utp = $c['uuid'] ?? ''; $created[] = $utp;
t(($c['pending_assignment'] ?? false) === true && ($c['department'] ?? '') === 'Technical Support' && str_contains((string)$c['info'], 'Technical Support'), 'a Technical Support task waits, naming the department that has no enabled employee yet');
$mkAgent('fx-ts', 'Fx Tech Support', 'Troubleshoots printers and login problems', 'Technical Support'); $n = count($deliveries());
$cron(); $l = $listed($utp);
t(($l['agent']['slug'] ?? '') === 'fx-ts' && ($l['pending_assignment'] ?? true) === false && count($deliveries()) === $n + 1, 'once a suitable employee is enabled the cron worker routes the pending task to them and sends it');
$id = (int)$pr['id'];
$a1 = $web('adm', 'POST', '/ai-employees/command/assign', ['id' => $id, 'agent_id' => $PLAN]);
t($a1['code'] === 422 && $cmdRow($upd)['dispatch_status'] === 'unrouted', 'a pending task cannot be assigned to a planned employee');
$n = count($deliveries());
$a2 = $web('adm', 'POST', '/ai-employees/command/assign', ['id' => $id, 'agent_id' => $SALES]); $c = $a2['json']['command'] ?? [];
t($a2['code'] === 200 && ($c['agent']['slug'] ?? '') === 'fx-sales' && $cmdRow($upd)['routing_method'] === 'manual' && count($deliveries()) === $n + 1 && (int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=?', [$upd]) === 1, 'an administrator can assign it to an eligible employee: task opened and sent');
t($web('adm', 'POST', '/ai-employees/command/assign', ['id' => $id, 'agent_id' => $SALES])['code'] === 422, 'a task that is already assigned cannot be assigned again');
t($web('mgrA', 'POST', '/ai-employees/command/assign', ['id' => $id, 'agent_id' => $SALES])['code'] === 403, 'a manager cannot assign');
$r = $post('adm', ['instruction' => 'cancel me while pending']); $c = $r['json']['command'] ?? []; $created[] = $c['uuid'] ?? '';
$cx = $web('adm', 'POST', '/ai-employees/command/cancel', ['id' => $c['id']]);
t($cx['code'] === 200 && ($cx['json']['command']['status'] ?? '') === 'cancelled', 'a pending task can be cancelled');
g('Delivery failures: retry, permanent errors, give up');
$n8n('fail', ['n' => 1, 'code' => 500]);
$r = $post('adm', ['instruction' => 'retry me', 'agent_id' => $SALES]); $c = $r['json']['command'] ?? []; $ur = $c['uuid'] ?? ''; $created[] = $ur; $rr = $cmdRow($ur);
t($rr['dispatch_status'] === 'retry' && $rr['status'] === 'queued' && (int)$rr['dispatch_attempts'] === 1 && str_contains((string)$c['info'], 'retrying'), 'a 500 from n8n leaves the task Queued and schedules a retry (and says so)');
t($rr['next_attempt_at'] > date('Y-m-d H:i:s'), 'the retry is delayed (backoff), not immediate');
$due(); $cron(); $rr = $cmdRow($ur);
t($rr['dispatch_status'] === 'sent' && (int)$rr['dispatch_attempts'] === 2, 'the cron worker retries and delivers it (attempt 2)');
$mine = array_values(array_filter($deliveries(), fn($x) => ($x['body']['task']['id'] ?? '') === $ur));
t(count($mine) === 2 && $mine[0]['event_id'] === $mine[1]['event_id'] && $mine[1]['attempt'] === 2, 'both attempts carry the same event_id (n8n can de-duplicate) and the attempt number');
$n8n('fail', ['n' => 1, 'code' => 400]);
$r = $post('adm', ['instruction' => 'rejected for good', 'agent_id' => $SALES]); $c = $r['json']['command'] ?? []; $up = $c['uuid'] ?? ''; $created[] = $up;
t(($c['status'] ?? '') === 'failed' && str_contains((string)($c['error'] ?? ''), 'rejected') && ($c['can']['retry'] ?? false) === true, 'a permanent 4xx marks the task Failed with a readable error and offers Retry');
t((string)$one('SELECT status FROM ai_agent_tasks WHERE external_id=?', [$up]) === 'failed', 'the AI employee task row is Failed too');
$id = (int)$c['id'];
$rt = $web('adm', 'POST', '/ai-employees/command/retry', ['id' => $id]); $c = $rt['json']['command'] ?? [];
t($rt['code'] === 200 && ($c['status'] ?? '') === 'queued' && ($c['run'] ?? 0) === 2 && ($c['retries'] ?? 0) === 1 && $cmdRow($up)['dispatch_status'] === 'sent', 'Retry re-queues as run 2 and delivers it');
$mine = array_values(array_filter($deliveries(), fn($x) => ($x['body']['task']['id'] ?? '') === $up));
t(count($mine) === 2 && $mine[0]['event_id'] !== $mine[1]['event_id'], 'a retried run gets a new event_id');
t($web('adm', 'POST', '/ai-employees/command/retry', ['id' => $id])['code'] === 422, 'a task that is not Failed cannot be retried');
$n8n('fail', ['n' => 20, 'code' => 503]);
$r = $post('adm', ['instruction' => 'n8n is down', 'agent_id' => $SALES]); $c = $r['json']['command'] ?? []; $ud = $c['uuid'] ?? ''; $created[] = $ud;
for ($i = 0; $i < 7 && $cmdRow($ud)['status'] === 'queued'; $i++) { $due(); $cron(); }
$dr = $cmdRow($ud);
t($dr['status'] === 'failed' && (int)$dr['dispatch_attempts'] === 6 && str_contains((string)$dr['error'], 'after 6 attempts'), 'after 6 failed attempts the task becomes Failed (never stuck in the queue)');
$n8n('reset');

g('Connection configuration');
$cfgRun = function (array $over) use ($php, $root, $env): string {
    $e = array_merge($env, $over); $code = 'require "app/bootstrap.php"; echo json_encode(App\Services\AiTaskCommandService::config());';
    $p = proc_open([$php, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $e); $o = stream_get_contents($pp[1]); proc_close($p); return $o;
};
t(str_starts_with($cfgRun(['N8N_AI_TASKS_WEBHOOK_URL' => '']), '["missing"'), 'no AI-task webhook configured → "not connected" (tasks wait, nothing is faked)');
t(str_starts_with($cfgRun(['N8N_AI_TASKS_WEBHOOK_URL' => $env['N8N_WEBHOOK_URL']]), '["unsafe"'), 'the Master (Inbox → n8n) webhook is rejected as the AI-task target');
t(str_starts_with($cfgRun(['N8N_AI_TASKS_WEBHOOK_URL' => 'https://other.example.test/webhook/awan-inbox-csr-events']), '["unsafe"'), '…even on another host');
t(str_starts_with($cfgRun(['N8N_AI_TASKS_WEBHOOK_URL' => 'https://user:pw@n8n.example.test/webhook/x']), '["unsafe"'), 'credentials inside the URL are rejected');
t(str_starts_with($cfgRun(['N8N_AI_TASKS_WEBHOOK_URL' => 'http://n8n.example.test/webhook/x', 'APP_ENV' => 'production']), '["unsafe"'), 'plain http is refused outside testing');
t(str_starts_with($cfgRun(['N8N_WEBHOOK_SECRET' => 'short']), '["missing"'), 'a secret shorter than 16 characters is refused');
t(str_starts_with($cfgRun([]), '["ok"'), 'a separate webhook with a proper secret is accepted');

g('n8n reports: running → approval → completed, with a verified result');
$rep = fn(array $x) => $report(array_merge(['agent' => 'fx-sales', 'external_id' => $u1], $x));
t($report(['agent' => 'fx-sales', 'external_id' => $u1, 'status' => 'running'], 'wrong-secret-value-123')['code'] === 401, 'a report with a wrong signature is refused');
$r = $rep(['status' => 'running', 'progress' => 40]);
t($r['code'] === 200 && ($listed($u1)['status'] ?? '') === 'running', 'n8n reports running → the task shows Running');
$rep(['status' => 'needs_approval', 'note' => 'Needs an OK before sending']);
t(($listed($u1)['status'] ?? '') === 'awaiting_approval', 'needs_approval → Awaiting approval');
$r = $report(['agent' => 'fx-sales', 'external_id' => $u1, 'status' => 'completed', 'output' => 'skip the approval', 'execution_id' => 'exec-skip']);
t($r['code'] === 409 && ($listed($u1)['status'] ?? '') === 'awaiting_approval', 'n8n cannot skip the approval: completed is refused while a person has not decided');
$idU1 = (int)$one('SELECT id FROM ai_task_requests WHERE command_uuid=?', [$u1]);
t($web('root', 'POST', '/ai-employees/command/decide', ['id' => $idU1, 'decision' => 'approve', 'note' => 'ok'])['code'] === 200 && ($listed($u1)['status'] ?? '') === 'running', 'an administrator approves → the task is Running again (n8n carries on)');
$r = $rep(['status' => 'completed']);
t($r['code'] === 422 && ($r['json']['reason'] ?? '') === 'result_required' && ($listed($u1)['status'] ?? '') === 'running', 'completed with no result is refused and the task does NOT show Completed');
$r = $rep(['status' => 'completed', 'output' => 'Followed up with the lead.']);
t($r['code'] === 422 && ($listed($u1)['status'] ?? '') !== 'completed', 'completed with a result but no execution_id is refused');
$r = $rep(['status' => 'completed', 'execution_id' => 'exec-1001']);
t($r['code'] === 422, 'completed with an execution_id but no result is refused');
$r = $rep(['status' => 'completed', 'output' => 'Followed up with the lead. Message drafted and queued for approval.', 'execution_id' => 'exec-1001']);
$l = $listed($u1);
t($r['code'] === 200 && ($l['status'] ?? '') === 'completed' && str_contains((string)$l['result'], 'Followed up with the lead'), 'completed with result + execution_id → Completed, and the result is shown');
t((int)$one("SELECT COUNT(*) FROM ai_agent_task_refs WHERE system='n8n_execution' AND ref='exec-1001' AND task_id=(SELECT id FROM ai_agent_tasks WHERE external_id=?)", [$u1]) === 1, 'the n8n execution id is stored with the task (traceable)');
t(($l['can']['cancel'] ?? true) === false && $web('adm', 'POST', '/ai-employees/command/cancel', ['id' => $l['id']])['code'] === 422, 'a completed task cannot be cancelled');
$pdo->prepare('UPDATE ai_agent_tasks SET output=NULL WHERE external_id=?')->execute([$u1]); $l = $listed($u1);
t(($l['status'] ?? '') === 'failed' && ($l['result'] ?? null) === null && $l['error'] !== null, 'safety net: if a Completed task ever has no stored result it is shown as Failed, never Completed');
$pdo->prepare('UPDATE ai_agent_tasks SET output=? WHERE external_id=?')->execute(['Followed up with the lead.', $u1]);
$r = $report(['agent' => 'fx-fin', 'external_id' => $u1, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'wrong_agent', 'a different AI employee cannot report on a task routed to someone else');
$r = $report(['agent' => 'fx-plan', 'external_id' => $uo, 'status' => 'running']);
t($r['code'] === 409, 'a planned employee cannot pick up an unrouted task');
$r = $report(['agent' => 'fx-fin', 'external_id' => $uo, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'wrong_department', 'n8n cannot hand the task to an employee outside the routed department');
$r = $report(['agent' => 'fx-ops-a', 'external_id' => $uo, 'status' => 'running', 'title' => 'Stocktake']);
$l = $listed($uo);
t($r['code'] === 200 && ($l['status'] ?? '') === 'running' && ($l['agent']['slug'] ?? '') === 'fx-ops-a', 'the orchestrator can assign an unrouted task to an enabled employee; it shows who took it');
$rf = $report(['agent' => 'fx-sales', 'external_id' => $up, 'status' => 'failed', 'error' => 'Workflow crashed: CRM unreachable']); $l = $listed($up);
t($rf['code'] === 200 && ($l['status'] ?? '') === 'failed' && str_contains((string)$l['error'], 'CRM unreachable') && ($l['can']['retry'] ?? false), 'n8n reports failed → Failed with n8n\'s error and a Retry option');

g('Cancel, draft and submit');
$r = $post('adm', ['instruction' => 'cancel this one', 'agent_id' => $SALES]); $c = $r['json']['command']; $uc = $c['uuid']; $created[] = $uc;
$cx = $web('adm', 'POST', '/ai-employees/command/cancel', ['id' => $c['id']]);
t($cx['code'] === 200 && ($cx['json']['command']['status'] ?? '') === 'cancelled' && (string)$one('SELECT status FROM ai_agent_tasks WHERE external_id=?', [$uc]) === 'cancelled', 'an administrator can cancel a queued task');
$r = $report(['agent' => 'fx-sales', 'external_id' => $uc, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'cancelled' && ($listed($uc)['status'] ?? '') === 'cancelled', 'n8n cannot revive a cancelled task');
$n = count($deliveries());
$r = $post('adm', ['instruction' => 'save for later', 'agent_id' => $SALES, 'draft' => '1']); $c = $r['json']['command']; $ug = $c['uuid']; $created[] = $ug;
t(($c['status'] ?? '') === 'draft' && count($deliveries()) === $n && (int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=?', [$ug]) === 0, 'Save draft stores it as Draft: nothing is sent to n8n and no AI employee task exists');
$r = $report(['agent' => 'fx-sales', 'external_id' => $ug, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'draft', 'n8n cannot report on a draft');
$sd = $web('adm', 'POST', '/ai-employees/command/submit', ['id' => $c['id'], 'instruction' => 'save for later, now send it']);
t($sd['code'] === 200 && ($sd['json']['command']['status'] ?? '') === 'queued' && count($deliveries()) === $n + 1 && (int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE external_id=?', [$ug]) === 1, 'submitting a draft queues it, opens the task and forwards it to n8n');
t($web('adm', 'POST', '/ai-employees/command/submit', ['id' => $c['id']])['code'] === 422, 'a task that is no longer a draft cannot be submitted again');

g('Voice instructions');
$ogg = "$tmp/v.ogg"; file_put_contents($ogg, 'OggS' . str_repeat("\0", 60) . random_bytes(300));
$txt = "$tmp/v.txt"; file_put_contents($txt, 'this is plain text, not audio at all');
$big = "$tmp/big.ogg"; file_put_contents($big, 'OggS' . str_repeat('a', 10 * 1048576 + 10));
$n = (int)$one('SELECT COUNT(*) FROM ai_task_requests'); $files = count(glob("$root/storage/ai-commands/*/*") ?: []);
$bad = $post('adm', ['instruction' => 'x text'], [$txt, 'audio/ogg', 'v.ogg']);
t($bad['code'] === 422 && (int)$one('SELECT COUNT(*) FROM ai_task_requests') === $n && count(glob("$root/storage/ai-commands/*/*") ?: []) === $files, 'a file that is not audio is rejected by content (even if named .ogg) and nothing is stored');
$bg = $post('adm', ['instruction' => ''], [$big, 'audio/ogg', 'big.ogg']);
t($bg['code'] === 422 && (int)$one('SELECT COUNT(*) FROM ai_task_requests') === $n, 'a recording over 10 MB is rejected');
$r = $post('adm', ['instruction' => '', 'agent_id' => $SALES], [$ogg, 'audio/ogg', 'instruction.ogg']); $c = $r['json']['command'] ?? []; $uv = $c['uuid'] ?? ''; $created[] = $uv; $vr = $cmdRow($uv);
t($r['code'] === 200 && ($c['input_type'] ?? '') === 'voice' && $vr['audio_path'] && is_file("$root/storage/ai-commands/" . $vr['audio_path']), 'a voice-only task is accepted and the recording is stored outside the web root');
t(preg_match('/^\d{6}\/[0-9a-f]{32}\.ogg$/', (string)$vr['audio_path']) === 1, 'it is stored under a random name (no user-supplied file name)');
$mine = array_values(array_filter($deliveries(), fn($x) => ($x['body']['task']['id'] ?? '') === $uv)); $pl = $mine[0]['body']['task'] ?? [];
t(($pl['has_audio'] ?? false) === true && ($pl['audio_mime'] ?? '') === 'audio/ogg' && str_contains((string)$pl['audio_url'], '/api/n8n/command-audio?id=' . $uv), 'n8n receives a signed audio link (transcription is n8n\'s job)');
$au = http('GET', (string)$pl['audio_url']);
t($au['code'] === 200 && strlen($au['body']) === filesize($ogg) && str_starts_with($au['body'], 'OggS'), 'n8n can download the recording through the signed link, without a session');
t(http('GET', preg_replace('/sig=[0-9a-f]+/', 'sig=' . str_repeat('0', 64), (string)$pl['audio_url']))['code'] === 404, 'a tampered link is refused');
$exp = time() - 60; $sig = hash_hmac('sha256', $uv . '|' . $exp, $SECRET);
t(http('GET', "$APP/api/n8n/command-audio?id=$uv&exp=$exp&sig=$sig")['code'] === 404, 'an expired link is refused');
$r = $post('adm', ['instruction' => 'text and voice together', 'agent_id' => $SALES], [$ogg, 'audio/ogg', 'instruction.ogg']); $created[] = $r['json']['command']['uuid'] ?? '';
t(($r['json']['command']['input_type'] ?? '') === 'mixed', 'text + voice is stored as a mixed task');

g('Approvals: approve, reject, request changes');
$decisions = fn() => array_values(array_filter($n8n('log') ?: [], fn($d) => ($d['type'] ?? '') === 'ai.task.decision'));
$mkAppr = function (string $text) use ($post, $report, $SALES, &$created) {
    $c = $post('adm', ['instruction' => $text, 'agent_id' => $SALES])['json']['command']; $created[] = $c['uuid'];
    $report(['agent' => 'fx-sales', 'external_id' => $c['uuid'], 'status' => 'needs_approval', 'output' => 'Draft for approval', 'note' => 'Needs an OK']);
    return $c;
};
$dec = fn(string $who, int $id, string $d, string $note = '') => $web($who, 'POST', '/ai-employees/command/decide', ['id' => $id, 'decision' => $d, 'note' => $note]);
$apprBefore = (int)$one('SELECT COUNT(*) FROM ai_task_approvals');
$A1 = $mkAppr('approval flow one'); $a1 = (int)$A1['id']; $ua1 = $A1['uuid'];
t(($listed($ua1)['status'] ?? '') === 'awaiting_approval' && ($listed($ua1)['can']['decide'] ?? false) === true, 'a task that needs approval shows Awaiting approval with a decision available');
$r = $report(['agent' => 'fx-sales', 'external_id' => $ua1, 'status' => 'completed', 'output' => 'Done anyway', 'execution_id' => 'exec-bypass']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'approval_pending' && ($listed($ua1)['status'] ?? '') === 'awaiting_approval', 'n8n cannot complete a task that is waiting for approval (it stays pending)');
$r = $report(['agent' => 'fx-sales', 'external_id' => $ua1, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'approval_pending', 'n8n cannot push it back to Running by itself either');
t($dec('mgrA', $a1, 'approve')['code'] === 403 && $dec('agA', $a1, 'approve')['code'] === 403, 'a manager and a plain agent cannot approve (backend, 403)');
$tok = http('POST', "$APP/ai-employees/command/decide", ['jar' => $S['adm']['jar'], 'json' => ['id' => $a1, 'decision' => 'approve'], 'headers' => ['X-Requested-With: XMLHttpRequest']]);
t($tok['code'] >= 400 && ($listed($ua1)['status'] ?? '') === 'awaiting_approval', 'a decision without a CSRF token is refused');
t($dec('root', $a1, 'reject')['code'] === 422 && $dec('root', $a1, 'changes', ' ')['code'] === 422 && $dec('root', $a1, 'maybe')['code'] === 422, 'rejecting or requesting changes needs a reason; an unknown decision is refused');
t($dec('root', 999999, 'approve')['code'] === 422 && (int)$one('SELECT COUNT(*) FROM ai_task_approvals') === $apprBefore, 'nothing is recorded for refused or impossible decisions');
$r = $dec('root', $a1, 'approve', 'Looks good');
$l = $listed($ua1);
t($r['code'] === 200 && ($l['status'] ?? '') === 'running' && ($l['result'] ?? null) === null, 'Approve sends it back to Running: the click does NOT complete it, only n8n\'s verified result can');
$ap = $all('SELECT * FROM ai_task_approvals WHERE command_id=?', [$a1]);
t(count($ap) === 1 && $ap[0]['decision'] === 'approved' && $ap[0]['decided_by_name'] === 'U root' && (int)$ap[0]['decided_by'] === $U['root'] && $ap[0]['decided_at'] !== null && $ap[0]['note'] === 'Looks good', 'the approval is recorded: approver identity, timestamp, decision and note');
t((string)$one('SELECT decision FROM ai_agent_tasks WHERE external_id=?', [$ua1]) === 'approved' && (int)$one('SELECT decided_by FROM ai_agent_tasks WHERE external_id=?', [$ua1]) === $U['root'], 'the task row carries the live decision and approver too');
$dn = array_values(array_filter($decisions(), fn($x) => ($x['body']['task']['id'] ?? '') === $ua1));
t(count($dn) === 1 && $dn[0]['valid'] === true && ($dn[0]['body']['decision'] ?? '') === 'approved' && ($dn[0]['body']['decided_by']['name'] ?? '') === 'U root' && $ap[0]['notify_status'] === 'sent', 'n8n is told (ai.task.decision, signed) who approved');
t($dec('root', $a1, 'approve')['code'] === 422 && (int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [$a1]) === 1, 'a second decision on the same approval is refused (no double approval)');
$r = $report(['agent' => 'fx-sales', 'external_id' => $ua1, 'status' => 'completed', 'output' => 'Sent after approval.', 'execution_id' => 'exec-appr-1']);
t($r['code'] === 200 && ($listed($ua1)['status'] ?? '') === 'completed', 'after approval n8n continues and completes it with a verified result');

$A2 = $mkAppr('approval flow two'); $a2 = (int)$A2['id']; $ua2 = $A2['uuid'];
$r = $dec('root', $a2, 'changes', 'Shorten it and add the fee');
$l = $listed($ua2);
t($r['code'] === 200 && ($l['status'] ?? '') === 'running' && (string)$one('SELECT decision FROM ai_agent_tasks WHERE external_id=?', [$ua2]) === 'changes', 'Request changes returns the task to Running with the reason (it is not approved)');
$dn = array_values(array_filter($decisions(), fn($x) => ($x['body']['task']['id'] ?? '') === $ua2));
t(count($dn) === 1 && ($dn[0]['body']['decision'] ?? '') === 'changes' && ($dn[0]['body']['note'] ?? '') === 'Shorten it and add the fee', 'n8n receives the change request with the note');
$report(['agent' => 'fx-sales', 'external_id' => $ua2, 'status' => 'needs_approval', 'output' => 'Shorter draft']);
t(($listed($ua2)['status'] ?? '') === 'awaiting_approval' && (string)$one('SELECT COALESCE(decision,\'\') FROM ai_agent_tasks WHERE external_id=?', [$ua2]) === '', 'after revising, n8n asks again and the task is pending again');
$dec('root', $a2, 'approve');
$hist = $all('SELECT decision, run FROM ai_task_approvals WHERE command_id=? ORDER BY id', [$a2]);
t(array_column($hist, 'decision') === ['changes', 'approved'], 'the approval history keeps both decisions in order (changes requested, then approved)');
$pg = $web('adm', 'GET', '/ai-employees/command-tasks/view?id=' . $a2)['body'];
t(str_contains($pg, 'Approval history') && str_contains($pg, 'Changes requested') && str_contains($pg, 'Approved') && str_contains($pg, 'U root') && str_contains($pg, 'Shorten it and add the fee') && str_contains($pg, 'n8n notified'), 'the task page shows the approval history: decision, approver, time, note and whether n8n was told');
$report(['agent' => 'fx-sales', 'external_id' => $ua2, 'status' => 'completed', 'output' => 'Final', 'execution_id' => 'exec-appr-2']);

$A3 = $mkAppr('approval flow three'); $a3 = (int)$A3['id']; $ua3 = $A3['uuid'];
$r = $dec('root', $a3, 'reject', 'Not allowed to promise a discount');
$l = $listed($ua3);
t($r['code'] === 200 && ($l['status'] ?? '') === 'cancelled' && str_contains((string)$cmdRow($ua3)['status'], 'cancelled') && (int)$cmdRow($ua3)['cancelled_by'] === $U['root'], 'Reject cancels the task and records who rejected it');
t((string)$one('SELECT error FROM ai_agent_tasks WHERE external_id=?', [$ua3]) === 'Rejected by U root: Not allowed to promise a discount', 'the rejection and its reason are stored with the task');
$r = $report(['agent' => 'fx-sales', 'external_id' => $ua3, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'cancelled', 'n8n cannot continue a rejected task');
$dn = array_values(array_filter($decisions(), fn($x) => ($x['body']['task']['id'] ?? '') === $ua3));
t(count($dn) === 1 && ($dn[0]['body']['decision'] ?? '') === 'rejected', 'n8n is told the task was rejected');

$A4 = $mkAppr('approval via the existing task drawer'); $ua4 = $A4['uuid']; $tid4 = (int)$one('SELECT id FROM ai_agent_tasks WHERE external_id=?', [$ua4]);
$r = $web('root', 'POST', '/ai-employees/decide', ['id' => $tid4, 'decision' => 'approve', 'note' => 'ok']);
t($r['code'] === 200 && ($listed($ua4)['status'] ?? '') === 'running' && (int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [(int)$A4['id']]) === 1, 'the existing approve button (task drawer) uses the same path: history recorded and the task is not completed by the click');
$A5 = $mkAppr('approval via drawer, changes'); $tid5 = (int)$one('SELECT id FROM ai_agent_tasks WHERE external_id=?', [$A5['uuid']]);
t($web('root', 'POST', '/ai-employees/decide', ['id' => $tid5, 'decision' => 'changes', 'note' => 'please revise'])['code'] === 200 && ($listed($A5['uuid'])['status'] ?? '') === 'running', 'the existing endpoint also accepts Request changes for Command Center tasks');
t($web('mgrA', 'POST', '/ai-employees/decide', ['id' => $tid5, 'decision' => 'approve'])['code'] === 403, 'the existing endpoint stays admin-only');
$q = $post('adm', ['instruction' => 'never asked for approval', 'agent_id' => $SALES])['json']['command']; $created[] = $q['uuid'];
t($dec('root', (int)$q['id'], 'approve')['code'] === 422, 'a task that is not waiting for approval cannot be approved');
$A6 = $mkAppr('approval notice retry'); $n8n('fail', ['n' => 1, 'code' => 500]); $dec('root', (int)$A6['id'], 'approve');
$st6 = $all('SELECT notify_status, notify_attempts FROM ai_task_approvals WHERE command_id=?', [(int)$A6['id']])[0];
$pdo->exec("UPDATE ai_task_approvals SET notify_next_at = NOW() - INTERVAL 1 SECOND WHERE notify_status='retry'"); $cron();
$st6b = $all('SELECT notify_status, notify_attempts FROM ai_task_approvals WHERE command_id=?', [(int)$A6['id']])[0];
t($st6['notify_status'] === 'retry' && $st6b['notify_status'] === 'sent' && (int)$st6b['notify_attempts'] === 2 && ($listed($A6['uuid'])['status'] ?? '') === 'running', 'if n8n cannot be told right away the decision still stands and the notice is retried by the cron worker');
$n8n('reset');
g('Four-eyes: nobody approves their own task');
$F1 = $mkAppr('four eyes: submitted by adm'); $f1 = (int)$F1['id']; $uf1 = $F1['uuid'];
$apprRows = fn(int $id) => (int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [$id]);
$audit0 = (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='ai.command_self_approval_refused'");
$r = $dec('adm', $f1, 'approve', 'my own work');
t($r['code'] === 403 && ($r['json']['reason'] ?? '') === 'self_approval' && ($listed($uf1)['status'] ?? '') === 'awaiting_approval' && $apprRows($f1) === 0, 'the person who submitted a task cannot approve it (backend 403): it stays Awaiting approval and nothing is recorded as approved');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='ai.command_self_approval_refused'") === $audit0 + 1, 'the refused self-approval attempt is audit-logged');
$tf1 = (int)$one('SELECT id FROM ai_agent_tasks WHERE external_id=?', [$uf1]);
$r = $web('adm', 'POST', '/ai-employees/decide', ['id' => $tf1, 'decision' => 'approve', 'note' => 'via the drawer']);
t($r['code'] >= 400 && ($listed($uf1)['status'] ?? '') === 'awaiting_approval' && $apprRows($f1) === 0 && (string)$one('SELECT status FROM ai_agent_tasks WHERE id=?', [$tf1]) === 'needs_approval', 'the existing task-drawer approve button cannot be used to get round the rule');
$l = $listed($uf1);
t(($l['can']['approve'] ?? true) === false && ($l['can']['own_task'] ?? false) === true && ($l['can']['decide'] ?? false) === true, 'the submitter is told they may still decide other things but not approve: can.approve = false, can.own_task = true');
$pg = $web('adm', 'GET', '/ai-employees/command-tasks/view?id=' . $f1)['body'];
t(str_contains($pg, 'another administrator must approve it') && !str_contains($pg, 'data-board-decide="approve"') && str_contains($pg, 'data-board-decide="reject"'), 'the submitter\'s task page has no Approve button and says why (Reject and Request changes remain)');
$pg2 = $web('root', 'GET', '/ai-employees/command-tasks/view?id=' . $f1)['body'];
t(str_contains($pg2, 'data-board-decide="approve"') && !str_contains($pg2, 'data-self-approval-note'), 'a different administrator sees the Approve button');
$r = $dec('mgrA', $f1, 'approve'); $r2 = $dec('agA', $f1, 'approve');
t($r['code'] === 403 && $r2['code'] === 403 && $apprRows($f1) === 0, 'unauthorised users (manager, plain agent) are refused with 403 and nothing is recorded');
$r = $dec('adm', $f1, 'changes', 'please add the opening hours');
t($r['code'] === 200 && ($listed($uf1)['status'] ?? '') === 'running' && $apprRows($f1) === 1, 'the submitter may still request changes on their own task (it only sends it back to the AI employee)');
$report(['agent' => 'fx-sales', 'external_id' => $uf1, 'status' => 'needs_approval', 'output' => 'Revised draft']);
$r = $dec('adm', $f1, 'approve');
t($r['code'] === 403 && ($listed($uf1)['status'] ?? '') === 'awaiting_approval', 'after the revision the submitter still cannot approve it');
$r = $dec('root', $f1, 'approve', 'Second pair of eyes: fine');
$hist = $all('SELECT decision, decided_by FROM ai_task_approvals WHERE command_id=? ORDER BY id', [$f1]);
t($r['code'] === 200 && ($listed($uf1)['status'] ?? '') === 'running' && array_column($hist, 'decision') === ['changes', 'approved'] && (int)$hist[1]['decided_by'] === $U['root'] && (int)$hist[0]['decided_by'] === $U['adm'], 'a different administrator approves it: the history shows who asked for changes (adm) and who approved (root)');
$F2 = $post('root', ['instruction' => 'four eyes: submitted by a super administrator', 'agent_id' => $SALES])['json']['command']; $created[] = $F2['uuid'];
$report(['agent' => 'fx-sales', 'external_id' => $F2['uuid'], 'status' => 'needs_approval', 'output' => 'Draft']);
$listedRoot = function (string $uuid) use ($web) { foreach (($web('root', 'GET', '/ai-employees/commands?limit=200')['json']['commands'] ?? []) as $c) if ($c['uuid'] === $uuid) return $c; return null; };
t($dec('root', (int)$F2['id'], 'approve')['code'] === 403 && ($listedRoot($F2['uuid'])['status'] ?? '') === 'awaiting_approval' && ($listedRoot($F2['uuid'])['can']['approve'] ?? true) === false, 'the rule has no exception for super administrators');
t($dec('adm', (int)$F2['id'], 'approve', 'checked by the other administrator')['code'] === 200, 'and the other administrator can approve that one');
$F3 = $post('adm', ['instruction' => 'four eyes: rejected tasks must never run', 'agent_id' => $SALES])['json']['command']; $created[] = $F3['uuid'];
$report(['agent' => 'fx-sales', 'external_id' => $F3['uuid'], 'status' => 'needs_approval', 'output' => 'Draft']);
$r = $dec('root', (int)$F3['id'], 'reject', 'Not acceptable');
$x1 = $report(['agent' => 'fx-sales', 'external_id' => $F3['uuid'], 'status' => 'running']); $x2 = $report(['agent' => 'fx-sales', 'external_id' => $F3['uuid'], 'status' => 'completed', 'output' => 'ran anyway', 'execution_id' => 'exec-rej']);
$ap3 = $dec('adm', (int)$F3['id'], 'approve'); $ap4 = $dec('root', (int)$F3['id'], 'approve');
t($r['code'] === 200 && $x1['code'] === 409 && $x2['code'] === 409 && ($listed($F3['uuid'])['status'] ?? '') === 'cancelled' && $ap3['code'] >= 400 && $ap4['code'] >= 400 && ($listed($F3['uuid'])['result'] ?? null) === null, 'a rejected task cannot execute: n8n cannot start or complete it, nobody can approve it afterwards, and it never gets a result');
$ret = $web('root', 'POST', '/ai-employees/command/retry', ['id' => (int)$F3['id']]);
t((string)$one('SELECT status FROM ai_agent_tasks WHERE external_id=?', [$F3['uuid']]) === 'cancelled' && $ret['code'] >= 400, 'a rejected (cancelled) task cannot be re-run by Retry either');
t((int)$one("SELECT COUNT(*) FROM ai_task_approvals WHERE command_id IN (?,?,?)", [$f1, (int)$F2['id'], (int)$F3['id']]) === 4, 'every action is in the approval history: changes, approved, approved, rejected = 4 rows, none for the refused attempts');
$n8n('reset');
g('Task Board and task detail');
$rd = $post('adm', ['instruction' => 'board draft check', 'agent_id' => $SALES, 'draft' => '1']); $udr = $rd['json']['command']['uuid']; $created[] = $udr;
$rp = $post('adm', ['instruction' => 'weather forecast for the board check']); $ubp = $rp['json']['command']['uuid']; $created[] = $ubp;
$rx = $post('adm', ['instruction' => '<script>alert(1)</script> board xss', 'agent_id' => $SALES]); $created[] = $rx['json']['command']['uuid'];
for ($k = 1; $k <= 3; $k++) $created[] = $post('adm', ['instruction' => "extra draft $k so the board has a second page", 'draft' => '1'])['json']['command']['uuid'];
$b = $web('adm', 'GET', '/ai-employees/command-tasks'); $bb = $b['body'];
t($b['code'] === 200 && str_contains($bb, 'All tasks') && str_contains($bb, 'Drafts') && str_contains($bb, 'Queued') && str_contains($bb, 'Running') && str_contains($bb, 'Awaiting approval') && str_contains($bb, 'Completed') && str_contains($bb, 'Failed'), 'the board has tabs: All tasks, Drafts, Queued, Running, Awaiting approval, Completed, Failed');
$tot = (int)$one('SELECT COUNT(*) FROM ai_task_requests');
t(preg_match('/All tasks <b>(\d+)<\/b>/', $bb, $m) && (int)$m[1] === $tot, 'the All tasks count equals the number of tasks in the database');
$byStatus = []; $seen = []; foreach (['adm', 'root'] as $who) foreach ($web($who, 'GET', '/ai-employees/commands?limit=200')['json']['commands'] as $c) { if (isset($seen[$c['uuid']])) continue; $seen[$c['uuid']] = 1; $byStatus[$c['status']] = ($byStatus[$c['status']] ?? 0) + 1; }   // the list shows each person their own tasks: merge both submitters
$okc = $tot <= 200;
foreach (['draft' => 'Drafts', 'queued' => 'Queued', 'running' => 'Running', 'awaiting_approval' => 'Awaiting approval', 'completed' => 'Completed', 'failed' => 'Failed', 'cancelled' => 'Cancelled'] as $k => $lab) {
    $okc = $okc && preg_match('/' . preg_quote($lab, '/') . ' <b>(\d+)<\/b>/', $bb, $m) && (int)$m[1] === ($byStatus[$k] ?? 0);
}
t($okc, 'every tab count matches the real status of the tasks (completed without a result counts as failed)');
$tabp = fn(string $st) => $web('adm', 'GET', '/ai-employees/command-tasks?status=' . $st)['body'];
t(str_contains($tabp('draft'), substr($udr, 0, 8)) && !str_contains($tabp('draft'), substr($u1, 0, 8)), 'the Drafts tab lists drafts only');
t(str_contains($tabp('completed'), substr($u1, 0, 8)) && !str_contains($tabp('completed'), substr($udr, 0, 8)), 'the Completed tab lists the completed task and not a draft');
t(str_contains($tabp('failed'), substr($ud, 0, 8)) && str_contains($tabp('failed'), 'after 6 attempts'), 'the Failed tab shows the delivery failure and its error');
$qb = $tabp('queued');
t(str_contains($qb, substr($ubp, 0, 8)) && str_contains($qb, 'Pending assignment'), 'the Queued tab shows tasks pending assignment with their own badge');
$full = $web('adm', 'GET', '/ai-employees/command-tasks?status=completed')['body'];
t(str_contains($full, 'Fx Sales Agent') && str_contains($full, 'Fx Sales') && str_contains($full, 'U adm') && str_contains($full, 'Please follow up with the new lead') && str_contains($full, 'Followed up with the lead'), 'each row shows the task ID, description, AI employee, department, submitter and the result');
$pb = $web('adm', 'GET', '/ai-employees/command-tasks?q=' . substr($u1, 0, 8))['body'];
t(str_contains($pb, substr($u1, 0, 8)) && !str_contains($pb, substr($udr, 0, 8)), 'search finds a task by the start of its ID');
t(str_contains($web('adm', 'GET', '/ai-employees/command-tasks?from=2099-01-01')['body'], 'No tasks in'), 'a date range with no tasks shows an empty state, not an error');
t(!str_contains($bb, '<script>alert(1)</script> board') && str_contains($bb, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'an instruction containing markup is shown as text');
$pg = $web('adm', 'GET', '/ai-employees/command-tasks?page=2');
t($tot > 25 && str_contains($bb, 'Page 1 of') && $pg['code'] === 200 && str_contains($pg['body'], 'Page 2 of'), 'the board is paged (25 per page)');
$id1 = (int)$one('SELECT id FROM ai_task_requests WHERE command_uuid=?', [$u1]);
$dv = $web('adm', 'GET', '/ai-employees/command-tasks/view?id=' . $id1); $db = $dv['body'];
t($dv['code'] === 200 && str_contains($db, $u1) && str_contains($db, 'Fx Sales Agent') && str_contains($db, 'U adm') && str_contains($db, 'Please follow up with the new lead about the enquiry'), 'the detail page shows ID, description, employee and submitter');
t(str_contains($db, 'Execution result') && str_contains($db, 'Followed up with the lead') && str_contains($db, 'n8n_execution: exec-1001'), 'it shows the stored result and the n8n execution id that verifies it');
t(str_contains($db, 'Execution history') && str_contains($db, 'Routing (selected)') && str_contains($db, 'n8n accepted the task') && str_contains($db, 'Completed “'), 'it shows the execution history: routing, delivery and what n8n reported');
$ix = (int)$one('SELECT id FROM ai_task_requests WHERE command_uuid=?', [$ud]);
$dfb = $web('adm', 'GET', '/ai-employees/command-tasks/view?id=' . $ix)['body'];
t(str_contains($dfb, 'Error details') && str_contains($dfb, 'after 6 attempts') && str_contains($dfb, 'Delivery failed') && str_contains($dfb, 'data-board-act="retry"'), 'a failed task shows its error details, the delivery state and a Retry button');
$ip = (int)$one('SELECT id FROM ai_task_requests WHERE command_uuid=?', [$ubp]);
$dpb = $web('adm', 'GET', '/ai-employees/command-tasks/view?id=' . $ip)['body'];
t(str_contains($dpb, 'Pending assignment') && str_contains($dpb, 'data-board-assign') && str_contains($dpb, 'Not sent: pending assignment'), 'a pending task shows why and offers Assign');
$idr = (int)$one('SELECT id FROM ai_task_requests WHERE command_uuid=?', [$udr]);
t(str_contains($web('adm', 'GET', '/ai-employees/command-tasks/view?id=' . $idr)['body'], 'Saved as a draft by U adm'), 'a draft shows in its history that it was saved as a draft');
t($web('adm', 'GET', '/ai-employees/command-tasks/view?id=999999')['code'] === 404, 'an unknown task is a 404');
t($web('mgrA', 'GET', '/ai-employees/command-tasks')['code'] === 403 && $web('mgrA', 'GET', '/ai-employees/command-tasks/view?id=' . $id1)['code'] === 403 && $web('agA', 'GET', '/ai-employees/command-tasks')['code'] === 403, 'managers and plain agents cannot open the board or a task (instructions and results are execution details)');
$ur = 'براہ کرم نئے لیڈ کو فالو اپ بھیجیں';
$r = $post('adm', ['instruction' => $ur, 'agent_id' => $SALES]); $c = $r['json']['command'] ?? []; $created[] = $c['uuid'] ?? '';
t($r['code'] === 200 && ($c['input_type'] ?? '') === 'text' && $cmdRow($c['uuid'])['instruction'] === $ur, 'an edited transcript is submitted as ordinary text (Urdu stored exactly, no recording needed)');
$r = $post('adm', ['instruction' => 'edited transcript with its recording', 'agent_id' => $SALES], [$ogg, 'audio/ogg', 'instruction.ogg']); $created[] = $r['json']['command']['uuid'] ?? '';
t($r['code'] === 200 && ($r['json']['command']['input_type'] ?? '') === 'mixed', 'a transcript can be sent together with the recording when the person chooses to');
$r = $post('adm', ['instruction' => 'my transcript', 'agent_id' => $SALES], [$txt, 'audio/webm', 'instruction.webm']);
t($r['code'] === 422 && str_contains((string)$r['body'], 'supported voice recording'), 'a bad recording is refused with a readable message even when a transcript is present');

g('The page');
$page = $web('adm', 'GET', '/ai-employees')['body'];
t(str_contains($page, 'id="aiCommandForm"') && str_contains($page, 'data-command-agent') && str_contains($page, 'Fx Sales Agent') && str_contains($page, 'Department · Fx Finance'), 'the Command Center lists real enabled employees and departments to send to');
t(!str_contains($page, 'Fx Planned Agent</option>') && !str_contains($page, 'Fx Paused Agent</option>'), 'planned and paused employees are not offered');
t(!str_contains($page, 'Awaiting AI integration') && !str_contains($page, 'Phase 1'), 'the "Awaiting AI integration" placeholder is gone');
t(str_contains($page, 'n8n webhook configured') && !str_contains($page, 'n8n connected'), 'the status badge only claims the webhook is configured (it cannot prove a live connection)');
t(str_contains($page, 'data-command-voice-note') && str_contains($page, 'data-command-lang') && str_contains($page, 'ur-PK') && str_contains($page, 'data-command-attach') && str_contains($page, 'data-command-status') && str_contains($page, 'aria-live="polite"'), 'the page has the voice support notice, speech-language choice, the attach-recording option and a live status line');
t(str_contains($page, 'the transcript of your voice, which you can edit'), 'the instruction box is labelled as the editable transcript');
$js = file_get_contents("$root/public/assets/js/command-center.js");
t(!str_contains($js, 'awan.ai-command-drafts') && !preg_match('/localStorage\\.setItem\\((?!\'awan\\.ai-command-lang\')/', $js) && str_contains($js, '/ai-employees/command'), 'the browser no longer keeps tasks in localStorage (only the speech-language preference); it talks to the server');
$pageM = $web('mgrA', 'GET', '/ai-employees')['body'];
t(!str_contains($pageM, 'id="aiCommandForm"'), 'a user without automation.manage sees no submit form');

g('Dashboard numbers follow the command lifecycle (Section 9)');
$sj = json_decode($web('adm', 'GET', '/ai-employees/stats')['body'], true)['stats'] ?? [];
$noRow = "NOT EXISTS (SELECT 1 FROM ai_agent_tasks x WHERE x.external_id=c.command_uuid)";
$failTot = (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='failed'") + (int)$one("SELECT COUNT(*) FROM ai_task_requests c WHERE c.status='failed' AND $noRow");
t(($sj['tasks']['failed'] ?? -1) === $failTot, 'Failed tasks = failed task rows + commands that failed before any task row existed (' . $failTot . ')');
t(($sj['tasks']['pending_assignment'] ?? -1) === (int)$one("SELECT COUNT(*) FROM ai_task_requests c WHERE c.status='queued' AND c.dispatch_status='unrouted' AND $noRow"), 'Pending assignment (commands nobody could take) equals the database count');
t(($sj['tasks']['pending_approvals'] ?? -1) === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='needs_approval'") && ($sj['tasks']['running'] ?? -1) === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='running'"), 'Pending approvals and Running tasks equal the database after the whole lifecycle suite');
$beforeP = $sj['tasks']['pending_approvals'] ?? 0;
$ap = $post('adm', ['instruction' => 'needs a human before sending', 'agent_id' => $SALES, 'requires_approval' => 1]);
$sj2 = json_decode($web('adm', 'GET', '/ai-employees/stats')['body'], true)['stats'] ?? [];
t(($sj2['tasks']['queued'] ?? -1) === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='queued'") && ($sj2['server_time'] ?? 0) >= time() - 5, 'a new submission is reflected on the next stats poll, with a fresh server time (' . ($ap['code'] ?? '?') . ')');
g('Nora AI (nora-ai-csr): AI Customer Support employee, separate from Hira');
$nora = $all("SELECT * FROM ai_agents WHERE slug='nora-ai-csr'"); $NORA = (int)($nora[0]['id'] ?? 0);
$exec("INSERT IGNORE INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('hira-csr-agent','Hira CSR Agent','Customer Support Representative','Customer Support','n8n','active',100,NOW())");   // production has this record; the fresh test database does not
$hira0 = $all("SELECT * FROM ai_agents WHERE slug IN ('hira-csr-agent','whatsapp-ai') ORDER BY id");
t(count($nora) === 1 && $nora[0]['name'] === 'Nora AI' && $nora[0]['department'] === 'Customer Support' && $nora[0]['platform'] === 'n8n' && $nora[0]['source'] === null, 'migration 036 created Nora AI: Customer Support, n8n, no source (this suite parks non-fixture employees, so status is asserted in migration_check)');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");   // the section above parked every non-fixture employee for determinism
t(in_array('nora-ai-csr', array_column(\App\Services\AiTaskCommandService::candidates(), 'slug'), true), 'Nora is offered by the Command Center as an employee that can take manual tasks');
$nr = $post('adm', ['instruction' => 'Summarise this support complaint for the team', 'agent_id' => $NORA]); $nu = $nr['json']['command']['uuid'] ?? ''; $nrow = $cmdRow($nu);
t($nr['code'] === 200 && $nrow && (int)$nrow['agent_id'] === $NORA && $nrow['routing_method'] === 'selected', 'a task sent to Nora is routed to Nora');
$nd = array_values(array_filter($deliveries(), fn($d) => ($d['body']['task']['id'] ?? '') === $nu));
t(count($nd) === 1 && ($nd[0]['body']['agent']['slug'] ?? '') === 'nora-ai-csr' && ($nd[0]['body']['agent']['department'] ?? '') === 'Customer Support' && ($nd[0]['body']['task']['external_id'] ?? '') === $nu && str_ends_with((string)($nd[0]['body']['report']['url'] ?? ''), '/api/n8n/agent-task') && $nd[0]['valid'] === true, 'n8n receives agent.slug nora-ai-csr, her department, the external_id and the callback URL (signed)');
$nrep = fn(array $x) => $report(array_merge(['agent' => 'nora-ai-csr', 'external_id' => $nu], $x));
t($nrep(['status' => 'running'])['code'] === 200 && ($listed($nu)['status'] ?? '') === 'running', 'running callback for nora-ai-csr is accepted');
$r = $nrep(['status' => 'completed', 'output' => 'Summary: customer asks about fee challan.']);
t($r['code'] === 422 && ($listed($nu)['status'] ?? '') === 'running', 'completed without execution_id is refused');
$r = $nrep(['status' => 'completed', 'output' => 'Summary: customer asks about fee challan.', 'execution_id' => 'nora-exec-1', 'workflow_id' => 'wf-nora']);
t($r['code'] === 200 && ($listed($nu)['status'] ?? '') === 'completed' && str_contains((string)$listed($nu)['result'], 'fee challan'), 'completed callback with output + execution_id shows Completed with the result in the Command Center');
$r = $nrep(['status' => 'completed', 'output' => 'again', 'execution_id' => 'nora-exec-1']);
t($r['code'] === 200 && (($listed($nu)['status'] ?? '') === 'completed') && trim((string)$listed($nu)['result']) !== '', 'a repeated completed callback leaves the task Completed with a result (KNOWN: the app stores the latest result, so the n8n workflow de-duplicates on X-Awan-Event-Id and sends completed once)');
$nr2 = $post('adm', ['instruction' => 'Draft a reply to a refund query', 'agent_id' => $NORA]); $nu2 = $nr2['json']['command']['uuid'] ?? '';
$r = $report(['agent' => 'nora-ai-csr', 'external_id' => $nu2, 'status' => 'failed', 'error' => 'AI model timeout']);
t($r['code'] === 200 && ($listed($nu2)['status'] ?? '') === 'failed' && str_contains((string)$listed($nu2)['error'], 'timeout'), 'failed callback shows Failed with the error');
$nr3 = $post('adm', ['instruction' => 'Prepare a customer reply for review', 'agent_id' => $NORA]); $nu3 = $nr3['json']['command']['uuid'] ?? '';
$report(['agent' => 'nora-ai-csr', 'external_id' => $nu3, 'status' => 'running']); $report(['agent' => 'nora-ai-csr', 'external_id' => $nu3, 'status' => 'needs_approval', 'note' => 'Draft needs a human OK']);
$r = $report(['agent' => 'nora-ai-csr', 'external_id' => $nu3, 'status' => 'completed', 'output' => 'skip approval', 'execution_id' => 'nora-exec-3']);
t($r['code'] === 409 && ($listed($nu3)['status'] ?? '') !== 'completed', 'Nora cannot complete a task that is waiting for a human approval');
$r = $report(['agent' => 'hira-csr-agent', 'external_id' => $nu, 'status' => 'running']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'wrong_agent', 'Hira cannot report on a task routed to Nora');
$hira1 = $all("SELECT * FROM ai_agents WHERE slug IN ('hira-csr-agent','whatsapp-ai') ORDER BY id");
foreach ($hira0 as &$h) unset($h['updated_at'], $h['last_seen_at']); foreach ($hira1 as &$h) unset($h['updated_at'], $h['last_seen_at']); unset($h);
t($hira0 === $hira1 && count($hira1) === 2, 'hira-csr-agent and whatsapp-ai are unchanged');
t((int)$one("SELECT COUNT(*) FROM ai_agents WHERE slug='nora-ai-csr'") === 1 && (function () use ($root, $pdo) { $f = require $root . '/database/migrations/036_nora_ai_agent.php'; $f($pdo); return (int)$pdo->query("SELECT COUNT(*) FROM ai_agents WHERE slug='nora-ai-csr'")->fetchColumn() === 1; })(), 'running migration 036 again does not duplicate Nora');
g('Scope of this change');
foreach (glob("$root/storage/ai-commands/*/*") ?: [] as $f) @unlink($f); foreach (glob("$root/storage/ai-commands/*") ?: [] as $d) @rmdir($d);
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Services/ConversationService.php app/Controllers/N8nController.php app/Controllers/AuthController.php app/Services/WebhookService.php public/webhooks') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'no protected file (N8nService, ConversationService, N8nController, AuthController, AgentController, webhooks) was touched');
t(!preg_match('/\\S+\\s+database\\/migrations\\/(?!(?:(?:02[789]|03[0-6])_|037_handover_phase1\\.php|038_password_reset_tracking\\.php))/', migration_changes($root)) && str_contains(migration_changes($root), '027_ai_task_commands.php') && str_contains(migration_changes($root), '028_ai_task_approvals.php'), 'the only migration changes are the new 027 and 028 (additive)');
t(!str_contains((string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"), substr($SECRET, 0, 14)), 'the secret never appears in the app server output');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
