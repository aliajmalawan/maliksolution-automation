<?php
/**
 * Human handover, phase 1: preferred agent, priority + answer time, PHP-authoritative pause, duplicate protection, Inbox notification records and
 * indicators, settings authorization, resume authorization (existing code paths only), migration 037 and its rollback.
 * Throw-away DB, mock Graph and n8n test doubles; nothing real is contacted and no WhatsApp message is sent to anyone.
 *
 *   php tests/handover_phase1.php          (DB_PORT may point at a temporary local MariaDB)
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8374; $PM = 8373; $PN = 8375;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_handover1_test';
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
echo "Human handover · phase 1\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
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
$act = fn(string $a, array $p = [], ?string $sig = null) => http('POST', "$APP/api/n8n/action", ['json' => ['action' => $a, 'params' => $p], 'headers' => ['X-Awan-Signature: ' . ($sig ?? $SECRET)]]);
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=" . (int)$CH['A']['id']);
$mkConv = function (string $name, string $wa) use ($exec, $CH): array {
    $ct = $exec('INSERT INTO contacts (wa_id,name,created_at) VALUES (?,?,NOW())', [$wa, $name]);
    $cv = $exec("INSERT INTO conversations (channel_id,contact_id,status,created_at) VALUES (?,?, 'open', NOW())", [$CH['A']['id'], $ct]);
    return ['conv' => $cv, 'contact' => $ct];
};
$seq = 0;
$msg = function (array $c, string $dir, string $sender, string $text) use ($exec, $CH, &$seq) {
    $seq++;
    return $exec("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type,timestamp) VALUES (?,?,?,?,?, 'text',?, 'sent',?, NOW() - INTERVAL ? SECOND)",
        [$c['conv'], $CH['A']['id'], $c['contact'], 'wamid.H' . $seq, $dir, $text, $sender, 1000 - $seq]);
};
$presence = fn(array $on) => $pdo->exec("UPDATE users SET presence='offline', last_seen_at=NOW() - INTERVAL 1 DAY") + $pdo->exec('UPDATE users SET presence="online", last_seen_at=NOW() WHERE id IN (' . implode(',', array_map('intval', $on ?: [0])) . ')');
$ev = fn(int $conv) => $all('SELECT * FROM handover_events WHERE conversation_id=? ORDER BY id', [$conv]);
$notes = fn(int $conv) => implode("\n", array_column($all('SELECT note FROM internal_notes WHERE conversation_id=?', [$conv]), 'note'));
$post = fn(string $who, string $path, array $f) => $web($who, 'POST', $path, $f);

$setting = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
$U['agA2'] = $mkUser('agA2', 'agent', [$CH['A']['id']]);
$U['dis'] = $mkUser('dis', 'agent', [$CH['A']['id']]); $pdo->exec("UPDATE users SET status='disabled' WHERE id=" . (int)$U['dis']);
$login = function (string $key) use (&$S, $APP, $PW, $tmp) {
    $jar = "$tmp/jar_$key.txt";
    $r = http('GET', "$APP/login", ['jar' => $jar]); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    http('POST', "$APP/login", ['jar' => $jar, 'form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => "$key@example.test", 'password' => $PW]]);
    $page = http('GET', "$APP/inbox", ['jar' => $jar]); preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $m2);
    $S[$key] = ['jar' => $jar, 'csrf' => html_entity_decode($m2[1] ?? '')];
};
$login('agA2');
$w2 = function (string $who, string $method, string $path, ?array $json = null) use (&$S, $APP) {
    return http($method, "$APP$path", ['jar' => $S[$who]['jar'], 'json' => $json ?? ($method === 'POST' ? [] : null),
        'headers' => ['X-CSRF-Token: ' . $S[$who]['csrf'], 'X-Requested-With: XMLHttpRequest', 'Accept: application/json']]);
};
$html = function (string $who, string $path) use (&$S, $APP) { return http('GET', "$APP$path", ['jar' => $S[$who]['jar']]); };
$HIRA = $U['agA']; $A2 = $U['agA2'];
$setPref = fn($v) => $pdo->prepare("INSERT INTO settings (skey,svalue) VALUES ('handover_preferred_user_id',?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)")->execute([(string)$v]);
$setKey = fn(string $k, string $v) => $pdo->prepare('INSERT INTO settings (skey,svalue) VALUES (?,?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)')->execute([$k, $v]);
$esc = fn(array $c, array $p = []) => $act('escalate', ['conversation_id' => $c['conv']] + $p);
$hv = fn(int $conv) => $all('SELECT * FROM handover_events WHERE conversation_id=? ORDER BY id', [$conv]);
$nt = fn(int $hid) => $all('SELECT * FROM handover_notifications WHERE handover_id=? ORDER BY id', [$hid]);
$isPaused = fn(int $conv) => (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$conv]);
$assignedTo = fn(int $conv) => $one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$conv]);
$online = fn(array $ids) => $presence($ids);
$cn = 0;
$chat = function (string $who, string $text = 'I need help with my invoice') use ($mkConv, $msg, &$cn) {
    $cn++; $c = $mkConv("$who $cn", '92300555' . str_pad((string)$cn, 4, '0', STR_PAD_LEFT)); $msg($c, 'in', 'customer', $text); return $c;
};
$prefsApi = fn(string $who, array $f) => $w2($who, 'POST', '/handover/settings', $f);
$parallel = function (int $n, string $php) use ($root, $env) {
    $ps = [];
    for ($i = 0; $i < $n; $i++) { $pr = proc_open([PHP_BINARY, '-r', $php], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env); $ps[] = [$pr, $pipes]; }
    $out = [];
    foreach ($ps as [$pr, $pipes]) { $out[] = json_decode(trim((string)stream_get_contents($pipes[1])), true); stream_get_contents($pipes[2]); proc_close($pr); }
    return $out;
};

g('Migration 037');
t((int)$one("SELECT COUNT(*) FROM migrations WHERE name='037_handover_phase1.php'") === 1, 'the migration is recorded');
t((int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events' AND COLUMN_NAME IN ('priority','sla_due_at','acknowledged_at')") === 3, 'handover_events has priority, sla_due_at and acknowledged_at');
t((int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_notifications'") === 1, 'handover_notifications exists');
$again = $run([$php, 'database/migrate.php']);
t(str_contains($again, 'skip    037_handover_phase1.php') && !str_contains($again, 'applied '), 'running the migrations again is a no-op');
$def = (string)$one("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events' AND COLUMN_NAME='priority'");
t(trim($def, "'") === 'normal', 'old rows get priority normal by default');
$fk = false;
try { $pdo->exec("INSERT INTO handover_notifications (handover_id,kind,channel,recipient_user_id,status,created_at) VALUES (999999,'queued','inbox',0,'recorded',NOW())"); } catch (PDOException $x) { $fk = true; }
t($fk, 'a notification cannot exist without its handover (foreign key)');

g('Settings: authorization and validation');
$before = (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='handover.settings'");
t($prefsApi('agA', ['preferred_user_id' => (string)$HIRA, 'sla_urgent' => 5, 'sla_normal' => 30])['code'] >= 400 && $setting('handover_preferred_user_id') === '', 'an agent cannot save handover settings');
t($prefsApi('mgrA', ['preferred_user_id' => (string)$HIRA, 'sla_urgent' => 5, 'sla_normal' => 30])['code'] >= 400 && $setting('handover_preferred_user_id') === '', 'a manager without automation.manage cannot either');
$noCsrf = http('POST', "$APP/handover/settings", ['jar' => $S['adm']['jar'], 'json' => ['preferred_user_id' => (string)$HIRA], 'headers' => ['X-Requested-With: XMLHttpRequest']]);
t($noCsrf['code'] >= 400 && $setting('handover_preferred_user_id') === '', 'a request without the CSRF token is refused');
$unauth = http('POST', "$APP/handover/settings", ['json' => ['preferred_user_id' => (string)$HIRA], 'headers' => ['X-Requested-With: XMLHttpRequest']]);
t($unauth['code'] >= 300 && $setting('handover_preferred_user_id') === '', 'an anonymous request is refused');
foreach ([['999999', 'a user that does not exist'], [(string)$U['dis'], 'a disabled user'], [(string)$U['mgrA'], 'a user whose role cannot reply to customers'], ['abc', 'text instead of an id'], ['-3', 'a negative id']] as [$id, $what]) {
    $r = $prefsApi('adm', ['preferred_user_id' => $id, 'sla_urgent' => 5, 'sla_normal' => 30]);
    t($r['code'] === 422 && $setting('handover_preferred_user_id') === '', "$what is refused");
}
foreach ([[0, 30], [5, 0], [5, 1441], [40, 30], ['x', 30]] as [$u, $n]) t($prefsApi('adm', ['preferred_user_id' => '', 'sla_urgent' => $u, 'sla_normal' => $n])['code'] === 422, "answer times $u / $n are refused");
t($prefsApi('adm', ['preferred_user_id' => (string)$HIRA, 'sla_urgent' => 5, 'sla_normal' => 30])['code'] === 200 && $setting('handover_preferred_user_id') === (string)$HIRA && $setting('handover_sla_urgent_minutes') === '5', 'an admin can choose the preferred agent from the list');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='handover.settings'") === $before + 1 && str_contains((string)$one("SELECT details FROM audit_logs WHERE action='handover.settings' ORDER BY id DESC LIMIT 1"), 'preferred_user=' . $HIRA), 'the change is audit-logged');
$page = $html('adm', '/handover')['body'];
t(str_contains($page, 'Preferred human CSR agent') && str_contains($page, 'U agA') && !str_contains($page, 'agA@example.test'), 'the admin sees the dropdown with names only (no e-mail addresses)');
t(!str_contains($html('agA', '/handover')['body'], 'Save handover settings'), 'an agent does not see the settings form');
t($prefsApi('adm', ['preferred_user_id' => '', 'sla_urgent' => 5, 'sla_normal' => 30])['code'] === 200 && $setting('handover_preferred_user_id') === '', 'the choice can be cleared');
$src = file_get_contents($root . '/app/Models/Setting.php') . file_get_contents($root . '/app/Services/HandoverService.php') . file_get_contents($root . '/app/Controllers/HandoverController.php');
t(!preg_match('/handover_preferred_user_id\'\s*=>\s*\'[1-9]/', $src) && !preg_match('/(?i)hira.{0,40}[=>]\s*\d{1,5}\b/', $src), 'no user id is hardcoded anywhere');

g('Assignment: preferred agent');
$setPref($HIRA); $setKey('handover_sla_urgent_minutes', '5'); $setKey('handover_sla_normal_minutes', '30');
$busy = $chat('Busy'); $pdo->exec("UPDATE conversations SET assigned_agent_id=$HIRA WHERE id=" . (int)$busy['conv']);   // Hira has more open chats than the other agent
$online([$HIRA, $A2]);
$c = $chat('Online'); $r = $esc($c);
t($r['code'] === 200 && $r['json']['handover']['assignment'] === 'assigned' && (int)$assignedTo($c['conv']) === $HIRA && $isPaused($c['conv']) === 1, 'Hira online and eligible: the chat is assigned to Hira even though another agent has fewer chats');
t((int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=? AND agent_id=?', [$c['conv'], $HIRA]) === 1, 'the assignment went through the existing assign() (history row)');
$online([$A2]);
$c = $chat('Offline'); $r = $esc($c);
t($r['json']['handover']['assignment'] === 'queued' && $assignedTo($c['conv']) === null && $isPaused($c['conv']) === 1, 'Hira offline: the chat waits in the queue (still paused)');
t((int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=?', [$c['conv']]) === 0 && str_contains($notes($c['conv']), 'no other agent was assigned') && str_contains($notes($c['conv']), 'is offline'), 'no other agent was assigned although one is online, and the note says why');
$pdo->exec("UPDATE users SET presence='online', last_seen_at=NOW() - INTERVAL 10 MINUTE WHERE id=$HIRA"); $pdo->exec("UPDATE users SET presence='online', last_seen_at=NOW() WHERE id=$A2");
$c = $chat('Stale'); $r = $esc($c);
t($r['json']['handover']['assignment'] === 'queued' && $assignedTo($c['conv']) === null, 'a stale heartbeat counts as offline');
$online([$HIRA, $A2]);
$setPref('');
$c = $chat('NoPref'); $r = $esc($c);
t($r['code'] === 200 && $r['json']['handover']['assignment'] === 'assigned' && in_array((int)$assignedTo($c['conv']), [$HIRA, $A2], true), 'preferred agent not chosen: no error, the previous rule applies');
$setPref(99999999); $c = $chat('Missing'); $r = $esc($c);
t($r['code'] === 200 && $r['json']['handover']['assignment'] === 'queued' && $assignedTo($c['conv']) === null && str_contains($notes($c['conv']), 'missing or disabled'), 'preferred user id no longer exists: queued, nobody else assigned');
$setPref($U['dis']); $c = $chat('Disabled'); $r = $esc($c);
t($r['json']['handover']['assignment'] === 'queued' && $assignedTo($c['conv']) === null, 'preferred user disabled: queued');
$setPref($U['agB']); $c = $chat('Ineligible'); $r = $esc($c);
t($r['json']['handover']['assignment'] === 'queued' && $assignedTo($c['conv']) === null && str_contains($notes($c['conv']), 'not allowed to take chats on this number'), 'preferred user has no access to this number: queued');
$setPref($HIRA); $c = $chat('Kept'); $pdo->exec("UPDATE conversations SET assigned_agent_id=$A2 WHERE id=" . (int)$c['conv']); $r = $esc($c);
t($r['json']['handover']['assignment'] === 'kept' && (int)$assignedTo($c['conv']) === $A2, 'a chat that already has an agent stays with them');

g('Priority and answer time');
$setPref($HIRA); $online([$HIRA, $A2]);
$c = $chat('Normal'); $r = $esc($c); $e = $hv($c['conv'])[0];
t($r['json']['handover']['priority'] === 'normal' && $e['priority'] === 'normal' && (int)$one('SELECT TIMESTAMPDIFF(MINUTE, handover_at, sla_due_at) FROM handover_events WHERE id=?', [$e['id']]) === 30, 'default is normal with a 30 minute answer time');
$c = $chat('Urgent'); $r = $esc($c, ['priority' => 'urgent']); $e = $hv($c['conv'])[0];
t($r['json']['handover']['priority'] === 'urgent' && (int)$one('SELECT TIMESTAMPDIFF(MINUTE, handover_at, sla_due_at) FROM handover_events WHERE id=?', [$e['id']]) === 5 && $r['json']['handover']['sla_due_at'] !== null, 'urgent: 5 minutes');
$c = $chat('Flag'); $r = $esc($c, ['urgent_flag' => true]);
t($r['json']['handover']['priority'] === 'urgent', 'urgent_flag also makes it urgent');
$c = $chat('Junk'); $r = $esc($c, ['priority' => 'critical!!']);
t($r['json']['handover']['priority'] === 'normal', 'an unknown priority value is treated as normal');
$setKey('handover_sla_urgent_minutes', '7'); $c = $chat('Custom'); $r = $esc($c, ['priority' => 'urgent']);
t((int)$one('SELECT TIMESTAMPDIFF(MINUTE, handover_at, sla_due_at) FROM handover_events WHERE conversation_id=?', [$c['conv']]) === 7, 'the answer time follows the saved setting'); $setKey('handover_sla_urgent_minutes', '5');

g('Duplicates');
$c = $chat('Dup'); $r1 = $esc($c); $r2 = $esc($c); $r3 = $esc($c, ['priority' => 'urgent']);
$rows = $hv($c['conv']);
t(count($rows) === 1 && $r1['json']['handover'] !== null && $r2['json']['already_with_human'] === true && $r2['json']['handover'] === null, 'a second escalation creates no second handover');
t($r3['json']['priority_raised'] === true && $hv($c['conv'])[0]['priority'] === 'urgent' && count($hv($c['conv'])) === 1, 'an urgent repeat raises the existing handover to urgent (still one record)');
$due = $hv($c['conv'])[0]['sla_due_at'];
$r4 = $esc($c, ['priority' => 'normal']); $r5 = $esc($c, ['priority' => 'urgent']);
t($hv($c['conv'])[0]['priority'] === 'urgent' && $r5['json']['priority_raised'] === false && $hv($c['conv'])[0]['sla_due_at'] === $due, 'priority is never lowered and a second raise changes nothing');
t(count($nt((int)$rows[0]['id'])) === 1, 'one Inbox notification record per handover');
$dupKey = false;
try { $hid = (int)$rows[0]['id']; $pdo->exec("INSERT INTO handover_notifications (handover_id,kind,channel,recipient_user_id,status,created_at) VALUES ($hid,'queued','inbox',0,'recorded',NOW())"); $pdo->exec("INSERT INTO handover_notifications (handover_id,kind,channel,recipient_user_id,status,created_at) VALUES ($hid,'queued','inbox',0,'recorded',NOW())"); } catch (PDOException $x) { $dupKey = true; }
t($dupKey, 'the database refuses a second identical notification');
$c = $chat('Both'); $r = $esc($c, ['priority' => 'urgent', 'urgent_flag' => true, 'reason_code' => 'customer_asked']);
t($r['code'] === 200 && count($hv($c['conv'])) === 1 && $hv($c['conv'])[0]['priority'] === 'urgent', 'both flags together: one handover');

g('Atomic AI pause (parallel processes)');
$c = $chat('Race'); $cid = (int)$c['conv'];
$code = 'require "app/bootstrap.php"; echo json_encode(App\\Services\\N8nActionService::run("escalate", ["conversation_id" => ' . $cid . ', "priority" => "urgent", "reason_code" => "other"])[1]);';
$out = $parallel(6, $code);
$escalated = count(array_filter($out, fn($o) => is_array($o) && ($o['escalated'] ?? false) === true));
t(count(array_filter($out, 'is_array')) === 6 && $escalated === 1, 'six simultaneous escalations: exactly one performs the pause (' . $escalated . ')');
$hid = $hv($cid) ? (int)$hv($cid)[0]['id'] : 0;
t(count($hv($cid)) === 1 && $isPaused($cid) === 1 && (int)$one('SELECT COUNT(*) FROM handover_notifications WHERE handover_id=?', [$hid]) === 1 && (int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=?', [$cid]) <= 1, 'one handover, one notification, at most one assignment');
t($one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cid]) === 'ai_escalated', 'PHP set the pause (reason ai_escalated)');

g('Contract: nobody is told that a person was notified');
$c = $chat('Contract'); $r = $esc($c, ['priority' => 'urgent']);
t($r['json']['human_notified'] === false && $r['json']['inbox_notification'] === 'recorded' && isset($r['json']['handover']['priority'], $r['json']['handover']['sla_due_at']), 'the answer says human_notified:false and inbox_notification:recorded');
t(str_contains($act('list_actions')['json']['actions']['escalate'], 'human_notified:false'), 'list_actions tells n8n not to claim that a person was informed');

g('The AI cannot answer after the escalation');
$sc = (int)$c['conv']; $wa = (string)$one('SELECT wa_id FROM contacts WHERE id=?', [$c['contact']]);
t($act('csr_context', ['conversation_id' => $sc, 'limit' => 1])['json']['ai_may_reply'] === false, 'csr_context: ai_may_reply=false');
$pdo->exec("UPDATE conversations SET last_inbound_at=NOW() WHERE id=$sc"); $mock('inbound', ['pnid' => $CH['A']['pnid'], 'to' => $wa]);
$rep = http('POST', "$APP/api/n8n/reply", ['json' => ['reply_id' => 'evt-p1-0001:reply', 'conversation_id' => $sc, 'contact_id' => (int)$c['contact'], 'channel_id' => (int)$CH['A']['id'], 'phone' => $wa, 'text' => 'AI answer'], 'headers' => ["X-Awan-Signature: $SECRET"]]);
t($rep['code'] === 409 && $rep['json']['reason'] === 'paused' && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='ai'", [$sc]) === 0, 'the reply endpoint refuses (409 paused) and stores nothing');

g('Inbox notification records and indicators');
$online([$HIRA, $A2]); $setPref($HIRA);
$cm = $chat('Mine', 'CUSTOMER-PRIVATE-TEXT-777'); $esc($cm, ['priority' => 'urgent', 'reason_code' => 'complaint']);
$online([$A2]); $cq = $chat('Queued'); $esc($cq, ['reason_code' => 'other']); $online([$HIRA, $A2]);
$hm = $hv($cm['conv'])[0]; $hq = $hv($cq['conv'])[0];
$nm = $nt((int)$hm['id']); $nq = $nt((int)$hq['id']);
t(count($nm) === 1 && $nm[0]['kind'] === 'assigned' && (int)$nm[0]['recipient_user_id'] === $HIRA && $nm[0]['channel'] === 'inbox' && $nm[0]['status'] === 'recorded', 'a handover assigned to Hira has an Inbox notification record for Hira');
t(count($nq) === 1 && $nq[0]['kind'] === 'queued' && (int)$nq[0]['recipient_user_id'] === 0, 'a waiting handover has a queue notification record');
$api = fn(string $who) => $w2($who, 'GET', '/api/notifications');
$ids = fn(string $who) => array_column($api($who)['json']['handover']['items'] ?? [], 'id');
$a = $api('agA')['json']['handover'] ?? null;
$mine = array_values(array_filter($a['items'] ?? [], fn($i) => $i['id'] === (int)$hm['id']));
t($a && $a['count'] >= 2 && $a['urgent'] >= 1 && $mine && $mine[0]['mine'] === true && $mine[0]['urgent'] === true && str_contains($mine[0]['url'], 'tab=mine') && str_starts_with($mine[0]['title'], 'Urgent handover'), 'Hira sees her urgent handover and the queue');
t(!str_contains(json_encode($api('agA')['json']), 'CUSTOMER-PRIVATE-TEXT-777') && !str_contains(json_encode($api('agA')['json']), 'summary'), 'the indicator payload carries no customer message text');
t(!in_array((int)$hm['id'], $ids('agA2'), true) && in_array((int)$hq['id'], $ids('agA2'), true), 'another agent sees the queue but not a chat that belongs to Hira');
t((($api('agB')['json']['handover']['count'] ?? -1) === 0), 'an agent without access to the number sees nothing');
$unauth = http('GET', "$APP/api/notifications");
t($unauth['code'] !== 200 && !str_contains($unauth['body'], 'handover'), 'an anonymous request gets no handover data');
t(!in_array((int)$hm['id'], $ids('adm'), true), 'a supervisor does not see another agent\'s chat while it is within its answer time');
$pdo->exec("UPDATE handover_events SET sla_due_at=NOW() - INTERVAL 1 MINUTE WHERE id=" . (int)$hm['id']);
$ad = array_values(array_filter($api('adm')['json']['handover']['items'] ?? [], fn($i) => $i['id'] === (int)$hm['id']));
t($ad && $ad[0]['overdue'] === true && $api('adm')['json']['handover']['overdue'] >= 1 && $api('mgrA')['json']['handover']['overdue'] >= 1, 'supervisors (admin, manager) see it once the answer time has passed');
t(!in_array((int)$hm['id'], $ids('agA2'), true), 'a normal agent still does not');
$hp = $html('agA', '/handover');
t($hp['code'] === 200 && str_contains($hp['body'], 'overdue by') && str_contains($hp['body'], 'id="nav-handover"') && str_contains($hp['body'], 'not</b> reached') && str_contains($hp['body'], 'Not sent outside the Inbox'), 'the screen shows priority, the overdue time and the polling limit; the menu has the badge');
t((string)$one('SELECT status FROM handover_notifications WHERE handover_id=?', [$hm['id']]) === 'seen', 'opening the screen marks Hira\'s own notification as seen');
$pdo->exec("UPDATE conversations SET last_inbound_at=NOW() WHERE id=" . (int)$cm['conv']); $mock('inbound', ['pnid' => $CH['A']['pnid'], 'to' => $one('SELECT wa_id FROM contacts WHERE id=?', [$cm['contact']])]);
$sent = $w2('agA', 'POST', '/api/send', ['conversation_id' => (int)$cm['conv'], 'text' => 'Hello, I am looking into it']);
t($sent['code'] === 200 && !in_array((int)$hm['id'], $ids('agA'), true) && !in_array((int)$hm['id'], $ids('adm'), true), 'once the agent writes to the customer the indicator disappears (even for supervisors)');
$cl = $w2('agA2', 'POST', '/handover/claim', ['id' => (int)$hq['id']]);
t($cl['code'] === 200 && !in_array((int)$hq['id'], $ids('agA2'), true) && (string)$one('SELECT status FROM handover_notifications WHERE handover_id=?', [$hq['id']]) === 'resolved' && $one('SELECT acknowledged_at FROM handover_events WHERE id=?', [$hq['id']]) !== null, 'claiming resolves the notification and records the acknowledgement');

g('Resume: authorization in the existing code paths');
$cr = $chat('Resume1'); $esc($cr, ['reason_code' => 'complaint']); $hr = $hv($cr['conv'])[0];
$post = fn(string $who, int $id, array $f = []) => $w2($who, 'POST', '/handover/resume', ['id' => $id] + $f);
t($post('agB', (int)$hr['id'], ['confirm' => '1'])['code'] >= 400 && $isPaused($cr['conv']) === 1, 'an agent without access to the number cannot resume it');
t($post('agA2', (int)$hr['id'], ['confirm' => '1'])['code'] >= 400 && $isPaused($cr['conv']) === 1, 'another agent who cannot see the chat cannot resume it');
$unauth = http('POST', "$APP/handover/resume", ['json' => ['id' => (int)$hr['id'], 'confirm' => '1'], 'headers' => ['X-Requested-With: XMLHttpRequest']]);
t($unauth['code'] >= 300 && $isPaused($cr['conv']) === 1, 'an anonymous request cannot');
$rr = $post('adm', (int)$hr['id']);
t($rr['code'] === 422 && ($rr['json']['needs_confirmation'] ?? false) === true && $isPaused($cr['conv']) === 1, 'a complaint needs an explicit confirmation even for a supervisor');
$rr = $post('adm', (int)$hr['id'], ['confirm' => '1']);
t($rr['code'] === 200 && $isPaused($cr['conv']) === 0 && (string)$one('SELECT status FROM handover_events WHERE id=?', [$hr['id']]) === 'closed' && (string)$one('SELECT status FROM handover_notifications WHERE handover_id=?', [$hr['id']]) === 'resolved', 'a supervisor can resume with confirmation: AI resumed, handover closed, notification resolved');
t($act('csr_context', ['conversation_id' => (int)$cr['conv'], 'limit' => 1])['json']['ai_may_reply'] === true, 'only then may the AI answer again');
$online([$A2]); $cq2 = $chat('Resume2'); $esc($cq2, ['reason_code' => 'other']); $hq2 = $hv($cq2['conv'])[0]; $online([$HIRA, $A2]);
t($post('agA', (int)$hq2['id'], ['confirm' => '1'])['code'] === 403 && $isPaused($cq2['conv']) === 1, 'an agent who does not hold the chat cannot resume a waiting handover');
$cm2 = $chat('Resume3'); $esc($cm2, ['reason_code' => 'other']); $h3 = $hv($cm2['conv'])[0];
t((int)$assignedTo($cm2['conv']) === $HIRA && $post('agA', (int)$h3['id'])['code'] === 200 && $isPaused($cm2['conv']) === 0, 'the agent who holds the chat can resume a non-sensitive handover');
echo "  note (protected file, NOT changed here, separate approval): the Inbox 'Resume AI' button (/api/ai/resume) accepts any agent who may reply in the chat\n";

g('Urgent priority race (parallel processes, mixed priorities)');
$mixed = function (int $cid, array $priorities) use ($root, $env) {
    $ps = [];
    foreach ($priorities as $p) {
        $code = 'require "app/bootstrap.php"; echo json_encode(App\\Services\\N8nActionService::run("escalate", ["conversation_id" => ' . $cid . ', "priority" => "' . $p . '", "reason_code" => "other"])[1]);';
        $pr = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env); $ps[] = [$pr, $pipes];
    }
    $out = [];
    foreach ($ps as [$pr, $pipes]) { $out[] = json_decode(trim((string)stream_get_contents($pipes[1])), true); stream_get_contents($pipes[2]); proc_close($pr); }
    return $out;
};
$bad = [];
for ($round = 0; $round < 8; $round++) {
    $c = $chat("Round$round"); $cid = (int)$c['conv'];
    $out = $mixed($cid, $round % 2 ? ['normal', 'urgent', 'normal', 'urgent', 'normal', 'normal'] : ['normal', 'normal', 'urgent', 'normal', 'urgent', 'normal']);
    $h = $hv($cid); $won = count(array_filter($out, fn($o) => is_array($o) && ($o['escalated'] ?? false) === true));
    $nid = $h ? (int)$h[0]['id'] : 0;
    if (count($h) !== 1 || ($h[0]['priority'] ?? '') !== 'urgent' || $won !== 1 || count(array_filter($out, 'is_array')) !== 6 || (int)$one('SELECT COUNT(*) FROM handover_notifications WHERE handover_id=?', [$nid]) !== 1 || (int)$one('SELECT TIMESTAMPDIFF(MINUTE, handover_at, sla_due_at) FROM handover_events WHERE id=?', [$nid]) > 5) $bad[] = "round $round: " . count($h) . ' handover(s), priority ' . ($h[0]['priority'] ?? '-') . ", $won pause(s)";
}
t(!$bad, 'in 8 rounds of 6 simultaneous escalations (some urgent, some normal) the result is always one urgent handover, one pause, one notification ' . implode('; ', $bad));
$c = $chat('Recreate'); $pdo->prepare("UPDATE conversations SET ai_paused=1, ai_paused_reason='ai_escalated', ai_paused_at=NOW() WHERE id=?")->execute([$c['conv']]);
$r = $esc($c, ['priority' => 'urgent']);
t(count($hv($c['conv'])) === 1 && $hv($c['conv'])[0]['priority'] === 'urgent' && $r['json']['already_with_human'] === true, 'a chat paused by an escalation whose handover record is missing gets its record from the next escalation');
$c = $chat('Takeover'); $pdo->prepare("UPDATE conversations SET ai_paused=1, ai_paused_reason='agent_takeover', ai_paused_at=NOW() WHERE id=?")->execute([$c['conv']]);
$r = $esc($c, ['priority' => 'urgent']);
t(count($hv($c['conv'])) === 0 && $r['json']['already_with_human'] === true && $r['json']['handover'] === null, 'a chat a person already took over gets no handover record');

g('Inbox "Resume AI" button (/api/ai/resume): who may use it');
$setKey('agent_see_unassigned', '1'); $setPref($HIRA); $online([$HIRA, $A2]);
$rs = fn(string $who, array $c, array $f = []) => $w2($who, 'POST', '/api/ai/resume', ['conversation_id' => (int)$c['conv']] + $f);
$ch1 = $chat('InboxResume1'); $esc($ch1, ['reason_code' => 'other']);               // assigned to Hira, not sensitive
t((int)$assignedTo($ch1['conv']) === $HIRA && $rs('agB', $ch1)['code'] >= 400 && $rs('agA2', $ch1)['code'] >= 400 && $isPaused($ch1['conv']) === 1, 'other agents (no access / cannot see the chat) cannot resume it');
$unauth = http('POST', "$APP/api/ai/resume", ['json' => ['conversation_id' => (int)$ch1['conv']], 'headers' => ['X-Requested-With: XMLHttpRequest']]);
t($unauth['code'] >= 300 && $isPaused($ch1['conv']) === 1, 'an anonymous request cannot');
t($rs('mgrA', $ch1)['code'] >= 400 && $isPaused($ch1['conv']) === 1, 'a manager (no permission to reply) cannot use the button');
$r = $rs('agA', $ch1);
t($r['code'] === 200 && $isPaused($ch1['conv']) === 0 && (string)$one('SELECT status FROM handover_events WHERE conversation_id=?', [$ch1['conv']]) === 'closed', 'the agent who holds the chat can resume it; the handover closes at once');
$online([$A2]); $chq = $chat('InboxResume2'); $esc($chq, ['reason_code' => 'other']);   // waiting in the queue, unassigned, visible to agents (setting on)
$denied = $rs('agA2', $chq);
t($denied['code'] === 403 && $isPaused($chq['conv']) === 1 && (string)$one("SELECT COUNT(*) FROM audit_logs WHERE action='conversation.ai_resume_denied'") !== '0', 'an agent who can see a waiting chat but does not hold it is refused (403) and the refusal is audit-logged');
t($rs('agA', $chq)['code'] === 403 && $isPaused($chq['conv']) === 1, 'even Hira cannot resume a chat she does not hold');
$r = $rs('adm', $chq);
t($r['code'] === 200 && $isPaused($chq['conv']) === 0, 'a supervisor can resume any chat');
$online([$HIRA, $A2]); $chs = $chat('InboxResume3'); $esc($chs, ['reason_code' => 'complaint']);   // sensitive: confirmation required
$r = $rs('agA', $chs);
t($r['code'] === 422 && ($r['json']['needs_confirmation'] ?? false) === true && $isPaused($chs['conv']) === 1, 'a sensitive handover needs an explicit confirmation on this button too');
t($rs('agA', $chs, ['confirm' => '1'])['code'] === 200 && $isPaused($chs['conv']) === 0, 'and then it works');
$cto = $chat('InboxTakeover'); $pdo->exec("UPDATE conversations SET assigned_agent_id=$HIRA, ai_paused=1, ai_paused_reason='agent_takeover' WHERE id=" . (int)$cto['conv']);
t($rs('agA2', $cto)['code'] >= 400 && $isPaused($cto['conv']) === 1 && $rs('agA', $cto)['code'] === 200 && $isPaused($cto['conv']) === 0, 'a manual take-over can be released by its holder only (or a supervisor)');
$cun = $chat('InboxUnassigned'); $pdo->exec("UPDATE conversations SET ai_paused=1, ai_paused_reason='agent_takeover' WHERE id=" . (int)$cun['conv']);
t($rs('agA2', $cun)['code'] === 403 && $rs('adm', $cun)['code'] === 200, 'an unassigned paused chat can be released by a supervisor, not by an ordinary agent');

g('Indicators after the AI was resumed from the Inbox');
$pdo->exec('UPDATE handover_events SET acknowledged_at=NOW() WHERE acknowledged_at IS NULL');   // older cases would fill the 8-item list
$online([$HIRA, $A2]); $cst = $chat('Stale'); $esc($cst, ['priority' => 'urgent', 'reason_code' => 'other']); $hst = $hv($cst['conv'])[0];
t(in_array((int)$hst['id'], $ids('agA'), true), 'the urgent handover is counted for Hira');
$rs('agA', $cst);
t(!in_array((int)$hst['id'], $ids('agA'), true) && !in_array((int)$hst['id'], $ids('adm'), true), 'after the AI was resumed it no longer counts as waiting (no stale badge)');

g('Queue visibility is explained');
$pdo->exec('UPDATE handover_events SET acknowledged_at=NOW() WHERE acknowledged_at IS NULL');   // older cases would fill the 8-item list
$setKey('agent_see_unassigned', '0'); $online([$A2]); $cvq = $chat('Hidden'); $esc($cvq, ['reason_code' => 'other']); $hvq = $hv($cvq['conv'])[0]; $online([$HIRA, $A2]);
t(!in_array((int)$hvq['id'], $ids('agA'), true) && in_array((int)$hvq['id'], $ids('adm'), true), 'with "agents may see unassigned chats" off, a waiting handover is visible to supervisors only');
t(str_contains($html('adm', '/handover')['body'], 'cannot see waiting handovers') && !str_contains($html('agA', '/handover')['body'], 'cannot see waiting handovers'), 'the screen warns the people who can change the setting');
$setKey('agent_see_unassigned', '1');
t(in_array((int)$hvq['id'], $ids('agA'), true) && !str_contains($html('adm', '/handover')['body'], 'cannot see waiting handovers'), 'with the setting on, agents see it and the warning is gone');

g('Without migration 037 (rollback) and re-applying it');
$sqlFile = function (string $f) use ($pdo, $root) { foreach (array_filter(array_map('trim', explode(';', file_get_contents("$root/database/rollback/$f")))) as $sql) { $sql = trim(preg_replace('/^--.*$/m', '', $sql)); if ($sql !== '') $pdo->exec($sql); } };
$sqlFile('037_handover_phase1_down.sql');
t((int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events' AND COLUMN_NAME IN ('priority','sla_due_at','acknowledged_at')") === 0 && (int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_notifications'") === 0 && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='037_handover_phase1.php'") === 0 && $setting('handover_sla_urgent_minutes') === '', 'rollback removes the table, the three columns, the migration record and the settings');
t((int)$one('SELECT COUNT(*) FROM handover_events') > 0 && (int)$one('SELECT COUNT(*) FROM conversations WHERE ai_paused=1') > 0 && (int)$one('SELECT COUNT(*) FROM conversation_assignments') > 0, 'handovers, assignments and the AI pause state are untouched by the rollback');
$cx = $chat('Legacy'); $r = $esc($cx, ['priority' => 'urgent']);
t($r['code'] === 200 && $r['json']['escalated'] === true && $r['json']['handover'] !== null && $isPaused($cx['conv']) === 1 && count($hv($cx['conv'])) === 1, 'without 037 an escalation still pauses the AI and records the handover (old behaviour)');
t($html('adm', '/handover')['code'] === 200 && ($w2('adm', 'GET', '/api/notifications')['json']['ok'] ?? false) === true, 'the screen and the notification API still work');
$re = $run([$php, 'database/migrate.php']);
t(str_contains($re, 'applied 037_handover_phase1.php') && (int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events' AND COLUMN_NAME='priority'") === 1, 're-applying 037 restores the columns and the table');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
