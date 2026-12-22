<?php
/**
 * Rules Assistant number assignment, activation states and routing guards.
 * Throw-away DB; no Meta, no n8n and no Claude is contacted (the actions are called the way n8n calls them, with the shared secret).
 *
 *   php tests/rules_activation.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8320; $PM = 8319; $PN = 8321;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_ractivation_test';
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
$agentId = (int)$one("SELECT id FROM ai_agents WHERE source='rules'");
$pdo->exec("UPDATE ai_agents SET status='active' WHERE source='rules'");
Setting::set(['automation_enabled' => '1', 'auto_welcome_enabled' => '0', 'auto_away_enabled' => '0']);
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');
$pnidOf = fn(int $ch) => $ch === $A ? $CH['A']['pnid'] : $CH['B']['pnid'];
$lastPnid = function () use ($mlog) { $l = $mlog(); return $l ? ($l[count($l) - 1]['pnid'] ?? null) : null; };

g('1. No number assigned');
$rd = R::readiness();
t($rd['state'] === 'not_configured' && str_contains($rd['label'], 'No number set to Rules'), 'with no number the state is Not configured: “No number set to Rules”');
t(AiAgentConn() === 'warn', 'the AI Employees page shows a warning, not Connected');
function AiAgentConn(): string { return \App\Services\AiAgentService::connection(R::agent())[0]; }
$rule(['name' => 'Hello', 'rule_type' => 'greeting', 'phrases' => 'hello', 'reply' => 'Hi there', 'priority' => 10]);
$c = $chat($A, 'NoNumber'); $b = $sends(); $inbound($c, 'hello');
t($sends() === $b, 'a message on a number that is not assigned gets no automatic reply');
t(R::readiness()['state'] === 'not_configured', 'a rule alone does not make it configured without a number');

g('2. Valid number assignment');
$page = $web('adm', 'GET', '/automation/rules')['body'];
t(str_contains($page, $CH['A']['name']) && str_contains($page, $CH['B']['name']), 'every eligible active number is listed by name');
$full = preg_replace('/\D/', '', (string)$CH['A']['display']);
$sec = (string)substr($page, (int)strpos($page, 'id="rulesAssignment"'), 6000); $sec = substr($sec, 0, (int)strpos($sec, '</section>'));
t($full !== '' && $sec !== '' && !str_contains(preg_replace('/\D/', '', strip_tags($sec)), $full), 'in the assignment panel the number is shown masked, never in full (the existing header switcher is unchanged)');
t(!str_contains($page, (string)$CH['A']['token']) && !str_contains($page, 'encrypted_access_token'), 'no access token reaches the page');
$r = $formPost('adm', '/automation/rules/channels', ['channels' => [$A]]);
t($r['code'] === 302 && $mode($A) === 'rules' && $mode($B) === 'off', 'saving assigns the chosen channel id (mode rules) and leaves the other number alone');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='rules.channel.assign'") >= 1, 'the assignment is audit-logged');
$pdo->exec("UPDATE whatsapp_channels SET api_status='error' WHERE id=$A"); $pdo->exec("UPDATE whatsapp_channels SET api_status='' WHERE id=$A");
t(R::readiness()['state'] === 'enabled', 'assigned + rule + agent on but Meta not verified = Enabled, not Connected');
$pdo->exec("UPDATE whatsapp_channels SET api_status='connected' WHERE id=$A");
t(R::readiness()['state'] === 'connected', 'verified connection but no reply sent yet = Connected');
t(str_contains($web('adm', 'GET', '/ai-employees/view?id=' . $agentId)['body'], $CH['A']['name']), 'the Rules Assistant profile shows the assigned number');

g('3. Invalid and inactive channels');
$pdo->exec("UPDATE whatsapp_channels SET is_active=0 WHERE id=$B");
$r = $formPost('adm', '/automation/rules/channels', ['channels' => [$A, $B]]);
t($r['code'] === 302 && $mode($B) === 'off' && $mode($A) === 'rules', 'an inactive number cannot be assigned (nothing changed)');
$r = $formPost('adm', '/automation/rules/channels', ['channels' => [$A, 999999]]);
t($mode($A) === 'rules' && (int)$one("SELECT COUNT(*) FROM whatsapp_channels WHERE automation_mode='rules'") === 1, 'an id that does not exist is rejected');
$res = R::assignChannels([$B], true, null);
t(!$res['ok'] && str_contains($res['error'], 'inactive'), 'the service reports the inactive number by name');
$pdo->exec("UPDATE whatsapp_channels SET is_active=1 WHERE id=$B");

g('4. Agent disabled');
$r = $formPost('adm', '/ai-employees/toggle', ['id' => $agentId, 'back' => 'rules']);
t($one('SELECT status FROM ai_agents WHERE id=?', [$agentId]) === 'paused', 'the agent is paused from the Rules page');
t(R::readiness()['state'] === 'configured', 'number + rule + paused agent = Configured (not Connected)');
$c = $chat($A, 'Off'); $b = $sends(); $inbound($c, 'hello');
t($sends() === $b && $log($c['conv'])[0]['outcome'] === 'skipped_agent_off', 'a paused agent sends nothing and the skip is logged');

g('5. Agent enabled, 6. greeting, 7. keyword');
$formPost('adm', '/ai-employees/toggle', ['id' => $agentId, 'back' => 'rules']);
t($one('SELECT status FROM ai_agents WHERE id=?', [$agentId]) === 'active', 'the agent is switched on again');
$rule(['name' => 'Fees', 'rule_type' => 'faq', 'phrases' => 'fee', 'reply' => 'Fees: 5000', 'priority' => 20]);
$c = $chat($A, 'Greet'); $b = $sends(); $inbound($c, 'hello');
t($sends() === $b + 1 && $sentTexts()[count($sentTexts()) - 1] === 'Hi there', 'a greeting is matched and answered once');
t($lastPnid() === $CH['A']['pnid'], 'the reply left through the SAME channel (Phone Number ID) the message arrived on');
$b = $sends(); $inbound($c, 'what is the fee');
t($sends() === $b + 1 && $sentTexts()[count($sentTexts()) - 1] === 'Fees: 5000', 'a keyword rule is matched and answered');
t(R::readiness()['state'] === 'available', 'after a real successful reply the state is Available');

g('8. No rule matched, 9. priority');
$b = $sends(); $inbound($c, 'zzz unrelated');
$l = $log($c['conv']);
t($sends() === $b && end($l)['outcome'] === 'no_match', 'no match: nothing is sent and the miss is logged for a human (no second automatic reply)');
$rule(['name' => 'Low', 'rule_type' => 'keyword', 'phrases' => 'price', 'reply' => 'LOW', 'priority' => 90]);
$rule(['name' => 'High', 'rule_type' => 'keyword', 'phrases' => 'price', 'reply' => 'HIGH', 'priority' => 5]);
$c2 = $chat($A, 'Prio'); $b = $sends(); $inbound($c2, 'price');
t($sends() === $b + 1 && $sentTexts()[count($sentTexts()) - 1] === 'HIGH', 'two rules match: only the higher-priority one answers, exactly one reply');

g('10. Duplicate webhook event');
$c3 = $chat($A, 'Dup'); $b = $sends(); $inbound($c3, 'hello', 'wamid.DUP1');
AutomationService::onInbound(Channel::find($A), $c3['conv'], $c3['wa'], ['last_inbound_at' => date('Y-m-d H:i:s'), 'agent_id' => null, 'last_auto_away_at' => null], 'text', 'hello');
t($sends() === $b + 1, 'the same inbound processed twice produces one reply');

g('11. Human takeover, 12. AI pause');
$c4 = $chat($A, 'Takeover'); $pdo->prepare('UPDATE conversations SET ai_paused=1 WHERE id=?')->execute([$c4['conv']]);
$b = $sends(); $inbound($c4, 'hello');
t($sends() === $b && $log($c4['conv'])[0]['outcome'] === 'skipped_takeover', 'a conversation taken over by a human gets no automatic reply');
$c5 = $chat($A, 'Paused'); N8nService::pauseAi($c5['conv'], 'manual', 'test');
$b = $sends(); $inbound($c5, 'hello');
t($sends() === $b, 'a conversation with the AI paused through the existing mechanism stays silent');
N8nService::resumeAi($c5['conv']); $b = $sends(); $inbound($c5, 'what is the fee');
t($sends() === $b + 1, 'after the existing resume it answers again');

g('13. Several WhatsApp channels');
$r = $formPost('adm', '/automation/rules/channels', ['channels' => [$A, $B]]);
t($mode($A) === 'rules' && $mode($B) === 'rules', 'two numbers can be assigned together');
$cb = $chat($B, 'OnB'); $b = $sends(); $inbound($cb, 'hello');
t($sends() === $b + 1 && $lastPnid() === $CH['B']['pnid'], 'a message on number B is answered through number B, never A');
$ca = $chat($A, 'OnA'); $inbound($ca, 'hello');
t($lastPnid() === $CH['A']['pnid'], 'a message on number A is answered through number A');
$formPost('adm', '/automation/rules/channels', ['channels' => [$A]]);
t($mode($B) === 'off' && $mode($A) === 'rules', 'a number can be removed (back to off) without touching the others');
$cb2 = $chat($B, 'OnB2'); $b = $sends(); $inbound($cb2, 'hello');
t($sends() === $b, 'a removed number is no longer answered by rules');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=$B");
$formPost('adm', '/automation/rules/channels', ['channels' => [$A, $B]]);
t($mode($B) === 'ai', 'a number the AI answers is NOT taken over without explicit confirmation');
$formPost('adm', '/automation/rules/channels', ['channels' => [$A, $B], 'confirm_move' => '1']);
t($mode($B) === 'rules', 'with the confirmation it is moved to Rules');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='off' WHERE id=$B");

g('14. Unauthorized actions');
$before = $mode($A) . $mode($B);
t($formPost('agA', '/automation/rules/channels', ['channels' => [$A, $B]])['code'] === 403 && $formPost('mgrA', '/automation/rules/channels', ['channels' => [$B]])['code'] === 403, 'an agent and a manager cannot change the assignment (403)');
$noCsrf = http('POST', "$APP/automation/rules/channels", ['jar' => $S['adm']['jar'], 'form' => ['channels' => [$B]]]);
t($noCsrf['code'] !== 302 && $before === $mode($A) . $mode($B), 'a request without the CSRF token is refused and changes nothing');
$res = R::assignChannels([$B], false, [$A]);
t(!$res['ok'] && str_contains($res['error'], 'access'), 'a user restricted to number A cannot assign number B');
t($formPost('agA', '/ai-employees/toggle', ['id' => $agentId])['code'] === 403, 'an agent cannot pause the Rules Assistant');

g('Edit form (Profile editor) channel assignment');
$ag = $one('SELECT 1') ? $pdo->query("SELECT * FROM ai_agents WHERE id=$agentId")->fetch() : [];
$base = ['id' => $agentId, 'name' => $ag['name'], 'role' => $ag['role'], 'department' => $ag['department'], 'description' => (string)$ag['description'], 'responsibilities' => (string)$ag['responsibilities'], 'icon' => $ag['icon'], 'color' => $ag['color'], 'platform' => $ag['platform'], 'model' => (string)$ag['model'], 'workflow_url' => '', 'status' => 'active', 'rules_channels_present' => '1'];
$sh = $web('adm', 'GET', '/ai-employees/view?id=' . $agentId)['body'];
t(str_contains($sh, 'WhatsApp Channel Assignment') && str_contains($sh, 'name="rules_channels[]"'), 'the Edit form of the Rules Assistant has a WhatsApp Channel Assignment section');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='off'");
$r = $formPost('adm', '/ai-employees/save', $base + ['rules_channels' => [$B]]);
t($mode($B) === 'rules' && $mode($A) === 'off', 'saving the edit form assigns the chosen number');
$r = $formPost('adm', '/ai-employees/save', $base);
t($mode($B) === 'off', 'saving with no box ticked removes the assignment');
$pdo->exec("UPDATE whatsapp_channels SET is_active=0 WHERE id=$B");
$formPost('adm', '/ai-employees/save', $base + ['rules_channels' => [$B]]);
t($mode($B) === 'off', 'the edit form refuses an inactive number');
$pdo->exec("UPDATE whatsapp_channels SET is_active=1 WHERE id=$B");
$formPost('agA', '/ai-employees/save', $base + ['rules_channels' => [$B]]);
t($mode($B) === 'off', 'an agent cannot assign through the edit form');
$formPost('adm', '/ai-employees/save', $base + ['rules_channels' => [$A, $A]]);
t($mode($A) === 'rules' && (int)$one("SELECT COUNT(*) FROM whatsapp_channels WHERE automation_mode='rules'") === 1, 'a duplicated id is saved once');
$conn = \App\Services\AiAgentService::connection(R::agent());
t(str_contains($conn[1], $CH['A']['name']) && !str_contains($conn[1], 'No number set'), 'the dashboard shows the assigned number instead of “No number set to Rules”');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='off'");
t(\App\Services\AiAgentService::connection(R::agent())[1] === 'No number assigned', 'with nothing assigned the dashboard says “No number assigned”');

g('Protected parts are untouched');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Controllers/N8nController.php app/Services/ConversationService.php app/Services/WebhookService.php app/Controllers/AuthController.php app/Models/Permissions.php public/webhooks public/index.php') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'protected files are unchanged');
t(!preg_match('/token|secret/i', implode(' ', array_map(fn($x) => $x['detail'] ?? '', R::readiness()['checks']))), 'the readiness checks contain no secrets');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
