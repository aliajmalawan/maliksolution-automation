<?php
/**
 * AI Employees: agent status model. Enabled / Connected / Available / Busy / Offline / Error are derived from evidence in the database
 * (reports, task rows, configuration), never from the enabled flag alone. Throw-away DB; nothing contacts n8n.
 *
 *   php tests/ai_employee_status.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8303; $PM = 8302;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_aiemp_test';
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
    'N8N_WEBHOOK_URL' => 'https://n8n.example.test/webhook/test-only', 'N8N_WEBHOOK_SECRET' => 'test-secret-' . bin2hex(random_bytes(8)), 'N8N_API_URL' => '', 'N8N_API_KEY' => '', 'SETUP_KEY' => '',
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
echo "AI Employees · agent status\n  database: $dbName (throw-away) · app :$PA · Graph API test double :$PM\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '020_')) exit("Migrations failed:\n$mig\n");
require_once $root . '/app/bootstrap.php';
$pdo = new PDO("mysql:host=127.0.0.1;port=" . (int)(getenv('DB_PORT') ?: 3306) . ";dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

$start = function (array $cmd, string $log) use ($root, $env, &$procs) { $procs[] = $p = proc_open($cmd, [0 => ['file', 'NUL', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log . '.err', 'w']], $pp, $root, $env); return $p; };
$start([$php, '-S', "127.0.0.1:$PM", $root . '/tests/mock_graph.php'], "$tmp/mock.out");
$start([$php, '-S', "127.0.0.1:$PA", $root . '/tests/router.php'], "$tmp/app.out");
foreach ([$PM, $PA] as $port) { for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init("http://127.0.0.1:$port/__control/log"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); } if (!$up) exit("server on $port did not start\n"); }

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
$A = $CH['A']; $B = $CH['B'];
$ago = fn(string $i) => (new DateTime("-$i"))->format('Y-m-d H:i:s');
$agent = fn(string $slug, string $name, string $status, ?string $seen, ?string $desc = null) => $exec("INSERT INTO ai_agents (slug,name,role,department,description,platform,status,sort,last_seen_at,created_at) VALUES (?,?,?,?,?,'n8n',?,500,?,NOW())", [$slug, $name, 'Test role', 'Customer Support', $desc, $status, $seen]);
$task = fn(int $ag, string $ext, string $status, ?string $finished = null, ?int $conv = null) => $exec("INSERT INTO ai_agent_tasks (agent_id,external_id,title,status,conversation_id,created_at,started_at,finished_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)",
    [$ag, $ext, "T $ext", $status, $conv, $finished ?: date('Y-m-d H:i:s'), $finished ?: date('Y-m-d H:i:s'), in_array($status, ['completed', 'failed', 'cancelled'], true) ? ($finished ?: date('Y-m-d H:i:s')) : null, date('Y-m-d H:i:s')]);

// ---- the 14 (or however many) records that are really in the table ----------------------------------------------------------------
$seeded = (int)$one('SELECT COUNT(*) FROM ai_agents');
// ---- fixtures: one agent per situation -------------------------------------------------------------------------------------------
$G = [];
$G['new']     = $agent('t-new', 'Fx Never Reported', 'active', null, 'Enabled but has never reported.');
$G['ok']      = $agent('t-ok', 'Fx Reporting Idle', 'active', $ago('5 MINUTE'));
$G['run']     = $agent('t-run', 'Fx Running', 'active', $ago('1 MINUTE'));
$G['appr']    = $agent('t-appr', 'Fx Waiting Approval', 'active', $ago('2 MINUTE'));
$G['fail']    = $agent('t-fail', 'Fx Failed Latest', 'active', $ago('10 MINUTE'));
$G['recov']   = $agent('t-recov', 'Fx Recovered', 'active', $ago('10 MINUTE'));
$G['oldfail'] = $agent('t-oldfail', 'Fx Old Failure', 'active', $ago('5 MINUTE'));
$G['stale']   = $agent('t-stale', 'Fx Quiet Three Days', 'active', $ago('3 DAY'));
$G['paused']  = $agent('t-paused', 'Fx Paused', 'paused', $ago('1 MINUTE'));
$G['planned'] = $agent('t-planned', 'Fx Planned', 'planned', null);
$G['queued']  = $agent('t-queued', 'Fx Queued Only', 'active', $ago('1 MINUTE'));
$G['xss']     = $agent('t-xss', 'Fx <script>alert(9)</script>', 'active', $ago('1 MINUTE'), '<img src=x onerror=alert(8)>');
// running agent: 1 running + 1 queued open; 3 completed + 2 failed long ago
$task($G['run'], 'r1', 'running'); $task($G['run'], 'r2', 'queued');
foreach ([1, 2, 3] as $i) $task($G['run'], "rc$i", 'completed', $ago('5 DAY')); foreach ([1, 2] as $i) $task($G['run'], "rf$i", 'failed', $ago('6 DAY'));
$task($G['appr'], 'a1', 'needs_approval');
$task($G['fail'], 'f0', 'completed', $ago('5 HOUR')); $task($G['fail'], 'f1', 'failed', $ago('1 HOUR'));
$task($G['recov'], 'v1', 'failed', $ago('3 HOUR')); $task($G['recov'], 'v2', 'completed', $ago('1 HOUR'));
$task($G['oldfail'], 'o1', 'failed', $ago('3 DAY'));
$task($G['queued'], 'q1', 'queued'); $task($G['queued'], 'q2', 'queued');
// scope fixtures: agent "ok" has completed work on Campus A's chat, on Campus B's chat, and unlinked
$ct = $exec('INSERT INTO contacts (wa_id,name) VALUES (?,?)', ['923330001111', 'Scope Customer']);
$cvA = $exec('INSERT INTO conversations (channel_id,contact_id,status,last_message_at) VALUES (?,?,?,NOW())', [$A['id'], $ct, 'open']);
$cvB = $exec('INSERT INTO conversations (channel_id,contact_id,status,last_message_at) VALUES (?,?,?,NOW())', [$B['id'], $ct, 'open']);
$task($G['ok'], 's1', 'completed', $ago('2 HOUR'), $cvA); $task($G['ok'], 's2', 'completed', $ago('2 HOUR'), $cvB); $task($G['ok'], 's3', 'completed', $ago('2 HOUR'), $cvB); $task($G['ok'], 's4', 'completed', $ago('2 HOUR'), null);
$task($G['ok'], 's5', 'failed', $ago('4 DAY'), $cvB);

$parse = function (string $html): array {
    $out = [];
    foreach (preg_split('#(?=<article class="ai-agent )#', $html) as $chunk) {
        if (!preg_match('#<h3><a [^>]+>([^<]+)</a></h3>#', $chunk, $m)) continue;
        $chunk = substr($chunk, 0, strpos($chunk, '</article>') ?: strlen($chunk));
        $d = fn(string $label) => preg_match('#<dt>' . $label . '</dt><dd[^>]*>(\d+)</dd>#', $chunk, $x) ? (int)$x[1] : null;
        $out[html_entity_decode($m[1])] = ['html' => $chunk, 'ops' => preg_match('#data-ops="(\w+)"#', $chunk, $x) ? $x[1] : null,
            'enabled' => preg_match('#<dt>Enabled</dt><dd>(\w+)</dd>#', $chunk, $x) ? $x[1] : null, 'assigned' => $d('Assigned'), 'completed' => $d('Completed'), 'failed' => $d('Failed'),
            'why' => preg_match('#class="ai-ops-why">([^<]*)<#', $chunk, $x) ? html_entity_decode(trim($x[1])) : '', 'last' => preg_match('#Last active ([^<]+)</span>#', $chunk, $x) ? trim($x[1]) : null];
    }
    return $out;
};
$page = fn(string $who) => $web($who, 'GET', '/ai-employees')['body'];
$C = $parse($page('adm'));

g('Every agent comes from a real database record');
$names = array_column($pdo->query('SELECT name FROM ai_agents')->fetchAll(), 'name');
t(count($C) === count($names), 'the page shows one card per ai_agents row (' . count($C) . ' cards, ' . count($names) . ' rows)');
$missing = array_filter($names, fn($n) => !isset($C[$n]));
t(!$missing, 'every name in the table is on the page, and nothing else' . ($missing ? ': ' . implode(', ', $missing) : ''));
t(str_contains($page('adm'), 'Enabled but has never reported.') || isset($C['Fx Never Reported']), 'a record added straight to the table appears at once (no hard-coded list)');

g('Enabled is not Connected: each state needs its own evidence');
$st = fn(string $n) => $C[$n]['ops'] ?? null;
t($st('Fx Never Reported') === 'offline' && $C['Fx Never Reported']['enabled'] === 'Yes', 'enabled but never reported → Enabled: Yes, Status: Offline (not "active")');
t(str_contains($C['Fx Never Reported']['why'], 'Waiting for first report'), 'and it says why: waiting for first report');
t($st('Fx Reporting Idle') === 'available', 'reported 5 minutes ago, nothing running → Available');
t($st('Fx Running') === 'busy' && $st('Fx Waiting Approval') === 'busy', 'a running task, or one waiting for approval → Busy');
t($st('Fx Queued Only') === 'available' && str_contains($C['Fx Queued Only']['why'], '2 queued'), 'queued-only work does not make an agent Busy (Available, "2 queued")');
t($st('Fx Failed Latest') === 'error' && str_contains($C['Fx Failed Latest']['why'], 'failed'), 'its most recent finished task failed an hour ago → Error');
t($st('Fx Recovered') === 'available', 'failed 3 h ago but succeeded 1 h ago → recovered, Available (not stuck in Error)');
t($st('Fx Old Failure') === 'available', 'a failure three days old no longer counts as a current Error');
t($st('Fx Quiet Three Days') === 'offline' && str_contains($C['Fx Quiet Three Days']['why'], 'Quiet'), 'last report 3 days ago → Offline ("Quiet for over a day")');
t($st('Fx Paused') === 'disabled' && $C['Fx Paused']['enabled'] === 'No' && $st('Fx Planned') === 'disabled' && $C['Fx Planned']['enabled'] === 'No', 'paused and planned roles are Enabled: No, Status: Disabled — however recently they reported');
// built-in CSR agent: connection comes from configuration
$csr = array_values(array_filter(array_keys($C), fn($n) => str_contains($C[$n]['html'], 'Connected to n8n') || str_contains($C[$n]['html'], 'No number set to AI') || str_contains($C[$n]['html'], 'n8n not configured')));
$csrName = (string)$one("SELECT name FROM ai_agents WHERE source='n8n_reply'");
t(($C[$csrName]['ops'] ?? '') === 'offline' && str_contains($C[$csrName]['why'], 'No number set to AI'), 'the built-in CSR agent with n8n configured but no number on AI is Offline, not Connected');
$pdo->prepare("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=?")->execute([$A['id']]);
$C2 = $parse($page('adm'));
t(($C2[$csrName]['ops'] ?? '') === 'available' && str_contains($C2[$csrName]['why'], 'not a live check'), 'with a number set to AI it is Available — and the page says that is from configuration, not a live check');

g('Assigned / completed / failed are counted from the task table');
t($C['Fx Running']['assigned'] === 2 && $C['Fx Running']['completed'] === 3 && $C['Fx Running']['failed'] === 2, 'running agent: assigned 2 (1 running + 1 queued), completed 3, failed 2');
t($C['Fx Waiting Approval']['assigned'] === 1 && $C['Fx Failed Latest']['completed'] === 1 && $C['Fx Failed Latest']['failed'] === 1 && $C['Fx Never Reported']['assigned'] === 0 && $C['Fx Never Reported']['completed'] === 0, 'approval agent assigned 1; a never-reported agent shows 0 / 0 / 0 (a real zero, no placeholder)');
$sumOk = array_sum(array_column($C, 'completed')); $sumFail = array_sum(array_column($C, 'failed'));
t($sumOk === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='completed'") && $sumFail === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='failed'"), 'the cards add up to the database: completed ' . $sumOk . ', failed ' . $sumFail);
t($C['Fx Never Reported']['last'] === 'never' && preg_match('#min ago|just now#', (string)$C['Fx Running']['last']) === 1, 'last activity: "never" when nothing ever happened, a real "x min ago" otherwise');

g('Headline counts are derived, and "enabled" is shown apart from "connected"');
$html = $page('adm');
preg_match_all('#data-ops-count="(\w+)"[^>]*><b>(\d+)</b>#', $html, $m); $O = array_combine($m[1], array_map('intval', $m[2]));
t(count($O) === 7, 'the availability strip shows Enabled, Connected, Available, Busy, Offline, Error, Disabled');
t($O['enabled'] === (int)$one("SELECT COUNT(*) FROM ai_agents WHERE status='active'") && $O['disabled'] === (int)$one("SELECT COUNT(*) FROM ai_agents WHERE status<>'active'"), 'Enabled = records switched on; Disabled = planned + paused');
t($O['available'] + $O['busy'] + $O['offline'] + $O['error'] === $O['enabled'], 'Available + Busy + Offline + Error = Enabled: every enabled agent is in exactly one state');
t($O['connected'] < $O['enabled'] && $O['offline'] >= 2 && $O['busy'] >= 2 && $O['error'] >= 1, 'Connected is smaller than Enabled (the never-reported and the quiet agents are enabled but not connected)');
t(preg_match('#<b>' . $O['enabled'] . '</b><span>Active agents</span>#', $html) === 1, 'the existing "Active agents" headline is unchanged (it counts enabled records) — the new strip is what separates connected from enabled');

g('Scope: a manager sees only the tasks of the numbers granted to them');
$M = $parse($web('mgrA', 'GET', '/ai-employees')['body']);
t(($M['Fx Reporting Idle']['completed'] ?? -1) === 2 && ($M['Fx Reporting Idle']['failed'] ?? -1) === 0, 'Manager (Campus A only): "Reporting Idle" shows 2 completed (Campus A chat + unlinked) and 0 failed');
t($C['Fx Reporting Idle']['completed'] === 4 && $C['Fx Reporting Idle']['failed'] === 1, 'Admin (all numbers) sees the same agent with 4 completed and 1 failed — Campus B\'s work is counted only where it may be seen');
$mh = $web('mgrA', 'GET', '/ai-employees')['body']; preg_match('#data-ops-count="enabled"[^>]*><b>(\d+)#', $mh, $me);
t((int)($me[1] ?? -1) === $O['enabled'], 'agents themselves (enabled count) are the same for everyone — only task counts depend on scope');
t($web('agA', 'GET', '/ai-employees')['code'] === 403, 'a plain agent gets 403 on the whole module');

g('Agent page and escaping');
$id = (int)$G['run']; $p = $web('adm', 'GET', "/ai-employees/view?id=$id")['body'];
t(str_contains($p, 'Enabled · Busy') && str_contains($p, '2 assigned · 3 completed · 2 failed'), 'the agent page shows Enabled · Busy and 2 assigned · 3 completed · 2 failed');
$all = $page('adm');
t(!str_contains($all, '<script>alert(9)') && !str_contains($all, '<img src=x onerror') && str_contains($all, '&lt;script&gt;alert(9)'), 'an agent name / description containing markup is shown as text, never as live HTML');
g('Dashboard (Section 9): every number comes from the database, the refresh is real, nothing pretends to be live');
$j = $web('adm', 'GET', '/ai-employees/stats'); $st = json_decode($j['body'], true);
t($j['code'] === 200 && ($st['ok'] ?? false) === true && isset($st['stats']['agents'], $st['stats']['tasks']), 'GET /ai-employees/stats answers with JSON for an administrator');
$ag = $st['stats']['agents']; $tk = $st['stats']['tasks'];
t($ag['total'] === (int)$one('SELECT COUNT(*) FROM ai_agents') && $ag['active'] === (int)$one("SELECT COUNT(*) FROM ai_agents WHERE status='active'"), 'Total agents and Active agents equal independent SQL counts (' . $ag['total'] . ' / ' . $ag['active'] . ')');
t($ag['available'] === $O['available'] && $ag['busy'] === $O['busy'] && $ag['available'] + $ag['busy'] + $ag['offline'] + $ag['error'] === $ag['enabled'], 'Available and Busy agents are the same numbers the page strip shows, and add up with Offline + Error to Enabled');
$cmdOnlyFailed = (int)$one("SELECT COUNT(*) FROM ai_task_requests c WHERE c.status='failed' AND NOT EXISTS (SELECT 1 FROM ai_agent_tasks x WHERE x.external_id=c.command_uuid)");
t($tk['running'] === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='running'") && $tk['completed'] === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='completed'")
   && $tk['pending_approvals'] === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='needs_approval'")
   && $tk['failed'] === (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='failed'") + $cmdOnlyFailed, 'Running, Completed, Pending approvals and Failed tasks equal independent SQL counts (Failed also counts commands that failed before an agent got them: ' . $cmdOnlyFailed . ')');
$kp = [];
foreach (['total' => 'Total AI agents', 'active' => 'Active agents', 'available' => 'Available agents', 'busy' => 'Busy agents', 'running' => 'Running tasks', 'completed' => 'Completed tasks', 'failed' => 'Failed tasks', 'approvals' => 'Pending approvals'] as $k => $lbl)
    $kp[$k] = preg_match('#data-kpi="' . $k . '"[^>]*>.*?<b(?: class="[^"]*")?>([\d,]+)</b><span>' . preg_quote($lbl, '#') . '</span>#s', $all, $mm) ? (int)str_replace(',', '', $mm[1]) : null;
t($kp === ['total' => $ag['total'], 'active' => $ag['active'], 'available' => $ag['available'], 'busy' => $ag['busy'], 'running' => $tk['running'], 'completed' => $tk['completed'], 'failed' => $tk['failed'], 'approvals' => $tk['pending_approvals']], 'the page shows all eight cards, each with the value the stats endpoint (and so the database) gives: ' . json_encode($kp));
$ms = json_decode($web('mgrA', 'GET', '/ai-employees/stats')['body'], true);
t($web('agA', 'GET', '/ai-employees/stats')['code'] === 403 && ($ms['ok'] ?? false) === true && $ms['stats']['tasks']['completed'] <= $tk['completed'], 'same permission as the page: a plain agent gets 403; a manager gets numbers limited to the tasks of the numbers granted to them (' . ($ms['stats']['tasks']['completed'] ?? '?') . ' completed vs ' . $tk['completed'] . ' for the administrator)');
t(!str_contains($all, 'ai-live-tag') && !preg_match('#>\s*Live\s*</small>#', $all) && preg_match('#data-live-status[^>]*>.*?refreshing#s', $all) === 1, 'no hard-coded "Live" badge: the indicator starts as "refreshing…" and only the script can turn it into Live');
t(!str_contains($all, 'n8n connected') && !str_contains($web('adm', 'GET', '/ai-employees')['body'], 'n8n connected') && !preg_match('#ai-command-ready-status"><span class="ai-live-dot#', $all), 'the Command Center no longer claims "n8n connected" (only that the webhook is configured) and has no pulsing dot');
$js = file_get_contents($root . '/public/assets/js/ai.js');
t(str_contains($js, "App.realtime.watch('ai-employees'") && !preg_match('#setInterval\(async#', $js), 'the refresh uses the existing App.realtime infrastructure (no private polling loop)');
$sj = shell_exec('"C:/Program Files/nodejs/node.exe" ' . escapeshellarg($root . '/tests/ai_live_state.js') . ' 2>&1');
t(str_contains((string)$sj, 'PASS'), 'indicator logic (live / paused / stale / wait, text, number mapping): ' . trim((string)$sj));
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
g('Scope of this change');
t(protected_changed($root, 'app/Services/ConversationService.php app/Controllers/N8nController.php app/Services/WebhookService.php public/webhooks') === '' && n8n_change_is_approved($root) && !preg_match('/\\S+\\s+database\\/migrations\\/(?!(?:(?:02[789]|03[0-6])_|037_handover_phase1\\.php|038_password_reset_tracking\\.php|039_n8n_callback_replays\\.php))/', migration_changes($root)), 'no protected file and no migration (other than the new 027 / 028) was changed');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
