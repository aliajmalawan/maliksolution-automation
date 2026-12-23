<?php
/**
 * Verified health reports of n8n AI employees (Hira).
 * Throw-away DB; no Meta, no n8n and no Claude is contacted (the actions are called the way n8n calls them, with the shared secret).
 *
 *   php tests/agent_health.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8317; $PM = 8316; $PN = 8318;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_health_test';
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
    'N8N_WEBHOOK_URL' => 'https://n8n.example.test/webhook/awan-inbox-csr-events', 'N8N_AI_TASKS_WEBHOOK_URL' => "http://127.0.0.1:$PN/ai-tasks", 'N8N_WEBHOOK_SECRET' => 'test-secret-' . bin2hex(random_bytes(8)), 'N8N_AI_TASKS_HMAC_KEY' => 'test-hmac-key-' . bin2hex(random_bytes(20)), 'N8N_API_URL' => '', 'N8N_API_KEY' => '', 'SETUP_KEY' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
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
echo "AI Employees · Agent health reports\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '032_')) exit("Migrations failed:\n$mig\n");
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

// ---- fixtures -------------------------------------------------------------------------------------------------------------------
use App\Services\AiAgentService as AG;
$SECRET = (string)$env['N8N_WEBHOOK_SECRET'];
$rep = fn(array $j, ?string $sig = null) => http('POST', "$APP/api/n8n/agent-task", ['json' => $j, 'headers' => ['X-Awan-Signature: ' . ($sig ?? $SECRET)]]);
$mkAgent = fn(string $slug, string $name, string $status = 'active', ?string $cb = null) => $exec("INSERT INTO ai_agents (slug,name,role,department,platform,status,callback_url,created_at) VALUES (?,?,'Customer Support Representative','Customer Support','n8n',?,?,NOW())", [$slug, $name, $status, $cb]);
$hira = $mkAgent('hira-csr-agent', 'Hira CSR Agent'); $other = $mkAgent('content-planner', 'Content Planner'); $planned = $mkAgent('future-agent', 'Future Agent', 'planned');
$conn = fn(string $slug) => AG::connection(AG::findBySlug($slug));
$good = fn(array $over = []) => array_replace_recursive(['agent' => 'hira-csr-agent', 'action' => 'health', 'agent_id' => $hira, 'execution_id' => 'exec-' . bin2hex(random_bytes(4)), 'version' => 'v1.2',
    'checks' => ['workflow_active' => true, 'whatsapp_mapped' => true, 'takeover_respected' => true, 'duplicate_guard' => true]], $over);
$lastH = fn(int $id = 0) => $all('SELECT * FROM ai_agent_health WHERE agent_id=? ORDER BY id DESC LIMIT 1', [$id ?: $hira])[0] ?? null;

g('Install and authentication');
t((int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_agent_health'") === 1, 'migration 034 created ai_agent_health');
t($rep($good(), 'wrong-secret')['code'] === 401 && http('POST', "$APP/api/n8n/agent-task", ['json' => $good()])['code'] === 401, 'a health report needs the n8n shared secret (401 without it)');
t($rep(['agent' => 'no-such-agent', 'action' => 'health'])['code'] === 404, 'an unknown agent is a 404');
t($rep(['agent' => 'future-agent', 'action' => 'health'])['code'] === 409, 'a planned (not yet activated) agent cannot report');

g('A record that is merely "active" is never Connected');
$c = $conn('hira-csr-agent');
t($c[0] === 'off' && $c[1] === 'Waiting for first health report', 'Hira has no report: "Waiting for first health report", not Connected');
$hb = $rep(['agent' => 'hira-csr-agent', 'action' => 'heartbeat']);
$c = $conn('hira-csr-agent');
t($hb['code'] === 200 && $c[0] === 'off' && str_contains($c[1], 'health report'), 'a plain heartbeat does NOT make Hira Connected (it only proves someone holds the secret)');
$tk = $rep(['agent' => 'hira-csr-agent', 'external_id' => 'task-1', 'title' => 'Answer a customer', 'status' => 'running']);
t($tk['code'] === 200 && $conn('hira-csr-agent')[0] === 'off', 'a task report does not make her Connected either');
$hb2 = $rep(['agent' => 'content-planner', 'action' => 'heartbeat']);
t($conn('content-planner')[0] === 'ok' && $conn('content-planner')[1] === 'Reporting', 'other n8n agents keep the old behaviour (heartbeat = Reporting); the health rule is not forced on them');

g('Server-side verification');
$r = $rep($good());
t($r['code'] === 200 && $r['json']['healthy'] === false && in_array('ai_number_ready', $r['json']['failed'], true), 'no WhatsApp number is in AI mode: the SERVER marks the report failing even though n8n said everything is fine');
$c = $conn('hira-csr-agent');
t($c[0] === 'bad' && str_contains($c[1], 'ai_number_ready'), 'Hira shows "Health check failing" with the reason');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=" . (int)$CH['A']['id']);
$r = $rep($good());
t($r['json']['healthy'] === true && $r['json']['failed'] === [] && $r['json']['valid_for_seconds'] === 21600, 'with an AI number and every check true the report passes');
$c = $conn('hira-csr-agent');
t($c[0] === 'ok' && $c[1] === 'Connected · health verified', 'only now Hira is Connected');
$row = $lastH(); $ck = json_decode($row['checks'], true);
t((int)$row['ok'] === 1 && $ck['agent_id_match'] === true && $ck['agent_active'] === true && $ck['ai_number_ready'] === true && $row['version'] === 'v1.2', 'the stored report holds the checks, including the three the server verified itself');
t($one('SELECT last_seen_at FROM ai_agents WHERE id=?', [$hira]) !== null, 'a stored report updates "last seen"');

g('Wrong or incomplete reports fail');
$wrong = $rep($good(['agent_id' => $other]));
t($wrong['json']['healthy'] === false && in_array('agent_id_match', $wrong['json']['failed'], true), 'reporting another agent\'s id fails the id check (mapping error)');
$noid = $good(); unset($noid['agent_id']);
t($rep($noid)['json']['healthy'] === false, 'a report without agent_id fails');
$miss = $good(); unset($miss['checks']['duplicate_guard']);
$m = $rep($miss);
t($m['json']['healthy'] === false && in_array('duplicate_guard (not reported)', $m['json']['failed'], true), 'a check that is not reported counts as failed');
$str = $rep($good(['checks' => ['workflow_active' => 'true', 'whatsapp_mapped' => 1]]));
t($str['json']['healthy'] === false && count($str['json']['failed']) >= 2, 'only a real JSON true counts: "true" or 1 are failures');
$off = $rep($good(['checks' => ['takeover_respected' => false]]));
t($off['json']['healthy'] === false && in_array('takeover_respected', $off['json']['failed'], true) && $conn('hira-csr-agent')[0] === 'bad', 'a workflow that says it does not respect AI pause fails and Hira shows as failing');
$extra = $rep($good(['checks' => ['made_up_check' => false]]));
t($extra['json']['healthy'] === true, 'unknown check names are ignored');
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE id=$hira");
$pz = $rep($good());
t($pz['json']['healthy'] === false && in_array('agent_active', $pz['json']['failed'], true) && $conn('hira-csr-agent')[0] === 'off', 'a paused agent fails the "switched on" check and shows Paused');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE id=$hira");
$pdo->exec("UPDATE ai_agents SET callback_url='https://n8n.example.test/webhook/hira-callback' WHERE id=$hira");
$cb = $rep($good());
t($cb['json']['healthy'] === false && in_array('callback_ok (not reported)', $cb['json']['failed'], true), 'once a callback URL is configured, callback_ok becomes required');
$cb2 = $rep($good(['checks' => ['callback_ok' => true]]));
t($cb2['json']['healthy'] === true, '... and passes when n8n reports it');

g('Idempotency, freshness and history');
$ex = 'exec-fixed-1'; $n0 = (int)$one('SELECT COUNT(*) FROM ai_agent_health WHERE agent_id=?', [$hira]);
$a1 = $rep($good(['execution_id' => $ex, 'checks' => ['callback_ok' => true]])); $a2 = $rep($good(['execution_id' => $ex, 'checks' => ['callback_ok' => true]]));
t($a1['json']['duplicate'] === false && $a2['json']['duplicate'] === true && (int)$one('SELECT COUNT(*) FROM ai_agent_health WHERE agent_id=?', [$hira]) === $n0 + 1, 'the same execution_id is stored once (a retried report is a duplicate)');
$pdo->exec('UPDATE ai_agent_health SET reported_at = NOW() - INTERVAL 7 HOUR WHERE agent_id=' . $hira);
$c = $conn('hira-csr-agent');
t($c[0] === 'warn' && str_contains($c[1], 'stale'), 'a passing report older than 6 hours makes Hira "stale", not Connected');
$rep($good(['checks' => ['callback_ok' => true]]));
t($conn('hira-csr-agent')[0] === 'ok', 'a fresh passing report makes her Connected again');
for ($i = 0; $i < 105; $i++) $rep($good(['checks' => ['callback_ok' => true], 'execution_id' => "bulk-$i"]));
t((int)$one('SELECT COUNT(*) FROM ai_agent_health WHERE agent_id=?', [$hira]) <= 101, 'only the latest ~100 reports are kept');
$ev = (int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE agent_id=? AND message LIKE 'Health report%'", [$hira]);
t($ev >= 2 && $ev < 20, 'a pass/fail change is written to the agent\'s activity log, but a steady stream of reports is not');
$rd = $rep($good(['detail' => 'token Bearer abcdef0123456789abcdef0123456789abcdef01 leaked', 'version' => 'v9 <script>', 'checks' => ['callback_ok' => true]]));
$row = $lastH();
t(!str_contains((string)$row['detail'], 'abcdef0123456789') && !str_contains((string)$row['version'], '<'), 'a secret in the detail is masked and the version is sanitised');

g('What administrators see');
$pg = $web('adm', 'GET', '/ai-employees/view?id=' . $hira);
t($pg['code'] === 200 && str_contains($pg['body'], 'Health report') && str_contains($pg['body'], 'checked by the server') && str_contains($pg['body'], 'Connected · health verified'), 'the agent page shows the health report, the server-verified checks and the Connected state');
$pg2 = $web('adm', 'GET', '/ai-employees/view?id=' . $other);
t($pg2['code'] === 200 && str_contains($pg2['body'], 'Optional for this agent'), 'an agent that is not required to report shows the panel as optional');
t($web('agA', 'GET', '/ai-employees/view?id=' . $hira)['code'] === 403, 'a plain agent still cannot open the page');
$pdo->exec("DELETE FROM ai_agent_health WHERE agent_id=$hira");
$pg3 = $web('adm', 'GET', '/ai-employees/view?id=' . $hira);
t(str_contains($pg3['body'], 'No health report received yet') && str_contains($pg3['body'], 'Waiting for first health report'), 'with no report the page says so and Hira is not Connected');

g('Scope of this change');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Controllers/N8nController.php app/Services/ConversationService.php app/Services/WebhookService.php app/Controllers/AuthController.php public/webhooks public/index.php') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'protected files are unchanged: the contract grew by one additive action inside AiAgentService, the controller and the existing actions are untouched');
t(!str_contains((string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"), substr($SECRET, 0, 14)), 'the shared secret never appears in the app server output');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
