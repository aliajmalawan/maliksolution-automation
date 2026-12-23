<?php
/**
 * The PHP behaviour that the integrated workflow's pause gate and escalation check rely on, against the real endpoints.
 * Throw-away DB and mock Graph; no Meta, n8n or AI is contacted.  Bootstrap copied from tests/handover.php.
 *
 *   php tests/nora_inbox_contract.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8364; $PM = 8363; $PN = 8365;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_noracontract_test';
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
echo "Nora · Inbox pause / reply contract\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '033_')) exit("Migrations failed:\n$mig\n");
require_once $root . '/app/bootstrap.php';
$pdo = new PDO("mysql:host=127.0.0.1;port={$env['DB_PORT']};dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
$SECRET = (string)$env['N8N_WEBHOOK_SECRET'];
$api = fn(string $path, array $json) => http('POST', "$APP/api/n8n/$path", ['json' => $json, 'headers' => ["X-Awan-Signature: $SECRET"]]);
$ctx = fn(int $conv) => $api('action', ['action' => 'csr_context', 'params' => ['conversation_id' => $conv, 'limit' => 1]]);
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=" . (int)$CH['A']['id']);
$mock('inbound', ['pnid' => $CH['A']['pnid'], 'to' => '923001110009']);
$ct = $exec('INSERT INTO contacts (wa_id,name,created_at) VALUES (?,?,NOW())', ['923001110009', 'Test Customer']);
$cv = $exec("INSERT INTO conversations (channel_id,contact_id,status,last_inbound_at,created_at) VALUES (?,?, 'open', NOW(), NOW())", [$CH['A']['id'], $ct]);
$reply = fn(string $id, string $text = 'AI answer') => $api('reply', ['reply_id' => $id, 'conversation_id' => $cv, 'contact_id' => $ct, 'channel_id' => (int)$CH['A']['id'], 'phone' => '923001110009', 'text' => $text]);
$aiRows = fn() => (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='ai'", [$cv]);
$web2 = fn(string $path, array $f = []) => $web('agA', 'POST', $path, ['conversation_id' => $cv] + $f);
$state = fn() => $one('SELECT CONCAT(ai_paused, ":", COALESCE(ai_paused_reason, "")) FROM conversations WHERE id=?', [$cv]);

g('Normal conversation');
$c = $ctx($cv);
t($c['code'] === 200 && $c['json']['ok'] === true && $c['json']['ai_may_reply'] === true, 'csr_context: ok, ai_may_reply=true');
t((int)$one('SELECT COUNT(*) FROM csr_interactions') === 0 && $state() === '0:', 'csr_context changes nothing');

g('A human agent replies from the Inbox (paused_reason agent_reply)');
$r = $web2('/api/send', ['text' => 'A person is answering']);
t($r['code'] === 200 && $state() === '1:agent_reply', 'the real send route pauses the AI with agent_reply (' . $r['code'] . ')');
$c = $ctx($cv);
t($c['json']['ai_may_reply'] === false && $c['json']['ai_blocked_reason'] === 'paused', 'csr_context: ai_may_reply=false, reason paused');
$x = $reply('evt-contract-0001:reply'); $y = $reply('evt-contract-0001:reply');
t($x['code'] === 409 && $x['json']['reason'] === 'paused' && $y['code'] === 409, 'reply endpoint: 409 paused, and again on a repeat');
t($aiRows() === 0 && (int)$one("SELECT COUNT(*) FROM n8n_replies WHERE status IN ('sent','reserved')") === 0, 'a 409 leaves no message and no sent or reserved marker');

g('Explicit resume from the Inbox');
t($web2('/api/ai/resume')['code'] === 200 && $state() === '0:' && $ctx($cv)['json']['ai_may_reply'] === true, 'after Resume AI: ai_may_reply=true');
$x = $reply('evt-contract-0001:reply'); $y = $reply('evt-contract-0001:reply');
t($x['code'] === 200 && $x['json']['ok'] === true && $y['code'] === 200 && ($y['json']['duplicate'] ?? false) === true && $aiRows() === 1, 'the refused reply_id is sent exactly once after resume; the repeat is reported as duplicate');

g('Take over button');
t($web2('/api/ai/pause')['code'] === 200 && $state() === '1:agent_takeover' && $ctx($cv)['json']['ai_may_reply'] === false && $reply('evt-contract-0002:reply')['code'] === 409, 'take over: context false and reply 409');
$web2('/api/ai/resume');

g('Global AI auto-reply OFF');
$pdo->exec("INSERT INTO settings (skey,svalue) VALUES ('ai_auto_reply_enabled','0') ON DUPLICATE KEY UPDATE svalue='0'");
$c = $ctx($cv); $x = $reply('evt-contract-0003:reply');
t($c['json']['ai_may_reply'] === false && $c['json']['ai_blocked_reason'] === 'ai_switched_off' && $x['code'] === 409 && $x['json']['reason'] === 'ai_switched_off' && $aiRows() === 1, 'switch off: context false (ai_switched_off), reply 409, nothing stored');
$pdo->exec("UPDATE settings SET svalue='1' WHERE skey='ai_auto_reply_enabled'");

g('Escalate action (what the workflow treats as recorded)');
$e = $api('action', ['action' => 'escalate', 'params' => ['conversation_id' => $cv, 'reason' => 'test', 'reason_code' => 'other']]);
t($e['code'] === 200 && $e['json']['ok'] === true && $e['json']['escalated'] === true && !empty($e['json']['handover']['assignment']) && $state() === '1:ai_escalated', 'escalate: ok, escalated, handover.assignment, AI paused');
$e = $api('action', ['action' => 'escalate', 'params' => ['conversation_id' => $cv]]);
t($e['code'] === 200 && $e['json']['already_with_human'] === true, 'second escalate: already_with_human');
t((int)$one('SELECT COUNT(*) FROM handover_events WHERE conversation_id=?', [$cv]) === 1, 'two escalate calls leave exactly one handover record');
t($ctx($cv)['json']['ai_may_reply'] === false && $reply('evt-contract-0004:reply')['code'] === 409, 'after escalation the AI is blocked');
t($ctx(99999999)['code'] === 404 && $api('action', ['action' => 'escalate', 'params' => ['conversation_id' => 99999999]])['code'] === 404, 'unknown conversation: 404');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
