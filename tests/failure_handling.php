<?php
/**
 * Failure handling: Meta unreachable, closed 24-hour window, an incoming delivery that fails to process (retry once, never twice),
 * and a send that died half-way. Throw-away DB, local app, Graph API test double.
 *
 *   php tests/failure_handling.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8301; $PM = 8300;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_failure')) . '_failure_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/failure_' . $rand(4); mkdir($tmp . '/mock', 0775, true);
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
echo "Failure handling\n  database: $dbName (throw-away) · app :$PA · Graph API test double :$PM\n";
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
$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }
$A = $CH['A'];
$sends = fn() => array_values(array_filter($mock('log') ?? [], fn($e) => ($e['kind'] ?? '') === 'message'));
$waValue = fn(array $ch, array $extra) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => $ch['waba'], 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => $ch['display'], 'phone_number_id' => $ch['pnid']]] + $extra]]]]];
$in = fn(array $ch, string $from, string $wamid, string $text) => $waValue($ch, ['contacts' => [['profile' => ['name' => 'Test Customer'], 'wa_id' => $from]], 'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string)time(), 'type' => 'text', 'text' => ['body' => $text]]]]);
$signed = fn(array $p) => http('POST', "$APP/webhooks/whatsapp.php", ['raw' => json_encode($p), 'headers' => ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', json_encode($p), $APPSECRET)]]);
$CUST = '923335550101';
$signed($in($A, $CUST, 'wamid.FH.1', 'hello')); $run([$php, 'cron/process_webhooks.php']);
$conv = (int)$one('SELECT id FROM conversations WHERE channel_id=?', [$A['id']]);
$mock('inbound', ['pnid' => $A['pnid'], 'to' => $CUST]);

g('A failed Meta response never loses the agent\'s message');
$r = $web('adm', 'POST', '/api/send', ['conversation_id' => $conv, 'text' => 'first reply']);
t($r['code'] === 200 && ($r['json']['message']['status'] ?? '') === 'sent', 'baseline: a reply goes out and is "sent"');
// -- Meta not reachable at all (connection refused)
$mockProc = $procs[0]; $st = proc_get_status($mockProc);
if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int)$st['pid'] . ' >NUL 2>&1'); else proc_terminate($mockProc);
usleep(800000);
$r = $web('adm', 'POST', '/api/send', ['conversation_id' => $conv, 'text' => 'while Meta is down']);
$row = $pdo->query("SELECT id,status,error_message,wamid FROM messages WHERE message_body='while Meta is down'")->fetch();
t($r['code'] >= 400 && ($r['json']['ok'] ?? true) === false && ($r['json']['message']['status'] ?? '') === 'failed', 'Meta unreachable: the API answers with an error and the message comes back as "failed"');
t($row && $row['status'] === 'failed' && $row['wamid'] === null && (string)$row['error_message'] !== '', 'the message is KEPT in the database as failed, with a reason and no WhatsApp id');
t(!str_contains((string)$row['error_message'], $A['token']) && !str_contains($r['body'], $A['token']), 'neither the stored reason nor the API answer contains the access token');
$th = $web('adm', 'GET', "/api/messages?conversation_id=$conv");
t(str_contains($th['body'], 'while Meta is down') && str_contains($th['body'], '"failed"'), 'the thread shows the failed message with its status (the agent sees it was not delivered)');
t((int)$one("SELECT COUNT(*) FROM messages WHERE message_body='while Meta is down'") === 1, 'exactly one row for it (no duplicate created by the error path)');
// -- Meta back
$start([$php, '-S', "127.0.0.1:$PM", $root . '/tests/mock_graph.php'], "$tmp/mock2.out");
for ($i = 0, $up = false; $i < 40 && !$up; $i++) { $c = curl_init("http://127.0.0.1:$PM/__control/log"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); }
t($up, 'the Graph API test double is back');
$mock('inbound', ['pnid' => $A['pnid'], 'to' => $CUST]);
$r = $web('adm', 'POST', '/api/send', ['conversation_id' => $conv, 'text' => 'after recovery']);
t($r['code'] === 200 && ($r['json']['message']['status'] ?? '') === 'sent', 'after Meta recovers, a new message sends normally');
t((int)$one("SELECT COUNT(*) FROM messages WHERE message_body='while Meta is down' AND status='failed'") === 1 && !array_filter($sends(), fn($e) => str_contains(json_encode($e), 'while Meta is down')), 'the failed message was NOT silently re-sent later (an agent decides; no surprise duplicates)');

g('24-hour window: refused before anything is sent');
$pdo->prepare('UPDATE conversations SET last_inbound_at=NOW() - INTERVAL 30 HOUR WHERE id=?')->execute([$conv]);
$n = count($sends());
$r = $web('adm', 'POST', '/api/send', ['conversation_id' => $conv, 'text' => 'too late']);
t($r['code'] >= 400 && count($sends()) === $n && (int)$one("SELECT COUNT(*) FROM messages WHERE message_body='too late'") === 0, 'a free-form message outside the window is refused (4xx), Meta is not called, nothing is stored');
$pdo->prepare('UPDATE conversations SET last_inbound_at=NOW() WHERE id=?')->execute([$conv]);

g('Incoming webhook that fails to process is kept and retried, once');
$pdo->exec("CREATE TRIGGER fh_block BEFORE INSERT ON messages FOR EACH ROW BEGIN IF NEW.wamid='wamid.FH.RETRY' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated database failure'; END IF; END");
$r = $signed($in($A, $CUST, 'wamid.FH.RETRY', 'please retry me'));
$ev = $pdo->query("SELECT id,processing_status,retry_count,error_message FROM webhook_events WHERE payload_json LIKE '%wamid.FH.RETRY%'")->fetch();
t($r['code'] === 200 && $ev, 'Meta still gets 200 and the raw delivery is stored first, although processing hits a database failure');
t($ev && $ev['processing_status'] !== 'processed' && (int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.FH.RETRY'") === 0, 'the event stays unprocessed (pending/failed) and no half-written message exists (' . ($ev['processing_status'] ?? '?') . ')');
$pdo->exec('DROP TRIGGER fh_block');
$pdo->prepare("UPDATE webhook_events SET next_attempt_at=NOW() - INTERVAL 1 SECOND, processing_status='pending' WHERE id=?")->execute([$ev['id']]);
$run([$php, 'cron/process_webhooks.php']); $run([$php, 'cron/process_webhooks.php']);
t((int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.FH.RETRY'") === 1 && (string)$one('SELECT processing_status FROM webhook_events WHERE id=?', [$ev['id']]) === 'processed', 'once the fault is gone the worker processes it: one message, event marked processed — two worker runs do not duplicate it');
t(str_contains($web('adm', 'GET', "/api/messages?conversation_id=$conv")['body'], 'please retry me'), 'the recovered message appears in the inbox');

g('A send that died half-way does not stay "pending" for ever');
$pdo->prepare("INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,timestamp,created_at,sent_by_user_id,sender_type) SELECT id,channel_id,contact_id,'out','text','crashed mid-send','pending',NOW(),NOW() - INTERVAL 20 MINUTE,?, 'agent' FROM conversations WHERE id=?")->execute([$U['adm'], $conv]);
$out = $run([$php, 'cron/maintenance.php']);
t((string)$one("SELECT status FROM messages WHERE message_body='crashed mid-send'") === 'failed', 'the maintenance job turns a 20-minute-old pending send (no WhatsApp id) into "failed" so the agent can see and redo it');

g('Scope');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Services/ConversationService.php app/Services/WebhookService.php app/Services/WhatsAppService.php public/webhooks') === '' && n8n_change_is_approved($root), 'no protected file was modified');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
