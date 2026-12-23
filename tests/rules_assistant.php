<?php
/**
 * Rules Assistant: rule matching, priority, business hours, simulation, match log, duplicate guard.
 * Throw-away DB; no Meta, no n8n and no Claude is contacted (the actions are called the way n8n calls them, with the shared secret).
 *
 *   php tests/rules_assistant.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8311; $PM = 8310; $PN = 8312;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_rules_test';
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
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules'");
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

g('Install and compatibility');
t((int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='automation_rules' AND COLUMN_NAME IN ('name','rule_type','phrases','priority','hours_scope','cooldown_minutes')") === 6, 'migration 031 added name, type, phrases, priority, hours scope and cooldown to automation_rules');
t((int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rules_log'") === 1, 'migration 031 created rules_log (the match log)');
$pdo->exec("INSERT INTO automation_rules (channel_id,match_type,keyword,reply) VALUES (NULL,'contains','legacy','Legacy answer')");
$lr = $all('SELECT * FROM automation_rules')[0];
t($lr['rule_type'] === 'keyword' && (int)$lr['priority'] === 100 && $lr['hours_scope'] === 'any' && (int)$lr['cooldown_minutes'] === 0 && (int)$lr['active'] === 1, 'a rule written the OLD way (keyword + reply only) gets safe defaults and keeps working');
$c0 = $chat($A, 'Legacy'); $b = $sends(); $inbound($c0, 'is this legacy thing?');
t($sends() === $b + 1 && $log($c0['conv'])[0]['outcome'] === 'replied' && $log($c0['conv'])[0]['matched'] === 'legacy', 'the legacy rule still answers, and the answer is now logged');
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');

g('Matching: exact, whole word, starts-with, careful partial, any script');
$mk = fn(string $type, string $phr) => ['match_type' => $type, 'keyword' => explode("\n", $phr)[0], 'phrases' => implode("\n", array_slice(explode("\n", $phr), 1))];
t(R::matchText($mk('word', 'hello'), 'Hello!') === 'hello' && R::matchText($mk('word', 'hello'), 'oh, HELLO there') === 'hello', 'whole word: case and punctuation do not matter');
t(R::matchText($mk('word', 'hello'), 'othello') === null && R::matchText($mk('word', 'hi'), 'this is nothing') === null, 'whole word: never matches inside another word ("hi" is not found in "this")');
t(R::matchText($mk('exact', 'price'), 'price') === 'price' && R::matchText($mk('exact', 'price'), 'what is the price') === null, 'exact: the whole message must equal the phrase');
t(R::matchText($mk('starts_with', 'fee'), 'fee structure please') === 'fee' && R::matchText($mk('starts_with', 'fee'), 'feedback') === null && R::matchText($mk('starts_with', 'fee'), 'the fee') === null, 'starts with: matches the beginning, but not "feedback"');
t(R::matchText($mk('contains', 'assalam o alaikum'), 'Assalam o Alaikum, jee') !== null && R::matchText($mk('word', "price\nfee\ncost"), 'total cost?') === 'cost', 'a phrase, and several alternative phrases (one per line)');
t(R::matchText($mk('word', 'سلام'), 'سلام علیکم') === 'سلام' && R::matchText($mk('word', 'سلام'), 'سلامت') === null, 'Urdu script: whole-word matching works and does not match inside a longer word');
t(R::matchText($mk('word', 'kitne paise'), 'bhai kitne   paise lagte hain?') === 'kitne paise', 'Roman Urdu phrases: spaces and punctuation are normalised');
t(R::matchText($mk('word', 'hello'), '') === null && R::matchText($mk('word', '   '), 'hello') === null, 'an empty message or an empty phrase never matches');

g('Saving rules: validation');
t($rule(['reply' => 'x', 'phrases' => ''])['ok'] === false && $rule(['reply' => '', 'phrases' => 'a b'])['ok'] === false, 'a rule needs a phrase and a reply');
t($rule(['phrases' => 'hi', 'match_type' => 'contains'])['ok'] === false && $rule(['phrases' => '!!!'])['ok'] === false, 'a short "contains anywhere" phrase (under 4 characters) and a phrase with no letters are refused');
t($rule(['phrases' => 'x', 'channel_id' => 99999])['ok'] === false && $rule(['phrases' => 'x', 'reply' => str_repeat('a', 1001)])['ok'] === false, 'an unknown number and an over-long reply are refused');
$id = $rule(['name' => 'Greeting', 'rule_type' => 'greeting', 'phrases' => "hello\nsalam", 'reply' => 'Hello! How can we help?', 'priority' => '5'])['id'];
$row = $all('SELECT * FROM automation_rules WHERE id=?', [$id])[0];
t($row['keyword'] === 'hello' && $row['phrases'] === 'salam' && (int)$row['priority'] === 5 && $row['rule_type'] === 'greeting', 'a valid rule is stored (first phrase in keyword, the others in phrases)');
R::save(['id' => $id, 'name' => 'Greeting v2', 'rule_type' => 'greeting', 'phrases' => 'hello', 'match_type' => 'word', 'reply' => 'Hi!', 'priority' => 7, 'hours_scope' => 'any', 'cooldown_minutes' => 30], $U['adm']);
$row = $all('SELECT * FROM automation_rules WHERE id=?', [$id])[0];
t($row['name'] === 'Greeting v2' && (int)$row['priority'] === 7 && (int)$row['cooldown_minutes'] === 30 && (int)$row['updated_by'] === $U['adm'] && (int)$one('SELECT COUNT(*) FROM automation_rules') === 1, 'editing updates the same rule (no duplicate) and records who changed it');
$w = $rule(['rule_type' => 'welcome', 'reply' => 'Welcome!', 'phrases' => ''])['id'];
t($all('SELECT * FROM automation_rules WHERE id=?', [$w])[0]['keyword'] === '(first message)', 'a welcome rule needs no keyword');
$pdo->exec('DELETE FROM automation_rules');

g('Priority, one reply per message, number assignment');
$lo = $rule(['name' => 'Low', 'phrases' => 'price', 'reply' => 'LOW', 'priority' => 50])['id'];
$hi = $rule(['name' => 'High', 'phrases' => 'price', 'reply' => 'HIGH', 'priority' => 10])['id'];
$ev = R::evaluate(['text' => 'what is the price', 'channel_id' => $A, 'first_contact' => false, 'ts' => time()]);
t((int)$ev['winner']['id'] === $hi && count($ev['matches']) === 2, 'when two rules match, the lower priority number wins');
$only = $rule(['name' => 'OnlyB', 'phrases' => 'campus', 'reply' => 'B only', 'channel_id' => $B, 'priority' => 1])['id'];
t(R::evaluate(['text' => 'campus', 'channel_id' => $A, 'first_contact' => false, 'ts' => time()])['winner'] === null && (int)R::evaluate(['text' => 'campus', 'channel_id' => $B, 'first_contact' => false, 'ts' => time()])['winner']['id'] === $only, 'a rule assigned to one number only applies on that number');
$b = $sends(); $c1 = $chat($A, 'Priority'); $inbound($c1, 'price please');
t($sends() === $b + 1 && $sentTexts()[$b] === 'HIGH' && count($log($c1['conv'])) === 1, 'live: exactly ONE reply (the higher-priority rule), one log row');
$pdo->exec('UPDATE automation_rules SET active=0 WHERE id=' . $hi);
t((int)R::evaluate(['text' => 'price', 'channel_id' => $A, 'first_contact' => false, 'ts' => time()])['winner']['id'] === $lo, 'a disabled rule is skipped and the next rule answers');
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');

g('Only messages that match are answered; no match is left for a human');
$rule(['phrases' => 'hello', 'reply' => 'Hello there']);
$b0 = $sends();
$c2 = $chat($A, 'Nomatch'); $inbound($c2, 'my invoice number 4471 is wrong');
$l = $log($c2['conv']);
t($sends() === $b0 && count($l) === 1 && $l[0]['outcome'] === 'no_match' && $l[0]['rule_key'] === 'none' && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction="out"', [$c2['conv']]) === 0, 'no rule matches: nothing is sent, nothing is stored as a reply, the miss is logged as no_match');
t(!str_contains(json_encode($all('SELECT * FROM rules_log')), '4471'), 'the log keeps the matched phrase only, never the customer\'s text');
t((int)$one("SELECT COUNT(*) FROM n8n_outbox") === 0 && N8nService::aiAllowed(['automation_mode' => 'rules']) === 'automation_mode_not_ai', 'a no-match on a Rules number is NOT forwarded to n8n/CSR today (the AI gate is unchanged): it stays for a human, see docs/RULES_ASSISTANT.md');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=$A"); $c3 = $chat($A, 'AIMode'); $b1 = $sends(); $inbound($c3, 'hello');
t($sends() === $b1 && !$log($c3['conv']), 'a number in AI mode is not touched by the Rules Assistant (modes stay exclusive)');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='off' WHERE id=$A"); $c3b = $chat($A, 'Off'); $inbound($c3b, 'hello');
t($sends() === $b1 && !$log($c3b['conv']), 'a number set to Off sends nothing');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules' WHERE id=$A");
Setting::set(['automation_enabled' => '0']); $c3c = $chat($A, 'Master'); $inbound($c3c, 'hello');
t($sends() === $b1 && !$log($c3c['conv']), 'the master automation switch off: nothing is sent');
Setting::set(['automation_enabled' => '1']);

g('Duplicate responses are prevented');
$pdo->exec('DELETE FROM rules_log'); $pdo->exec('DELETE FROM automation_rules'); $rule(['phrases' => 'hello', 'reply' => 'Hello once', 'cooldown_minutes' => 60]);
$c4 = $chat($A, 'Dup'); $b = $sends(); $m = $inbound($c4, 'hello');
AutomationService::onInbound(Channel::find($A), $c4['conv'], $c4['wa'], ['last_inbound_at' => date('Y-m-d H:i:s'), 'agent_id' => null, 'last_auto_away_at' => null], 'text', 'hello'); // the same message processed a second time
t($sends() === $b + 1 && count(array_filter($log($c4['conv']), fn($x) => $x['outcome'] === 'replied')) === 1, 'the same message processed twice (a retried webhook) is answered once');
$inbound($c4, 'hello again');
$l = $log($c4['conv']);
t($sends() === $b + 1 && end($l)['outcome'] === 'skipped_cooldown', 'a second matching message inside the cooldown is not answered again and is logged as held back');
$pdo->exec('UPDATE rules_log SET created_at = NOW() - INTERVAL 2 HOUR WHERE outcome="replied"'); $inbound($c4, 'hello after a while');
t($sends() === $b + 2, 'after the cooldown has passed the rule may answer again');
$pdo->exec('UPDATE automation_rules SET cooldown_minutes=0'); $inbound($c4, 'hello'); $inbound($c4, 'hello');
t($sends() === $b + 4, 'cooldown 0 keeps the old behaviour (answers every matching message)');
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');
$rule(['name' => 'First', 'phrases' => 'price', 'reply' => 'P1', 'priority' => 1, 'cooldown_minutes' => 60]); $rule(['name' => 'Second', 'phrases' => 'price', 'reply' => 'P2', 'priority' => 2, 'cooldown_minutes' => 60]);
$c5 = $chat($A, 'Fall'); $b = $sends(); $inbound($c5, 'price'); $inbound($c5, 'price');
$t = $sentTexts();
t($sends() === $b + 2 && $t[$b] === 'P1' && $t[$b + 1] === 'P2', 'when the best rule is on cooldown the next matching rule answers instead (never the same text twice)');

g('Welcome, away and business hours (timezone aware)');
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');
$rule(['rule_type' => 'welcome', 'reply' => 'Welcome to Malik Solution', 'phrases' => '']); $rule(['rule_type' => 'away', 'reply' => 'We are closed now', 'phrases' => '', 'cooldown_minutes' => 720]);
$c6 = $chat($A, 'Welcome'); $b = $sends(); $inbound($c6, 'good morning');
t($sends() === $b + 1 && $sentTexts()[$b] === 'Welcome to Malik Solution', 'a welcome rule answers a first message (inside hours)');
$inbound($c6, 'thanks');
t($sends() === $b + 1, 'a welcome rule never answers a second message');
$setHours('closed');
$c7 = $chat($A, 'Away'); $b = $sends(); $inbound($c7, 'anyone there'); $inbound($c7, 'hello??');
t($sends() === $b + 1 && $sentTexts()[$b] === 'We are closed now', 'outside business hours the away rule answers once; the welcome rule stays quiet and the repeat is held back by the cooldown');
$setHours('open'); $c8 = $chat($A, 'AwayOpen'); $b = $sends(); $inbound($c8, 'x'); $inbound($c8, 'y');
t(!in_array('We are closed now', array_slice($sentTexts(), $b), true), 'the away rule stays silent during business hours');
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');
$k = ['timezone' => 'Asia/Karachi', 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00'];
$mon10k = gmmktime(5, 0, 0, 3, 2, 2026); // Monday 2026-03-02 05:00 UTC = 10:00 in Karachi = 00:00 in New York
t(R::isOpen($mon10k, $k) === true && R::isOpen($mon10k, ['timezone' => 'America/New_York'] + $k) === false, 'the same instant is open in Karachi (10:00) and closed in New York (00:00): the configured timezone decides');
t(R::isOpen(gmmktime(5, 0, 0, 3, 7, 2026), $k) === false && R::isOpen(gmmktime(13, 30, 0, 3, 2, 2026), $k) === false, 'a Saturday and a Monday evening (18:30 local) are closed');
$night = ['start' => '22:00', 'end' => '06:00', 'days' => [1, 2, 3, 4, 5, 6, 7]] + $k;
t(R::isOpen(gmmktime(18, 0, 0, 3, 2, 2026), $night) === true && R::isOpen(gmmktime(7, 0, 0, 3, 2, 2026), $night) === false, 'an overnight shift (22:00-06:00) is open at 23:00 and closed at 12:00');
$rule(['name' => 'Inside', 'phrases' => 'visit', 'reply' => 'IN', 'hours_scope' => 'inside']); $rule(['name' => 'Outside', 'phrases' => 'visit', 'reply' => 'OUT', 'hours_scope' => 'outside']);
$sim = fn(array $x = []) => R::simulate($x + ['text' => 'visit', 'channel_id' => $A, 'first_contact' => false, 'ts' => time()]);
$setHours('open'); $o1 = $sim(); $setHours('closed'); $o2 = $sim(); $setHours('open');
t($o1['reply'] === 'IN' && $o2['reply'] === 'OUT', 'rules limited to inside / outside business hours follow the clock');
t(R::saveHours(['timezone' => 'Mars/Base', 'hours_start' => '09:00', 'hours_end' => '18:00', 'days' => [1]]) !== null && R::saveHours(['timezone' => 'Asia/Karachi', 'hours_start' => '9am', 'hours_end' => '18:00', 'days' => [1]]) !== null
  && R::saveHours(['timezone' => 'Asia/Karachi', 'hours_start' => '09:00', 'hours_end' => '09:00', 'days' => [1]]) !== null && R::saveHours(['timezone' => 'Asia/Karachi', 'hours_start' => '09:00', 'hours_end' => '18:00', 'days' => []]) !== null, 'invalid timezone, time, equal times and no working day are all refused');
t(R::saveHours(['timezone' => 'Asia/Dubai', 'hours_start' => '08:30', 'hours_end' => '17:30', 'days' => ['1', '2', '9']]) === null && Setting::get('timezone') === 'Asia/Dubai' && Setting::get('hours_days') === '1,2' && Setting::get('hours_start') === '08:30', 'valid hours and timezone are saved (junk weekdays dropped)');
$setHours('open');
$pdo->exec('DELETE FROM automation_rules'); $pdo->exec('DELETE FROM rules_log');

g('Web: pages, permissions, saving, simulation');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules'");
t($web('adm', 'GET', '/automation/rules')['code'] === 200 && $web('mgrA', 'GET', '/automation/rules')['code'] === 403 && $web('agA', 'GET', '/automation/rules')['code'] === 403, 'only administrators can open the Rules Assistant page');
$formPost = fn(string $who, string $path, array $f) => http('POST', "$APP$path", ['jar' => $S[$who]['jar'], 'form' => $f + ['_csrf' => $S[$who]['csrf']]]);
$r = $formPost('adm', '/automation/rules/save', ['name' => 'FAQ fees', 'rule_type' => 'faq', 'phrases' => "fee\nfees\nfees kitni hai", 'match_type' => 'word', 'reply' => 'Fees start at 5000 PKR per month.', 'priority' => 20, 'hours_scope' => 'any', 'cooldown_minutes' => 60, 'channel_id' => 0]);
$rid = (int)$one("SELECT id FROM automation_rules WHERE name='FAQ fees'");
t($r['code'] === 302 && $rid > 0 && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='automation.rule.create'") === 1, 'creating a rule through the form works and is audited');
t($formPost('mgrA', '/automation/rules/save', ['phrases' => 'x', 'reply' => 'y'])['code'] === 403 && $formPost('agA', '/automation/rules/enable', ['id' => $rid])['code'] === 403 && (int)$one('SELECT COUNT(*) FROM automation_rules') === 1, 'a manager and an agent cannot create or toggle rules (403)');
$noCsrf = http('POST', "$APP/automation/rules/save", ['jar' => $S['adm']['jar'], 'form' => ['phrases' => 'z', 'reply' => 'z']]);
t($noCsrf['code'] !== 302 && (int)$one('SELECT COUNT(*) FROM automation_rules') === 1, 'without the CSRF token nothing is saved');
$formPost('adm', '/automation/rules/save', ['id' => $rid, 'name' => 'FAQ fees', 'rule_type' => 'faq', 'phrases' => 'fee', 'match_type' => 'word', 'reply' => 'Updated', 'priority' => 20, 'hours_scope' => 'any', 'cooldown_minutes' => 60, 'channel_id' => 0]);
t((int)$one('SELECT COUNT(*) FROM automation_rules') === 1 && $one('SELECT reply FROM automation_rules WHERE id=?', [$rid]) === 'Updated' && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='automation.rule.update'") === 1, 'editing through the form updates the rule (audited)');
$formPost('adm', '/automation/rules/enable', ['id' => $rid]);
t((int)$one('SELECT active FROM automation_rules WHERE id=?', [$rid]) === 0, 'a rule can be disabled from the page');
$formPost('adm', '/automation/rules/enable', ['id' => $rid]);
t((int)$one('SELECT active FROM automation_rules WHERE id=?', [$rid]) === 1, '... and enabled again');
$page = $web('adm', 'GET', '/automation/rules')['body'];
t(str_contains($page, 'FAQ fees') && str_contains($page, 'simForm') && str_contains($page, 'rules.js'), 'the page lists the rule and has the test form');
$h = $formPost('adm', '/automation/rules/hours', ['timezone' => 'Nowhere/Land', 'hours_start' => '09:00', 'hours_end' => '18:00', 'days' => [1]]);
t($h['code'] === 302 && Setting::get('timezone') !== 'Nowhere/Land', 'an invalid timezone submitted through the form is refused');
$pdo->exec('DELETE FROM rules_log');
$b = $sends(); $nl = (int)$one('SELECT COUNT(*) FROM rules_log'); $nm = (int)$one('SELECT COUNT(*) FROM messages');
$s1 = $web('adm', 'POST', '/automation/rules/test', ['text' => 'fee kitni hai?', 'channel_id' => $A]);
t($s1['code'] === 200 && $s1['json']['reply'] === 'Updated' && $s1['json']['rule']['id'] === $rid && $s1['json']['matched'] === 'fee' && $s1['json']['trace'][0]['result'] === 'winner', 'simulation: reports the rule that would answer, the matched phrase and the reply');
$s2 = $web('adm', 'POST', '/automation/rules/test', ['text' => 'something unrelated', 'channel_id' => $A]);
t($s2['json']['no_match'] === true && $s2['json']['reply'] === null && str_contains($s2['json']['no_match_action'], 'human'), 'simulation: no match is reported, with what happens next');
Setting::set(['hours_start' => '09:00', 'hours_end' => '18:00', 'hours_days' => '1,2,3,4,5']);
$s3 = $web('adm', 'POST', '/automation/rules/test', ['text' => 'fee', 'channel_id' => $B, 'at' => '2026-03-07T11:00']);
$s3b = $web('adm', 'POST', '/automation/rules/test', ['text' => 'fee', 'channel_id' => $B, 'at' => '2026-03-02T11:00']);
$setHours('open');
t($s3['code'] === 200 && $s3['json']['open_now'] === false && $s3b['json']['open_now'] === true, 'simulation: a chosen date/time is evaluated in the business timezone (Saturday 11:00 closed, Monday 11:00 open)');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=$B"); $s4 = $web('adm', 'POST', '/automation/rules/test', ['text' => 'fee', 'channel_id' => $B])['json']; $pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules' WHERE id=$B");
t(count($s4['notes']) >= 1 && str_contains(implode(' ', $s4['notes']), 'would not run'), 'simulation warns when the chosen number is not in Rules mode');
t($web('adm', 'POST', '/automation/rules/test', ['text' => ''])['code'] === 422 && $web('adm', 'POST', '/automation/rules/test', ['text' => 'a', 'at' => 'garbage'])['code'] === 422 && $web('agA', 'POST', '/automation/rules/test', ['text' => 'fee'])['code'] === 403, 'simulation: empty text and a bad date are 422, an agent is 403');
t($sends() === $b && (int)$one('SELECT COUNT(*) FROM rules_log') === $nl && (int)$one('SELECT COUNT(*) FROM messages') === $nm, 'simulation sent nothing to the customer API, wrote no log row and stored no message');
$old = http('POST', "$APP/automation/rules", ['jar' => $S['adm']['jar'], 'form' => ['_csrf' => $S['adm']['csrf'], 'keyword' => 'oldform', 'reply' => 'old', 'match_type' => 'contains', 'channel_id' => 0]]);
t($old['code'] === 302 && (int)$one("SELECT COUNT(*) FROM automation_rules WHERE keyword='oldform'") === 1 && $web('adm', 'GET', '/automation')['code'] === 200, 'the existing Automation page and its rule form keep working');
$formPost('adm', '/automation/rules/remove', ['id' => (int)$one("SELECT id FROM automation_rules WHERE keyword='oldform'")]);
t((int)$one("SELECT COUNT(*) FROM automation_rules WHERE keyword='oldform'") === 0, 'a rule can be deleted');

g('Log of matches');
$pdo->exec('DELETE FROM rules_log'); $c9 = $chat($A, 'Logged'); $inbound($c9, 'fee please'); $inbound($c9, 'random question');
$l = $log($c9['conv']);
t(count($l) === 2 && $l[0]['rule_name'] === 'FAQ fees' && $l[0]['matched'] === 'fee' && (int)$l[0]['reply_message_id'] > 0 && $l[1]['outcome'] === 'no_match', 'the log records which rule matched which message, the phrase, the reply message and the misses');
$pg = $web('adm', 'GET', '/automation/rules')['body'];
t(str_contains($pg, 'FAQ fees') && str_contains($pg, 'no match') && str_contains($pg, '#' . $c9['conv']), 'the log is shown on the page');
$dupe = false; try { $pdo->exec("INSERT INTO rules_log (conversation_id,message_id,rule_key,outcome,created_at) SELECT conversation_id,message_id,rule_key,'replied',NOW() FROM rules_log LIMIT 1"); } catch (PDOException $e) { $dupe = true; }
t($dupe, 'the database itself refuses a second decision for the same message and rule');
t((int)$one('SELECT COUNT(*) FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE a.source="rules"') >= 1, 'every automatic reply still shows up as a task of the Rules Assistant agent');

g('Message templates and protected parts are untouched');
t((int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='message_templates'") === 1 && !str_contains(file_get_contents($root . '/app/Services/RulesAssistantService.php') . file_get_contents($root . '/app/Controllers/RulesAssistantController.php'), 'message_templates'), 'the Rules Assistant never reads or writes the message template system');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Controllers/N8nController.php app/Services/ConversationService.php app/Services/WebhookService.php app/Controllers/AuthController.php app/Controllers/TemplateController.php app/Models/Template.php public/webhooks public/index.php') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'protected files (N8nService, N8nController, ConversationService, webhooks, templates, public/index.php) are unchanged');
t(!str_contains((string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"), substr((string)$env['N8N_WEBHOOK_SECRET'], 0, 14)), 'no secret appears in the app server output');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
