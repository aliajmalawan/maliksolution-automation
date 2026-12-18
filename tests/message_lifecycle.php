<?php
/**
 * WhatsApp message lifecycle across TWO connected numbers (two campuses) — webhook → store → inbox → reply → delivery status — and
 * that the numbers stay isolated and no secret ever leaves the server.
 *
 *   php tests/message_lifecycle.php [--keep]
 *
 *   - throw-away database <DB_NAME>_lifecycle_test, the real app on 127.0.0.1:8295, the Graph API TEST DOUBLE on 127.0.0.1:8294
 *     (tests/mock_graph.php enforces "this token belongs to this phone number"); nothing leaves 127.0.0.1; no real Meta / n8n call.
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8295; $PM = 8294;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_lifecycle')) . '_lifecycle_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/lifecycle_' . $rand(4); mkdir($tmp . '/mock', 0775, true);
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
    'N8N_WEBHOOK_URL' => '', 'N8N_WEBHOOK_SECRET' => '', 'N8N_API_URL' => '', 'N8N_API_KEY' => '', 'SETUP_KEY' => '',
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
echo "WhatsApp message lifecycle · two numbers\n  database: $dbName (throw-away) · app :$PA · Graph API test double :$PM\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '020_')) exit("Migrations failed:\n$mig\n");
require_once $root . '/app/bootstrap.php';
$pdo = new PDO("mysql:host=127.0.0.1;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
$U = ['root' => $mkUser('root', 'super_admin', []), 'adm' => $mkUser('adm', 'admin', []), 'agA' => $mkUser('agA', 'agent', [$CH['A']['id']]), 'agB' => $mkUser('agB', 'agent', [$CH['B']['id']])];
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
$webhook = function (array|string $payload, ?string $secret = null, bool $sign = true) use ($APP, $APPSECRET): array {
    $raw = is_array($payload) ? json_encode($payload) : $payload; $h = [];
    if ($sign) $h[] = 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $raw, $secret ?? $APPSECRET);
    return http('POST', "$APP/webhooks/whatsapp.php", ['raw' => $raw, 'headers' => $h]);
};
$waValue = fn(array $ch, array $extra) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => $ch['waba'], 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => $ch['display'], 'phone_number_id' => $ch['pnid']]] + $extra]]]]];
$inbound = fn(array $ch, string $from, string $name, string $wamid, string $text, ?int $ts = null) => $waValue($ch, ['contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]], 'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string)($ts ?? time()), 'type' => 'text', 'text' => ['body' => $text]]]]);
$statusHook = fn(array $ch, string $wamid, string $status, string $to, ?int $ts = null) => $waValue($ch, ['statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string)($ts ?? time()), 'recipient_id' => $to]]]);
$worker = fn() => $run([$php, 'cron/process_webhooks.php']);
$sends = fn() => array_values(array_filter($mock('log') ?? [], fn($e) => ($e['kind'] ?? '') === 'message'));

$pass = 0; $fail = 0; $group = ''; $info = [];
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }
$CUST = '923335550001';   // the SAME customer writes to both campuses
$A = $CH['A']; $B = $CH['B'];

// =================================================================== 1. webhook receiving + validation
g('Meta webhook: verification, signature, durable storage, duplicates');
$v = http('GET', "$APP/webhooks/whatsapp.php?hub_mode=subscribe&hub_verify_token=$VERIFY&hub_challenge=12345");
t($v['code'] === 200 && $v['body'] === '12345', 'the verification handshake echoes the challenge for the right verify token');
t(http('GET', "$APP/webhooks/whatsapp.php?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=1")['code'] === 403, 'a wrong verify token is refused (403)');
$n0 = (int)$one('SELECT COUNT(*) FROM webhook_events');
t($webhook($inbound($A, $CUST, 'Customer One', 'wamid.BAD1', 'unsigned'), null, false)['code'] === 401 && $webhook($inbound($A, $CUST, 'Customer One', 'wamid.BAD2', 'wrong key'), 'not-the-app-secret')['code'] === 401, 'an unsigned or wrongly signed delivery is refused (401)');
t((int)$one('SELECT COUNT(*) FROM webhook_events') === $n0 && (int)$one('SELECT COUNT(*) FROM messages') === 0, 'a refused delivery stores nothing at all');
$body1 = json_encode($inbound($A, $CUST, 'Customer One', 'wamid.IN.A1', 'Hello campus A'));
t($webhook($body1)['code'] === 200 && $webhook($body1)['code'] === 200, 'a signed delivery is acknowledged (200) — twice (Meta retries)');
t((int)$one('SELECT COUNT(*) FROM webhook_events WHERE payload_json LIKE ?', ['%wamid.IN.A1%']) === 1, 'the identical body is stored once (event hash)');
$worker();
t((int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.IN.A1'") === 1 && (int)$one("SELECT COUNT(*) FROM webhook_events WHERE processing_status='processed'") >= 1, 'it is processed into exactly one message');
$webhook($inbound($A, $CUST, 'Customer One', 'wamid.IN.A1', 'Hello campus A', time() + 5)); $worker();   // a DIFFERENT body carrying the SAME message id
t((int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.IN.A1'") === 1, 'the same message id in a different payload still produces one message');

// =================================================================== 2. contact / conversation matching
g('Contact and conversation matching');
$convA = (int)$one('SELECT id FROM conversations WHERE channel_id=?', [$A['id']]);
t($convA > 0 && (int)$one('SELECT COUNT(*) FROM contacts WHERE wa_id=?', [$CUST]) === 1 && $one('SELECT name FROM contacts WHERE wa_id=?', [$CUST]) === 'Customer One', 'a new customer becomes one contact (digits-only WhatsApp id) with their profile name');
$m = $pdo->query("SELECT conversation_id, channel_id, direction, message_body, status FROM messages WHERE wamid='wamid.IN.A1'")->fetch();
t((int)$m['conversation_id'] === $convA && (int)$m['channel_id'] === $A['id'] && $m['direction'] === 'in' && $m['message_body'] === 'Hello campus A' && $m['status'] === 'received', 'the message is stored inbound, on Campus A\'s conversation');
$webhook($inbound($A, $CUST, 'Customer One', 'wamid.IN.A2', 'Second message')); $worker();
t((int)$one('SELECT COUNT(*) FROM conversations WHERE channel_id=?', [$A['id']]) === 1 && (int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convA]) === 2, 'a second message reuses the conversation and raises the unread count');
$webhook($inbound($B, $CUST, 'Customer One', 'wamid.IN.B1', 'Hello campus B')); $worker();
$convB = (int)$one('SELECT id FROM conversations WHERE channel_id=?', [$B['id']]);
t($convB > 0 && $convB !== $convA && (int)$one('SELECT COUNT(*) FROM contacts WHERE wa_id=?', [$CUST]) === 1, 'the same customer writing to Campus B: ONE contact, a SEPARATE conversation per number');
t((int)$one('SELECT conversation_id FROM messages WHERE wamid=?', ['wamid.IN.B1']) === $convB && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$convA]) === 2, 'each number\'s messages stay in that number\'s conversation');
$ghost = $webhook($inbound(['pnid' => '999000999', 'waba' => '123', 'display' => 'x'], '923339990000', 'Ghost', 'wamid.GHOST', 'to an unknown number')); $worker();
t($ghost['code'] === 200 && (int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.GHOST'") === 0 && (int)$one("SELECT COUNT(*) FROM webhook_events WHERE processing_status='ignored'") === 1, 'a delivery for an unknown phone_number_id is acknowledged but ignored (nothing stored in any inbox)');

// =================================================================== 3. inbox visibility
g('Inbox: each campus sees only its own number');
$ids = fn(array $r) => array_column($r['json']['items'] ?? [], 'id');
t($ids($web('agA', 'GET', '/api/conversations?filter=all')) === [$convA] && $ids($web('agB', 'GET', '/api/conversations?filter=all')) === [$convB], 'the Campus A agent lists only conversation A, the Campus B agent only B');
t(count($ids($web('adm', 'GET', '/api/conversations?filter=all'))) === 2 && $web('agA', 'GET', '/api/unread')['json']['unread'] === 2 && $web('agB', 'GET', '/api/unread')['json']['unread'] === 1, 'an Admin sees both; unread badges are counted per visible number only');
t($web('agA', 'GET', "/api/messages?conversation_id=$convB")['code'] === 404 && $web('agB', 'GET', "/api/messages?conversation_id=$convA")['code'] === 404, 'opening the other campus\'s conversation by id is refused (404)');
t(!str_contains($web('agA', 'GET', '/api/messages?conversation_id=' . $convA)['body'], 'Hello campus B'), 'Campus A\'s thread never contains Campus B\'s message');
$sr = $web('agA', 'GET', '/api/search?q=campus')['body'];
t(str_contains($sr, 'Hello campus A') && !str_contains($sr, 'Hello campus B'), 'global search finds Campus A text for A\'s agent and never Campus B text');
t(!str_contains($web('agA', 'GET', '/api/notifications')['body'], 'Hello campus B') && $web('agA', 'GET', "/api/statuses?conversation_id=$convB")['code'] === 404, 'notifications and delivery statuses are scoped too');
t($web('agA', 'GET', '/api/templates?channel_id=' . $B['id'])['code'] === 403 && $web('agA', 'POST', '/api/start', ['channel_id' => $B['id'], 'phone' => '923339998888'])['code'] === 403, 'an agent cannot use the other number (templates, start a chat → 403)');
$ct = (int)$one('SELECT id FROM contacts WHERE wa_id=?', [$CUST]);
$cp = $web('agA', 'GET', "/contacts/view?id=$ct");
t($cp['code'] === 200 && str_contains($cp['body'], 'Campus A') && !str_contains($cp['body'], 'Campus B'), 'the shared customer\'s contact page, opened by A\'s agent, lists only Campus A\'s conversation');
$pdo->prepare('UPDATE contacts SET notes=? WHERE id=?')->execute(['NOTE-WRITTEN-AT-CAMPUS-B', $ct]);
if (str_contains($web('agA', 'GET', "/contacts/view?id=$ct")['body'], 'NOTE-WRITTEN-AT-CAMPUS-B')) $info[] = 'FINDING: contacts.notes / name / e-mail belong to the CONTACT (one row per WhatsApp number), so a note written for the same customer at Campus B is visible to Campus A\'s agent on the contact page. Conversations and messages are NOT shared.';

// =================================================================== 4. reply through the correct number
g('Reply goes out through the number the conversation belongs to');
$mock('inbound', ['pnid' => $A['pnid'], 'to' => $CUST]); $mock('inbound', ['pnid' => $B['pnid'], 'to' => $CUST]);
$r = $web('agA', 'POST', '/api/send', ['conversation_id' => $convA, 'text' => 'Reply from A']);
t($r['code'] === 200 && ($r['json']['message']['status'] ?? '') === 'sent', 'the Campus A agent replies; the message is accepted (sent)');
$s1 = $sends(); $last = end($s1) ?: [];
t(count($s1) === 1 && ($last['pnid'] ?? null) === $A['pnid'] && ($last['token_hint'] ?? '') === 'AAAA' && ($last['to'] ?? '') === $CUST, 'Meta received it on Campus A\'s phone number, with Campus A\'s token, to the customer');
$wamidA = (string)$one("SELECT wamid FROM messages WHERE conversation_id=? AND direction='out'", [$convA]);
t(str_starts_with($wamidA, 'wamid.MOCK') && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction='out'", [$convA]) === 1 && (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$convA]) === $U['agA'], 'one outbound row with Meta\'s message id; replying claims the unassigned chat');
t($web('agA', 'POST', '/api/send', ['conversation_id' => $convB, 'text' => 'sneaky'])['code'] === 404 && count($sends()) === 1, 'the Campus A agent cannot send into Campus B\'s conversation — nothing reaches Meta');
$r = $web('agB', 'POST', '/api/send', ['conversation_id' => $convB, 'text' => 'Reply from B']);
$s2 = $sends(); $last = end($s2) ?: [];
t($r['code'] === 200 && count($s2) === 2 && ($last['pnid'] ?? null) === $B['pnid'] && ($last['token_hint'] ?? '') === 'BBBB', 'the Campus B agent\'s reply leaves through Campus B\'s number and token');
$wamidB = (string)$one("SELECT wamid FROM messages WHERE conversation_id=? AND direction='out'", [$convB]);
$pdo->prepare('UPDATE whatsapp_channels SET encrypted_access_token=? WHERE id=?')->execute([App\Services\EncryptionService::encrypt($B['token']), $A['id']]);   // simulate a wrongly configured token on A
$r = $web('adm', 'POST', '/api/send', ['conversation_id' => $convA, 'text' => 'with the wrong token']);
t($r['code'] === 502 && ($r['json']['message']['status'] ?? '') === 'failed' && (string)$one("SELECT status FROM messages WHERE id=?", [$r['json']['message']['id'] ?? 0]) === 'failed', 'Meta refusing the token (mock enforces token ↔ number) leaves a visible FAILED message, not a silent loss');
t(!str_contains((string)$one('SELECT error_message FROM messages WHERE id=?', [$r['json']['message']['id'] ?? 0]), $B['token']), 'the stored error text does not contain the token');
$pdo->prepare('UPDATE whatsapp_channels SET encrypted_access_token=? WHERE id=?')->execute([App\Services\EncryptionService::encrypt($A['token']), $A['id']]);

// =================================================================== 5. delivery status callbacks
g('Delivery status callbacks');
$webhook($statusHook($A, $wamidA, 'delivered', $CUST)); $webhook($statusHook($A, $wamidA, 'read', $CUST, time() + 2)); $worker();
t((string)$one('SELECT status FROM messages WHERE wamid=?', [$wamidA]) === 'read' && (string)$one('SELECT status FROM messages WHERE wamid=?', [$wamidB]) === 'sent', 'delivered → read updates Campus A\'s message only; Campus B\'s message is untouched');
$webhook($statusHook($A, $wamidA, 'delivered', $CUST, time() - 60)); $worker();
t((string)$one('SELECT status FROM messages WHERE wamid=?', [$wamidA]) === 'read', 'a late "delivered" never moves a read message backwards');
$log = $all('SELECT status FROM message_status_logs WHERE wamid=? ORDER BY id', [$wamidA]);
t(count($log) === 3 && array_column($log, 'status') === ['sent', 'delivered', 'read'], 'the status history keeps sent, delivered and read once each');
$webhook($statusHook($B, $wamidB, 'delivered', $CUST)); $webhook($statusHook($B, $wamidB, 'failed', $CUST, time() + 1)); $worker();
t((string)$one('SELECT status FROM messages WHERE wamid=?', [$wamidB]) === 'delivered', 'a late "failed" cannot undo a delivered message');
$webhook($statusHook($B, $wamidB, 'delivered', $CUST)); $webhook($statusHook($B, $wamidB, 'delivered', $CUST)); $worker();
t((int)$one('SELECT COUNT(*) FROM message_status_logs WHERE wamid=? AND status="delivered"', [$wamidB]) === 1, 'a repeated status callback does not duplicate the history');
$st = $web('agA', 'GET', "/api/statuses?conversation_id=$convA")['json']['items'] ?? [];
t(count($st) >= 1 && in_array('read', array_column($st, 'status'), true) && !in_array($wamidB, array_column($st, 'wamid'), true), 'the inbox status poll shows A\'s ticks and none of B\'s messages');

// =================================================================== 6. secrets
g('No access token or webhook secret is ever exposed');
$secrets = ['token A' => $A['token'], 'token B' => $B['token'], 'app secret' => $APPSECRET, 'verify token' => $VERIFY, 'app key' => $APPKEY,
            'encrypted blob A' => (string)$one('SELECT encrypted_access_token FROM whatsapp_channels WHERE id=?', [$A['id']])];
$pages = ['/', '/inbox', '/channels', '/integrations/whatsapp', '/integrations/n8n', '/logs/api', '/logs/webhooks', '/logs/audit', '/system', '/templates', '/contacts', '/agents', '/automation', '/reports', '/api/conversations?filter=all', "/api/messages?conversation_id=$convA", '/api/notifications'];
$leaks = [];
foreach (['root', 'adm', 'agA'] as $who) foreach ($pages as $p) { $body = $web($who, 'GET', $p)['body']; foreach ($secrets as $name => $val) if ($val !== '' && str_contains($body, $val)) $leaks[] = "$name in $who GET $p"; }
t(!$leaks, 'none of the secrets appears in any page or JSON the Super Admin, an Admin or an agent can open' . ($leaks ? ': ' . implode('; ', array_slice($leaks, 0, 3)) : ''));
$haystack = (string)$all('SELECT GROUP_CONCAT(CONCAT_WS(" ", endpoint, response_summary) SEPARATOR " ") x FROM api_logs')[0]['x'] . ' ' . (string)$all('SELECT GROUP_CONCAT(error_message SEPARATOR " ") x FROM webhook_events')[0]['x'] . ' ' . (string)$all('SELECT GROUP_CONCAT(error_message SEPARATOR " ") x FROM messages')[0]['x'];
foreach (glob($root . '/storage/logs/*.log') ?: [] as $f) $haystack .= ' ' . (string)@file_get_contents($f);
$bad = array_keys(array_filter($secrets, fn($v) => $v !== '' && str_contains($haystack, $v)));
t(!$bad, 'the API log, the webhook log, message errors and the application error log contain no secret' . ($bad ? ': ' . implode(', ', $bad) : ''));
$ch = $all('SELECT encrypted_access_token e FROM whatsapp_channels');
t(!str_contains($ch[0]['e'], $A['token']) && !str_contains($ch[1]['e'], $B['token']) && App\Services\EncryptionService::decrypt($ch[0]['e']) === $A['token'], 'tokens are stored encrypted, not in clear text');
t($web('adm', 'POST', '/channels/access-token', ['id' => $A['id']])['code'] === 403 && $web('agA', 'POST', '/channels/verify-token', ['id' => $A['id']])['code'] === 403 && $web('adm', 'POST', '/channels/app-secret', ['id' => $A['id']])['code'] === 403, 'revealing a token / app secret / verify token is refused for Admin and agents (Super Admin only)');
t($web('root', 'GET', '/channels')['code'] === 200 && !str_contains($web('root', 'GET', '/channels')['body'], $A['token']), 'even the Super Admin\'s channel page shows only the last characters of a token');

// =================================================================== 7. scope
g('Scope');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' ' . $a));
t(protected_changed($root, 'app/Services/WebhookService.php app/Services/ConversationService.php app/Services/WhatsAppService.php public/webhooks') === '', 'the webhook, conversation and WhatsApp sender code were not modified by this verification');

foreach ($info as $i) echo "\n  INFO $i\n";
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
