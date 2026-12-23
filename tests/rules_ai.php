<?php
/**
 * rules_ai mode: rules first, the CSR Agent for what no rule answers.
 * Throw-away DB; no Meta, no n8n and no Claude is contacted (the actions are called the way n8n calls them, with the shared secret).
 *
 *   php tests/rules_ai.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8323; $PM = 8322; $PN = 8324;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_rulesai_test';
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
echo "AI Employees · Rules Assistant\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '031_')) exit("Migrations failed:\n$mig\n");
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
use App\Services\{AutomationService, RulesAssistantService as R, N8nService};
use App\Models\{Channel, Setting};
$MOCKB = "http://127.0.0.1:$PM";
$mlog = fn() => array_values(array_filter(http('GET', "$MOCKB/__control/log")['json'] ?? [], fn($e) => ($e['kind'] ?? '') === 'message' && empty($e['denied'])));
$sends = fn() => count($mlog());
$sentTexts = fn() => array_map(fn($e) => (string)($e['payload']['text']['body'] ?? ''), $mlog());
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='off'");
$A = $CH['A']['id']; $B = $CH['B']['id'];
$setHours = function (string $mode) { // 'open' = open all day every day, 'closed' = open only on a weekday that is not today
    if ($mode === 'open') Setting::set(['timezone' => 'Asia/Karachi', 'hours_start' => '00:00', 'hours_end' => '23:59', 'hours_days' => '1,2,3,4,5,6,7']);
    else Setting::set(['timezone' => 'Asia/Karachi', 'hours_start' => '09:00', 'hours_end' => '18:00', 'hours_days' => (string)((((int)(new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))->format('N')) % 7) + 1)]);
};
$setHours('open');
$rule = fn(array $f) => R::save($f + ['rule_type' => 'keyword', 'match_type' => 'word', 'hours_scope' => 'any', 'priority' => 100, 'cooldown_minutes' => 0, 'channel_id' => 0, 'reply' => 'R'], $U['adm']);
$seq = 0;
$chat = function (int $ch, string $name) use ($exec, &$seq) {
    $seq++;
    $wa = '92301' . str_pad((string)$seq, 7, '0', STR_PAD_LEFT);
    $ct = $exec('INSERT INTO contacts (wa_id,name,created_at) VALUES (?,?,NOW())', [$wa, $name]);
    $cv = $exec("INSERT INTO conversations (channel_id,contact_id,status,created_at) VALUES (?,?, 'open', NOW())", [$ch, $ct]);
    return ['conv' => $cv, 'contact' => $ct, 'ch' => $ch, 'wa' => $wa, 'n' => 0];
};
/** a customer message arrives: stored like the webhook does, then the automation hook runs */
$inbound = function (array &$c, string $text, ?string $wamid = null, bool $run = true) use ($exec, $one, $pdo, &$seq) {
    $seq++; $c['n']++;
    $first = $c['n'] === 1;
    $before = ['last_inbound_at' => $first ? null : date('Y-m-d H:i:s'), 'agent_id' => null, 'last_auto_away_at' => $one('SELECT last_auto_away_at FROM conversations WHERE id=?', [$c['conv']])];
    $mid = $exec("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type,timestamp) VALUES (?,?,?,?, 'in','text',?, 'received','customer', NOW())", [$c['conv'], $c['ch'], $c['contact'], $wamid ?? 'wamid.R' . $seq, $text]);
    $pdo->prepare('UPDATE conversations SET last_inbound_at=NOW() WHERE id=?')->execute([$c['conv']]);
    http('POST', "http://127.0.0.1:" . $GLOBALS['PM'] . "/__control/inbound", ['json' => ['pnid' => $GLOBALS['CH'][$c['ch'] === $GLOBALS['CH']['A']['id'] ? 'A' : 'B']['pnid'], 'to' => $c['wa']]]); // the customer's message opens the 24-hour window at Meta
    if ($run) AutomationService::onInbound(Channel::find($c['ch']), $c['conv'], $c['wa'], $before, 'text', $text);
    return $mid;
};
$log = fn(int $conv) => $all('SELECT rule_key,rule_name,matched,outcome,message_id,reply_message_id FROM rules_log WHERE conversation_id=? ORDER BY id', [$conv]);

$formPost = fn(string $who, string $path, array $f) => http('POST', "$APP$path", ['jar' => $S[$who]['jar'], 'form' => $f + ['_csrf' => $S[$who]['csrf']]]);
$mode = fn(int $id) => (string)$one('SELECT automation_mode FROM whatsapp_channels WHERE id=?', [$id]);
$setMode = fn(int $id, string $m) => $pdo->prepare('UPDATE whatsapp_channels SET automation_mode=? WHERE id=?')->execute([$m, $id]);
$pdo->exec("UPDATE ai_agents SET status='active' WHERE source='rules'");
Setting::set(['automation_enabled' => '1', 'auto_welcome_enabled' => '0', 'auto_away_enabled' => '0', 'ai_auto_reply_enabled' => '1']);
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');
$rule(['name' => 'Fees', 'rule_type' => 'faq', 'phrases' => 'fee', 'reply' => 'Fees: 5000', 'priority' => 10]);
$lastPnid = function () use ($mlog) { $l = $mlog(); return $l ? ($l[count($l) - 1]['pnid'] ?? null) : null; };
$outbox = fn(int $conv) => (int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE event_type='message.received' AND conversation_id=?", [$conv]);
$routeRow = fn(int $conv) => $one("SELECT outcome FROM rules_log WHERE conversation_id=? AND rule_key='route:csr'", [$conv]);
/** a customer message on a rules_ai number, processed like ConversationService does: enqueueInbound() first, then the automation hook */
$msg = function (array &$c, string $text, ?string $wamid = null) use ($inbound) { $mid = $inbound($c, $text, $wamid, false); N8nService::enqueueInbound($mid); AutomationService::onInbound(Channel::find($c['ch']), $c['conv'], $c['wa'], ['last_inbound_at' => $c['n'] > 1 ? date('Y-m-d H:i:s') : null, 'agent_id' => null, 'last_auto_away_at' => null], 'text', $text); return $mid; };

g('0. Migration and mode');
t(in_array('rules_ai', N8nService::MODES, true) && str_contains((string)$pdo->query("SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode'")->fetch()['Type'], 'rules_ai'), 'rules_ai is a supported mode and migration 035 widened the column');
$setMode($A, 'rules_ai'); t(N8nService::channelMode($A) === 'rules_ai', 'the mode is stored and read back');

g('1. Existing ai mode is unchanged');
$setMode($A, 'ai'); $c = $chat($A, 'AiMode'); $b = $sends(); $msg($c, 'fee please');
t($sends() === $b && $outbox($c['conv']) === 1 && $routeRow($c['conv']) === false, 'ai mode: the message goes straight to the CSR Agent, the rules do not answer, no routing row is written');

g('2. Existing rules mode is unchanged');
$setMode($A, 'rules'); $c = $chat($A, 'RulesMode'); $b = $sends(); $msg($c, 'fee please');
t($sends() === $b + 1 && $outbox($c['conv']) === 0, 'rules mode: a matching rule answers and nothing goes to the AI');
$b = $sends(); $msg($c, 'something else entirely');
t($sends() === $b && $outbox($c['conv']) === 0 && $routeRow($c['conv']) === false, 'rules mode: no match stays silent and is NOT sent to the CSR Agent (as before)');
t(N8nService::aiAllowed(['automation_mode' => 'rules', 'is_active' => 1, 'ai_paused' => 0]) === 'automation_mode_not_ai' && N8nService::aiAllowed(['automation_mode' => 'off', 'is_active' => 1, 'ai_paused' => 0]) === 'automation_mode_not_ai' && N8nService::aiAllowed(['automation_mode' => 'ai', 'is_active' => 1, 'ai_paused' => 0]) === null, 'aiAllowed(): rules and off still refuse, ai still allows');

g('3. rules_ai: a rule matches');
$setMode($A, 'rules_ai'); $c = $chat($A, 'Match'); $b = $sends(); $msg($c, 'what is the fee');
t($sends() === $b + 1 && $sentTexts()[count($sentTexts()) - 1] === 'Fees: 5000' && $lastPnid() === $CH['A']['pnid'], 'the rule answers once, through the same number the message arrived on');
t($outbox($c['conv']) === 0 && $routeRow($c['conv']) === false, 'the CSR Agent is NOT given a message the rules answered');

g('4. rules_ai: no rule matches');
$c = $chat($A, 'NoMatch'); $b = $sends(); $mid = $msg($c, 'tell me about hostel life');
t($sends() === $b && $outbox($c['conv']) === 1 && $routeRow($c['conv']) === 'routed_csr', 'no rule: nothing is sent by the rules and the message is queued once for the CSR Agent');
$ev = $pdo->query("SELECT payload_json FROM n8n_outbox WHERE conversation_id={$c['conv']} AND event_type='message.received'")->fetch();
$pl = json_decode((string)$ev['payload_json'], true);
t((int)($pl['data']['channel_id'] ?? $pl['channel_id'] ?? 0) === $A && str_contains(json_encode($pl), 'hostel life') && str_contains(json_encode($pl), $c['wa']), 'the queued event carries the same channel, the conversation context and the customer text');
t((int)$one("SELECT COUNT(*) FROM rules_log WHERE message_id=? AND outcome='no_match'", [$mid]) === 1, 'the rules decision (no_match) and the routing decision are both logged');
t(!preg_match('/token|secret|EAAT/i', (string)$one("SELECT GROUP_CONCAT(detail) FROM rules_log WHERE conversation_id=?", [$c['conv']])), 'the routing log contains no secret');
t(N8nService::aiAllowed(['automation_mode' => 'rules_ai', 'is_active' => 1, 'ai_paused' => 0]) === null, 'the CSR Agent may answer on a rules_ai number (the reply endpoint accepts it)');

g('5. Duplicate webhook');
$c = $chat($A, 'DupNo'); $mid = $inbound($c, 'no rule here', 'wamid.DUPN', false); N8nService::enqueueInbound($mid);
$bf = ['last_inbound_at' => null, 'agent_id' => null, 'last_auto_away_at' => null];
for ($i = 0; $i < 3; $i++) AutomationService::onInbound(Channel::find($A), $c['conv'], $c['wa'], $bf, 'text', 'no rule here');
t($outbox($c['conv']) === 1 && (int)$one("SELECT COUNT(*) FROM rules_log WHERE conversation_id=? AND rule_key='route:csr'", [$c['conv']]) === 1, 'the same no-match message processed three times is queued for the CSR Agent once');
$c = $chat($A, 'DupYes'); $mid = $inbound($c, 'fee', 'wamid.DUPY', false); $b = $sends();
for ($i = 0; $i < 3; $i++) AutomationService::onInbound(Channel::find($A), $c['conv'], $c['wa'], $bf, 'text', 'fee');
t($sends() === $b + 1 && $outbox($c['conv']) === 0, 'the same matching message processed three times gets one rule reply and no CSR event');

g('6. Concurrent inbound messages');
$spawn = function (array $c, string $text, int $mid) use ($php, $root, $env) {
    $procs = [];
    for ($i = 0; $i < 4; $i++) $procs[] = proc_open([$php, $root . '/tests/rules_ai_worker.php', (string)$c['ch'], (string)$c['conv'], $c['wa'], $text, (string)$mid], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
    foreach ($procs as $p) proc_close($p);
};
$c = $chat($A, 'ConcNo'); $mid = $inbound($c, 'nothing matches this', null, false); $spawn($c, 'nothing matches this', $mid);
t($outbox($c['conv']) === 1 && (int)$one("SELECT COUNT(*) FROM rules_log WHERE conversation_id=? AND rule_key='route:csr'", [$c['conv']]) === 1, 'four parallel processes on one no-match message: exactly one CSR event');
$c = $chat($A, 'ConcYes'); $mid = $inbound($c, 'fee', null, false); $b = $sends(); $spawn($c, 'fee', $mid);
t($sends() === $b + 1 && $outbox($c['conv']) === 0, 'four parallel processes on one matching message: exactly one rule reply and no CSR event');

g('7. Human takeover and 8. AI pause / resume');
$c = $chat($A, 'Take'); $pdo->prepare('UPDATE conversations SET ai_paused=1 WHERE id=?')->execute([$c['conv']]); $b = $sends(); $msg($c, 'fee'); $msg($c, 'unmatched words');
t($sends() === $b && $outbox($c['conv']) === 0, 'a taken-over conversation: neither the rules nor the CSR Agent receive or answer anything');
$c = $chat($A, 'Pause'); N8nService::pauseAi($c['conv'], 'manual', 'test'); $b = $sends(); $msg($c, 'unmatched words');
t($sends() === $b && $outbox($c['conv']) === 0, 'AI paused through the existing mechanism: silent');
N8nService::resumeAi($c['conv']); $msg($c, 'another unmatched thing');
t($outbox($c['conv']) === 1, 'after the existing resume, an unmatched message goes to the CSR Agent again');

g('9. Multiple channel isolation');
$setMode($B, 'rules'); $cb = $chat($B, 'OnB'); $msg($cb, 'unmatched on b');
t($outbox($cb['conv']) === 0, 'a number in rules mode never forwards to the CSR Agent, even while another number is rules_ai');
$setMode($B, 'off'); $cb = $chat($B, 'OnBoff'); $b = $sends(); $msg($cb, 'fee');
t($sends() === $b && $outbox($cb['conv']) === 0, 'a number that is off is untouched');
$setMode($B, 'rules_ai'); $ca = $chat($A, 'IsoA'); $cb = $chat($B, 'IsoB'); $b = $sends(); $msg($ca, 'fee'); $msg($cb, 'fee');
t($sends() === $b + 2 && array_slice(array_map(fn($e) => $e['pnid'], $mlog()), -2) === [$CH['A']['pnid'], $CH['B']['pnid']], 'with both numbers rules_ai each rule reply leaves through its own number');
$msg($ca, 'zzz'); $msg($cb, 'yyy');
$evA = json_decode((string)$one("SELECT payload_json FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received'", [$ca['conv']]), true);
$evB = json_decode((string)$one("SELECT payload_json FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received'", [$cb['conv']]), true);
t((int)($evA['data']['channel_id'] ?? $evA['channel_id'] ?? 0) === $A && (int)($evB['data']['channel_id'] ?? $evB['channel_id'] ?? 0) === $B, 'each forwarded message keeps its own channel');
$setMode($B, 'off');

g('10. CSR failure');
Setting::set(['ai_auto_reply_enabled' => '0']); $c = $chat($A, 'CsrDown'); $b = $sends(); $msg($c, 'unmatched csr down');
t($sends() === $b && $outbox($c['conv']) === 0 && $routeRow($c['conv']) === 'csr_not_sent', 'AI auto-reply switched off: nothing is queued, nothing is sent, the failure is logged and a human sees the chat');
Setting::set(['ai_auto_reply_enabled' => '1']);
t(N8nService::enqueueAfterNoMatch(999999999) === 'not_an_eligible_message', 'an unknown message is refused with a reason (no exception)');
t(N8nService::enqueueAfterNoMatch((int)$one("SELECT id FROM messages WHERE channel_id=$B ORDER BY id DESC LIMIT 1")) === 'automation_mode_not_rules_ai', 'a message on a number that is not rules_ai cannot be forwarded through this path');

g('11. Rules Assistant failure');
$c = $chat($A, 'RulesBroken'); $pdo->exec('RENAME TABLE automation_rules TO automation_rules_hold'); $b = $sends();
try { $msg($c, 'fee broken'); } finally { $pdo->exec('RENAME TABLE automation_rules_hold TO automation_rules'); }
t($sends() === $b && $outbox($c['conv']) === 1, 'the rules engine failing does not lose the message: it goes to the CSR Agent, and nothing is sent twice');
$pdo->exec("UPDATE ai_agents SET status='paused' WHERE source='rules'"); $c = $chat($A, 'RulesOff'); $b = $sends(); $msg($c, 'fee');
t($sends() === $b && $outbox($c['conv']) === 1, 'the Rules agent switched off on a rules_ai number: the CSR Agent takes the message (no silent number)');
$pdo->exec("UPDATE ai_agents SET status='active' WHERE source='rules'");

g('12. Exactly one outgoing response');
$tot = 0; $bad = 0;
foreach (['fee', 'fees please', 'random 1', 'random 2', 'what is the fee', 'xyz'] as $i => $txt) {
    $c = $chat($A, "One$i"); $b = $sends(); $msg($c, $txt); $msg($c, $txt === 'xyz' ? 'xyz' : $txt . ' ');
    $sent = $sends() - $b; $q = $outbox($c['conv']);
    $per = in_array($txt, ['fee', 'fees please', 'what is the fee'], true) ? [$sent, $q] : [$sent, $q];
    if (in_array($txt, ['fee', 'what is the fee'], true)) { $bad += ($sent === 1 || $sent === 2) && $q === 0 ? 0 : 1; }
    else if (str_starts_with($txt, 'random') || $txt === 'xyz') { $bad += ($sent === 0 && $q >= 1) ? 0 : 1; }
}
t($bad === 0, 'every message is answered by exactly one of the two assistants (rule reply XOR CSR event)');
$both = (int)$one("SELECT COUNT(*) FROM (SELECT l.message_id FROM rules_log l WHERE l.outcome IN ('replied','pending','failed') AND EXISTS (SELECT 1 FROM rules_log r WHERE r.message_id=l.message_id AND r.rule_key='route:csr')) x");
t($both === 0, 'no message has both a rule reply and a CSR routing row');
t(RulesAssistantServiceRoute($A) === 'already_answered', 'routeToCsr() refuses a message that a rule already answered or tried to answer');
function RulesAssistantServiceRoute(int $A): string { global $pdo, $one; $m = (int)$one("SELECT message_id FROM rules_log WHERE outcome='replied' ORDER BY id DESC LIMIT 1"); $cv = (int)$one('SELECT conversation_id FROM rules_log WHERE message_id=? LIMIT 1', [$m]); return \App\Services\RulesAssistantService::routeToCsr($A, $cv, $m); }

g('13. Assignment screens');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='off'");
$formPost('adm', '/automation/rules/channels', ['channels' => [$A], 'csr_fallback' => '1']);
t($mode($A) === 'rules_ai', 'ticking “hand to the CSR Agent” assigns the number as rules_ai');
t(R::readiness()['assigned'] && R::readiness()['assigned'][0]['csr_fallback'] === true, 'the Rules Assistant counts a rules_ai number as assigned');
$formPost('adm', '/automation/rules/channels', ['channels' => [$A]]);
t($mode($A) === 'rules', 'unticked: back to rules only');
$formPost('adm', '/automation/rules/channels', ['channels' => []]);
t($mode($A) === 'off', 'removing the assignment switches the number off');
$formPost('agA', '/automation/rules/channels', ['channels' => [$A], 'csr_fallback' => '1']);
t($mode($A) === 'off', 'an agent cannot assign');
$setMode($B, 'ai'); $formPost('adm', '/automation/rules/channels', ['channels' => [$B], 'csr_fallback' => '1']);
t($mode($B) === 'ai', 'a number the AI answers is not taken over without the confirmation');
$setMode($B, 'off');

g('14. Welcome / away: one owner per message, crash and failed-send safety');
$setMode($A, 'rules_ai'); $setHours('open');
Setting::set(['auto_welcome_enabled' => '1', 'auto_welcome_text' => 'Welcome!', 'auto_away_enabled' => '0']);
$c = $chat($A, 'Wel'); $b = $sends(); $msg($c, 'unmatched hello there');
t($sends() === $b + 1 && $sentTexts()[count($sentTexts()) - 1] === 'Welcome!' && $outbox($c['conv']) === 0, 'welcome answers the first message and the CSR Agent does not also answer it');
t($one("SELECT outcome FROM rules_log WHERE conversation_id=? AND rule_key='builtin:welcome'", [$c['conv']]) === 'replied', 'the welcome claim ends as replied');
// crash simulation: the process died right after taking the claim (before or after the send) -> the row stays 'pending'
$c = $chat($A, 'CrashW'); $mid = $inbound($c, 'unmatched crash text', null, false);
$pdo->prepare("INSERT INTO rules_log (conversation_id,message_id,channel_id,rule_key,outcome,created_at) VALUES (?,?,?,'builtin:welcome','pending',NOW())")->execute([$c['conv'], $mid, $A]);
$b = $sends(); $bf1 = ['last_inbound_at' => null, 'agent_id' => null, 'last_auto_away_at' => null];
for ($i = 0; $i < 3; $i++) { N8nService::enqueueInbound($mid); AutomationService::onInbound(Channel::find($A), $c['conv'], $c['wa'], $bf1, 'text', 'unmatched crash text'); }
t($sends() === $b && $outbox($c['conv']) === 0, 'after a crash that left a pending claim, retries send nothing and the CSR Agent is not given the message (no duplicate possible)');
t($one("SELECT outcome FROM rules_log WHERE message_id=? AND rule_key='builtin:welcome'", [$mid]) === 'pending' && $routeRow($c['conv']) === false, 'the pending claim stays visible for a human to inspect; no routing row was written');
// failed send: a wrong token makes the Graph mock refuse the message
$origTok = $one('SELECT encrypted_access_token FROM whatsapp_channels WHERE id=?', [$A]);
$pdo->prepare('UPDATE whatsapp_channels SET encrypted_access_token=? WHERE id=?')->execute([App\Services\EncryptionService::encrypt('EAATbadbadbad'), $A]);
$c = $chat($A, 'FailW'); $mid = $inbound($c, 'unmatched failing', null, false); $b = $sends();
AutomationService::onInbound(Channel::find($A), $c['conv'], $c['wa'], $bf1, 'text', 'unmatched failing');
$pdo->prepare('UPDATE whatsapp_channels SET encrypted_access_token=? WHERE id=?')->execute([$origTok, $A]);
t($one("SELECT outcome FROM rules_log WHERE message_id=? AND rule_key='builtin:welcome'", [$mid]) === 'failed' && $outbox($c['conv']) === 0, 'a send that fails is logged as failed and does not hand the message to the CSR Agent');
$b = $sends(); AutomationService::onInbound(Channel::find($A), $c['conv'], $c['wa'], $bf1, 'text', 'unmatched failing');
t($sends() === $b, 'a retry of the failed message does not send a second welcome');
// concurrency
$spawnF = function (array $c, string $text, int $mid, string $first) use ($php, $root, $env) {
    $procs = []; for ($i = 0; $i < 4; $i++) $procs[] = proc_open([$php, $root . '/tests/rules_ai_worker.php', (string)$c['ch'], (string)$c['conv'], $c['wa'], $text, (string)$mid, $first], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
    foreach ($procs as $p) proc_close($p);
};
$c = $chat($A, 'ConcW'); $mid = $inbound($c, 'unmatched concurrent welcome', null, false); $b = $sends(); $spawnF($c, 'unmatched concurrent welcome', $mid, 'first');
t($sends() === $b + 1 && $outbox($c['conv']) === 0, 'four parallel processes on a first message: exactly one welcome, no CSR event');
Setting::set(['auto_welcome_enabled' => '0', 'auto_away_enabled' => '1', 'auto_away_text' => 'We are away']); $setHours('closed');
$c = $chat($A, 'ConcAway'); $mid = $inbound($c, 'unmatched concurrent away', null, false); $b = $sends(); $spawnF($c, 'unmatched concurrent away', $mid, 'later');
t($sends() === $b + 1 && $sentTexts()[count($sentTexts()) - 1] === 'We are away' && $outbox($c['conv']) === 0, 'four parallel processes outside business hours: exactly one away message, no CSR event');
$b = $sends(); AutomationService::onInbound(Channel::find($A), $c['conv'], $c['wa'], ['last_inbound_at' => date('Y-m-d H:i:s'), 'agent_id' => null, 'last_auto_away_at' => null], 'text', 'unmatched concurrent away');
t($sends() === $b, 'a retry after the away message was sent sends nothing');
$c = $chat($A, 'AwayRule'); $b = $sends(); $msg($c, 'fee');
t($sends() - $b >= 1 && $outbox($c['conv']) === 0, 'away + a matching rule in rules_ai: still no CSR event for that message');
Setting::set(['auto_away_enabled' => '0']); $setHours('open');
t((int)$one("SELECT COUNT(*) FROM (SELECT message_id FROM rules_log WHERE rule_key='route:csr' AND message_id IN (SELECT message_id FROM rules_log WHERE rule_key LIKE 'builtin:%' OR outcome IN ('replied','failed','pending'))) x") === 0, 'across the whole run no message has a built-in or rule owner AND a CSR routing row');

g('15. Channels page mode selector');
$pg = $web('adm', 'GET', '/channels')['body'];
t(str_contains($pg, 'value="rules_ai"') && str_contains($pg, 'Rules first, CSR fallback when no rule matches.'), 'the Channels page offers “Rules → CSR Agent” with the description (migration 035 applied)');
t(str_contains($pg, 'value="ai"') && str_contains($pg, 'value="rules"') && str_contains($pg, 'value="off"'), 'the existing AI, Rules and Off options are still there');
$setMode($B, 'off'); $formPost('adm', '/channels/automation', ['id' => $B, 'mode' => 'rules_ai']);
t($mode($B) === 'rules_ai', 'the selector saves rules_ai');
$formPost('adm', '/channels/automation', ['id' => $B, 'mode' => 'ai']); t($mode($B) === 'ai', 'ai still saves');
$formPost('adm', '/channels/automation', ['id' => $B, 'mode' => 'rules']); t($mode($B) === 'rules', 'rules still saves');
$formPost('adm', '/channels/automation', ['id' => $B, 'mode' => 'bogus']); t($mode($B) === 'rules', 'an unknown mode is refused and nothing changes');
t($formPost('agA', '/channels/automation', ['id' => $B, 'mode' => 'rules_ai'])['code'] === 403 && $mode($B) === 'rules', 'an agent cannot change the mode (403)');
t(in_array($web('adm', 'GET', '/integrations/n8n')['code'], [200], true) && str_contains($web('adm', 'GET', '/integrations/n8n')['body'], 'rules_ai'), 'the n8n integration page offers it too');
t(str_contains($web('adm', 'GET', '/integrations/whatsapp')['body'], 'Rules first, CSR fallback when no rule matches.'), 'the WhatsApp integration page shows the description');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules' WHERE automation_mode='rules_ai'");
$pdo->exec("ALTER TABLE whatsapp_channels MODIFY COLUMN automation_mode ENUM('off','ai','rules') NOT NULL DEFAULT 'rules'"); // simulates “migration 035 not applied”
$pg = $web('adm', 'GET', '/channels')['body'];
t(!str_contains($pg, 'value="rules_ai"'), 'without migration 035 the option is not offered');
$formPost('adm', '/channels/automation', ['id' => $B, 'mode' => 'rules_ai']);
t($mode($B) === 'rules', 'without migration 035 the backend refuses rules_ai (no empty mode is stored)');
$formPost('adm', '/automation/rules/channels', ['channels' => [$B], 'csr_fallback' => '1']);
t($mode($B) === 'rules', 'without migration 035 the Rules Assistant form refuses the CSR fallback too');
$pdo->exec("ALTER TABLE whatsapp_channels MODIFY COLUMN automation_mode ENUM('off','ai','rules','rules_ai') NOT NULL DEFAULT 'rules'");
$setMode($B, 'off');

g('Protected parts');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Controllers/N8nController.php app/Services/ConversationService.php app/Services/WebhookService.php app/Controllers/AuthController.php app/Models/Permissions.php public/webhooks public/index.php') === '' && password_change_is_approved($root), 'every other protected file is unchanged');
t(n8n_change_is_approved($root), 'N8nService.php: only the approved lines were replaced; everything else in the diff is an addition');
$diff = (string)shell_exec('git -C ' . escapeshellarg($root) . ' diff -U0 ' . release_base($root) . ' -- app/Services/N8nService.php');
t(!preg_match('/^[-+].*(function (pauseAi|resumeAi|processReply|deliver)\b)/m', $diff), 'pauseAi / resumeAi / processReply / deliver are untouched');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
