<?php
/**
 * Customer Support dashboard: every number is checked against fixtures with known answers, for each role.
 *
 *   php tests/message_lifecycle.php [--keep]
 *
 *   - throw-away database <DB_NAME>_dashboard_test, the real app on 127.0.0.1:8297, the Graph API TEST DOUBLE on 127.0.0.1:8296
 *     (tests/mock_graph.php enforces "this token belongs to this phone number"); nothing leaves 127.0.0.1; no real Meta / n8n call.
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8297; $PM = 8296;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_dashboard')) . '_dashboard_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/dashboard_' . $rand(4); mkdir($tmp . '/mock', 0775, true);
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
echo "Support dashboard · live numbers\n  database: $dbName (throw-away) · app :$PA · Graph API test double :$PM\n";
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
$U = ['root' => $mkUser('root', 'super_admin', []), 'adm' => $mkUser('adm', 'admin', []), 'agA' => $mkUser('agA', 'agent', [$CH['A']['id']]), 'agB' => $mkUser('agB', 'agent', [$CH['B']['id']]), 'idle' => $mkUser('idle', 'agent', [$CH['A']['id']])];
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
$A = $CH['A']; $B = $CH['B']; $n = 0;
$ct = function () use ($exec, &$n) { $n++; return $exec('INSERT INTO contacts (wa_id,name) VALUES (?,?)', ['92300000' . str_pad((string)$n, 4, '0', STR_PAD_LEFT), "Cust $n"]); };
$cv = fn(array $ch, string $status, ?int $agent, int $unread = 0) => $exec('INSERT INTO conversations (channel_id,contact_id,assigned_agent_id,status,unread_count,last_message_at,last_inbound_at,last_message_preview) VALUES (?,?,?,?,?,NOW(),NOW(),?)', [$ch['id'], $ct(), $agent, $status, $unread, 'hi']);
$msg = fn(int $conv, array $ch, string $dir, string $status, string $ts, ?int $by = null, int $auto = 0) => $exec("INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,timestamp,sent_by_user_id,is_auto,sender_type) VALUES (?,?,(SELECT contact_id FROM conversations WHERE id=?),?,'text','x',?,?,?,?,?)",
    [$conv, $ch['id'], $conv, $dir, $status, $ts, $by, $auto, $dir === 'in' ? 'customer' : ($auto ? 'automation' : 'agent')]);
$ago = fn(string $i) => (new DateTime("-$i"))->format('Y-m-d H:i:s');

// ---- fixtures with known answers --------------------------------------------------------------------------------------------
// Campus A: 3 open (a1 unassigned unread 2, a2 agA unread 1, a3 agA), 2 pending (a4 agA, a5 unassigned), 1 resolved (a6 agA)   → 6
// Campus B: 2 open (b1 agB unread 3, b2 unassigned), 1 resolved (b3 unassigned)                                                  → 3
$a1 = $cv($A, 'open', null, 2); $a2 = $cv($A, 'open', $U['agA'], 1); $a3 = $cv($A, 'open', $U['agA']);
$a4 = $cv($A, 'pending', $U['agA']); $a5 = $cv($A, 'pending', null); $a6 = $cv($A, 'closed', $U['agA']);
$b1 = $cv($B, 'open', $U['agB'], 3); $b2 = $cv($B, 'open', null); $b3 = $cv($B, 'closed', null);
// failed sends: A 1 in the last 24 h + 1 three days ago; B 1 in the last 24 h. A failed INBOUND-looking row and a failed internal state must not count as outgoing.
$msg($a3, $A, 'out', 'failed', $ago('2 HOUR'), $U['agA']); $msg($a3, $A, 'out', 'failed', $ago('3 DAY'), $U['agA']); $msg($b1, $B, 'out', 'failed', $ago('1 HOUR'), $U['agB']);
$msg($a3, $A, 'out', 'sent', $ago('30 MINUTE'), $U['agA']);                       // sent today (A)
$msg($a3, $A, 'in', 'received', $ago('20 MINUTE'));                                // received today (A)
// first response: a1 customer 5h ago → human reply 120 s later (agA); a2 customer 6h ago → ONLY an automatic reply (must not count);
//                 b1 customer 4h ago → human reply 600 s later (agB); a5 customer 40 days ago → human reply 10 s later (outside the 30-day window)
$msg($a1, $A, 'in', 'received', $ago('5 HOUR')); $msg($a1, $A, 'out', 'sent', (new DateTime('-5 HOUR +120 SECOND'))->format('Y-m-d H:i:s'), $U['agA']);
$msg($a2, $A, 'in', 'received', $ago('6 HOUR')); $msg($a2, $A, 'out', 'sent', $ago('5 HOUR 59 MINUTE'), null, 1);
$msg($b1, $B, 'in', 'received', $ago('4 HOUR')); $msg($b1, $B, 'out', 'sent', (new DateTime('-4 HOUR +600 SECOND'))->format('Y-m-d H:i:s'), $U['agB']);
$msg($a5, $A, 'in', 'received', $ago('40 DAY')); $msg($a5, $A, 'out', 'sent', (new DateTime('-40 DAY +10 SECOND'))->format('Y-m-d H:i:s'), $U['agA']);
// an agent-less manager scenario needs agent_see_unassigned = 1 (set above)

$dash = function (string $who) use ($web) { $r = $web($who, 'GET', '/'); preg_match_all('#<div class="stat-num"[^>]*>([^<]*)</div>\s*<div class="stat-label">([^<]*)</div>#', $r['body'], $m); return ['code' => $r['code'], 'body' => $r['body'], 'c' => array_combine($m[2], array_map('trim', $m[1]))]; };

g('Admin sees every number: counts match the database');
$d = $dash('adm'); $c = $d['c'];
t($d['code'] === 200, 'the dashboard opens');
t($c['Total conversations'] === '9', 'total conversations = 9 (6 + 3)');
t($c['Open'] === '5' && $c['Pending'] === '2' && $c['Resolved'] === '2', 'open 5, pending 2, resolved 2 — pending is no longer counted as open');
t((int)$c['Open'] + (int)$c['Pending'] + (int)$c['Resolved'] === (int)$c['Total conversations'], 'open + pending + resolved = total');
t($c['Unassigned'] === '3', 'unassigned = 3 (a1, a5, b2); a resolved unassigned chat (b3) is not counted');
t($c['Unread conversations'] === '3' && str_contains($d['body'], '6 unread messages'), 'unread = 3 conversations (not the 6 messages); the message total is shown beside it');
t($c['Failed to send (24h)'] === '2' && str_contains($d['body'], '3 failed in total'), 'failed to send = 2 in the last 24 h (A 1, B 1); the 3-day-old one is only in the total of 3');
t($c['Received today'] >= '1' && $c['Sent today'] >= '1' && $c['Sent today'] === (string)(int)$one("SELECT COUNT(*) FROM messages WHERE direction='out' AND status<>'failed' AND timestamp>=CURDATE()"), 'received / sent today come from message rows; failed sends are not "sent"');
t(str_contains($d['body'], '6m 0s') && str_contains($d['body'], '2 chats'), 'avg first response = (120 s + 600 s) / 2 = 6m 0s from 2 chats — the automatic-only chat and the 40-day-old chat are excluded');

g('Per agent');
t(preg_match('#<td>U agA</td><td class="text-end">2</td><td class="text-end">1</td><td class="text-end">1</td><td class="text-end">1</td>#', $d['body']) === 1, 'agent A: open 2, pending 1, resolved 1, unread 1');
t(preg_match('#<td>U agB</td><td class="text-end">1</td><td class="text-end">0</td><td class="text-end">0</td><td class="text-end">1</td>#', $d['body']) === 1, 'agent B: open 1, pending 0, resolved 0, unread 1');
t(str_contains($d['body'], '<td>U idle</td>') && !str_contains($d['body'], '<td>U adm</td>'), 'an agent with no chats still appears (0 load); an admin with none does not');
t(!str_contains($d['body'], 'Open chats per agent'), 'the old table (open only, unscoped) is gone');

g('Permissions: a Campus A agent sees only Campus A (own chats + unassigned, as in the inbox)');
$d = $dash('agA'); $c = $d['c'];
t($c['Total conversations'] === '6' && $c['Open'] === '3' && $c['Pending'] === '2' && $c['Resolved'] === '1', 'agent A: total 6, open 3, pending 2, resolved 1 — nothing from Campus B (b1..b3 are invisible)');
t($c['Unassigned'] === '2' && $c['Unread conversations'] === '2' && $c['Failed to send (24h)'] === '1' && str_contains($d['body'], '2 failed in total'), 'unassigned 2 (a1, a5), unread 2, failed 1 (24 h) / 2 in total — Campus B\'s failed send is not counted');
t(str_contains($d['body'], '2m 0s') && str_contains($d['body'], '1 chat'), 'avg first response = 2m 0s from 1 chat (Campus B\'s 10-minute reply is not mixed in)');
t(!str_contains($d['body'], 'Campus B') && !str_contains($d['body'], '<td>U agB</td>') && !str_contains($d['body'], 'Conversations per agent'), 'Campus B\'s number, its agent and the team table (no monitor permission) are not shown');

g('Permissions: a Campus B agent');
$d = $dash('agB'); $c = $d['c'];
t($c['Total conversations'] === '3' && $c['Open'] === '2' && $c['Resolved'] === '1' && $c['Pending'] === '0' && $c['Unassigned'] === '1' && $c['Unread conversations'] === '1', 'agent B: total 3, open 2, pending 0, resolved 1, unassigned 1, unread 1');
t(str_contains($d['body'], '10m 0s') && $c['Failed to send (24h)'] === '1', 'first response 10m 0s (own number only); failed 1');

g('The agent without chats and the "no data" case');
$d = $dash('idle'); $c = $d['c'];
t($c['Total conversations'] === '2' && $c['Unassigned'] === '2' && $c['Open'] === '1' && $c['Pending'] === '1' , 'an agent without chats of their own sees only the two unassigned Campus A chats (a1 open, a5 pending) — not agent A\'s 4 assigned chats');
$pdo->exec("DELETE FROM messages WHERE direction='out' AND is_auto=0 AND sent_by_user_id IS NOT NULL AND status<>'failed'");
$d = $dash('adm');
t(str_contains($d['body'], 'no answered chats in the last 30 days') && !str_contains($d['body'], '6m 0s'), 'with no human reply in 30 days the card says so ("—"); no number is invented');

g('Everything is counted live from the database');
$pdo->prepare("UPDATE conversations SET status='closed' WHERE id=?")->execute([$a3]);
$c = $dash('adm')['c'];
t($c['Open'] === '4' && $c['Resolved'] === '3' && $c['Total conversations'] === '9', 'resolving a chat moves it from Open to Resolved immediately; the total does not change');
t($web('agA', 'GET', '/inbox?filter=closed')['code'] === 200, 'the "Resolved" card link (inbox filter=closed) works');

$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' ' . $a));
g('Scope');
t(protected_changed($root, 'app/Services/ConversationService.php app/Controllers/N8nController.php app/Services/WebhookService.php public/webhooks') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'no protected file was modified');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
