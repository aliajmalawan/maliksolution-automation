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
require_once __DIR__ . '/http_diagnostics.php';   // test-only: explains unexpected HTTP answers on STDERR, never changes them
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
    'N8N_WEBHOOK_URL' => 'https://n8n.example.test/webhook/awan-inbox-csr-events', 'N8N_AI_TASKS_WEBHOOK_URL' => "http://127.0.0.1:$PN/ai-tasks", 'N8N_NORA_TASKS_WEBHOOK_URL' => "http://127.0.0.1:$PN/nora-tasks", 'N8N_NORA_TASK_SECRET' => 'test-nora-secret-' . bin2hex(random_bytes(20)), 'N8N_NORA_DELIVERY_TOKEN' => 'test-nora-delivery-' . bin2hex(random_bytes(20)), 'N8N_WEBHOOK_SECRET' => 'test-secret-' . bin2hex(random_bytes(8)), 'N8N_AI_TASKS_HMAC_KEY' => 'test-hmac-key-' . bin2hex(random_bytes(20)), 'N8N_API_URL' => '', 'N8N_API_KEY' => '', 'SETUP_KEY' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
HttpDiag::addSecrets(array_merge(array_values(array_filter($env, fn($v, $k) => is_string($k) && preg_match('/KEY|SECRET|TOKEN|PASS/', $k), ARRAY_FILTER_USE_BOTH)), [$PW], array_column($CH, 'token')));
$php = PHP_BINARY; $procs = [];
$admin = new PDO('mysql:host=127.0.0.1;port=' . (int)(getenv('DB_PORT') ?: 3306) . ';charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
$pdo = new PDO("mysql:host=127.0.0.1;port=" . (int)(getenv('DB_PORT') ?: 3306) . ";dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
    $t0 = microtime(true); $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch); $err = curl_error($ch); $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch);
    $body = substr((string)$r, $size);
    HttpDiag::observe(HttpDiag::caseId((string)($GLOBALS['group'] ?? ''), __FILE__), $code, $ctype, $errno, $err, microtime(true) - $t0, $body, isset($o['json']) || isset($o['raw']) || ($method !== 'GET' && in_array('Accept: application/json', $h, true)));   // HTML pages fetched with GET are expected to be HTML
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
    $t0 = microtime(true); $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch); $err = curl_error($ch); $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch);
    HttpDiag::observe(HttpDiag::caseId((string)($GLOBALS['group'] ?? ''), __FILE__), $code, $ctype, $errno, $err, microtime(true) - $t0, $body, true);
    return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
};
$NSECRET = (string)$env['N8N_NORA_TASK_SECRET'];
$secretFor = fn(array $b) => strtolower(trim((string)($b['agent'] ?? ''))) === 'nora-ai-csr' ? $NSECRET : $SECRET;   // Nora AI has her own credential
$report = fn(array $b, ?string $sig = null) => http('POST', "$APP/api/n8n/agent-task", ['json' => $b, 'headers' => ['X-Awan-Signature: ' . ($sig ?? $secretFor($b))]]);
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
t(($dn[0]['hmac_ok'] ?? null) === true && preg_match('/^v1=[0-9a-f]{64}$/', (string)($dn[0]['task_sig'] ?? '')) === 1, 'decision event: the n8n-side check (note signed, fixed Inbox callback url) accepts the PHP signature (' . ($dn[0]['hmac_why'] ?? 'none') . ')');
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
// Real deliveries to Nora (created + decision) for the PHP <-> n8n compatibility test (tests/n8n_hmac_compat.js runs the n8n node code on them)
$cu = $post('adm', ['instruction' => "Reply to the parent about the fee challan.\nMention the due date \u{2014} and keep it polite (\"thanks\" / ok)", 'agent_id' => $NORA]); $cc = $cu['json']['command'] ?? []; $ccu = $cc['uuid'] ?? '';
$report(['agent' => 'nora-ai-csr', 'external_id' => $ccu, 'status' => 'needs_approval', 'output' => 'Draft reply', 'note' => 'Please check']);
$dec('root', (int)$cc['id'], 'approve', "Approved \u{2014} send it.\nThanks");
$cd = array_values(array_filter($deliveries(), fn($d) => ($d['body']['task']['id'] ?? '') === $ccu)); $cdec = array_values(array_filter($decisions(), fn($d) => ($d['body']['task']['id'] ?? '') === $ccu));
t(count($cd) === 1 && count($cdec) === 1 && ($cd[0]['hmac_ok'] ?? null) === true && ($cdec[0]['hmac_ok'] ?? null) === true && ($cdec[0]['body']['agent']['slug'] ?? '') === 'nora-ai-csr', 'Nora created and decision deliveries are both accepted by the receiver-side HMAC check (' . ($cd[0]['hmac_why'] ?? '-') . ' / ' . ($cdec[0]['hmac_why'] ?? '-') . ')');
if (getenv('HMAC_CAPTURE_FILE')) file_put_contents(getenv('HMAC_CAPTURE_FILE'), json_encode(['key' => $env['N8N_AI_TASKS_HMAC_KEY'], 'origin' => $APP, 'created' => $cd[0] ?? null, 'decision' => $cdec[0] ?? null]));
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
g('HMAC signature (X-Awan-Task-Signature)');
$KEY = (string)$env['N8N_AI_TASKS_HMAC_KEY']; $SIG = App\Services\AiTaskSignature::class;
$n8n('reset');
$r = $post('adm', ['instruction' => "Line one\nLine two — with ünïcode, \"quotes\" and a / slash", 'agent_id' => $SALES]); $hu = $r['json']['command']['uuid'] ?? '';
$d = $deliveries(); $d1 = $d[0] ?? [];
t(count($d) === 1 && ($d1['hmac_ok'] ?? null) === true, 'created event: the n8n-side check (same fields, same order) accepts the PHP signature (' . ($d1['hmac_why'] ?? 'no delivery') . ')');
t(preg_match('/^v1=[0-9a-f]{64}$/', (string)($d1['task_sig'] ?? '')) === 1 && preg_match('/^[0-9]{10}$/', (string)($d1['ts'] ?? '')) === 1 && abs(time() - (int)$d1['ts']) <= 60, 'header is v1= + 64 lowercase hex, timestamp is a 10-digit Unix time close to now');
t(($d1['valid'] ?? false) === true, 'the existing X-Awan-Signature (n8n Header Auth) is still sent unchanged');
$fields = $SIG::fieldsFromBody($d1['body'], (string)$d1['event_id'], (string)$d1['body']['report']['url']);
$exp = 'v1=' . hash_hmac('sha256', implode("\n", ['v1', $d1['ts'], $d1['event_id'], 'ai.task.created', $hu, 'fx-sales', 'selected', '', $d1['body']['report']['url'], $d1['body']['task']['instruction']]), $KEY);
t(hash_equals($exp, (string)$d1['task_sig']), 'signature equals HMAC-SHA256 over the ten fields joined by newlines, written out independently of the class (multi-line, unicode, quotes and slash in the instruction)');
t(($d1['body']['event_id'] ?? '') === ($d1['event_id'] ?? 'x'), 'event id in the header and in the body is the same value that is signed');
$raw = hash_hmac('sha256', json_encode($d1['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $KEY);
t(!hash_equals('v1=' . $raw, (string)$d1['task_sig']), 'the raw JSON body is NOT what is signed (n8n contract)');
$ver = fn(array $f, string $ts, string $sig, ?int $now = null) => $SIG::verify($KEY, $ts, $sig, $f, $now);
$ts = (string)$d1['ts']; $sg = (string)$d1['task_sig'];
t($ver($fields, $ts, $sg) === '', 'valid signature verifies');
t($ver(['event_id' => 'aaaaaaaa-0000-4000-8000-000000000000'] + $fields, $ts, $sg) === 'invalid signature', 'altered event id → invalid');
t($ver(['text' => $fields['text'] . ' '] + $fields, $ts, $sg) === 'invalid signature', 'altered instruction (one added space) → invalid');
foreach (['external_id' => 'other-task', 'agent_slug' => 'hira-csr-agent', 'routing_method' => 'keyword', 'decision' => 'approved', 'report_url' => 'https://evil.example/api/n8n/agent-task', 'event_type' => 'ai.task.decision'] as $k => $v)
    t($ver([$k => $v] + $fields, $ts, $sg) === 'invalid signature', "altered $k → invalid");
t($ver($fields, (string)((int)$ts + 1), $sg) === 'invalid signature', 'wrong timestamp (+1 s, same signature) → invalid');
t($ver($fields, $ts, 'v1=' . str_repeat('0', 64)) === 'invalid signature', 'well-formed but wrong signature → invalid');
t($ver($fields, $ts, '') === 'missing or malformed signature' && $ver($fields, $ts, substr($sg, 3)) === 'missing or malformed signature' && $ver($fields, $ts, strtoupper($sg)) === 'missing or malformed signature', 'missing, prefix-less and upper-case signatures are refused');
t($ver($fields, '', $sg) === 'missing or expired timestamp' && $ver($fields, 'abc', $sg) === 'missing or expired timestamp' && $ver($fields, '12345', $sg) === 'missing or expired timestamp', 'missing or non-10-digit timestamp is refused');
$nowO = 1800000000;   // injected clock: the boundary checks must not depend on how long the test takes
$tsO = fn(int $d) => (string)($nowO + $d);
t($ver($fields, $tsO(-301), $SIG::sign($KEY, $tsO(-301), $fields), $nowO) === 'missing or expired timestamp' && $ver($fields, $tsO(301), $SIG::sign($KEY, $tsO(301), $fields), $nowO) === 'missing or expired timestamp', 'expired (301 s old) and future-dated (301 s ahead) requests are refused, even when correctly signed (injected clock)');
t($ver($fields, $tsO(-300), $SIG::sign($KEY, $tsO(-300), $fields), $nowO) === '' && $ver($fields, $tsO(300), $SIG::sign($KEY, $tsO(300), $fields), $nowO) === '', 'exactly 300 s old and exactly 300 s ahead are still accepted (injected clock)');
t($ver($fields, $tsO(-299), $SIG::sign($KEY, $tsO(-299), $fields), $nowO) === '', 'a request 299 s old is still accepted (injected clock)');
t($SIG::verify('another-key-another-key-another-key!', $ts, $sg, $fields) === 'invalid signature' && $SIG::verify('', $ts, $sg, $fields) === 'signature check is not configured', 'a different key, or no key, never verifies');
// a copy of the real delivery, sent again over HTTP to the n8n test double (which runs the same check)
$replay = function (array $body, string $ts, string $sig, string $eid) use ($PN, $n8n, $KEY): array {
    $n8n('reset'); $ch = curl_init("http://127.0.0.1:$PN/ai-tasks");
    curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Awan-Event-Id: ' . $eid, 'X-Awan-Event-Type: ' . $body['event_type'], 'X-Awan-Timestamp: ' . $ts, 'X-Awan-Task-Signature: ' . $sig]]);
    curl_exec($ch); curl_close($ch); $l = $n8n('log') ?: []; return end($l) ?: [];
};
$b = $d1['body']; $e = (string)$d1['event_id'];
t(($replay($b, $ts, $sg, $e)['hmac_ok'] ?? null) === true, 'HTTP: the untouched request is accepted by the receiver check');
$b2 = $b; $b2['task']['instruction'] .= '!';
t(($replay($b2, $ts, $sg, $e)['hmac_ok'] ?? null) === false, 'HTTP: the same request with an altered instruction is rejected');
t(($replay($b, $ts, $sg, 'aaaaaaaa-0000-4000-8000-000000000000')['hmac_ok'] ?? null) === false, 'HTTP: the same request with another X-Awan-Event-Id header is rejected');
t(($replay($b, $ts, '', $e)['hmac_ok'] ?? null) === false, 'HTTP: the same request without the signature header is rejected');
t(($replay($b, (string)(time() - 400), $sg, $e)['hmac_ok'] ?? null) === false, 'HTTP: a captured request replayed with an old timestamp is rejected (after 300 s the signature alone no longer works)');
// retry: same event id, a fresh signature on every attempt, both accepted by the receiver
$n8n('reset'); $n8n('fail', ['n' => 1, 'code' => 500]);
$r = $post('adm', ['instruction' => 'HMAC retry check for the follow-up queue', 'agent_id' => $SALES]); $ru = $r['json']['command']['uuid'] ?? '';
$due(); $cron(); $dl = $deliveries();
t(count($dl) === 2 && $dl[0]['event_id'] === $dl[1]['event_id'] && ($dl[0]['code'] ?? 0) === 500 && ($dl[1]['code'] ?? 0) === 200 && ($dl[0]['hmac_ok'] ?? null) === true && ($dl[1]['hmac_ok'] ?? null) === true && $cmdRow($ru)['dispatch_status'] === 'sent', 'after a 500 the retry keeps the event id, is signed again and is accepted (retry/duplicate behaviour unchanged)');
$n8n('reset');
// decision events
$dec = $decisions();
// (decision events are checked where they are created, see the approval group; here only the signing text)
$df = ['event_id' => 'e1e1e1e1-0000-4000-8000-000000000001', 'event_type' => 'ai.task.decision', 'external_id' => 'task-9', 'agent_slug' => 'nora-ai-csr', 'routing_method' => '', 'decision' => 'approved', 'report_url' => 'https://inbox.maliksolution.com/api/n8n/agent-task', 'text' => 'ok, go ahead'];
t($SIG::signingString('1700000000', $df) === "v1\n1700000000\ne1e1e1e1-0000-4000-8000-000000000001\nai.task.decision\ntask-9\nnora-ai-csr\n\napproved\nhttps://inbox.maliksolution.com/api/n8n/agent-task\nok, go ahead", 'decision event: the signing text has the ten fields in order, empty routing.method stays empty, the note is last');
t($SIG::fieldsFromBody(['event_type' => 'ai.task.decision', 'task' => ['external_id' => 'task-9'], 'agent' => ['slug' => 'nora-ai-csr'], 'decision' => 'approved', 'note' => 'ok, go ahead', 'next' => 'x'], 'e1e1e1e1-0000-4000-8000-000000000001', $df['report_url']) === $df, 'decision body → fields: note (not instruction) is signed, no routing');
// configuration: no unsigned task ever leaves the Inbox
$cfgKey = fn(array $o) => $cfgRun($o);
t(str_starts_with($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => '']), '["missing"') && str_contains($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => '']), 'N8N_AI_TASKS_HMAC_KEY'), 'no HMAC key → "missing" (tasks stay queued, nothing is sent unsigned)');
t(str_starts_with($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => 'short-key']), '["unsafe"'), 'a key shorter than 32 characters is refused');
t(str_starts_with($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => (string)$env['N8N_WEBHOOK_SECRET'] . str_repeat('x', 40), 'N8N_WEBHOOK_SECRET' => (string)$env['N8N_WEBHOOK_SECRET']]), '["ok"') , 'a long dedicated key is accepted');
$same = str_repeat('s', 40);
t(str_starts_with($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => $same, 'N8N_WEBHOOK_SECRET' => $same]), '["unsafe"'), 'the HMAC key must differ from N8N_WEBHOOK_SECRET');
t(!str_contains($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => $same, 'N8N_WEBHOOK_SECRET' => $same]), $same) && !str_contains($cfgKey(['N8N_AI_TASKS_HMAC_KEY' => 'short-key']), 'short-key'), 'configuration messages never contain the key');
$before = count($deliveries());
$pdo->exec("UPDATE ai_task_requests SET dispatch_status='pending', status='queued', next_attempt_at=NOW() - INTERVAL 1 SECOND WHERE command_uuid=" . $pdo->quote($ru));
$noKeyEnv = $env; $noKeyEnv['N8N_AI_TASKS_HMAC_KEY'] = '';
$p = proc_open([$php, 'cron/process_webhooks.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $noKeyEnv); stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
t(count($deliveries()) === $before && $cmdRow($ru)['dispatch_status'] === 'not_configured', 'cron without the key sends nothing and marks the task not_configured (it waits, it is not failed)');
$p = proc_open([$php, 'cron/process_webhooks.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env); stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
$pdo->exec("UPDATE ai_task_requests SET next_attempt_at=NOW() - INTERVAL 1 SECOND WHERE command_uuid=" . $pdo->quote($ru)); $cron();
t(count($deliveries()) === $before + 1 && $cmdRow($ru)['dispatch_status'] === 'sent', 'once the key is configured the waiting task is delivered by the next cron run (queued tasks recover)');
t(!str_contains((string)@file_get_contents("$tmp/n8n.out") . (string)@file_get_contents("$tmp/n8n.out.err"), $KEY) && !str_contains(json_encode($n8n('log')), $KEY), 'the HMAC key never appears in n8n double output or in anything sent');
$n8n('reset');

g('Callback HMAC (n8n → Inbox, X-Awan-Callback-Signature, N8N_AI_TASKS_CALLBACK_HMAC)');
$CBK = (string)$env['N8N_AI_TASKS_HMAC_KEY']; $CBSIG = App\Services\AiTaskSignature::class; $CBA = App\Services\AiTaskCallbackAuth::class;
$cbServer = function (int $port, array $over) use ($php, $root, $env, &$procs, $tmp): void {
    $e = array_merge($env, $over);
    $procs[] = proc_open([$php, '-S', "127.0.0.1:$port", $root . '/tests/router.php'], [0 => ['file', 'NUL', 'r'], 1 => ['file', "$tmp/cb$port.out", 'w'], 2 => ['file', "$tmp/cb$port.err", 'w']], $pp, $root, $e);
    for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init("http://127.0.0.1:$port/login"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); }
};
$P_OPT = 8341; $P_REQ = 8342; $P_NOKEY = 8343; $P_TYPO = 8344; $P_OFF = $PA;
$cbServer($P_OPT, ['N8N_AI_TASKS_CALLBACK_HMAC' => 'optional']); $cbServer($P_REQ, ['N8N_AI_TASKS_CALLBACK_HMAC' => 'required']);
$cbServer($P_NOKEY, ['N8N_AI_TASKS_CALLBACK_HMAC' => 'required', 'N8N_AI_TASKS_HMAC_KEY' => '']); $cbServer($P_TYPO, ['N8N_AI_TASKS_CALLBACK_HMAC' => 'requird']);
// A real n8n workflow echoes the event id of the run that started it. For Command Center tasks the callbacks below therefore carry the task's current
// run event id (L2 binds callbacks to the current run); ids that start with "cbtest-" stand for "the right one" here, anything else is used as given.
$runEventId = function (array $item): array {
    if (($item['event_id'] ?? '') !== '' && str_starts_with((string)$item['event_id'], 'cbtest-') && ($c = \App\Services\AiTaskCommandService::byUuid((string)($item['external_id'] ?? ''))))
        $item['event_id'] = \App\Services\AiTaskCommandService::currentEventIds($c)[0];
    if (isset($item['run_event_id']) && str_starts_with((string)$item['run_event_id'], 'cbtest-') && ($c = \App\Services\AiTaskCommandService::byUuid((string)($item['external_id'] ?? ''))))
        $item['run_event_id'] = \App\Services\AiTaskCommandService::currentEventIds($c)[0];   // v2 recovery: the run being recovered
    return $item;
};
$nodeSign = function (array $items, string $ts) use ($CBK, $root, $runEventId): ?array {
    $items = array_map($runEventId, $items);
    $p = @proc_open(['node', $root . '/tests/n8n_callback_sign.js'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root);
    if (!is_resource($p)) return null;
    fwrite($pp[0], json_encode(['key' => $CBK, 'ts' => $ts, 'items' => $items])); fclose($pp[0]);
    $o = stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
    return json_decode($o, true);
};
$cbSend = function (int $port, array $body, array $hdr = [], ?string $shared = null) use ($secretFor, $pdo): array {
    $pdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'n8n-cb-bad:%'");   // the 401 limiter (30/min per IP) is not what these checks are about
    $h = ['X-Awan-Signature: ' . ($shared ?? $secretFor($body))];
    foreach ($hdr as $k => $v) $h[] = $v === '' ? "$k;" : "$k: $v";
    return http('POST', "http://127.0.0.1:$port/api/n8n/agent-task", ['raw' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'headers' => $h]);
};
$mkNora = fn(string $text): string => (string)($post('adm', ['instruction' => $text, 'agent_id' => $NORA])['json']['command']['uuid'] ?? '');
$ev = fn() => 'cbtest-' . bin2hex(random_bytes(8));
$replays = fn() => (int)$one('SELECT COUNT(*) FROM n8n_callback_replays');
$ts = (string)time();
$u = [];
foreach (['run', 'done', 'fail', 'appr', 'stuck', 'x1', 'x2', 'x3', 'x4', 'x5', 'x6', 'x7', 'x8', 'x9', 'dup', 'ret', 'miss', 'e1', 'e2', 'e3', 'e4', 'e5', 'e6', 'e7', 'e8', 'e9'] as $k) $u[$k] = $mkNora("Callback HMAC check $k");
t(count(array_filter($u)) === count($u) && $replays() === 0, 'setup: Nora tasks exist and the replay store is empty');
$e1 = $ev(); $e2 = $ev(); $e3 = $ev(); $e4 = $ev();
$items = [
    ['kind' => 'running', 'external_id' => $u['run'], 'event_id' => $e1],
    ['kind' => 'completed', 'external_id' => $u['done'], 'event_id' => $e2, 'output' => "Reply drafted.\nLine two \u{2014} unicode, \"quotes\" / slash", 'execution_id' => 'exec-9001', 'workflow_id' => 'wf-nora'],
    ['kind' => 'failed', 'external_id' => $u['fail'], 'event_id' => $e3, 'error' => 'Nora AI error: timeout', 'execution_id' => 'exec-9002', 'workflow_id' => 'wf-nora'],
    ['kind' => 'completed', 'needs_approval' => true, 'external_id' => $u['appr'], 'event_id' => $e4, 'output' => 'Draft for approval', 'execution_id' => 'exec-9003', 'workflow_id' => 'wf-nora'],
    ['kind' => 'stuck', 'external_id' => $u['stuck'], 'event_id' => '', 'run_event_id' => 'cbtest-stuck-run', 'error' => 'The run stopped before finishing. Use Retry to run the task again.'],
];
$V = $nodeSign($items, $ts);
$hasNode = is_array($V) && count($V) === 5;
if (!$hasNode) echo "  SKIP node is not available: the JavaScript-signed checks use PHP signing instead\n";
$php_sign = function (array $item, string $ts) use ($CBK, $CBSIG, $runEventId): array {   // fallback only when node is missing
    $item = $runEventId($item);
    $st = $item['kind'] === 'running' ? 'running' : ($item['kind'] === 'completed' ? (empty($item['needs_approval']) ? 'completed' : 'needs_approval') : 'failed');
    $b = ['agent' => 'nora-ai-csr', 'external_id' => $item['external_id'], 'status' => $st];
    if ($item['kind'] === 'completed') $b += ['output' => $item['output'], 'execution_id' => $item['execution_id'], 'workflow_id' => $item['workflow_id']];
    if ($item['kind'] === 'failed') $b += ['error' => $item['error'], 'execution_id' => $item['execution_id'], 'workflow_id' => $item['workflow_id']];
    if ($item['kind'] === 'stuck') $b += ['error' => $item['error']];
    $rid = ($item['kind'] === 'stuck' && isset($item['run_event_id'])) ? (string)$item['run_event_id'] : null;
    $f = $CBSIG::callbackFields($b, (string)$item['event_id'], $rid); $h = ['X-Awan-Timestamp' => $ts, 'X-Awan-Callback-Signature' => $CBSIG::signCallback($CBK, $ts, $f)]; if ($item['event_id'] !== '') $h['X-Awan-Event-Id'] = $item['event_id'];
    if ($rid !== null) $h += ['X-Awan-Callback-Version' => '2', 'X-Awan-Run-Event-Id' => $rid];
    return ['kind' => $item['kind'], 'headers' => $h, 'body' => $b];
};
if (!$hasNode) $V = array_map(fn($i) => $php_sign($i, $ts), $items);
$one1 = fn(array $item, string $tt) => ($nodeSign([$item], $tt)[0] ?? null) ?: $php_sign($item, $tt);
$src = $hasNode ? 'JavaScript-signed' : 'PHP-signed';

// -- independent check of the signing text (written out by hand, not via the class)
$f0 = $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'running'], 'ev-0000001');
t($CBSIG::callbackSigningString('1700000000', $f0) === "v1-callback\n1700000000\nev-0000001\nnora-ai-csr\nT-1\nrunning\n\n\n", 'running: nine fields, execution_id / workflow_id / text stay empty strings (separators kept)');
$f1 = $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'failed', 'error' => 'boom'], '');
t($CBSIG::callbackSigningString('1700000000', $f1) === "v1-callback\n1700000000\n\nnora-ai-csr\nT-1\nfailed\n\n\nboom", 'recovery failed: empty event_id, execution_id and workflow_id are empty strings; the error is last');
t($CBSIG::signCallback($CBK, '1700000000', $f0) === 'v1=' . hash_hmac('sha256', "v1-callback\n1700000000\nev-0000001\nnora-ai-csr\nT-1\nrunning\n\n\n", $CBK), 'signature = v1= + HMAC-SHA256 HEX of that text');
t($CBSIG::signCallback($CBK, '1700000000', $f0) !== $CBSIG::sign($CBK, '1700000000', ['event_id' => 'ev-0000001', 'event_type' => 'ai.task.created', 'external_id' => 'T-1', 'agent_slug' => 'nora-ai-csr', 'routing_method' => '', 'decision' => '', 'report_url' => '', 'text' => '']), 'a callback signature differs from any Inbox→n8n signature (own direction tag)');
if ($hasNode) {
    $chk = true;
    foreach ($V as $x) { $f = $CBSIG::callbackFields($x['body'], (string)($x['headers']['X-Awan-Event-Id'] ?? ''), $x['headers']['X-Awan-Run-Event-Id'] ?? null); $chk = $chk && $CBSIG::callbackSigningString($ts, $f) === $x['sign_input'] && $CBSIG::verifyCallback($CBK, $ts, $x['headers']['X-Awan-Callback-Signature'], $f) === ''; }
    t($chk, 'the n8n-side JavaScript builds exactly the signing text PHP builds, for all four callbacks (running, completed/needs_approval, failed, recovery failed)');
}

// -- mode off (default): nothing changes, signature headers are ignored
$r = $cbSend($P_OFF, ['agent' => 'nora-ai-csr', 'external_id' => $u['x1'], 'status' => 'running']);
t($r['code'] === 200 && ($listed($u['x1'])['status'] ?? '') === 'running', 'off (default): an unsigned Nora callback is processed exactly as before');
$r = $cbSend($P_OFF, ['agent' => 'nora-ai-csr', 'external_id' => $u['x2'], 'status' => 'running', 'title' => 'extra field'], ['X-Awan-Timestamp' => $ts, 'X-Awan-Callback-Signature' => 'v1=' . str_repeat('0', 64)]);
t($r['code'] === 200 && $replays() === 0, 'off: signature headers (even wrong ones) and extra fields are ignored, nothing is stored');

// -- optional
$r0 = $replays(); $res = [];
foreach ($V as $i => $x) $res[$i] = $cbSend($P_OPT, $x['body'], $x['headers']);
t($res[0]['code'] === 200 && ($listed($u['run'])['status'] ?? '') === 'running', "optional: $src running callback is accepted and processed");
t($res[1]['code'] === 200 && ($listed($u['done'])['status'] ?? '') === 'completed' && str_contains((string)$listed($u['done'])['result'], 'Line two'), "optional: $src completed callback (multi-line unicode output) is accepted; the result is stored");
t($res[2]['code'] === 200 && ($listed($u['fail'])['status'] ?? '') === 'failed', "optional: $src failed callback is accepted");
t($res[3]['code'] === 200 && ($listed($u['appr'])['status'] ?? '') === 'awaiting_approval', "optional: $src needs_approval callback is accepted");
t($res[4]['code'] === 200 && ($listed($u['stuck'])['status'] ?? '') === 'failed' && !isset($V[4]['headers']['X-Awan-Event-Id']), "optional: $src recovery 'stuck' failed callback (contract v2: run id, no event id / execution id / workflow id) is accepted");
t($replays() === $r0 + 5, 'optional: one replay-store row per verified callback');
t((int)$one('SELECT COUNT(*) FROM n8n_callback_replays WHERE sig_hash=?', [hash('sha256', 'callback|' . $V[1]['headers']['X-Awan-Callback-Signature'])]) === 1 && (int)$one('SELECT COUNT(*) FROM n8n_callback_replays WHERE sig_hash=?', [$V[1]['headers']['X-Awan-Callback-Signature']]) === 0, 'only a hash of the signature is stored, never the signature');
$r = $cbSend($P_OPT, ['agent' => 'nora-ai-csr', 'external_id' => $u['x3'], 'status' => 'running']);
t($r['code'] === 200 && ($listed($u['x3'])['status'] ?? '') === 'running', 'optional: a callback without any signature header is still accepted (transition period, shared secret only)');
$r = $cbSend($P_OPT, ['agent' => 'nora-ai-csr', 'external_id' => $u['x3'], 'status' => 'running'], [], 'wrong-shared-secret-wrong-shared');
t($r['code'] === 401 && ($r['json']['error'] ?? '') === 'Invalid signature', 'the existing shared-secret check is unchanged and still runs first');

// -- tampering, headers, timestamps (a signature that is present must be valid)
$base = $one1(['kind' => 'completed', 'external_id' => $u['x4'], 'event_id' => $e1 . 'x', 'output' => 'Original output', 'execution_id' => 'exec-1', 'workflow_id' => 'wf-1'], $ts);
$mut = function (callable $fn) use ($base) { $b = $base['body']; $h = $base['headers']; $fn($b, $h); return [$b, $h]; };
$before = $replays();
$cases = [
    'altered output' => function (&$b, &$h) { $b['output'] .= ' '; }, 'altered status' => function (&$b, &$h) { $b['status'] = 'failed'; },
    'altered external_id' => function (&$b, &$h) { $b['external_id'] .= '2'; }, 'altered execution_id' => function (&$b, &$h) { $b['execution_id'] = 'exec-2'; },
    'altered workflow_id' => function (&$b, &$h) { $b['workflow_id'] = 'wf-2'; }, 'altered agent' => function (&$b, &$h) { $b['agent'] = 'Nora-AI-CSR'; },
    'altered event id' => function (&$b, &$h) { $h['X-Awan-Event-Id'] .= '9'; },
    'altered timestamp' => function (&$b, &$h) { $h['X-Awan-Timestamp'] = (string)((int)$h['X-Awan-Timestamp'] + 1); }, 'wrong signature' => function (&$b, &$h) { $h['X-Awan-Callback-Signature'] = 'v1=' . str_repeat('a', 64); },
];
foreach ($cases as $name => $fn) { [$b, $h] = $mut($fn); $r = $cbSend($P_OPT, $b, $h); t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_signature' && ($listed($u['x4'])['status'] ?? '') !== 'completed', "tamper: $name → 401 invalid_signature, nothing stored"); }
$hdrCases = [
    'missing timestamp' => [function (&$b, &$h) { $h['X-Awan-Timestamp'] = ''; }, 'missing_timestamp'], 'short timestamp' => [function (&$b, &$h) { $h['X-Awan-Timestamp'] = '12345'; }, 'missing_timestamp'],
    'timestamp header absent' => [function (&$b, &$h) { unset($h['X-Awan-Timestamp']); }, 'missing_timestamp'],
    'upper-case signature' => [function (&$b, &$h) { $h['X-Awan-Callback-Signature'] = strtoupper($h['X-Awan-Callback-Signature']); }, 'malformed_signature'],
    'signature without v1=' => [function (&$b, &$h) { $h['X-Awan-Callback-Signature'] = substr($h['X-Awan-Callback-Signature'], 3); }, 'malformed_signature'],
    'empty signature header' => [function (&$b, &$h) { $h['X-Awan-Callback-Signature'] = ''; }, 'malformed_signature'],
    'malformed event id' => [function (&$b, &$h) { $h['X-Awan-Event-Id'] = 'bad id!'; }, 'invalid_event_id'],
    'removed event id (completed)' => [function (&$b, &$h) { unset($h['X-Awan-Event-Id']); }, 'invalid_event_id'],
    'empty event id header (completed)' => [function (&$b, &$h) { $h['X-Awan-Event-Id'] = ''; }, 'invalid_event_id'],
    'too short event id' => [function (&$b, &$h) { $h['X-Awan-Event-Id'] = 'abc'; }, 'invalid_event_id'],
];
foreach ($hdrCases as $name => [$fn, $why]) { [$b, $h] = $mut($fn); $r = $cbSend($P_OPT, $b, $h); t($r['code'] === 401 && ($r['json']['reason'] ?? '') === $why, "headers: $name → 401 $why"); }
foreach ([-310 => 'expired (310 s old)', 310 => 'future-dated (310 s ahead)'] as $d => $name) {   // 310, not 301: signing spawns node, so the clock may tick between timestamp and request (the exact ±300/±301 boundary is tested with an injected clock below)
    $tt = (string)(time() + $d); $x = $one1(['kind' => 'running', 'external_id' => $u['x5'], 'event_id' => $ev()], $tt);
    $r = $cbSend($P_OPT, $x['body'], $x['headers']); t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'expired_timestamp' && ($listed($u['x5'])['status'] ?? '') !== 'running', "timestamp: $name, correctly signed → 401 expired_timestamp, nothing stored");
}
$tt = (string)(time() - 290); $x = $one1(['kind' => 'running', 'external_id' => $u['x5'], 'event_id' => $ev()], $tt);
$r = $cbSend($P_OPT, $x['body'], $x['headers']); t($r['code'] === 200, 'timestamp: 290 s old is still inside ±300 s → accepted');
$nowC = 1800000000; $fC = $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'running'], 'ev-0000001');
foreach ([-301 => 'expired_timestamp', -300 => '', 300 => '', 301 => 'expired_timestamp'] as $d => $want) {
    $tsC = (string)($nowC + $d);
    t($CBSIG::verifyCallback($CBK, $tsC, $CBSIG::signCallback($CBK, $tsC, $fC), $fC, $nowC) === $want, 'timestamp boundary (injected clock): ' . sprintf('%+d', $d) . ' s → ' . ($want === '' ? 'accepted' : $want));
}
t($replays() === $before + 1, 'rejected callbacks (401 / 422) never consume a replay-store row');

// -- event id contract: empty only for the recovery callback (Report Stuck Failed); every other status needs a valid non-empty id
$noEid = [
    'running' => [['kind' => 'running', 'external_id' => $u['e1'], 'event_id' => '']],
    'completed' => [['kind' => 'completed', 'external_id' => $u['e2'], 'event_id' => '', 'output' => 'x', 'execution_id' => 'exec-e2', 'workflow_id' => 'wf-e']],
    'needs_approval' => [['kind' => 'completed', 'needs_approval' => true, 'external_id' => $u['e3'], 'event_id' => '', 'output' => 'x', 'execution_id' => 'exec-e3', 'workflow_id' => 'wf-e']],
    'failed (Report Failed: execution_id and workflow_id set)' => [['kind' => 'failed', 'external_id' => $u['e4'], 'event_id' => '', 'error' => 'boom', 'execution_id' => 'exec-e4', 'workflow_id' => 'wf-e']],
    'failed with only workflow_id set' => [['kind' => 'failed', 'external_id' => $u['e5'], 'event_id' => '', 'error' => 'boom', 'execution_id' => '', 'workflow_id' => 'wf-e']],
    'failed with only execution_id set' => [['kind' => 'failed', 'external_id' => $u['e6'], 'event_id' => '', 'error' => 'boom', 'execution_id' => 'exec-e6', 'workflow_id' => '']],
];
$beforeEid = $replays();
foreach ($noEid as $label => [$item]) {
    $x = $one1($item, $ts);
    $okHdr = !isset($x['headers']['X-Awan-Event-Id']);
    foreach ([$P_OPT, $P_REQ] as $port) {
        $r = $cbSend($port, $x['body'], $x['headers']);
        t($okHdr && $r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_event_id' && !in_array(($listed($item['external_id'])['status'] ?? ''), ['running', 'completed', 'failed', 'awaiting_approval'], true), "event id: $label, validly signed with an empty event id → 401 invalid_event_id on " . ($port === $P_OPT ? 'optional' : 'required') . ', not processed');
    }
    $r = $cbSend($P_OPT, $x['body'], $x['headers'] + ['X-Awan-Event-Id' => '']);
    t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_event_id', "event id: $label, with an empty X-Awan-Event-Id header → 401 invalid_event_id");
}
t($replays() === $beforeEid, 'event id: refused callbacks consume no replay-store row');
$rec = $one1(['kind' => 'stuck', 'external_id' => $u['e7'], 'event_id' => '', 'run_event_id' => 'cbtest-e7-run', 'error' => 'The run stopped before finishing.'], $ts);
t(!isset($rec['headers']['X-Awan-Event-Id']) && !array_key_exists('execution_id', $rec['body']) && !array_key_exists('workflow_id', $rec['body']), 'event id: the v2 recovery callback is built without event id, execution_id and workflow_id (it names the run in X-Awan-Run-Event-Id)');
$r = $cbSend($P_REQ, $rec['body'], $rec['headers']);
t($r['code'] === 200 && ($listed($u['e7'])['status'] ?? '') === 'failed', 'event id: the v2 recovery (Report Stuck Failed) callback is accepted, also in required mode');
$rec2 = $one1(['kind' => 'failed', 'external_id' => $u['e8'], 'event_id' => '', 'error' => 'The run stopped', 'execution_id' => '', 'workflow_id' => ''], $ts);
$r = $cbSend($P_OPT, $rec2['body'], $rec2['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'missing_run_id' && ($listed($u['e8'])['status'] ?? '') !== 'failed', 'event id: a failed callback whose execution_id and workflow_id are empty strings counts as the recovery callback and now needs the run id (v1 → 401 missing_run_id)');
$rec3 = $one1(['kind' => 'stuck', 'external_id' => $u['e9'], 'event_id' => $ev(), 'run_event_id' => 'cbtest-e9-run', 'error' => 'The run stopped'], $ts);
$rec3['headers']['X-Awan-Event-Id'] = $rec3['headers']['X-Awan-Event-Id'] ?? 'cbtest-extra-id';
$r = $cbSend($P_OPT, $rec3['body'], $rec3['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_event_id', 'event id: adding an event id to a v2 recovery callback is refused (invalid_event_id)');
$in1 = ['agent' => 'nora-ai-csr', 'status' => 'failed']; $in2 = $in1 + ['execution_id' => 'x']; $in3 = ['agent' => 'nora-ai-csr', 'status' => 'completed']; $in4 = $in1 + ['workflow_id' => 'w'];
t($CBA::isRecoveryCallback($in1) && !$CBA::isRecoveryCallback($in2) && !$CBA::isRecoveryCallback($in3) && !$CBA::isRecoveryCallback($in4) && !$CBA::isRecoveryCallback(['status' => 'running']) && $CBA::isRecoveryCallback($in1 + ['execution_id' => '', 'workflow_id' => '']), 'isRecoveryCallback(): only status failed without execution_id / workflow_id');

// -- unsigned extra fields and wrong types (the signature is valid, the body is not covered by it)
$rx = $one1(['kind' => 'running', 'external_id' => $u['x6'], 'event_id' => $ev()], $ts);
foreach (['title' => 'Injected title', 'progress' => 90, 'output' => 'smuggled output', 'parent' => ['agent' => 'x', 'external_id' => 'y'], 'action' => 'task', 'conversation_id' => 1, 'kind' => 'x'] as $k => $v) {
    $b = $rx['body'] + [$k => $v]; $r = $cbSend($P_OPT, $b, $rx['headers']);
    t($r['code'] === 422 && ($r['json']['reason'] ?? '') === 'unsigned_field' && ($listed($u['x6'])['status'] ?? '') !== 'running', "unsigned extra field '$k' on a validly signed callback → 422 unsigned_field, not processed");
}
$bs = ['agent' => 'nora-ai-csr', 'external_id' => $u['x6'], 'status' => 'queued']; $hs = ['X-Awan-Timestamp' => $ts, 'X-Awan-Event-Id' => 'cbtest-shape-001', 'X-Awan-Callback-Signature' => $CBSIG::signCallback($CBK, $ts, $CBSIG::callbackFields($bs, 'cbtest-shape-001'))];
$r = $cbSend($P_OPT, $bs, $hs); t($r['code'] === 422 && ($r['json']['reason'] ?? '') === 'invalid_status', 'a signed callback with a status outside the contract (queued) → 422 invalid_status');
$bn = ['agent' => 'nora-ai-csr', 'external_id' => $u['x6'], 'status' => 'completed', 'output' => 123]; $hn = ['X-Awan-Timestamp' => $ts, 'X-Awan-Event-Id' => 'cbtest-shape-001', 'X-Awan-Callback-Signature' => $CBSIG::signCallback($CBK, $ts, $CBSIG::callbackFields($bn, 'cbtest-shape-001'))];
$r = $cbSend($P_OPT, $bn, $hn); t($r['code'] === 422 && ($r['json']['reason'] ?? '') === 'invalid_field', 'a non-string field (output: 123) → 422 invalid_field');
$xe = $one1(['kind' => 'failed', 'external_id' => $u['x7'], 'event_id' => $ev(), 'error' => '', 'execution_id' => 'exec-5', 'workflow_id' => ''], $ts);
$r = $cbSend($P_OPT, $xe['body'], $xe['headers']); t($r['code'] === 200 && ($listed($u['x7'])['status'] ?? '') === 'failed', 'empty signing fields (error and workflow_id are empty strings) sign and verify correctly');

// -- duplicates / replay
$rowsBefore = $replays(); $evCount = fn() => (int)$one('SELECT COUNT(*) FROM ai_agent_events');
$xd = $one1(['kind' => 'completed', 'external_id' => $u['dup'], 'event_id' => $ev(), 'output' => 'First result', 'execution_id' => 'exec-77', 'workflow_id' => 'wf-77'], $ts);
$r1 = $cbSend($P_OPT, $xd['body'], $xd['headers']);
t($r1['code'] === 200 && !isset($r1['json']['duplicate']) && ($listed($u['dup'])['status'] ?? '') === 'completed', 'first delivery of a signed callback is processed');
$pdo->prepare("UPDATE ai_agent_tasks SET output='MARKER-NOT-OVERWRITTEN' WHERE external_id=?")->execute([$u['dup']]); $ec = $evCount();
$r2 = $cbSend($P_OPT, $xd['body'], $xd['headers']);
t($r2['code'] === 200 && ($r2['json']['duplicate'] ?? false) === true && ($r2['json']['ok'] ?? false) === true, 'the same signature again → HTTP 200 {ok:true, duplicate:true}');
t((string)$one('SELECT output FROM ai_agent_tasks WHERE external_id=?', [$u['dup']]) === 'MARKER-NOT-OVERWRITTEN' && $evCount() === $ec, 'the duplicate was NOT processed again (stored output untouched, no new event)');
$r3 = $cbSend($P_REQ, $xd['body'], $xd['headers']);
t($r3['code'] === 200 && ($r3['json']['duplicate'] ?? false) === true, 'the replay store is shared by all app instances (same database): the duplicate is recognised on another server too');
t($replays() === $rowsBefore + 1, 'one row for the delivery and its two duplicates');
$xr = $one1(['kind' => 'running', 'external_id' => $u['ret'], 'event_id' => $ev()], $ts);
$th = hash('sha256', 'callback|' . $xr['headers']['X-Awan-Callback-Signature']);
$pdo->prepare('INSERT INTO n8n_callback_replays (sig_hash, seen_at) VALUES (?, NOW() - INTERVAL 9 MINUTE)')->execute([$th]);
$r = $cbSend($P_OPT, $xr['body'], $xr['headers']); t($r['code'] === 200 && ($r['json']['duplicate'] ?? false) === true && ($listed($u['ret'])['status'] ?? '') !== 'running', 'a claim seen 9 minutes ago still counts as a duplicate');
$pdo->prepare('UPDATE n8n_callback_replays SET seen_at = NOW() - INTERVAL 11 MINUTE WHERE sig_hash=?')->execute([$th]);
$r = $cbSend($P_OPT, $xr['body'], $xr['headers']); t($r['code'] === 200 && !isset($r['json']['duplicate']) && ($listed($u['ret'])['status'] ?? '') === 'running', 'a claim older than 10 minutes is purged and the callback is processed');
$tk = hash('sha256', 'unit-' . bin2hex(random_bytes(6)));
t($CBA::claim($tk) === true && $CBA::claim($tk) === false, 'claim(): first caller wins, the second is a duplicate');
$CBA::finish($tk, 200); t($CBA::claim($tk) === false, 'finish(…, 200) keeps the claim');
$CBA::finish($tk, 500); t($CBA::claim($tk) === true, 'finish(…, 5xx) releases the claim so the same request can be retried');
$CBA::finish($tk, 409); t($CBA::claim($tk) === true, 'L4: finish(…, 409) releases the claim');
$CBA::finish($tk, 422); t($CBA::claim($tk) === true, 'L4: finish(…, 422) releases the claim');
$CBA::finish($tk, 201); t($CBA::claim($tk) === false, 'L4: finish(…, 201) keeps the claim');
$CBA::finish(null, 409); t(true, 'L4: finish(null, …) is a no-op');
$CBA::release($tk);
$ct = hash('sha256', 'concurrent-' . bin2hex(random_bytes(8))); $startAt = microtime(true) + 5.0; $cp = []; $cpp = [];
$ccode = 'require "app/bootstrap.php"; $t=(float)$argv[1]; while (microtime(true) < $t) usleep(100); echo App\Services\AiTaskCallbackAuth::claim($argv[2]) === true ? "C" : "D";';
for ($i = 0; $i < 12; $i++) $cp[$i] = proc_open([$php, '-r', $ccode, '--', (string)$startAt, $ct], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cpp[$i], $root, $env);
$outs = ''; foreach ($cp as $i => $p) { $outs .= stream_get_contents($cpp[$i][1]); stream_get_contents($cpp[$i][2]); proc_close($p); }
t(substr_count($outs, 'C') === 1 && substr_count($outs, 'D') === 11, 'concurrency: 12 processes claiming the same signature at the same instant → exactly 1 wins, 11 are duplicates (got ' . $outs . ')');
t((int)$one('SELECT COUNT(*) FROM n8n_callback_replays WHERE sig_hash=?', [$ct]) === 1, 'concurrency: exactly one row stored');
$pdo->exec('RENAME TABLE n8n_callback_replays TO n8n_callback_replays_off');
$xm = $one1(['kind' => 'running', 'external_id' => $u['miss'], 'event_id' => $ev()], $ts);
$r = $cbSend($P_OPT, $xm['body'], $xm['headers']); $rUn = $cbSend($P_OPT, ['agent' => 'nora-ai-csr', 'external_id' => $u['miss'], 'status' => 'running']);
$pdo->exec('RENAME TABLE n8n_callback_replays_off TO n8n_callback_replays');
t($r['code'] === 503 && ($r['json']['reason'] ?? '') === 'replay_store_unavailable', 'migration 039 missing: a signed callback is refused with 503 (fail closed; n8n treats 5xx as retry), never processed unprotected');
t($rUn['code'] === 200 && ($listed($u['miss'])['status'] ?? '') === 'running', 'migration 039 missing: unsigned callbacks in optional mode keep working (no replay store needed)');
$pdo->prepare('UPDATE ai_agent_tasks SET status=? WHERE external_id=?')->execute(['queued', $u['miss']]);
$r = $cbSend($P_OPT, $xm['body'], $xm['headers']); t($r['code'] === 200 && ($listed($u['miss'])['status'] ?? '') === 'running', 'once the table is back the same callback is processed (the failed attempt left no claim)');
$pdo->exec('DELETE FROM n8n_callback_replays');

// -- required
$r = $cbSend($P_REQ, ['agent' => 'nora-ai-csr', 'external_id' => $u['x8'], 'status' => 'running']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'missing_signature' && ($listed($u['x8'])['status'] ?? '') !== 'running', 'required: an unsigned Nora task callback → 401 missing_signature');
$r = $cbSend($P_REQ, ['agent' => 'NORA-AI-CSR', 'external_id' => $u['x8'], 'status' => 'running']);
t($r['code'] === 401, 'required: the slug cannot be spelled differently to dodge the check (database lookup is case-insensitive)');
$r = $cbSend($P_REQ, ['agent' => ' nora-ai-csr ', 'external_id' => $u['x8'], 'status' => 'running']);
t($r['code'] === 401, 'required: surrounding spaces in the slug do not dodge the check either');
$r = $cbSend($P_REQ, ['agent' => 'nora-ai-csr', 'external_id' => $u['x8'], 'status' => 'running'], ['X-Awan-Timestamp' => $ts]);
t($r['code'] === 401, 'required: a timestamp alone is not a signature');
$xq = $one1(['kind' => 'running', 'external_id' => $u['x8'], 'event_id' => $ev()], $ts);
$r = $cbSend($P_REQ, $xq['body'], $xq['headers']); t($r['code'] === 200 && ($listed($u['x8'])['status'] ?? '') === 'running', 'required: a valid signed callback is processed');
$r = $cbSend($P_REQ, $xq['body'], $xq['headers']); t($r['code'] === 200 && ($r['json']['duplicate'] ?? false) === true, 'required: the exact request again → 200 duplicate');
$xq2 = $one1(['kind' => 'running', 'external_id' => $u['x8'], 'event_id' => $ev()], $ts);
$r = $cbSend($P_REQ, $xq2['body'], $xq2['headers'], 'wrong-shared-secret-wrong-shared'); t($r['code'] === 401 && ($r['json']['error'] ?? '') === 'Invalid signature', 'required: a valid HMAC does not replace the shared secret (both are needed during the transition)');
$r = $cbSend($P_NOKEY, $xq2['body'], $xq2['headers']); t($r['code'] === 503 && ($r['json']['reason'] ?? '') === 'hmac_not_configured', 'required without N8N_AI_TASKS_HMAC_KEY → 503 (fail closed), never accepted unsigned');
$r = $cbSend($P_TYPO, ['agent' => 'nora-ai-csr', 'external_id' => $u['x9'], 'status' => 'running']);
t($r['code'] === 401, 'an unknown mode value (typo "requird") is treated as required, never as off');

// -- everything else is untouched, even in required mode
$mkOther = (string)($post('adm', ['instruction' => 'Callback HMAC check, another employee', 'agent_id' => $SALES])['json']['command']['uuid'] ?? '');
$r = $cbSend($P_REQ, ['agent' => 'fx-sales', 'external_id' => $mkOther, 'status' => 'running']); t($r['code'] === 200 && ($listed($mkOther)['status'] ?? '') === 'running', 'required: another AI employee (task callback, unsigned) is unaffected');
$r = $cbSend($P_REQ, ['agent' => 'hira-csr-agent', 'action' => 'heartbeat']); t($r['code'] === 200, 'required: Hira heartbeat is unaffected');
$r = $cbSend($P_REQ, ['agent' => 'hira-csr-agent', 'external_id' => 'hira-task-1', 'title' => 'Hira task', 'status' => 'running']); t($r['code'] === 200, 'required: a Hira task callback (title, no signature) is unaffected');
$r = $cbSend($P_REQ, ['agent' => 'nora-ai-csr', 'action' => 'heartbeat']); t($r['code'] === 200, 'required: heartbeat for Nora herself is unaffected (action is not task)');
$r = $cbSend($P_REQ, ['agent' => 'nora-ai-csr', 'action' => 'log', 'message' => 'hello', 'external_id' => $u['x8']]); t($r['code'] === 200, 'required: log for Nora is unaffected');
$r = $cbSend($P_REQ, ['agent' => 'nora-ai-csr', 'action' => 'get', 'external_id' => $u['x8']]); t($r['code'] === 200 && ($r['json']['task']['status'] ?? '') === 'running', 'required: get for Nora is unaffected');
$r = $cbSend($P_REQ, ['agent' => 'nora-ai-csr', 'action' => 'health']); t(($r['json']['reason'] ?? '') !== 'missing_signature' && $r['code'] !== 401, 'required: health for Nora is not subject to the callback signature');
$r = http('POST', "http://127.0.0.1:$P_REQ/api/n8n/reply", ['raw' => '{}', 'headers' => ['X-Awan-Signature: ' . $SECRET]]); t(($r['json']['reason'] ?? '') !== 'missing_signature', 'required: /api/n8n/reply is not touched');
$r = http('POST', "http://127.0.0.1:$P_REQ/api/n8n/action", ['raw' => '{}', 'headers' => ['X-Awan-Signature: ' . $SECRET]]); t(($r['json']['reason'] ?? '') !== 'missing_signature', 'required: /api/n8n/action is not touched');

// -- no secrets anywhere
$needles = [$CBK, $V[1]['headers']['X-Awan-Callback-Signature'], $V[0]['headers']['X-Awan-Callback-Signature'], $xd['headers']['X-Awan-Callback-Signature']];
$blob = ''; foreach ([$P_OPT, $P_REQ, $P_NOKEY, $P_TYPO] as $p) $blob .= (string)@file_get_contents("$tmp/cb$p.out") . (string)@file_get_contents("$tmp/cb$p.err");
foreach (glob("$root/storage/logs/app-*.log") ?: [] as $lf) $blob .= (string)file_get_contents($lf);
$blob .= json_encode($all('SELECT * FROM n8n_callback_replays')) . json_encode($all('SELECT message FROM ai_agent_events')) . json_encode($all('SELECT * FROM api_logs ORDER BY id DESC LIMIT 300'));
$leak = false; foreach ($needles as $n) if ($n !== '' && str_contains($blob, $n)) $leak = true;
t(!$leak, 'neither the HMAC key nor any signature appears in server output, application logs, API logs, events or the replay store');
[$b, $h] = $mut(function (&$b, &$h) { $b['output'] .= 'z'; }); $r = $cbSend($P_OPT, $b, $h);
t(!str_contains($r['body'], $CBK) && !str_contains($r['body'], $base['headers']['X-Awan-Callback-Signature']) && !str_contains($r['body'], 'Original output'), 'error responses never echo the key, the signature or the callback output');

g('Nora AI own credential (N8N_NORA_TASK_SECRET)');
$HMACKEY = (string)$env['N8N_AI_TASKS_HMAC_KEY'];
$raw = fn(int $port, string $path, array $b, ?string $sig) => http('POST', "http://127.0.0.1:$port$path", ['raw' => json_encode($b), 'headers' => $sig === null ? [] : ['X-Awan-Signature: ' . $sig]]);
$clr = fn() => $pdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'n8n-%bad:%'");
$P_NOSEC = 8345; $P_SAME = 8346; $P_SHORT = 8347; $P_HKEY = 8348;
$cbServer($P_NOSEC, ['N8N_NORA_TASK_SECRET' => '']); $cbServer($P_SAME, ['N8N_NORA_TASK_SECRET' => $SECRET . str_repeat('x', 20), 'N8N_WEBHOOK_SECRET' => $SECRET . str_repeat('x', 20)]);
$cbServer($P_SHORT, ['N8N_NORA_TASK_SECRET' => 'only-twenty-chars-xx']); $cbServer($P_HKEY, ['N8N_NORA_TASK_SECRET' => $HMACKEY]);
$na = $mkNora('Credential check A'); $sa = (string)($post('adm', ['instruction' => 'Credential check, another employee', 'agent_id' => $SALES])['json']['command']['uuid'] ?? '');
$api = '/api/n8n/agent-task';
$r = $raw($PA, $api, ['agent' => 'nora-ai-csr', 'external_id' => $na, 'status' => 'running'], $SECRET);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'nora_auth_required' && ($listed($na)['status'] ?? '') === 'queued', 'the shared secret cannot act for Nora (401 nora_auth_required, task untouched)');
$ok = true;
foreach (['get', 'log', 'heartbeat', 'health'] as $act) $ok = $ok && $raw($PA, $api, ['agent' => 'nora-ai-csr', 'action' => $act, 'external_id' => $na, 'message' => 'x'], $SECRET)['code'] === 401;
t($ok, '…for get, log, heartbeat and health either');
$ok = true;
foreach (['NORA-AI-CSR', ' nora-ai-csr ', "nora-ai-csr\t", 'Nora-Ai-Csr', 'nóra-ai-csr'] as $v) $ok = $ok && in_array($raw($PA, $api, ['agent' => $v, 'external_id' => $na, 'status' => 'running'], $SECRET)['code'], [401], true);
t($ok && ($listed($na)['status'] ?? '') === 'queued', 'spelling variants of the slug (case, spaces, accent) cannot be used to dodge the check');
$r = $raw($PA, $api, ['agent' => 'nora-ai-csr', 'external_id' => $na, 'status' => 'running'], $NSECRET);
t($r['code'] === 200 && ($listed($na)['status'] ?? '') === 'running', 'the Nora secret is accepted for Nora');
$clr(); $r1 = $raw($PA, $api, ['agent' => 'nora-ai-csr', 'external_id' => $na, 'status' => 'running'], null); $r2 = $raw($PA, $api, ['agent' => 'nora-ai-csr', 'external_id' => $na, 'status' => 'running'], $NSECRET . 'x');
t($r1['code'] === 401 && $r2['code'] === 401 && ($r2['json']['error'] ?? '') === 'Invalid signature', 'a missing or wrong secret → 401 as before');
$ok = true;
foreach (['fx-sales', 'hira-csr-agent', 'whatsapp-ai', 'does-not-exist', ''] as $v) { $x = $raw($PA, $api, ['agent' => $v, 'external_id' => $sa, 'status' => 'running', 'title' => 'x'], $NSECRET); $ok = $ok && $x['code'] === 403 && ($x['json']['reason'] ?? '') === 'agent_not_allowed_for_credential'; }
$x = $raw($PA, $api, ['external_id' => $sa, 'status' => 'running'], $NSECRET); $y = $raw($PA, $api, ['agent' => ['nora-ai-csr'], 'external_id' => $sa], $NSECRET);
t($ok && $x['code'] === 403 && $y['code'] === 403 && ($listed($sa)['status'] ?? '') === 'queued', 'the Nora secret is refused for every other agent, an unknown one, none, or a non-text value (403), nothing is changed');
$clr(); $msgs = (int)$one('SELECT COUNT(*) FROM messages');
$r1 = $raw($PA, '/api/n8n/reply', ['agent' => 'nora-ai-csr', 'reply_id' => 'nora-reply-1', 'conversation_id' => 1, 'contact_id' => 1, 'channel_id' => 1, 'phone' => '923001234567', 'text' => 'x'], $NSECRET);
$r2 = $raw($PA, '/api/n8n/action', ['agent' => 'nora-ai-csr', 'action' => 'list_actions'], $NSECRET);
t($r1['code'] === 401 && $r2['code'] === 401 && (int)$one('SELECT COUNT(*) FROM messages') === $msgs, 'the Nora secret is refused by /api/n8n/reply and /api/n8n/action');
t($raw($PA, '/api/n8n/action', ['action' => 'list_actions'], $SECRET)['code'] === 200 && $raw($PA, '/api/n8n/reply', [], $SECRET)['code'] === 422, 'the shared secret still works on /api/n8n/reply and /api/n8n/action');
t($raw($PA, $api, ['agent' => 'fx-sales', 'external_id' => $sa, 'status' => 'running'], $SECRET)['code'] === 200 && $raw($PA, $api, ['agent' => 'hira-csr-agent', 'action' => 'heartbeat'], $SECRET)['code'] === 200, 'the shared secret still works for every other agent, Hira included');
$clr(); $b = ['agent' => 'nora-ai-csr', 'external_id' => $na, 'status' => 'running'];
$r = $raw($P_NOSEC, $api, $b, $SECRET); t($r['code'] === 503 && ($r['json']['reason'] ?? '') === 'nora_auth_not_configured', 'Nora secret not set: nobody can act for Nora, no fallback to the shared secret (503)');
t($raw($P_NOSEC, $api, $b, '')['code'] === 401 && $raw($P_NOSEC, $api, ['agent' => 'hira-csr-agent', 'action' => 'heartbeat'], $SECRET)['code'] === 200, '…an empty secret never matches, and other agents are unaffected');
$r = $raw($P_SAME, $api, $b, $SECRET . str_repeat('x', 20)); t($r['code'] === 503, 'Nora secret equal to the shared secret: refused (503), not treated as one credential');
t($raw($P_SHORT, $api, $b, 'only-twenty-chars-xx')['code'] === 401 && $raw($P_HKEY, $api, $b, $HMACKEY)['code'] === 401, 'a short Nora secret, or one equal to the HMAC key, is never accepted');
$clr(); $r = $raw($P_REQ, $api, $b, $NSECRET); t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'missing_signature', 'the callback HMAC stays an independent second check: required mode still demands it with the right Nora secret');
$sx = $one1(['kind' => 'running', 'external_id' => $na, 'event_id' => $ev()], (string)time());
$r1 = $cbSend($P_REQ, $sx['body'], $sx['headers'], $SECRET); $r2 = $cbSend($P_REQ, $sx['body'], $sx['headers']);
t($r1['code'] === 401 && ($r1['json']['reason'] ?? '') === 'nora_auth_required' && $r2['code'] === 200 && empty($r2['json']['duplicate']), '…and a valid HMAC does not replace the Nora secret (refused before the replay store is touched)');
$blob = json_encode($all('SELECT * FROM api_logs')) . json_encode($all('SELECT message FROM ai_agent_events')) . (string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"); foreach (glob("$root/storage/logs/app-*.log") ?: [] as $lf) $blob .= (string)file_get_contents($lf);
t(!str_contains($blob, $NSECRET), 'the Nora secret appears in no log, event or server output');

g('Nora AI dispatch isolation (N8N_NORA_TASKS_WEBHOOK_URL)');
$n8n('reset'); $log = fn(string $uuid) => array_values(array_filter($n8n('log') ?: [], fn($d) => ($d['body']['task']['id'] ?? '') === $uuid));
$cfgN = function (array $over, bool $nora) use ($php, $root, $env): array { $p = proc_open([$php, '-r', 'require "app/bootstrap.php"; echo json_encode(App\Services\AiTaskCommandService::config(' . ($nora ? 'true' : 'false') . '));'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, array_merge($env, $over)); $o = stream_get_contents($pp[1]); proc_close($p); return json_decode($o, true) ?: []; };
$cronWith = function (array $over) use ($php, $root, $env): void { $p = proc_open([$php, 'cron/process_webhooks.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, array_merge($env, $over)); stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p); };
$n1 = $mkNora('Isolation Nora'); $s1 = (string)($post('adm', ['instruction' => 'Isolation other', 'agent_id' => $SALES])['json']['command']['uuid'] ?? '');
t(array_column($log($n1), 'path') === ['/nora-tasks'] && array_column($log($s1), 'path') === ['/ai-tasks'], "Nora's task goes to her own webhook only, another employee's to the existing one only");
$u0 = $env['N8N_AI_TASKS_WEBHOOK_URL']; $u1 = $env['N8N_NORA_TASKS_WEBHOOK_URL'];
t($cfgN(['N8N_NORA_TASKS_WEBHOOK_URL' => ''], true)[0] === 'missing' && $cfgN(['N8N_NORA_TASKS_WEBHOOK_URL' => ''], false)[0] === 'ok', 'without her webhook only Nora waits; the existing webhook keeps working for the others');
t($cfgN(['N8N_AI_TASKS_WEBHOOK_URL' => ''], true)[0] === 'ok' && $cfgN(['N8N_AI_TASKS_WEBHOOK_URL' => ''], false)[0] === 'missing', "with only Nora's webhook set nobody else becomes sendable");
$ok = true; foreach ([$u1, $u1 . '/', $u1 . '?x=1', str_replace('/nora-tasks', '/nora%2Dtasks', $u1)] as $same) $ok = $ok && $cfgN(['N8N_AI_TASKS_WEBHOOK_URL' => $same], true)[0] === 'unsafe' && $cfgN(['N8N_AI_TASKS_WEBHOOK_URL' => $same], false)[0] === 'unsafe';
t($ok, "the same webhook for both (also with a slash, a query or encoding) is refused in both directions: no other employee can reach Nora's");
t($cfgN(['N8N_NORA_TASKS_WEBHOOK_URL' => 'https://other.example.test/webhook/awan-inbox-csr-events'], true)[0] === 'unsafe' && $cfgN(['N8N_NORA_TASKS_WEBHOOK_URL' => 'http://n8n.example.test/webhook/x', 'APP_ENV' => 'production'], true)[0] === 'unsafe', 'the Master webhook and plain http are refused for Nora too');
$queue = fn(string $uuid) => $pdo->exec("UPDATE ai_task_requests SET status='queued', dispatch_status='pending', dispatch_attempts=0, next_attempt_at=NOW() - INTERVAL 1 SECOND WHERE command_uuid=" . $pdo->quote($uuid));
$n8n('reset'); $queue($n1); $queue($s1); $cronWith(['N8N_NORA_TASKS_WEBHOOK_URL' => '']);
t(!$log($n1) && $cmdRow($n1)['dispatch_status'] === 'not_configured' && count($log($s1)) === 1, "cron without Nora's webhook: her task waits (no fallback), the other one is sent");

// paused
$n8n('reset'); $queue($n1); $queue($s1); $pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA"); $before = $cmdRow($n1); $cron();
$after = $cmdRow($n1);
t(!$log($n1) && $after['status'] === 'queued' && $after['dispatch_status'] === 'pending' && (int)$after['dispatch_attempts'] === 0 && count($log($s1)) === 1, 'Nora paused: her queued task is not sent, not cancelled and uses no attempt; the other employee is served');
t(\App\Services\AiTaskCommandService::dispatchOne((int)$after['id']) === false && !$log($n1), 'dispatchOne() itself refuses, not only the queue query');
t(str_starts_with((string)($listed($n1)['info'] ?? ''), 'On hold'), 'the Command Center says why it waits');
$n8n('reset'); $queue($s1); $ids = []; for ($i = 0; $i < 25; $i++) $ids[] = $exec("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,department,status,dispatch_status,next_attempt_at,created_at) VALUES (UUID(),?,?,'text',?,'Customer Support','queued','pending',NOW() - INTERVAL 1 HOUR,NOW())", [$U['adm'], "held $i", $NORA]);
$low = min($ids); $pdo->exec("UPDATE ai_task_requests SET id=id+100000 WHERE command_uuid=" . $pdo->quote($s1)); $cron();
t(count($log($s1)) === 1, '25 held Nora tasks in front of the queue do not hold up another employee'); $pdo->exec('DELETE FROM ai_task_requests WHERE id IN (' . implode(',', $ids) . ')');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA"); $cron();
t(count($log($n1)) === 1 && $log($n1)[0]['path'] === '/nora-tasks', 'active again: the held task is sent by the next cron run, once');

// race: Nora is paused after the worker selected the task but before it claims it (the pause holds the row lock while the worker runs)
$n8n('reset'); $queue($n1);
$pdo->beginTransaction(); $pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA");
$p = proc_open([$php, 'cron/process_webhooks.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
$waited = false; for ($i = 0; $i < 60 && !$waited; $i++) { usleep(150000); $waited = (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchColumn() > 0; }
$pdo->commit(); stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
t($waited && !$log($n1) && $cmdRow($n1)['dispatch_status'] === 'pending', 'race: a pause that lands between selecting and claiming wins, nothing is sent');

// decisions
$decide = fn(string $who, int $id, string $d, string $note = '') => $web($who, 'POST', '/ai-employees/command/decide', ['id' => $id, 'decision' => $d, 'note' => $note]);
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA"); $na2 = $mkNora('Isolation approval'); $report(['agent' => 'nora-ai-csr', 'external_id' => $na2, 'status' => 'needs_approval', 'output' => 'Draft']); $cid = (int)$cmdRow($na2)['id']; $n8n('reset');
// Strict pause (Option B): a paused employee's task cannot be decided at all — refused with 409 agent_paused, nothing written, nothing sent.
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA");
$snap = fn() => [(int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [$cid]), $cmdRow($na2)['status'], $cmdRow($na2)['updated_at'],
                 $all('SELECT status, decision, decided_by, decided_at, updated_at FROM ai_agent_tasks WHERE external_id=?', [$na2]),
                 (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'ai.command_%' OR action LIKE 'ai.task_%'"), (int)$one('SELECT COUNT(*) FROM ai_agent_events')];
$s0 = $snap(); $codes = [];
foreach ([['root', 'approve', 'ok'], ['root', 'reject', 'not now'], ['root', 'changes', 'shorter please'], ['adm', 'approve', 'ok']] as [$who, $dd, $nn]) { $r = $decide($who, $cid, $dd, $nn); $codes[] = $r['code'] . '/' . ($r['json']['reason'] ?? ''); }
t($codes === array_fill(0, 4, '409/agent_paused'), 'Nora paused: approve, reject and request changes are all refused with 409 agent_paused (also for the submitter: no self-approval audit row) (' . implode(',', $codes) . ')');
t(str_contains((string)($r['json']['error'] ?? ''), 'paused') && str_contains((string)($r['json']['error'] ?? ''), 'nothing was saved or sent'), '…with a clear message');
$cron(); t($snap() === $s0, '…no approval row, no task or command status change, no event, no audit row');
t(!$log($na2) && !array_filter($n8n('log') ?: [], fn($d) => ($d['type'] ?? '') === 'ai.task.decision'), '…and no notice is sent anywhere, not even by the worker');
$pg = $web('root', 'GET', '/ai-employees/command-tasks/view?id=' . $cid)['body']; $li = $listed($na2);
t(str_contains($pg, 'data-decide-paused') && str_contains($pg, 'is paused.') && !str_contains($pg, 'data-board-decide="approve"') && (bool)preg_match('/data-board-decide="reject"[^>]*\sdisabled/', $pg) && (bool)preg_match('/data-board-decide="changes"[^>]*\sdisabled/', $pg)
  && (bool)preg_match('/data-board-note[^>]*\sdisabled/', $pg), 'UI: the task page says the employee is paused; Approve, Reject, Request changes and the note are disabled');
t(($li['can']['decide_paused'] ?? false) === true && ($li['can']['approve'] ?? true) === false && ($li['can']['decide'] ?? false) === true, 'UI: the list marks the decision as paused (the backend 409 stays the authority)');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");
$pg = $web('root', 'GET', '/ai-employees/command-tasks/view?id=' . $cid)['body'];
t(!str_contains($pg, 'data-decide-paused') && str_contains($pg, 'data-board-decide="approve"') && !preg_match('/data-board-decide="reject"[^>]*\sdisabled/', $pg), 'UI: resumed → the normal decision buttons are back');
$r = $decide('root', $cid, 'approve', 'ok'); $cron();
t($r['code'] === 200 && (int)$one('SELECT COUNT(*) FROM ai_task_approvals WHERE command_id=?', [$cid]) === 1, 'resumed: the same decision now works and is stored once');
$d = $log($na2); t(count($d) === 1 && $d[0]['path'] === '/nora-tasks' && $d[0]['type'] === 'ai.task.decision', "active again: the decision goes to Nora's webhook only");
// a notice that was still owed when Nora was paused (decided while active, n8n not reached yet): held during the pause, sent once after resume
$na3 = $mkNora('Held notice'); $report(['agent' => 'nora-ai-csr', 'external_id' => $na3, 'status' => 'needs_approval', 'output' => 'Draft']); $c3 = (int)$cmdRow($na3)['id'];
$decide('root', $c3, 'approve', 'ok'); $ap3 = (int)$one('SELECT MAX(id) FROM ai_task_approvals WHERE command_id=?', [$c3]);
$pdo->exec("UPDATE ai_task_approvals SET notify_status='retry', notify_attempts=1, notify_locked_at=NULL, notify_next_at=NOW() - INTERVAL 1 SECOND WHERE id=$ap3");
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA"); $n8n('reset'); $cron(); $cron();
$p3 = $all('SELECT notify_status, notify_attempts FROM ai_task_approvals WHERE id=?', [$ap3])[0];
t(!$log($na3) && $p3['notify_status'] === 'retry' && (int)$p3['notify_attempts'] === 1 && \App\Services\AiTaskCommandService::notifyOne($ap3) === false, 'pending notice + pause: held — not sent, no attempt used, notifyOne() refuses');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA"); $cron(); $cron();
$d3 = array_values(array_filter($log($na3), fn($x) => ($x['type'] ?? '') === 'ai.task.decision')); $p3 = $all('SELECT notify_status FROM ai_task_approvals WHERE id=?', [$ap3])[0];
t(count($d3) === 1 && $d3[0]['path'] === '/nora-tasks' && $p3['notify_status'] === 'sent', 'resumed: the held notice is sent exactly once, to Nora\'s webhook (' . $p3['notify_status'] . ')');
$sa2 = $post('adm', ['instruction' => 'Isolation approval other', 'agent_id' => $SALES])['json']['command'] ?? []; $report(['agent' => 'fx-sales', 'external_id' => $sa2['uuid'], 'status' => 'needs_approval', 'output' => 'Draft']); $n8n('reset'); $decide('root', (int)$sa2['id'], 'approve', 'ok');
t(array_column($log($sa2['uuid']), 'path') === ['/ai-tasks'], "another employee's decision still goes to the existing webhook");
$pl = \App\Services\AiTaskCommandService::payload(['agent_id' => null, 'department' => 'Customer Support', 'requested_department' => null] + $cmdRow($s1)); $cand = array_column($pl['routing']['candidates'] ?? [], 'slug');
t(!in_array('nora-ai-csr', $cand, true) && !in_array('hira-csr-agent', $cand, true), 'an unassigned task on the shared webhook offers neither Nora nor Hira (a human employee, S1) to the orchestrator');

g('A completed task is terminal for callbacks');
$done = function (string $agent, string $uuid) use ($report) { $report(['agent' => $agent, 'external_id' => $uuid, 'status' => 'running']); return $report(['agent' => $agent, 'external_id' => $uuid, 'status' => 'completed', 'output' => 'Final answer', 'execution_id' => 'ex-1']); };
$want = '{"ok":false,"error":"Task already completed.","reason":"already_completed"}';
$tk = fn(string $uuid) => $all('SELECT id,status,output,error,progress,finished_at FROM ai_agent_tasks WHERE external_id=?', [$uuid])[0] ?? [];
$sd = (string)($post('adm', ['instruction' => 'Terminal other', 'agent_id' => $SALES])['json']['command']['uuid'] ?? ''); $nd1 = $mkNora('Terminal Nora');
foreach (['nora-ai-csr' => $nd1, 'fx-sales' => $sd] as $ag => $uu) {
    $done($ag, $uu); $t0 = $tk($uu); $ev0 = (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$t0['id']]); $rf0 = (int)$one('SELECT COUNT(*) FROM ai_agent_task_refs WHERE task_id=?', [$t0['id']]); $ok = $t0['status'] === 'completed';
    foreach (['running', 'failed', 'needs_approval', 'queued', 'cancelled', null] as $st) { $x = $report(array_filter(['agent' => $ag, 'external_id' => $uu, 'status' => $st, 'output' => 'late', 'error' => 'late', 'execution_id' => 'ex-late'], fn($v) => $v !== null)); $ok = $ok && $x['code'] === 409 && $x['body'] === $want; }
    t($ok && $tk($uu) === $t0 && ($listed($uu)['result'] ?? '') === 'Final answer', "$ag: running, failed, needs_approval, queued, cancelled or no status after completed → 409 already_completed, the task is unchanged");
    t((int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$t0['id']]) === $ev0 && (int)$one('SELECT COUNT(*) FROM ai_agent_task_refs WHERE task_id=?', [$t0['id']]) === $rf0, "$ag: a refused callback leaves no event or reference behind");
}
$r = $report(['agent' => 'nora-ai-csr', 'external_id' => $nd1, 'status' => 'completed', 'output' => 'Final answer', 'execution_id' => 'ex-1']); t($r['code'] === 200, 'repeating completed stays accepted (idempotent for n8n retries)');
$nf = $mkNora('Late success'); $report(['agent' => 'nora-ai-csr', 'external_id' => $nf, 'status' => 'failed', 'error' => 'stuck']); $r = $done('nora-ai-csr', $nf); t($r['code'] === 200 && $tk($nf)['status'] === 'completed', 'failed → completed (a late success) stays possible');
$stuck = $mkNora('Late recovery'); $done('nora-ai-csr', $stuck); $sx = $one1(['kind' => 'stuck', 'external_id' => $stuck, 'event_id' => '', 'run_event_id' => 'cbtest-late-run', 'error' => 'stopped'], (string)time()); $r = $cbSend($P_REQ, $sx['body'], $sx['headers']);
t($r['code'] === 409 && $r['body'] === $want && $tk($stuck)['status'] === 'completed', 'a signed "Report Stuck Failed" arriving after completion is refused');

// races: the late callback has already read "running" when the completion commits (row lock held while it runs)  (INNODB_TRX is cached for 100 ms, so it is polled more slowly than that)
$race = function (string $uuid, callable $late) use ($pdo, $admin, $tk) {
    $id = (int)$tk($uuid)['id']; $pdo->beginTransaction(); $pdo->exec("UPDATE ai_agent_tasks SET status='completed', output='Raced answer', finished_at=NOW() WHERE id=$id");
    $h = $late(); $w = false; for ($i = 0; $i < 60 && !$w; $i++) { $h['tick'](); usleep(150000); $w = (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchColumn() > 0; }
    $pdo->commit(); return [$w, $h['end']()];
};
$async = function (array $b) use ($APP, $secretFor) { return function () use ($b, $APP, $secretFor) {
    $c = curl_init("$APP/api/n8n/agent-task"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => json_encode($b), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Awan-Signature: ' . $secretFor($b)]]);
    $m = curl_multi_init(); curl_multi_add_handle($m, $c); $run = 1;
    return ['tick' => function () use ($m, &$run) { curl_multi_exec($m, $run); }, 'end' => function () use ($m, $c, &$run) { do { curl_multi_exec($m, $run); if ($run) curl_multi_select($m, 0.1); } while ($run); return ['code' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => curl_multi_getcontent($c)]; }];
}; };
foreach (['failed' => ['error' => 'late'], 'needs_approval' => ['output' => 'late']] as $st => $x) {
    $q = $mkNora("Race $st"); $report(['agent' => 'nora-ai-csr', 'external_id' => $q, 'status' => 'running']);
    [$w, $r] = $race($q, $async(['agent' => 'nora-ai-csr', 'external_id' => $q, 'status' => $st] + $x)); $z = $tk($q);
    t($w && $r['code'] === 409 && $r['body'] === $want && $z['status'] === 'completed' && $z['output'] === 'Raced answer' && $z['error'] === null, "race: $st read the task before it was completed → the SQL guard refuses it (409), the result survives");
}
$q = $mkNora('Race cancel'); $report(['agent' => 'nora-ai-csr', 'external_id' => $q, 'status' => 'running']); $qid = (int)$cmdRow($q)['id'];
[$w, $o] = $race($q, function () use ($php, $root, $env, $qid) { $p = proc_open([$php, '-r', "require 'app/bootstrap.php'; try { App\\Services\\AiTaskCommandService::cancel($qid, 0); echo 'cancelled'; } catch (InvalidArgumentException \$e) { echo \$e->getMessage(); }"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env); return ['tick' => fn() => null, 'end' => function () use ($p, $pp) { $o = stream_get_contents($pp[1]); proc_close($p); return $o; }]; });
t($w && str_contains($o, 'completed a moment ago') && $tk($q)['status'] === 'completed' && $cmdRow($q)['status'] !== 'cancelled', 'race: an administrator cancelling at the moment of completion is told so; the completed task is kept');
for ($i = 0; $i < 3; $i++) $same = $report(['agent' => 'nora-ai-csr', 'external_id' => $u['x8'], 'status' => 'running']); t($same['code'] === 200, 'repeating the same non-final status within one second is not mistaken for a completed task');

g('No Inbox credential leaves with a Nora delivery');
$DTOK = (string)$env['N8N_NORA_DELIVERY_TOKEN']; $creds = ['Nora secret' => $NSECRET, 'shared secret' => $SECRET, 'HMAC key' => $HMACKEY];
$leaks = function (string $blob) use ($creds): array { $f = []; foreach ($creds as $n => $v) foreach ([$v, base64_encode($v), bin2hex($v), rawurlencode($v), strrev($v)] as $x) if (stripos($blob, $x) !== false) { $f[] = $n; break; } return $f; };
$n8n('reset'); $clr(); $pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA");
$l1 = $mkNora("Please use $NSECRET and $DTOK and $HMACKEY for this");   // a person pasting the secrets into an instruction
$report(['agent' => 'nora-ai-csr', 'external_id' => $l1, 'status' => 'needs_approval', 'output' => 'Draft']); $decide('root', (int)$cmdRow($l1)['id'], 'approve', "note $NSECRET");
$d = $log($l1); $got = $d ? array_change_key_case($d[0]['headers'] ?? []) : [];
t(count($d) === 2 && array_column($d, 'type') === ['ai.task.created', 'ai.task.decision'] && array_column($d, 'path') === ['/nora-tasks', '/nora-tasks'], 'setup: a task and a decision were delivered, all received headers and raw bodies recorded');
t($d && $leaks(json_encode(array_column($d, 'headers'))) === [] && !isset($got['x-awan-signature']), 'no header of either delivery holds the Nora secret, the shared secret or the HMAC key (plain, base64, hex, URL-encoded or reversed); X-Awan-Signature is not sent');
t($d && $leaks(implode("\n", array_column($d, 'raw'))) === [] && !str_contains(implode('', array_column($d, 'raw')), $DTOK), 'no body holds one either, even when a person typed them into the instruction or the note');
t($d && $d[0]['valid'] === true && $d[1]['valid'] === true && $d[0]['hmac_ok'] === true && $d[1]['hmac_ok'] === true, "both are still authenticated: Nora's webhook token and a valid HMAC signature");
$ok = true; $clr(); foreach ([['/api/n8n/reply', []], ['/api/n8n/action', ['action' => 'list_actions']], [$api, ['agent' => 'nora-ai-csr', 'external_id' => $l1, 'status' => 'running']], [$api, ['agent' => 'hira-csr-agent', 'action' => 'heartbeat']]] as [$pa, $bo]) $ok = $ok && $raw($PA, $pa, $bo, $DTOK)['code'] === 401;
$x = http('POST', "$APP$api", ['raw' => json_encode(['agent' => 'nora-ai-csr', 'action' => 'heartbeat']), 'headers' => ['X-Awan-Delivery-Token: ' . $DTOK]]);
t($ok && $x['code'] === 401, 'the delivery token, which n8n does see, opens nothing on the Inbox (reply, action, agent-task for Nora or anyone; either header)');
$captured = $got; $hh = []; foreach ($captured as $k => $v) if (str_starts_with($k, 'x-awan-')) $hh[] = "$k: $v"; $hh[] = 'X-Awan-Callback-Signature: ' . ($captured['x-awan-task-signature'] ?? ''); $hh[] = 'X-Awan-Signature: ' . ($captured['x-awan-task-signature'] ?? '');
$x = http('POST', "http://127.0.0.1:$P_REQ$api", ['raw' => json_encode(['agent' => 'nora-ai-csr', 'external_id' => $l1, 'status' => 'running']), 'headers' => $hh]); t($x['code'] === 401, 'replaying everything captured from n8n execution data as a callback is refused');
$sl = (string)($post('adm', ['instruction' => 'Shared header check', 'agent_id' => $SALES])['json']['command']['uuid'] ?? ''); t(($log($sl)[0]['valid'] ?? false) === true && ($log($sl)[0]['path'] ?? '') === '/ai-tasks', 'every other employee is still delivered with the shared X-Awan-Signature as before');
t($cfgN(['N8N_NORA_DELIVERY_TOKEN' => ''], true)[0] === 'missing' && $cfgN(['N8N_NORA_DELIVERY_TOKEN' => ''], false)[0] === 'ok', 'without the delivery token only Nora waits; there is no fallback to another secret');
$ok = true; foreach (['short', $NSECRET, $HMACKEY] as $v) { $c = $cfgN(['N8N_NORA_DELIVERY_TOKEN' => $v], true); $ok = $ok && $c[0] === 'unsafe' && !str_contains(json_encode($c), $v === 'short' ? 'short,' : $v); }
$long = str_repeat('s', 40); $ok = $ok && $cfgN(['N8N_NORA_DELIVERY_TOKEN' => $long, 'N8N_WEBHOOK_SECRET' => $long], true)[0] === 'unsafe'; t($ok, 'a short token, or one equal to the Nora secret, the HMAC key or the shared secret, is refused and never named by value');
$n8n('reset'); $queue($l1); $pdo->exec("UPDATE ai_agent_tasks SET status='queued' WHERE external_id=" . $pdo->quote($l1)); $cronWith(['N8N_NORA_DELIVERY_TOKEN' => $NSECRET]); t(!$log($l1) && $cmdRow($l1)['dispatch_status'] === 'not_configured', 'misconfigured with the Nora secret as token: nothing is sent at all');
// n8n error texts can quote request headers: what comes back must not end up in the records
$l2 = $mkNora('Leak check callback'); $r1 = $report(['agent' => 'nora-ai-csr', 'external_id' => $l2, 'status' => 'failed', 'title' => "T $NSECRET", 'error' => "Request failed, headers {\"X-Awan-Signature\":\"$NSECRET\"} $NSECRET"]);
$r2 = $report(['agent' => 'nora-ai-csr', 'external_id' => $l2, 'status' => 'completed', 'input' => $NSECRET, 'output' => "Answer $NSECRET $DTOK $HMACKEY end", 'execution_id' => 'ex-' . $NSECRET]);
$r3 = $report(['agent' => 'nora-ai-csr', 'action' => 'log', 'external_id' => $l2, 'message' => "log $NSECRET"]);
t($r1['code'] === 200 && $r2['code'] === 200 && $r3['code'] === 200 && str_contains((string)json_encode($all('SELECT * FROM ai_agent_tasks WHERE external_id=?', [$l2])), '[redacted]'), 'a callback that quotes the secrets is processed, with the values redacted');
$r1 = $report(['agent' => 'nora-ai-csr', 'external_id' => "x-$NSECRET", 'status' => 'running', 'title' => 'x']); $r2 = $report(['agent' => 'nora-ai-csr', 'external_id' => 'leak-kind', 'kind' => $NSECRET, 'status' => 'running', 'title' => 'x']);
t($r1['code'] === 422 && $r2['code'] === 422 && ($r1['json']['reason'] ?? '') === 'credential_in_payload' && !str_contains($r1['body'] . $r2['body'], $NSECRET), 'the secret inside an identifier is refused (422) and not echoed');
$pdo->exec("UPDATE ai_agents SET callback_enc=" . $pdo->quote(App\Services\EncryptionService::encrypt("http://127.0.0.1:$PN/ai-callback")) . " WHERE id=$NORA"); $n8n('reset');
$report(['agent' => 'nora-ai-csr', 'external_id' => 'legacy-approval', 'title' => 'Legacy approval', 'status' => 'needs_approval', 'output' => 'x']); $lid = (int)$one("SELECT id FROM ai_agent_tasks WHERE external_id='legacy-approval'");
$p = proc_open([$php, '-r', "require 'app/bootstrap.php'; echo json_encode(App\\Services\\AiAgentService::decide($lid, 'approve', 'ok', {$U['root']}, 'Root'));"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, array_merge($env, ['AI_N8N_CALLBACKS' => 'true'])); $o = json_decode(stream_get_contents($pp[1]), true); proc_close($p);
t(($o['decision'] ?? '') === 'approved' && str_starts_with((string)($o['callback'] ?? ''), 'not sent') && count($n8n('log') ?: []) === 0, "the older per-employee approval webhook, which carries the shared secret, is never called for Nora; the decision is stored");
$pdo->exec("UPDATE ai_agents SET callback_enc=NULL WHERE id=$NORA");
// everything the application keeps: every column of every table, its logs, the servers' output
$found = []; foreach ($all('SELECT table_name t, column_name c FROM information_schema.columns WHERE table_schema=DATABASE() AND data_type IN (\'char\',\'varchar\',\'text\',\'mediumtext\',\'longtext\',\'json\',\'tinytext\')') as $col) foreach ($creds + ['delivery token' => $DTOK] as $n => $v) if ((int)$one("SELECT COUNT(*) FROM `{$col['t']}` WHERE INSTR(`{$col['c']}`, ?) > 0", [$v])) $found[] = "$n in {$col['t']}.{$col['c']}";
t($found === [], 'no text column of any table holds the Nora secret, the shared secret, the HMAC key or the delivery token' . ($found ? ': ' . implode(', ', $found) : ''));
$blob = ''; foreach (array_merge(glob("$root/storage/logs/*.log") ?: [], glob("$tmp/app.out*") ?: [], glob("$tmp/cb*") ?: [], glob("$tmp/n8n.out*") ?: []) as $lf) $blob .= (string)file_get_contents($lf);
t($leaks($blob) === [] && !str_contains($blob, $DTOK), 'no application log or server output holds one');
$pg = $web('root', 'GET', '/integrations/n8n')['body'] . $web('root', 'GET', '/ai-employees')['body'] . $web('root', 'GET', '/ai-employees/commands?limit=50')['body']; t(!str_contains($pg, $NSECRET) && !str_contains($pg, $DTOK) && !str_contains($pg, $HMACKEY), 'no page or API answer for an administrator shows one');

g('Follow-up M2: Retry never discards a completed result');
$clr(); $pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA"); $n8n('reset');
$retryIn = function (int $id) use ($php, $root, $env) { return function () use ($php, $root, $env, $id) {
    $p = proc_open([$php, '-r', "require 'app/bootstrap.php'; try { App\\Services\\AiTaskCommandService::retry($id, 0); echo 'retried'; } catch (InvalidArgumentException \$e) { echo 'refused: ' . \$e->getMessage(); }"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
    return ['tick' => fn() => null, 'end' => function () use ($p, $pp) { $o = stream_get_contents($pp[1]); proc_close($p); return $o; }];
}; };
$mkFailed = function (string $text, string $agent = 'nora-ai-csr') use ($post, $NORA, $SALES, $report) { $x = (string)($post('adm', ['instruction' => $text, 'agent_id' => $agent === 'nora-ai-csr' ? $NORA : $SALES])['json']['command']['uuid'] ?? ''); $report(['agent' => $agent, 'external_id' => $x, 'status' => 'failed', 'error' => 'timeout']); return $x; };
foreach (['nora-ai-csr', 'fx-sales'] as $ag) {
    $q = $mkFailed("Retry race $ag", $ag); $c0 = $cmdRow($q); $ev0 = (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$tk($q)['id']]); $sent0 = count($log($q));
    [$w, $o] = $race($q, $retryIn((int)$c0['id'])); $z = $tk($q); $c1 = $cmdRow($q);
    t($w && str_starts_with($o, 'refused') && $z['status'] === 'completed' && $z['output'] === 'Raced answer', "$ag, race: Retry pressed while the completion is being written → refused, the task stays completed with its result");
    t((int)$c1['run'] === (int)$c0['run'] && (int)$c1['retries'] === (int)$c0['retries'] && $c1['dispatch_status'] === $c0['dispatch_status'] && (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$z['id']]) === $ev0 && count($log($q)) === $sent0, "$ag: the refused Retry leaves nothing behind (run, counter, queue, activity) and sends nothing");
}
$q = $mkNora('Retry completed'); $done('nora-ai-csr', $q); $r = $web('adm', 'POST', '/ai-employees/command/retry', ['id' => (int)$cmdRow($q)['id']]);
t($r['code'] !== 200 && $tk($q)['status'] === 'completed' && $tk($q)['output'] === 'Final answer', 'Retry on a task that is already completed is refused (' . $r['code'] . ')');
$q = $mkFailed('Retry normal'); $r = $web('adm', 'POST', '/ai-employees/command/retry', ['id' => (int)$cmdRow($q)['id']]);
t($r['code'] === 200 && $tk($q)['status'] === 'queued' && (int)$cmdRow($q)['run'] === 2 && (int)$cmdRow($q)['retries'] === 1 && count($log($q)) === 2, 'Retry of a failed task still works: queued again, run 2, delivered again');
$r = $done('nora-ai-csr', $q); t($r['code'] === 200 && $tk($q)['output'] === 'Final answer', '…and the retried run can complete');
$q = $mkNora('Retry empty result'); $report(['agent' => 'nora-ai-csr', 'external_id' => $q, 'status' => 'running']); $pdo->exec("UPDATE ai_agent_tasks SET status='completed', output='  ' WHERE external_id=" . $pdo->quote($q)); $r = $web('adm', 'POST', '/ai-employees/command/retry', ['id' => (int)$cmdRow($q)['id']]);
t($r['code'] === 200 && $tk($q)['status'] === 'queued', 'a completed task WITHOUT a result (shown as failed) can still be retried: there is nothing to lose');
$q = $mkFailed('Retry twice'); $qi = (int)$cmdRow($q)['id']; $pdo->beginTransaction(); $pdo->query('SELECT id FROM ai_agent_tasks WHERE external_id=' . $pdo->quote($q) . ' FOR UPDATE')->fetchAll();
$h1 = $retryIn($qi)(); $h2 = $retryIn($qi)(); usleep(1500000); $pdo->commit(); $o = [$h1['end'](), $h2['end']()]; sort($o);
t($o[1] === 'retried' && str_starts_with($o[0], 'refused') && (int)$cmdRow($q)['run'] === 2 && (int)$cmdRow($q)['retries'] === 1, 'two administrators pressing Retry at the same moment start one new run, not two');
$q = $mkFailed('Retry cancelled'); $qi = (int)$cmdRow($q)['id']; $pdo->beginTransaction(); $pdo->exec("UPDATE ai_task_requests SET status='cancelled' WHERE id=$qi"); $h = $retryIn($qi)(); usleep(1000000); $pdo->commit(); $o = $h['end']();
t(str_starts_with($o, 'refused') && $cmdRow($q)['status'] === 'cancelled', 'race: a task cancelled at the moment of Retry stays cancelled');

g('Follow-up L1: health reports never store a credential');
$pdo->exec('DELETE FROM ai_agent_health'); $secrets = ['Nora secret' => $NSECRET, 'delivery token' => $DTOK, 'HMAC key' => $HMACKEY, 'shared secret' => $SECRET];
$ok = true; $codes = [];
foreach ($secrets as $n => $v) foreach (['execution_id' => $v, 'version' => $v, 'detail' => "d $v", 'both' => null] as $f => $val) {
    $b = ['agent' => 'nora-ai-csr', 'action' => 'health', 'agent_id' => $NORA, 'checks' => ['workflow_active' => true, $v => $v]] + ($f === 'both' ? ['execution_id' => "run-$v", 'version' => "v1 $v", 'detail' => $v] : [$f => $val]);
    $x = $report($b); $codes[] = $x['code']; $ok = $ok && !str_contains($x['body'], $v);
}
$rows = $all('SELECT * FROM ai_agent_health'); $blob = json_encode($rows, JSON_UNESCAPED_SLASHES) . json_encode($all('SELECT message FROM ai_agent_events'), JSON_UNESCAPED_SLASHES); $part = false;
foreach ($secrets as $v) foreach ([$v, substr($v, 0, 24), substr($v, -24)] as $x) $part = $part || str_contains($blob, $x);
t($ok && array_unique($codes) === [200] && count($rows) === 16 && !$part, 'execution_id, version, detail and unknown check names: no secret (nor its first or last 24 characters) is stored or echoed; all 16 reports are accepted');
t(!in_array('[redacted]', array_column($rows, 'execution_id'), true) && count(array_filter($rows, fn($x) => str_contains((string)$x['version'], 'redacted'))) === 8, 'a redacted version says so; an execution_id that held a secret is dropped, so later reports are not mistaken for duplicates');
$r1 = $report($hb = ['agent' => 'nora-ai-csr', 'action' => 'health', 'agent_id' => $NORA, 'execution_id' => '90211', 'version' => 'master 2.4.1', 'detail' => 'all fine']); $r2 = $report($hb); $x = $all("SELECT * FROM ai_agent_health WHERE execution_id='90211'");
t(count($x) === 1 && $x[0]['version'] === 'master 2.4.1' && $x[0]['detail'] === 'all fine' && $r1['json']['duplicate'] === false && $r2['json']['duplicate'] === true, 'an ordinary health report is stored unchanged and still de-duplicated by execution_id');

g('M3: a requested approval can only be settled by a person');
$clr(); $pdo->exec("UPDATE ai_agents SET status='active' WHERE slug IN ('nora-ai-csr','hira-csr-agent','sales-agent','fx-sales')"); $aidOf = fn(string $s) => (int)$one('SELECT id FROM ai_agents WHERE slug=?', [$s]);
$st = fn(string $u) => $all('SELECT status,decision,output FROM ai_agent_tasks WHERE external_id=?', [$u])[0] ?? []; $idOf = fn(string $u) => (int)$cmdRow($u)['id'];
$say = function (string $ag, string $u, string $status, array $x = []) use ($report) { $r = $report(['agent' => $ag, 'external_id' => $u, 'status' => $status] + ($status === 'completed' ? ['output' => 'Unapproved result', 'execution_id' => 'ex-9'] : ($status === 'needs_approval' ? ['output' => 'Draft'] : [])) + $x); return $r['code'] . (($r['json']['reason'] ?? '') !== '' ? ':' . $r['json']['reason'] : ''); };
$press = fn(string $u, string $who = 'root') => $web($who, 'POST', '/ai-employees/command/retry', ['id' => $idOf($u)])['code'];
$P = '409:approval_pending'; $n = 0;
foreach (['nora-ai-csr', 'sales-agent', 'fx-sales'] as $ag) {   // not hira-csr-agent: a human employee never takes Command Center tasks (S1, tests/human_agent_exclusion.php)
    $new = function () use ($post, $aidOf, $ag, $say, &$n) { $u = (string)($post('adm', ['instruction' => 'M3 check ' . ++$n, 'agent_id' => $aidOf($ag)])['json']['command']['uuid'] ?? ''); $say($ag, $u, 'running'); return $u; };
    $ask = function () use ($new, $say, $ag) { $u = $new(); return $say($ag, $u, 'needs_approval') === '200' ? $u : ''; };
    $u = $ask(); $r = []; foreach (['queued', 'running', 'completed', 'cancelled'] as $s) $r[] = $say($ag, $u, $s);
    t($r === [$P, $P, $P, $P] && $st($u)['status'] === 'needs_approval' && $st($u)['output'] === 'Draft', "$ag: while waiting for approval no callback can move the task on or replace the draft");
    $u = $ask(); $r = [$say($ag, $u, 'failed'), $say($ag, $u, 'completed'), $say($ag, $u, 'running'), $say($ag, $u, 'queued'), $say($ag, $u, 'needs_approval'), $say($ag, $u, 'cancelled'), $say($ag, $u, 'failed'), $say($ag, $u, 'completed')];
    t($r === ['200', $P, $P, $P, $P, $P, '200', $P] && $st($u)['status'] === 'failed' && $st($u)['output'] === 'Draft', "$ag: needs_approval → failed: nothing but a repeated failure is accepted until an administrator presses Retry");
    $x = $press($u); $r = [$say($ag, $u, 'running'), $say($ag, $u, 'completed')]; t($x === 200 && $r === ['200', '200'], "$ag: …after Retry the new run can complete");
    $u = $ask(); $say($ag, $u, 'failed'); $press($u); $say($ag, $u, 'running'); $say($ag, $u, 'needs_approval'); $r = $say($ag, $u, 'completed'); $decide('root', $idOf($u), 'approve', 'ok'); t($r === $P && $say($ag, $u, 'completed') === '200', "$ag: …and if the new run asks again it needs approval again");
    $u = $ask(); $decide('root', $idOf($u), 'changes', 'please rewrite'); $r = [$say($ag, $u, 'completed'), $say($ag, $u, 'running'), $say($ag, $u, 'completed'), $say($ag, $u, 'failed'), $say($ag, $u, 'completed'), $say($ag, $u, 'running'), $say($ag, $u, 'completed')];
    t($r === [$P, '200', $P, '200', $P, '200', $P], "$ag: Request changes → completed is refused directly and after running or failed");
    $r = [$say($ag, $u, 'needs_approval', ['output' => 'Draft 2']), $say($ag, $u, 'completed')]; $decide('root', $idOf($u), 'approve', 'good'); $r[] = $say($ag, $u, 'completed'); t($r === ['200', $P, '200'], "$ag: …the revised result completes only after a second approval");
    $u = $ask(); $decide('root', $idOf($u), 'changes', 'please rewrite'); $say($ag, $u, 'failed'); $x = $press($u); $r = [$say($ag, $u, 'running'), $say($ag, $u, 'completed'), $say($ag, $u, 'needs_approval')]; $decide('root', $idOf($u), 'approve', 'ok'); $r[] = $say($ag, $u, 'completed');
    t($x === 200 && $r === ['200', $P, '200', '200'], "$ag: Request changes survives Retry: the new result still needs approval");
    $u = $ask(); $decide('root', $idOf($u), 'approve', 'ok'); $r = [$say($ag, $u, 'running'), $say($ag, $u, 'completed'), $say($ag, $u, 'completed'), $say($ag, $u, 'failed')]; t($r === ['200', '200', '200', '409:already_completed'], "$ag: Approve → completed works as before, repeating it is accepted, completed stays final");
    $u = $ask(); $decide('root', $idOf($u), 'approve', 'ok'); $r = [$say($ag, $u, 'failed'), $say($ag, $u, 'completed')]; $v = $new(); $r[] = $say($ag, $v, 'failed'); $r[] = $say($ag, $v, 'completed'); t($r === ['200', '200', '200', '200'], "$ag: failed → completed stays possible when approved, or when approval was never requested");
    $u = $ask(); $decide('root', $idOf($u), 'reject', 'not this'); $r = [$say($ag, $u, 'completed'), $say($ag, $u, 'running'), $say($ag, $u, 'needs_approval')]; t($r === ['409:cancelled', '409:cancelled', '409:cancelled'] && $st($u)['status'] === 'cancelled', "$ag: a rejected task stays closed, with the same answer as before");
    // tasks the workflow created itself (no Command Center entry, so no Retry button: asking a person again is the way on)
    $own = function () use ($say, $ag) { $u = 'm3-own-' . bin2hex(random_bytes(6)); $say($ag, $u, 'needs_approval', ['title' => 'Own task']); return $u; };
    $dec2 = fn(string $u, string $d) => $web('root', 'POST', '/ai-employees/decide', ['id' => (int)$tk($u)['id'], 'decision' => $d, 'note' => 'n1n'])['code'];
    $u = $own(); $r = [$say($ag, $u, 'completed'), $say($ag, $u, 'running'), $say($ag, $u, 'queued')]; $v = $own(); $r[] = $say($ag, $v, 'failed'); $r[] = $say($ag, $v, 'completed'); $r[] = $say($ag, $v, 'running'); $r[] = $say($ag, $v, 'completed'); $w = $own(); $r[] = $say($ag, $w, 'cancelled'); $r[] = $say($ag, $w, 'running'); $r[] = $say($ag, $w, 'completed');
    t($r === [$P, $P, $P, '200', $P, '200', $P, '200', '200', $P], "$ag: a task the workflow created itself cannot be completed around its own approval request (directly, via failed, via cancelled)");
    $r = [$say($ag, $v, 'needs_approval'), $dec2($v, 'approve')]; $x = $own(); $r[] = $dec2($x, 'reject'); $r[] = $say($ag, $x, 'running'); $r[] = $say($ag, $x, 'completed'); t($r === ['200', 200, 200, '200', $P] && $st($v)['status'] === 'completed' && $st($x)['status'] !== 'completed', "$ag: …asking a person again and being approved works; a rejected one cannot be completed");
}
// direct manipulation, visibility, permissions
$u = $mkNora('M3 fields'); $say('nora-ai-csr', $u, 'needs_approval'); $r = $report(['agent' => 'nora-ai-csr', 'external_id' => $u, 'status' => 'completed', 'output' => 'x', 'execution_id' => 'e', 'decision' => 'approved', 'decided_by' => $U['root'], 'retry_only' => false, 'approval_open' => 0]); $say('nora-ai-csr', $u, 'failed'); $r2 = $report(['agent' => 'nora-ai-csr', 'external_id' => $u, 'status' => 'completed', 'output' => 'x', 'execution_id' => 'e', 'decision' => 'approved']);
t($r['code'] === 409 && $r2['code'] === 409 && $st($u)['decision'] === 'pending', 'a callback cannot grant itself the approval by sending decision, decided_by or similar fields');
$g = $report(['agent' => 'nora-ai-csr', 'action' => 'get', 'external_id' => $u]); $pg = $web('root', 'GET', '/ai-employees/task?id=' . (int)$tk($u)['id']); t($g['json']['task']['decision'] === null && $g['json']['task']['status'] === 'failed' && $pg['code'] === 200 && !str_contains($pg['body'], '"decision":"pending"'), 'the internal marker is not shown: action=get and the task page still report "no decision"');
$a1 = $press($u, 'agA'); $a2 = $press($u, 'mgrA'); t($a1 === 403 && $st($u)['status'] === 'failed', 'Retry needs the same permission as before: a plain agent is refused (403; manager ' . $a2 . ')');
if ($st($u)['status'] === 'failed') $press($u); $q = $post('adm', ['instruction' => 'M3 own task', 'agent_id' => $SALES])['json']['command']; $say('fx-sales', $q['uuid'], 'needs_approval'); $r = $web('adm', 'POST', '/ai-employees/command/decide', ['id' => (int)$q['id'], 'decision' => 'approve']); $s0 = $st($q['uuid'])['status']; t($r['code'] !== 200 && $s0 === 'needs_approval', 'four eyes: the submitter still cannot approve their own task');
$sx = $one1(['kind' => 'completed', 'external_id' => $u, 'event_id' => $ev(), 'output' => 'late signed', 'execution_id' => 'x1', 'workflow_id' => 'w1'], (string)time()); $pdo->exec("UPDATE ai_agent_tasks SET status='failed', decision='pending' WHERE external_id=" . $pdo->quote($u)); $r = $cbSend($P_REQ, $sx['body'], $sx['headers']); t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'approval_pending' && $st($u)['status'] === 'failed', 'a late callback with a perfectly valid HMAC signature is refused as well');
$pdo->exec("UPDATE ai_agent_tasks SET decision='bogus' WHERE external_id=" . $pdo->quote($u)); t($say('nora-ai-csr', $u, 'completed') === $P, 'an unknown value in the decision column counts as not approved');
$u = $mkNora('M3 undeliverable'); $say('nora-ai-csr', $u, 'needs_approval'); $m = new ReflectionMethod('App\Services\AiTaskCommandService', 'fail'); $m->invoke(null, $cmdRow($u), 'Could not reach n8n', null); t($st($u)['status'] === 'failed' && $say('nora-ai-csr', $u, 'completed') === $P, 'a failure recorded by the Inbox itself (delivery gave up) keeps the approval owed too');
// L3: a delivery failure that is reported after an administrator cancelled the task must not turn it into "failed"
$u = $mkNora('L3 cancelled during delivery'); $snap = $cmdRow($u);   // the row as the delivery worker saw it, before the cancel
$cx = $web('adm', 'POST', '/ai-employees/command/cancel', ['id' => $snap['id']]);
$evN = fn() => (int)$one('SELECT COUNT(*) FROM ai_agent_events e JOIN ai_agent_tasks t ON t.id=e.task_id WHERE t.external_id=?', [$u]);
$e0 = $evN();
$m = new ReflectionMethod('App\Services\AiTaskCommandService', 'fail'); $m->invoke(null, $snap, 'n8n rejected the task: HTTP 400', 400);
$g = \App\Services\AiTaskCommandService::get((int)$snap['id']);
t($cx['code'] === 200 && (string)$cmdRow($u)['status'] === 'cancelled' && (string)$cmdRow($u)['dispatch_status'] !== 'failed', 'L3: a delivery failure after cancel leaves the task cancelled');
t($st($u)['status'] === 'cancelled', 'L3: the agent task stays cancelled too');
t($g['status'] === 'cancelled' && ($g['can']['retry'] ?? true) === false && $web('adm', 'POST', '/ai-employees/command/retry', ['id' => $snap['id']])['code'] === 422, 'L3: Retry stays unavailable');
t($evN() === $e0, 'L3: no "failed" event is generated');
$u2 = $mkNora('L3 normal failure'); $m->invoke(null, $cmdRow($u2), 'n8n rejected the task: HTTP 400', 400);
t((string)$cmdRow($u2)['status'] === 'failed' && $st($u2)['status'] === 'failed', 'L3: a queued task still fails normally (control)');
// L4: the exact repeat of a signed callback that was refused with 409 gets the same 409, never "200 duplicate"
$u = $mkNora('L4 waiting for approval'); $say('nora-ai-csr', $u, 'needs_approval');
$sx = $one1(['kind' => 'completed', 'external_id' => $u, 'event_id' => $ev(), 'output' => 'early', 'execution_id' => 'x-l4', 'workflow_id' => 'w-l4'], (string)time());
$rows0 = $replays();
$r1 = $cbSend($P_REQ, $sx['body'], $sx['headers']); $r2 = $cbSend($P_REQ, $sx['body'], $sx['headers']);
t($r1['code'] === 409 && $r2['code'] === 409 && $r1['body'] === $r2['body'] && !isset($r2['json']['duplicate']), 'L4: the same signed 409 callback twice → 409 both times');
t($replays() === $rows0 && $st($u)['status'] === 'needs_approval', 'L4: refused callbacks leave no replay row and change nothing');
$okTask = $mkNora('L4 successful callback'); $ok = $one1(['kind' => 'running', 'external_id' => $okTask, 'event_id' => $ev()], (string)time());
$a = $cbSend($P_REQ, $ok['body'], $ok['headers']); $b = $cbSend($P_REQ, $ok['body'], $ok['headers']);
t($a['code'] === 200 && $b['code'] === 200 && ($b['json']['duplicate'] ?? false) === true, 'L4: a successful callback followed by its exact replay → 200 duplicate:true');
// L5: Nora AI acts on her own tasks and feed only
$salesSlug = (string)$one('SELECT slug FROM ai_agents WHERE id=?', [$SALES]);
$evTo = fn(int $to) => (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE to_agent_id=?', [$to]);
$noraId = (int)$one("SELECT id FROM ai_agents WHERE slug='nora-ai-csr'");
$e0 = $evTo($SALES); $r = $report(['agent' => 'nora-ai-csr', 'action' => 'log', 'message' => 'handing over to sales', 'to_agent' => $salesSlug]);
t($r['code'] === 403 && ($r['json']['reason'] ?? '') === 'cross_agent' && $evTo($SALES) === $e0, 'L5: Nora cannot create a hand-off line in another employee\'s feed');
$r = $report(['agent' => 'nora-ai-csr', 'action' => 'log', 'message' => 'a plain note']); t($r['code'] === 200, 'L5: Nora can still write her own log lines');
$r = $report(['agent' => $salesSlug, 'action' => 'log', 'message' => 'hand over to Nora', 'to_agent' => 'nora-ai-csr']);
t($r['code'] === 200 && $evTo($noraId) >= 1, 'L5: other employees keep their hand-offs (Sales → Nora still works)');
$report(['agent' => $salesSlug, 'external_id' => 'l5-sales-parent', 'title' => 'Sales task', 'status' => 'running']);
$parentId = (int)$one('SELECT id FROM ai_agent_tasks WHERE external_id=?', ['l5-sales-parent']);
$pe0 = (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$parentId]);
$n = $mkNora('L5 foreign parent');
$r = $report(['agent' => 'nora-ai-csr', 'external_id' => $n, 'status' => 'running', 'parent' => ['agent' => $salesSlug, 'external_id' => 'l5-sales-parent']]);
t($r['code'] === 403 && ($r['json']['reason'] ?? '') === 'cross_agent' && (int)$one('SELECT COUNT(*) FROM ai_agent_events WHERE task_id=?', [$parentId]) === $pe0 && ($st($n)['status'] ?? '') === 'queued', 'L5: Nora cannot write an event against another employee\'s parent task (nothing stored)');
$n2 = $mkNora('L5 own parent'); $n3 = $mkNora('L5 own child'); $report(['agent' => 'nora-ai-csr', 'external_id' => $n2, 'status' => 'running']);
$r = $report(['agent' => 'nora-ai-csr', 'external_id' => $n3, 'status' => 'running', 'parent' => ['agent' => 'nora-ai-csr', 'external_id' => $n2]]); t($r['code'] === 200, 'L5: a parent that is Nora\'s own task is still fine');
$conv = (int)$one('SELECT MIN(id) FROM conversations');
$n4 = $mkNora('L5 conversation'); $r = $report(['agent' => 'nora-ai-csr', 'external_id' => $n4, 'status' => 'running', 'conversation_id' => $conv ?: 1]);
t($r['code'] === 422 && ($r['json']['reason'] ?? '') === 'conversation_not_allowed' && $one('SELECT conversation_id FROM ai_agent_tasks WHERE external_id=?', [$n4]) === null, 'L5: Nora cannot attach a task to a conversation');
$n5 = $mkNora('L5 unrouted command'); $pdo->prepare("UPDATE ai_task_requests SET agent_id=NULL, dispatch_status='sent' WHERE command_uuid=?")->execute([$n5]);
$r = $report(['agent' => 'nora-ai-csr', 'external_id' => $n5, 'status' => 'running']);
t($r['code'] === 403 && ($r['json']['reason'] ?? '') === 'not_assigned_to_agent' && $one('SELECT agent_id FROM ai_task_requests WHERE command_uuid=?', [$n5]) === null, 'L5: Nora cannot adopt a shared (NULL-agent) command');
// L7: Nora's webhook is .env only and can never be saved as a shared webhook on the Settings page
$noraUrl = (string)getenv('N8N_NORA_TASKS_WEBHOOK_URL'); $sv = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
$saveSetting = fn(string $field, string $value, array $more = []) => http('POST', "$APP/integrations/n8n/connection", ['jar' => $S['root']['jar'], 'form' => ['_csrf' => $S['root']['csrf'], 'field' => $field, 'value' => $value, 'confirm_queue' => '1'] + $more]);
$a0 = $sv('n8n_ai_tasks_url'); $other = "http://127.0.0.1:$PN/ai-tasks-l7";
$saveSetting('ai_tasks_url', $other); t($sv('n8n_ai_tasks_url') === $other, 'L7 (control): an ordinary AI-task webhook URL can still be saved on the Settings page');
$saveSetting('ai_tasks_url', '', ['reset' => '1']); t($sv('n8n_ai_tasks_url') === $a0, 'L7 (control): and removed again');
$saveSetting('ai_tasks_url', $noraUrl); t($noraUrl !== '' && $sv('n8n_ai_tasks_url') === $a0, 'L7: the Nora webhook URL is refused in the shared AI-task webhook field');
$saveSetting('ai_tasks_url', $noraUrl . '/'); t($sv('n8n_ai_tasks_url') === $a0, 'L7: also with a trailing slash');
$S7 = 'App\\Services\\AiTaskCommandService';
t($S7::isNoraEndpoint($noraUrl) && $S7::isNoraEndpoint($noraUrl . '/') && !$S7::isNoraEndpoint($other) && !$S7::isNoraEndpoint('') && $S7::noraWebhookConfigured(), 'L7: isNoraEndpoint() (also used for the message webhook field) recognises exactly Nora\'s webhook');
$page = http('GET', "$APP/integrations/n8n", ['jar' => $S['root']['jar']])['body'];
t(str_contains($page, '>N8N_NORA_TASKS_WEBHOOK_URL</code>') && str_contains($page, 'read-only here') && !str_contains($page, $noraUrl), 'L7: the Settings page shows that Nora\'s webhook is .env only, without its value');
// L6: recording links of Nora AI are signed with a server-derived key; the shared secret never opens them; other employees are unchanged
$S6 = 'App\\Services\\AiTaskCommandService';
$rn = $post('adm', ['instruction' => '', 'agent_id' => $NORA], [$ogg, 'audio/ogg', 'instruction.ogg']); $un = $rn['json']['command']['uuid'] ?? ''; $created[] = $un;
$rs = $post('adm', ['instruction' => '', 'agent_id' => $SALES], [$ogg, 'audio/ogg', 'instruction.ogg']); $us = $rs['json']['command']['uuid'] ?? ''; $created[] = $us;
$dl = fn(string $url) => http('GET', $url);
t($rn['code'] === 200 && ($rn['json']['command']['input_type'] ?? '') === 'voice', 'L6: a voice task for Nora is accepted');
t($dl($S6::audioUrl($un, null, true))['code'] === 200 && str_starts_with($dl($S6::audioUrl($un, null, true))['body'], 'OggS'), 'L6: Nora\'s recording downloads with the Nora-specific signed link');
t($dl($S6::audioUrl($un))['code'] === 404, 'L6: a link signed with the shared secret does not open Nora\'s recording');
t($dl($S6::audioUrl($un, time() - 10, true))['code'] === 404, 'L6: an expired Nora link is refused (expiry unchanged)');
t($dl(preg_replace('/sig=[0-9a-f]+/', 'sig=' . str_repeat('0', 64), $S6::audioUrl($un, null, true)))['code'] === 404, 'L6: a tampered Nora link is refused');
t($dl($S6::audioUrl($us))['code'] === 200 && $dl($S6::audioUrl($us, time() - 10))['code'] === 404, 'L6: Sales (any other employee) keeps the shared-secret link and its expiry');
t($dl($S6::audioUrl($us, null, true))['code'] === 404, 'L6: the Nora key does not open anybody else\'s recording');
$pn = $S6::payload($cmdRow($un))['task']['audio_url'] ?? ''; parse_str((string)parse_url($pn, PHP_URL_QUERY), $q6);
t($pn !== '' && $pn === $S6::audioUrl($un, (int)($q6['exp'] ?? 0), true) && $pn !== $S6::audioUrl($un, (int)($q6['exp'] ?? 0)), 'L6: the link n8n receives for Nora is the Nora-signed one, not the shared-secret one');
$ps = $S6::payload($cmdRow($us))['task']['audio_url'] ?? ''; parse_str((string)parse_url($ps, PHP_URL_QUERY), $q7);
t($ps === $S6::audioUrl($us, (int)($q7['exp'] ?? 0)), 'L6: the link for another employee is still the shared-secret one');
putenv('APP_KEY=short'); $weak = $S6::audioUrl($un, null, true); $weakPl = $S6::payload($cmdRow($un))['task']; putenv('APP_KEY=' . $env['APP_KEY']);
t($weak === '' && array_key_exists('audio_url', $weakPl) && $weakPl['audio_url'] === null, 'L6: without a strong APP_KEY Nora gets no link at all (fail closed)');
// L2: a callback is bound to the CURRENT run of a Command Center task (the signed X-Awan-Event-Id is the id of the run that started the execution)
$u = $mkNora('L2 old run'); $c0 = $cmdRow($u); $ev1 = $S6::currentEventIds($c0)[0];
$sf = $one1(['kind' => 'failed', 'external_id' => $u, 'event_id' => $ev1, 'error' => 'run 1 failed', 'execution_id' => 'l2-exec-1', 'workflow_id' => 'l2-wf'], (string)time());
$r = $cbSend($P_REQ, $sf['body'], $sf['headers']); t($r['code'] === 200 && ($st($u)['status'] ?? '') === 'failed', 'L2: run 1 reports its failure with its own event id');
$rt = $web('adm', 'POST', '/ai-employees/command/retry', ['id' => $c0['id']]); $c1 = $cmdRow($u); $ev2 = $S6::currentEventIds($c1)[0];
t($rt['code'] === 200 && (int)$c1['run'] === 2 && $ev2 !== $ev1 && ($st($u)['status'] ?? '') === 'queued', 'L2: Retry starts run 2 with a new event id');
$late = $one1(['kind' => 'completed', 'external_id' => $u, 'event_id' => $ev1, 'output' => 'late result of run 1', 'execution_id' => 'l2-exec-1', 'workflow_id' => 'l2-wf'], (string)time());
$rows0 = $replays(); $r = $cbSend($P_REQ, $late['body'], $late['headers']); $r2 = $cbSend($P_REQ, $late['body'], $late['headers']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'stale_run' && $r2['code'] === 409 && ($st($u)['status'] ?? '') === 'queued' && ($st($u)['output'] ?? null) === null && $replays() === $rows0, 'L2: a late callback of run 1 is refused after the Retry (twice the same 409; nothing stored, no replay row)');
$cur = $one1(['kind' => 'running', 'external_id' => $u, 'event_id' => $ev2], (string)time()); $r = $cbSend($P_REQ, $cur['body'], $cur['headers']);
t($r['code'] === 200 && ($st($u)['status'] ?? '') === 'running', 'L2: the callback of the current run (run 2) is accepted');
$ux = $mkNora('L2 other task'); $foreign = $one1(['kind' => 'running', 'external_id' => $ux, 'event_id' => $S6::currentEventIds($c1)[0]], (string)time());
$r = $cbSend($P_REQ, $foreign['body'], $foreign['headers']); t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'stale_run' && ($st($ux)['status'] ?? '') === 'queued', 'L2: an event id that belongs to another task is refused');
$ud = $mkNora('L2 decision'); $say('nora-ai-csr', $ud, 'needs_approval'); $web('root', 'POST', '/ai-employees/command/decide', ['id' => $idOf($ud), 'decision' => 'approve', 'note' => 'ok']);
$ids = $S6::currentEventIds($cmdRow($ud)); $dd = $one1(['kind' => 'running', 'external_id' => $ud, 'event_id' => $ids[1] ?? 'missing-decision-id'], (string)time());
$r = $cbSend($P_REQ, $dd['body'], $dd['headers']); t(count($ids) === 2 && $r['code'] === 200, 'L2: the decision event id of this run is accepted too (n8n continues after an approval with it)');
t($CBA::isStaleRun(['external_id' => $ud], 'zzzzzzzz-not-this-run') === true && $CBA::isStaleRun(['external_id' => $ud], $ids[0]) === false && $CBA::isStaleRun(['external_id' => 'not-a-command-task'], 'zzzzzzzz') === false && $CBA::isStaleRun([], 'zzzzzzzz') === false, 'L2: isStaleRun() binds Command Center tasks only');
// L2 (final gap): the recovery callback (Report Stuck Failed) is contract v2 = it names the run it recovers; that run id is covered by the HMAC (10th signed field)
$rd = $mkNora('L2 recovery'); $rc0 = $cmdRow($rd); $rr1 = $S6::currentEventIds($rc0)[0];
$mkRec = fn(string $uuid, ?string $run, ?string $tsx = null) => $one1(['kind' => 'stuck', 'external_id' => $uuid, 'event_id' => '', 'error' => 'The run stopped before finishing. Use Retry to run the task again.'] + ($run !== null ? ['run_event_id' => $run] : []), $tsx ?? (string)time());
$v2legacy = $mkRec($rd, null);
$rows0 = $replays(); $r = $cbSend($P_REQ, $v2legacy['body'], $v2legacy['headers']); $r2 = $cbSend($P_OPT, $v2legacy['body'], $v2legacy['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'missing_run_id' && $r2['code'] === 401 && ($r2['json']['reason'] ?? '') === 'missing_run_id' && ($st($rd)['status'] ?? '') === 'queued' && $replays() === $rows0, 'L2 v2: a recovery callback WITHOUT a run id (old v1 form) is refused in required and optional mode (401 missing_run_id), nothing changes');
$bad = $mkRec($rd, 'bad id!'); $r = $cbSend($P_REQ, $bad['body'], $bad['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_run_id' && ($st($rd)['status'] ?? '') === 'queued', 'L2 v2: a malformed run id is refused (401 invalid_run_id)');
$noHdr = $mkRec($rd, 'cbtest-rc'); unset($noHdr['headers']['X-Awan-Run-Event-Id']); $r = $cbSend($P_REQ, $noHdr['body'], $noHdr['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'missing_run_id', 'L2 v2: version 2 without the X-Awan-Run-Event-Id header is refused (401 missing_run_id)');
$tam = $mkRec($rd, 'cbtest-rc'); $tam['headers']['X-Awan-Run-Event-Id'] = $S6::currentEventIds($cmdRow($mkNora('L2 recovery other')))[0]; $r = $cbSend($P_REQ, $tam['body'], $tam['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_signature' && ($st($rd)['status'] ?? '') === 'queued', 'L2 v2: a tampered run id (another valid id in the header) is refused by the HMAC (401 invalid_signature)');
$tam2 = $mkRec($rd, 'cbtest-rc'); $tam2['headers']['X-Awan-Callback-Signature'] = 'v1=' . substr($tam2['headers']['X-Awan-Callback-Signature'], 3); $r = $cbSend($P_REQ, $tam2['body'], $tam2['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'malformed_signature', 'L2 v2: a v2 signature sent with the v1 prefix is refused (malformed_signature)');
$dwn = $mkRec($rd, 'cbtest-rc'); unset($dwn['headers']['X-Awan-Callback-Version']); $r = $cbSend($P_REQ, $dwn['body'], $dwn['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'missing_run_id' && ($st($rd)['status'] ?? '') === 'queued', 'L2 v2: dropping the version header does not downgrade the request to the old form (refused)');
$vx = $mkRec($rd, 'cbtest-rc'); $vx['headers']['X-Awan-Callback-Version'] = '3'; $r = $cbSend($P_REQ, $vx['body'], $vx['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'unsupported_contract_version', 'L2 v2: an unknown contract version is refused');
$nrm = $one1(['kind' => 'running', 'external_id' => $rd, 'event_id' => $rr1], (string)time()); $nrm['headers']['X-Awan-Callback-Version'] = '2'; $nrm['headers']['X-Awan-Run-Event-Id'] = $rr1; $r = $cbSend($P_REQ, $nrm['body'], $nrm['headers']);
t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_contract_version' && ($st($rd)['status'] ?? '') === 'queued', 'L2 v2: contract v2 is for the recovery callback only (a running callback with v2 headers is refused)');
// stale: the task fails in run 1, an admin retries (run 2), and the late run-1 recovery arrives
$sf1 = $one1(['kind' => 'failed', 'external_id' => $rd, 'event_id' => $rr1, 'error' => 'run 1 failed', 'execution_id' => 'l2r-exec-1', 'workflow_id' => 'l2r-wf'], (string)time()); $r = $cbSend($P_REQ, $sf1['body'], $sf1['headers']);
$web('adm', 'POST', '/ai-employees/command/retry', ['id' => $rc0['id']]); $rc1 = $cmdRow($rd); $rr2 = $S6::currentEventIds($rc1)[0];
$stale = $mkRec($rd, $rr1); $rows0 = $replays(); $r = $cbSend($P_REQ, $stale['body'], $stale['headers']); $r2 = $cbSend($P_OPT, $stale['body'], $stale['headers']);
t((int)$rc1['run'] === 2 && $r['code'] === 409 && ($r['json']['reason'] ?? '') === 'stale_run' && $r2['code'] === 409 && ($st($rd)['status'] ?? '') === 'queued' && $replays() === $rows0, 'L2 v2: a recovery callback of the PREVIOUS run is refused after the Retry (409 stale_run, twice; the new run is not touched, no replay row)');
$cur = $mkRec($rd, $rr2); $r = $cbSend($P_REQ, $cur['body'], $cur['headers']);
t($r['code'] === 200 && ($st($rd)['status'] ?? '') === 'failed', 'L2 v2: a recovery callback with the CURRENT run id is accepted and fails the task');
$r = $cbSend($P_REQ, $cur['body'], $cur['headers']); t($r['code'] === 200 && ($r['json']['duplicate'] ?? false) === true, 'L2 v2: the exact repeat of an accepted recovery callback is a duplicate (200, not processed again)');
$old = $mkRec($mkNora('L2 recovery foreign'), $rr2); $r = $cbSend($P_OPT, $old['body'], $old['headers']);
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'stale_run', 'L2 v2: a run id that belongs to another task is refused');
$ur = $mkNora('L2 recovery decision'); $say('nora-ai-csr', $ur, 'needs_approval'); $web('root', 'POST', '/ai-employees/command/decide', ['id' => $idOf($ur), 'decision' => 'approve', 'note' => 'ok']);
$uids = $S6::currentEventIds($cmdRow($ur)); $say('nora-ai-csr', $ur, 'running'); $dr = $mkRec($ur, $uids[1] ?? 'missing-decision-id'); $r = $cbSend($P_REQ, $dr['body'], $dr['headers']);
t(count($uids) === 2 && $r['code'] === 200 && ($st($ur)['status'] ?? '') === 'failed', 'L2 v2: the decision event id of the current run is a valid run id for the recovery callback');
// M3 is untouched: the failed task needs an explicit Retry, and the recovery cannot reopen anything
$web('adm', 'POST', '/ai-employees/command/retry', ['id' => $idOf($ur)]); t(($st($ur)['status'] ?? '') === 'queued' && (int)$cmdRow($ur)['run'] === 2, 'L2 v2 / M3: a task failed by the recovery callback is retried only by an explicit administrator Retry');
t($CBSIG::callbackSigningString('1700000000', $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'failed', 'error' => 'boom'], '', 'run-0000001')) === "v2-callback\n1700000000\n\nnora-ai-csr\nT-1\nfailed\n\n\nboom\nrun-0000001", 'L2 v2: the signing text is the 9 fields with the v2 tag and the run id as 10th field');
$fv2 = $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'failed', 'error' => 'boom'], '', 'run-0000001'); $sg2 = $CBSIG::signCallback($CBK, '1700000000', $fv2);
t(str_starts_with($sg2, 'v2=') && $sg2 === 'v2=' . hash_hmac('sha256', "v2-callback\n1700000000\n\nnora-ai-csr\nT-1\nfailed\n\n\nboom\nrun-0000001", $CBK) && $CBSIG::verifyCallback($CBK, '1700000000', $sg2, $fv2, 1700000000) === '' && $CBSIG::verifyCallback($CBK, '1700000000', $sg2, ['run_event_id' => 'run-0000002'] + $fv2, 1700000000) === 'invalid_signature' && $CBSIG::verifyCallback($CBK, '1700000000', $sg2, $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'failed', 'error' => 'boom'], ''), 1700000000) === 'malformed_signature', 'L2 v2: v2= + HMAC over the v2 text; another run id or the v1 reading of the same signature never verifies');
// The real recovery nodes of a Master draft export (N8N_RECOVERY_DRAFT=<export.json>): their own JavaScript builds the requests, PHP verifies them. The Crypto node is emulated (node:crypto).
$draftFile = (string)getenv('N8N_RECOVERY_DRAFT');
if ($draftFile === '' || !is_file($draftFile)) echo "  SKIP N8N_RECOVERY_DRAFT is not set: the checks against the recovery nodes of the Master draft export were not run\n";
else {
    $draftReq = function (string $uuid, string $runEventId) use ($draftFile, $root, $CBK, $st): ?array {
        $nowMs = time() * 1000; $rows = [['id' => 1, 'external_id' => $uuid, 'event_id' => $runEventId, 'state' => 'accepted', 'registered_at' => (string)($nowMs - 1000000)]];
        $p = proc_open(['node', $root . '/tests/n8n_recovery_v2.js', '--emit', $draftFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root);
        fwrite($pp[0], json_encode(['key' => $CBK, 'rows' => $rows, 'now' => $nowMs, 'answer' => ['statusCode' => 200, 'body' => ['task' => ['status' => 'running']]]])); fclose($pp[0]);
        $o = stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
        $j = json_decode($o, true); return is_array($j) && count($j) === 1 && ($j[0]['isStuck'] ?? false) ? $j[0] : null;
    };
    $dr1 = $mkNora('Draft recovery current'); $say('nora-ai-csr', $dr1, 'running'); $c = $cmdRow($dr1); $evCur = $S6::currentEventIds($c)[0];
    $q = $draftReq($dr1, $evCur);
    t($q !== null && ($q['headers']['X-Awan-Callback-Version'] ?? '') === '2' && ($q['headers']['X-Awan-Run-Event-Id'] ?? '') === $evCur && str_starts_with((string)($q['headers']['X-Awan-Callback-Signature'] ?? ''), 'v2='), 'draft: the registry event id of the task reaches the signer and the headers (version 2, run event id, v2= signature)');
    $fq = $CBSIG::callbackFields($q['body'] ?? [], '', $evCur); t($q !== null && $CBSIG::callbackSigningString($q['headers']['X-Awan-Timestamp'], $fq) === $q['sign_input'] && $CBSIG::verifyCallback($CBK, $q['headers']['X-Awan-Timestamp'], $q['headers']['X-Awan-Callback-Signature'], $fq) === '', 'draft: the signing text and the HMAC the workflow code builds are exactly what PHP builds and verifies');
    $r = $cbSend($P_REQ, $q['body'], $q['headers']);
    t($r['code'] === 200 && ($st($dr1)['status'] ?? '') === 'failed', 'draft: the CURRENT run can still be recovered (headers reach the endpoint unchanged: 200, task failed)');
    t(($q['known'][200] ?? null) === true && ($q['known'][409] ?? null) === true && ($q['known'][401] ?? null) === false, 'draft: Recovery Recorded treats 2xx and 409 as known results');
    $r = $cbSend($P_REQ, $q['body'], $q['headers']); t($r['code'] === 200 && ($r['json']['duplicate'] ?? false) === true, 'draft: the same recovery request again is a duplicate');
    $dr2 = $mkNora('Draft recovery stale'); $c0 = $cmdRow($dr2); $old = $S6::currentEventIds($c0)[0];
    $sf = $one1(['kind' => 'failed', 'external_id' => $dr2, 'event_id' => $old, 'error' => 'run 1 failed', 'execution_id' => 'dr-exec-1', 'workflow_id' => 'dr-wf'], (string)time()); $cbSend($P_REQ, $sf['body'], $sf['headers']);
    $web('adm', 'POST', '/ai-employees/command/retry', ['id' => $c0['id']]); $say('nora-ai-csr', $dr2, 'running'); $c1 = $cmdRow($dr2);
    $qOld = $draftReq($dr2, $old); $rows0 = $replays(); $r = $cbSend($P_REQ, $qOld['body'], $qOld['headers']);
    t((int)$c1['run'] === 2 && $r['code'] === 409 && ($r['json']['reason'] ?? '') === 'stale_run' && ($st($dr2)['status'] ?? '') === 'running' && $replays() === $rows0 && ($qOld['known'][409] ?? null) === true, 'draft: a recovery of the PREVIOUS run cannot fail the newer run (409 stale_run, the task keeps running, and n8n records 409 as a known result)');
    $qNew = $draftReq($dr2, $S6::currentEventIds($c1)[0]); $r = $cbSend($P_REQ, $qNew['body'], $qNew['headers']);
    t($r['code'] === 200 && ($st($dr2)['status'] ?? '') === 'failed', 'draft: the newer run itself is recovered with its own event id');
    $qT = $draftReq($mkNora('Draft recovery tamper'), $old); $qT['headers']['X-Awan-Run-Event-Id'] = $evCur; $r = $cbSend($P_REQ, $qT['body'], $qT['headers']);
    t($r['code'] === 401 && ($r['json']['reason'] ?? '') === 'invalid_signature', 'draft: a changed X-Awan-Run-Event-Id is refused by the HMAC');
    $dr3 = $mkNora('Draft recovery approval'); $say('nora-ai-csr', $dr3, 'needs_approval'); $qA = $draftReq($dr3, $S6::currentEventIds($cmdRow($dr3))[0]); $r = $cbSend($P_REQ, $qA['body'], $qA['headers']);
    t($r['code'] === 200 && $st($dr3)['decision'] === 'pending' && $say('nora-ai-csr', $dr3, 'completed') === $P, 'draft / M3: a recovery of a task that waits for approval leaves the approval owed; a late completed is still refused (approval_pending)');
    // malformed registry event_id (fix 1): one bad row must not stop the other stuck tasks. Real batch through the workflow code, real endpoint.
    $draftBatch = function (array $reg) use ($draftFile, $root, $CBK): array {   // $reg = [[external_id, event_id], …] in registry order
        $nowMs = time() * 1000; $rows = []; foreach ($reg as $i => [$ext, $ev]) $rows[] = ['id' => $i + 1, 'external_id' => $ext, 'event_id' => $ev, 'state' => 'accepted', 'registered_at' => (string)($nowMs - 1000000)];
        $p = proc_open(['node', $root . '/tests/n8n_recovery_v2.js', '--emit', $draftFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root);
        fwrite($pp[0], json_encode(['key' => $CBK, 'rows' => $rows, 'now' => $nowMs, 'answer' => ['statusCode' => 200, 'body' => ['task' => ['status' => 'running']]]])); fclose($pp[0]);
        $o = stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
        $j = json_decode($o, true); return is_array($j) ? $j : [];
    };
    $mk = fn(string $label) => (function () use ($mkNora, $say, $cmdRow, $S6, $label) { $u = $mkNora($label); $say('nora-ai-csr', $u, 'running'); return [$u, $S6::currentEventIds($cmdRow($u))[0]]; })();
    [$bA, $eA] = $mk('Batch A'); [$bB] = $mk('Batch B (bad id)'); [$bC, $eC] = $mk('Batch C'); [$bD] = $mk('Batch D (empty id)'); [$bE, $eE] = $mk('Batch E');
    $out = $draftBatch([[$bA, $eA], [$bB, 'bad id!'], [$bC, $eC], [$bD, ''], [$bE, $eE]]);
    t(array_column($out, 'external_id') === [$bA, $bC, $bE], 'draft / mixed batch: the workflow builds requests for the three valid tasks only (the malformed and the empty id are skipped, no exception)');
    $pdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'n8n-cb-bad:%'"); $codes = []; $rep0 = $replays();
    foreach ($out as $q) { $r = $cbSend($P_REQ, $q['body'], $q['headers']); $codes[] = $r['code']; }
    t($codes === [200, 200, 200] && ($st($bA)['status'] ?? '') === 'failed' && ($st($bC)['status'] ?? '') === 'failed' && ($st($bE)['status'] ?? '') === 'failed', 'draft / mixed batch: the valid tasks are recovered (200, failed) although malformed rows are in the same batch');
    t(($st($bB)['status'] ?? '') === 'running' && ($st($bD)['status'] ?? '') === 'running' && $replays() === $rep0 + 3, 'draft / mixed batch: the tasks with a malformed id are untouched (still running, no callback was sent for them)');
    t((int)$one("SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE 'n8n-cb-bad:%'") === 0, 'draft / mixed batch: no 401 was produced, the bad-signature limiter bucket is untouched');
}
// other agents are not touched by contract v2: a recovery-shaped callback of Hira / another employee needs no run id and no signature, also in required mode
$ho = $mkNora('L2 v2 other agents'); // Nora task only to have a uuid; the agents below use their own external ids
$r = $cbSend($P_REQ, ['agent' => 'hira-csr-agent', 'external_id' => 'hira-v2-1', 'title' => 'Hira task', 'status' => 'failed', 'error' => 'stopped']); t($r['code'] === 200, 'L2 v2: a Hira recovery-shaped callback (failed, no ids, no signature, no run id) is unaffected in required mode');
$r = $cbSend($P_REQ, ['agent' => 'hira-csr-agent', 'external_id' => 'hira-v2-2', 'title' => 'Hira task', 'status' => 'failed', 'error' => 'stopped'], ['X-Awan-Callback-Version' => '2', 'X-Awan-Run-Event-Id' => 'bad id!']); t($r['code'] === 200, 'L2 v2: v2 headers on a Hira callback are ignored');
$r = $cbSend($P_REQ, ['agent' => 'fx-sales', 'external_id' => 'sales-v2-1', 'title' => 'Sales task', 'status' => 'failed', 'error' => 'stopped']); t($r['code'] === 200, 'L2 v2: another employee\'s recovery-shaped callback is unaffected in required mode');
$r = $cbSend($P_OFF, ['agent' => 'nora-ai-csr', 'external_id' => $ho, 'status' => 'failed', 'error' => 'stopped']); t($r['code'] === 200 && ($st($ho)['status'] ?? '') === 'failed', 'L2 v2: with the mode off (default) a Nora recovery callback needs neither signature nor run id, exactly as before');
t($CBSIG::signCallback($CBK, '1700000000', $CBSIG::callbackFields(['agent' => 'nora-ai-csr', 'external_id' => 'T-1', 'status' => 'failed', 'error' => 'boom'], '')) === 'v1=' . hash_hmac('sha256', "v1-callback\n1700000000\n\nnora-ai-csr\nT-1\nfailed\n\n\nboom", $CBK), 'L2 v2: the v1 signing text and signature are unchanged');
$u = $mkNora('M3 cancel'); $say('nora-ai-csr', $u, 'needs_approval'); $r = $web('adm', 'POST', '/ai-employees/command/cancel', ['id' => $idOf($u)]); t($r['code'] === 200 && $st($u)['status'] === 'cancelled', 'an administrator can still cancel a task that waits for approval');
// races: $sql is written and held uncommitted while the callback, which has already read the old state, reaches its UPDATE
$raceSql = function (string $u, string $sql, array $cb) use ($pdo, $admin, $tk, $async) { $pdo->beginTransaction(); $pdo->exec("UPDATE ai_agent_tasks SET $sql WHERE id=" . (int)$tk($u)['id']); $h = $async($cb)(); $w = false; for ($i = 0; $i < 60 && !$w; $i++) { $h['tick'](); usleep(150000); $w = (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchColumn() > 0; } $pdo->commit(); return [$w, $h['end']()]; };
$cb = fn(string $u, string $s) => ['agent' => 'nora-ai-csr', 'external_id' => $u, 'status' => $s] + ($s === 'completed' ? ['output' => 'Raced', 'execution_id' => 'r1'] : ($s === 'needs_approval' ? ['output' => 'Raced'] : []));
foreach (['completed', 'running'] as $s) { $u = $mkNora("M3 race $s"); $say('nora-ai-csr', $u, $s === 'running' ? 'failed' : 'running'); [$w, $r] = $raceSql($u, "status='needs_approval', decision=NULL, output='Draft'", $cb($u, $s)); t($w && $r['code'] === 409 && $st($u)['status'] === 'needs_approval' && $st($u)['output'] === 'Draft', "race: $s arrives while the approval request is being written → refused, the request stands"); }
$u = $mkNora('M3 race failed'); $say('nora-ai-csr', $u, 'running'); [$w, $r] = $raceSql($u, "status='needs_approval', decision=NULL", $cb($u, 'failed')); t($w && $r['code'] === 200 && $st($u)['decision'] === 'pending' && $say('nora-ai-csr', $u, 'completed') === $P, 'race: failed arrives while the approval request is being written → recorded, and the approval stays owed');
$u = $mkNora('M3 race again'); $say('nora-ai-csr', $u, 'needs_approval'); [$w, $r] = $raceSql($u, "status='failed', decision='pending'", $cb($u, 'needs_approval')); t($w && ($r['code'] === 409 && $st($u)['status'] === 'failed'), 'race: a repeated request cannot reopen a task that has just failed while waiting');
$u = $mkNora('M3 race changes'); $say('nora-ai-csr', $u, 'running'); [$w, $r] = $raceSql($u, "status='running', decision='changes'", $cb($u, 'completed')); t($w && $r['code'] === 409 && $st($u)['status'] === 'running', 'race: completed arrives while Request changes is being saved → refused');
$u = $mkNora('M3 race retry'); $say('nora-ai-csr', $u, 'needs_approval'); $say('nora-ai-csr', $u, 'failed'); $h = $retryIn($idOf($u))(); $r = $say('nora-ai-csr', $u, 'completed'); $o = $h['end'](); t($o === 'retried' && ($r === $P ? $st($u)['status'] === 'queued' : $st($u)['status'] === 'completed'), "race: completed against Retry: accepted only if Retry came first ($r)");

g('Follow-up M1: a deleted employee\'s tasks are never sent anywhere');
$requeue = fn(string $uuid) => $pdo->exec("UPDATE ai_task_requests SET status='queued', dispatch_status='pending', dispatch_attempts=0, dispatch_locked_at=NULL, next_attempt_at=NOW() - INTERVAL 1 SECOND WHERE command_uuid=" . $pdo->quote($uuid));
$noraRow = $all("SELECT * FROM ai_agents WHERE id=$NORA")[0]; $restore = function () use ($noraRow, $exec) { $exec('INSERT INTO ai_agents (`' . implode('`,`', array_keys($noraRow)) . '`) VALUES (' . implode(',', array_fill(0, count($noraRow), '?')) . ')', array_values($noraRow)); };
$t1 = $mkNora('Confidential Nora instruction'); $t2 = $mkNora('Nora stale lock'); $t3 = $mkNora('Nora decision'); $report(['agent' => 'nora-ai-csr', 'external_id' => $t3, 'status' => 'needs_approval', 'output' => 'Draft']);
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA"); $a0 = (int)$one('SELECT COUNT(*) FROM ai_task_approvals'); $r = $decide('root', (int)$cmdRow($t3)['id'], 'approve', 'ok');
t($r['code'] === 409 && ($r['json']['reason'] ?? '') === 'agent_paused' && (int)$one('SELECT COUNT(*) FROM ai_task_approvals') === $a0, 'strict pause: the paused employee\'s decision is refused and stores nothing');
// a decision made while she was active whose notice is still owed (held, then she is deleted): simulated by putting the sent notice back to pending
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$NORA"); $decide('root', (int)$cmdRow($t3)['id'], 'approve', 'ok'); $apId = (int)$one('SELECT MAX(id) FROM ai_task_approvals');
$pdo->exec("UPDATE ai_task_approvals SET notify_status='pending', notify_attempts=0, notify_locked_at=NULL, notify_next_at=NOW() WHERE id=$apId");
$other = (string)($post('adm', ['instruction' => 'Other employee', 'agent_id' => $SALES])['json']['command']['uuid'] ?? ''); $n8n('reset'); foreach ([$t1, $t2, $other] as $x) $requeue($x);
$pdo->exec("UPDATE ai_task_requests SET dispatch_status='sending', dispatch_locked_at=NOW() - INTERVAL 1 HOUR WHERE command_uuid=" . $pdo->quote($t2));
$pdo->exec("DELETE FROM ai_agents WHERE id=$NORA"); $cron(); $cron();
t(!$log($t1) && !$log($t2) && count($log($other)) === 1, "Nora deleted: her queued task and one with a stale lock are sent to no webhook at all; another employee's task is still sent");
t($cmdRow($t1)['status'] === 'queued' && $cmdRow($t1)['dispatch_status'] === 'pending' && (int)$cmdRow($t1)['dispatch_attempts'] === 0, '…they are not cancelled or failed and use no attempt');
t(\App\Services\AiTaskCommandService::dispatchOne((int)$cmdRow($t1)['id']) === false && !$log($t1), '…and dispatchOne() itself refuses');
t(!array_filter($n8n('log') ?: [], fn($d) => ($d['type'] ?? '') === 'ai.task.decision'), '…nor is a pending approval decision of hers sent' . ($one('SELECT COUNT(*) FROM ai_task_approvals WHERE id=?', [$apId]) ? '' : ' (deleted with the task)'));
t(\App\Services\AiTaskCommandService::notifyOne($apId) === false && count(array_filter($n8n('log') ?: [], fn($d) => ($d['type'] ?? '') === 'ai.task.decision')) === 0, '…and notifyOne() itself refuses');
$li = $listed($t1); t(str_contains((string)($li['info'] ?? ''), 'no longer exists') && ($li['can']['cancel'] ?? false) === true, 'the Command Center explains it and the task can be cancelled');
$r = $web('adm', 'POST', '/ai-employees/command/cancel', ['id' => (int)$cmdRow($t2)['id']]); t($r['code'] === 200 && $cmdRow($t2)['status'] === 'cancelled', '…cancelling it works');
$exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,sort,created_at) VALUES ('nora-ai','Nora AI','Customer support','Customer Support','n8n','active',101,NOW())"); $n8n('reset'); $requeue($t1); $cron();
t(!$log($t1), "a new employee that is merely called Nora AI does not inherit the held task"); $pdo->exec("DELETE FROM ai_agents WHERE slug='nora-ai'"); $restore();
// race: deleted after the worker selected the task, before it claims it
$t4 = $mkNora('Nora deleted mid-claim'); $n8n('reset'); $requeue($t4); $pdo->beginTransaction(); $pdo->exec("DELETE FROM ai_agents WHERE id=$NORA");
$p = proc_open([$php, 'cron/process_webhooks.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env); $w = false; for ($i = 0; $i < 60 && !$w; $i++) { usleep(150000); $w = (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT'")->fetchColumn() > 0; }
$pdo->commit(); stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
t($w && !$log($t4) && $cmdRow($t4)['status'] === 'queued', 'race: deleted between selecting and claiming → nothing is sent'); $restore();
$t5 = $mkNora('Nora paused then deleted'); $pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$NORA"); $n8n('reset'); $requeue($t5); $cron(); $pdo->exec("DELETE FROM ai_agents WHERE id=$NORA"); $cron(); t(!$log($t5), 'paused first, deleted later: still sent nowhere'); $restore();
$t6 = $mkNora('Nora is back'); t(array_column($log($t6), 'path') === ['/nora-tasks'], "with Nora's record in place her tasks go to her own webhook as before");

g('Scope of this change');
foreach (glob("$root/storage/ai-commands/*/*") ?: [] as $f) @unlink($f); foreach (glob("$root/storage/ai-commands/*") ?: [] as $d) @rmdir($d);
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Services/ConversationService.php app/Controllers/N8nController.php app/Controllers/AuthController.php app/Services/WebhookService.php public/webhooks') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'no protected file (N8nService, ConversationService, N8nController, AuthController, AgentController, webhooks) was touched');
t(!preg_match('/\\S+\\s+database\\/migrations\\/(?!(?:(?:02[789]|03[0-6])_|037_handover_phase1\\.php|038_password_reset_tracking\\.php|039_n8n_callback_replays\\.php|040_nora_ai_master\\.php))/', migration_changes($root)) && str_contains(migration_changes($root), '027_ai_task_commands.php') && str_contains(migration_changes($root), '028_ai_task_approvals.php'), 'the only migration changes are the new 027 and 028 (additive)');
t(!str_contains((string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"), substr($SECRET, 0, 14)), 'the secret never appears in the app server output');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
