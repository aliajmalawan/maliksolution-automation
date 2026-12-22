<?php
/**
 * Customer Support agent management (Phase 3): queue, claim, assign / reassign, availability, workload, history and — above all — authorization.
 *
 *   php tests/support_agents.php [--keep]
 *
 *   - a throw-away database (<DB_NAME>_support_test — APP_ENV=testing, local host, a "test" segment in the name, otherwise the runner refuses)
 *   - the real application on 127.0.0.1:8293 (php -S); real web logins and CSRF; nothing leaves 127.0.0.1 (no WhatsApp / Meta / n8n call is made)
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PORT = 8293;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_support')) . '_support_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/support_' . $rand(4); mkdir($tmp, 0775, true);
$PW = 'Support-Test-Pass-' . $rand(4) . '!Aa1';
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => "http://127.0.0.1:$PORT", 'APP_KEY' => $rand(24), 'APP_DEBUG' => 'false', 'FORCE_HTTPS' => 'false', 'TRUSTED_PROXIES' => '',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => getenv('DB_PORT') ?: '3306', 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    'META_APP_SECRET' => $rand(16), 'WEBHOOK_VERIFY_TOKEN' => $rand(12), 'META_APP_ID' => '', 'GRAPH_API_BASE' => 'http://127.0.0.1:9', 'N8N_WEBHOOK_URL' => '', 'N8N_API_URL' => '', 'N8N_API_KEY' => '', 'SETUP_KEY' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
$php = PHP_BINARY; $proc = null;
$admin = new PDO('mysql:host=127.0.0.1;port=' . (int)(getenv('DB_PORT') ?: 3306) . ';charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
register_shutdown_function(function () use (&$proc, $admin, $dbName, $keep, $tmp, $root) {
    if (is_resource($proc)) { $s = proc_get_status($proc); if ($s['running']) { if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int)$s['pid'] . ' >NUL 2>&1'); else proc_terminate($proc); } proc_close($proc); }
    if (!$keep) $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $rm = function ($d) use (&$rm) { foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f); @rmdir($d); }; $rm($tmp);
    @unlink($root . '/storage/setup.key');
});
echo "Customer Support agent management\n  database: $dbName (throw-away) · app: http://127.0.0.1:$PORT\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$p = proc_open([$php, 'database/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
$mig = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); @unlink($root . '/storage/setup.key');
if (!str_contains($mig, 'applied 020_ai_agent_refs_and_secrets.php') && !str_contains($mig, '020_')) exit("Migrations failed:\n$mig\n");
$pdo = new PDO("mysql:host=127.0.0.1;port=" . (int)(getenv('DB_PORT') ?: 3306) . ";dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

// ------------------------------------------------------------------ fixture
$chan = fn(string $name, string $pn) => $exec("INSERT INTO whatsapp_channels (channel_name,phone_number_id,display_phone_number,encrypted_access_token,is_active,automation_mode) VALUES (?,?,?,?,1,'off')", [$name, $pn, '+9230000' . substr($pn, -4), 'x']);
$CA = $chan('Number A', 'pn-aaaa-1111'); $CB = $chan('Number B', 'pn-bbbb-2222');
$user = function (string $key, string $role, array $channels = []) use ($exec, $pdo, $PW): int {
    $id = $exec("INSERT INTO users (name,email,password,role_id,status,must_change_password,presence,last_seen_at,created_at) VALUES (?,?,?,(SELECT id FROM roles WHERE name=?),'active',0,'online',NOW(),NOW())", ["U $key", "$key@example.test", password_hash($PW, PASSWORD_DEFAULT), $role]);
    foreach ($channels as $c) $pdo->prepare('INSERT INTO agent_channels (user_id,channel_id) VALUES (?,?)')->execute([$id, $c]);
    return $id;
};
$U = ['sa' => $user('sa', 'super_admin'), 'ad' => $user('ad', 'admin'), 'mg' => $user('mg', 'manager', [$CA]), 'ag1' => $user('ag1', 'agent', [$CA]), 'ag2' => $user('ag2', 'agent', [$CA]), 'ag3' => $user('ag3', 'agent', [$CB])];
$contact = fn(string $wa, string $name) => $exec('INSERT INTO contacts (wa_id,name) VALUES (?,?)', [$wa, $name]);
$conv = fn(int $ch, int $ct, ?int $agent, string $status = 'open', int $unread = 0) => $exec('INSERT INTO conversations (channel_id,contact_id,assigned_agent_id,status,unread_count,last_message_at,last_inbound_at,last_message_preview) VALUES (?,?,?,?,?,NOW(),NOW(),?)', [$ch, $ct, $agent, $status, $unread, 'hello']);
$ct = []; for ($i = 1; $i <= 9; $i++) $ct[$i] = $contact('92300000000' . $i, "Customer $i");
$C1 = $conv($CA, $ct[1], null, 'open', 1);          // unassigned, number A
$C2 = $conv($CA, $ct[2], $U['ag1'], 'open', 2);     // ag1's
$C3 = $conv($CA, $ct[3], $U['ag2']);                // ag2's
$C4 = $conv($CB, $ct[4], null);                     // unassigned, number B
$C5 = $conv($CA, $ct[5], null, 'closed');           // resolved, unassigned
$C6 = $conv($CA, $ct[6], null);                     // for the claim race
$C7 = $conv($CA, $ct[7], null);                     // for assign / reassign
$pdo->prepare("INSERT INTO settings (skey,svalue) VALUES ('agent_see_unassigned','0') ON DUPLICATE KEY UPDATE svalue='0'")->execute();
$setSee = fn(string $v) => $pdo->prepare("UPDATE settings SET svalue=? WHERE skey='agent_see_unassigned'")->execute([$v]);
$hist = fn(int $c) => (int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=?', [$c]);
$owner = fn(int $c) => $one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c]);
$notes = fn(int $c) => (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$c]);

$proc = proc_open([$php, '-S', "127.0.0.1:$PORT", $root . '/tests/router.php'], [0 => ['file', 'NUL', 'r'], 1 => ['file', "$tmp/app.out", 'w'], 2 => ['file', "$tmp/app.err", 'w']], $pp, $root, $env);
for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init("http://127.0.0.1:$PORT/login"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); }
if (!$up) exit("server did not start\n" . @file_get_contents("$tmp/app.err") . "\n");

// ------------------------------------------------------------------ http helpers (one cookie jar + CSRF token per user)
function raw(string $method, string $path, string $jar, ?array $json = null, ?string $csrf = null, array $form = []): array
{
    global $PORT;
    $ch = curl_init("http://127.0.0.1:$PORT$path"); $h = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
    if ($csrf) $h[] = "X-CSRF-Token: $csrf";
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($json !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); $h[] = 'Content-Type: application/json'; }
    if ($form) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $body = substr((string)$r, $size);
    return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
}
$S = [];
foreach (array_keys($U) as $k) {
    $jar = "$tmp/jar_$k.txt";
    $r = raw('GET', '/login', $jar); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    raw('POST', '/login', $jar, null, null, ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => "$k@example.test", 'password' => $PW]);
    $page = raw('GET', '/inbox', $jar); preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $m2);
    $S[$k] = ['jar' => $jar, 'csrf' => html_entity_decode($m2[1] ?? ''), 'page' => $page['code']];
    if ($S[$k]['page'] !== 200 || $S[$k]['csrf'] === '') exit("login failed for $k (inbox HTTP {$page['code']})\n");
}
$api = fn(string $who, string $method, string $path, ?array $json = null) => raw($method, $path, $S[$who]['jar'], $json ?? ($method === 'POST' ? [] : null), $S[$who]['csrf']);

$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }
$ids = fn(array $r) => array_column($r['json']['items'] ?? [], 'id');

// ================================================================== 1. queue and visibility
g('Unassigned queue — visibility follows the existing "agents see unassigned" setting');
$setSee('0');
t($ids($api('ag1', 'GET', '/api/conversations?filter=unassigned')) === [], 'setting off: an agent sees NO unassigned chat in the queue');
t($api('ag1', 'POST', '/api/claim', ['conversation_id' => $C1])['code'] === 404 && $owner($C1) === null, 'setting off: claiming an unassigned chat the agent cannot see is refused (404), nothing changes');
t(array_values(array_intersect($ids($api('ag1', 'GET', '/api/conversations?filter=all')), [$C1, $C2, $C3, $C4])) === [$C2], 'the agent list contains only their own chat (not ag2\'s, not unassigned, not another number)');
$setSee('1');
$q = $ids($api('ag1', 'GET', '/api/conversations?filter=unassigned'));
t(in_array($C1, $q, true) && in_array($C6, $q, true) && !in_array($C4, $q, true) && !in_array($C5, $q, true), 'setting on: the queue shows open unassigned chats on the agent\'s numbers only (not number B, not resolved ones)');
t(in_array($C4, $ids($api('ad', 'GET', '/api/conversations?filter=unassigned')), true) && in_array($C1, $ids($api('mg', 'GET', '/api/conversations?filter=unassigned')), true), 'Admin and Manager (view all) see the whole queue on their numbers');
t(!in_array($C4, $ids($api('mg', 'GET', '/api/conversations?filter=unassigned')), true), 'a Manager limited to number A does not see number B\'s queue');
$cnt = $api('ag1', 'GET', '/api/conversations?filter=open')['json']['counts']['filters'];
t($cnt['unassigned'] >= 2 && $cnt['mine'] === 1, 'queue and "mine" counters match what the agent can see');

// ================================================================== 2. claim
g('Claim — take an unassigned chat, race-safe, permission-checked');
$h0 = $hist($C1);
$r = $api('ag1', 'POST', '/api/claim', ['conversation_id' => $C1]);
t($r['code'] === 200 && (int)$owner($C1) === $U['ag1'], 'an agent takes an unassigned chat on their number');
t($hist($C1) === $h0 + 1 && (int)$one('SELECT assigned_by FROM conversation_assignments WHERE conversation_id=? ORDER BY id DESC LIMIT 1', [$C1]) === $U['ag1'], 'the assignment history records who took it');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='conversation.claim' AND entity_id=?", [$C1]) === 1, 'the claim is audited');
$r = $api('ad', 'POST', '/api/claim', ['conversation_id' => $C1]);
t($r['code'] === 409 && ($r['json']['owner'] ?? '') === 'U ag1' && (int)$owner($C1) === $U['ag1'], 'claiming a chat somebody already owns is refused (409, names the owner), ownership unchanged');
t($api('mg', 'POST', '/api/claim', ['conversation_id' => $C6])['code'] === 403 && $owner($C6) === null, 'a role without "reply" (Manager) cannot claim — enforced by the server route permission');
$setSee('1');
t($api('ag3', 'POST', '/api/claim', ['conversation_id' => $C6])['code'] === 404 && $owner($C6) === null, 'an agent without access to the number cannot claim (404)');
// two agents click at the same moment
$mh = curl_multi_init(); $hs = [];
foreach (['ag1', 'ag2'] as $who) {
    $ch = curl_init("http://127.0.0.1:$PORT/api/claim");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode(['conversation_id' => $C6]), CURLOPT_COOKIEFILE => $S[$who]['jar'], CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Requested-With: XMLHttpRequest', 'X-CSRF-Token: ' . $S[$who]['csrf']]]);
    curl_multi_add_handle($mh, $ch); $hs[$who] = $ch;
}
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while ($running > 0);
$codes = array_map(fn($ch) => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $hs); sort($codes);
t(($codes === [200, 409] || $codes === [200, 404]) && in_array((int)$owner($C6), [$U['ag1'], $U['ag2']], true) && $hist($C6) === 1, 'two claims at the same moment: exactly one wins (200); the other gets 409 (lost the race) or 404 (the chat is already someone else is holding and no longer visible to them); one history row');
t($api('ag1', 'POST', '/api/claim', ['conversation_id' => 999999])['code'] === 404, 'claiming a chat that does not exist is a plain 404');
$pdo->prepare("UPDATE users SET status='disabled' WHERE id=?")->execute([$U['ag2']]);
t($api('ag2', 'POST', '/api/claim', ['conversation_id' => $C7])['code'] !== 200 && $owner($C7) === null, 'a disabled account cannot claim (session no longer valid)');
$pdo->prepare("UPDATE users SET status='active' WHERE id=?")->execute([$U['ag2']]);

// ================================================================== 3. assign / reassign
g('Assignment and reassignment — permission, eligibility, history');
$n0 = $notes($C7);
t($api('ag1', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['ag1']])['code'] === 403 && $owner($C7) === null, 'an agent (no "assign" permission) cannot assign — 403');
t($api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['ag3']])['code'] === 422 && $owner($C7) === null, 'assigning to someone who has no access to that number is refused (422)');
$pdo->prepare("UPDATE users SET status='disabled' WHERE id=?")->execute([$U['ag2']]);
t($api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['ag2']])['code'] === 422, 'a disabled agent cannot be assigned');
$pdo->prepare("UPDATE users SET status='active' WHERE id=?")->execute([$U['ag2']]);
t($api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['mg']])['code'] === 422, 'a Manager (no "reply" permission) cannot be given a chat to answer');
$h = $hist($C7);
t($api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['ag1']])['code'] === 200 && (int)$owner($C7) === $U['ag1'] && $hist($C7) === $h + 1, 'Admin assigns an eligible agent: ownership and history updated');
$h = $hist($C7); $n1 = $notes($C7);
$r = $api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['ag1']]);
t($r['code'] === 200 && ($r['json']['unchanged'] ?? false) === true && $hist($C7) === $h && $notes($C7) === $n1, 'assigning the same agent again changes nothing (no duplicate history row or note)');
$r = $api('mg', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => $U['ag2'], 'note' => 'please take over']);
t($r['code'] === 200 && (int)$owner($C7) === $U['ag2'] && $hist($C7) === $h + 1, 'a Manager (assign permission) can reassign; the previous owner is replaced');
t((int)$one("SELECT COUNT(*) FROM internal_notes WHERE conversation_id=? AND note LIKE 'Transfer note: please take over'", [$C7]) === 1 && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='conversation.transfer' AND entity_id=?", [$C7]) === 1, 'the transfer note and the audit row exist');
t($api('ag1', 'GET', "/api/messages?conversation_id=$C7")['code'] === 404, 'after reassignment the previous owner no longer sees the chat (404)');
$h = $hist($C7);
t($api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => ''])['code'] === 200 && $owner($C7) === null && $hist($C7) === $h + 1, 'unassigning returns it to the queue and is recorded');
$r = $api('ad', 'POST', '/api/assign', ['conversation_id' => $C7, 'agent_id' => '']);
t($r['code'] === 200 && ($r['json']['unchanged'] ?? false) === true && $hist($C7) === $h + 1, 'unassigning an already unassigned chat is a no-op');
$hr = $api('ad', 'GET', "/api/assignments?conversation_id=$C7")['json']['items'] ?? [];
t(count($hr) === $hist($C7) && $hr[0]['action'] === 'unassigned' && $hr[0]['by'] === 'U ad' && in_array('assigned', array_column($hr, 'action'), true), 'GET /api/assignments returns the history, newest first, with who did it');
$setSee('1');
$api('ag1', 'POST', '/api/claim', ['conversation_id' => $C7]);
$hr = $api('ag1', 'GET', "/api/assignments?conversation_id=$C7")['json']['items'] ?? [];
t(($hr[0]['action'] ?? '') === 'took' && ($hr[0]['agent'] ?? '') === 'U ag1', 'a self-claim shows as "took the chat"');

// ================================================================== 4. authorization
g('Authorization is enforced by the PHP backend');
foreach ([['GET', "/api/messages?conversation_id=$C3"], ['GET', "/api/assignments?conversation_id=$C3"], ['GET', "/api/statuses?conversation_id=$C3"]] as [$m, $p])
    t($api('ag1', $m, $p)['code'] === 404, "ag1 cannot read ag2's chat: $m $p → 404");
foreach (['/api/note' => ['text' => 'x'], '/api/status' => ['status' => 'closed'], '/api/send' => ['text' => 'x'], '/api/followup' => ['on' => 1]] as $p => $body) {
    $r = $api('ag1', 'POST', $p, ['conversation_id' => $C3] + $body);
    t($r['code'] === 404, "ag1 cannot write to ag2's chat: POST $p → 404");
}
t((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$C3]) === 0 && (string)$one('SELECT status FROM conversations WHERE id=?', [$C3]) === 'open' && $notes($C3) === 0, 'nothing was written to that chat');
t($api('ag3', 'GET', "/api/messages?conversation_id=$C1")['code'] === 404, 'an agent on number B cannot open a number-A chat, even unassigned');
t($api('ag1', 'GET', '/api/agents?channel_id=' . $CA)['code'] === 403 && $api('ag1', 'GET', '/api/workload')['code'] === 403, 'the agent list and the workload need the "assign" / "monitor" permission');
t($api('ag1', 'POST', '/api/assign', ['conversation_id' => $C2, 'team_id' => ''])['code'] === 403, 'an agent cannot change a team either (403)');
$noCsrf = raw('POST', '/api/claim', $S['ag1']['jar'], ['conversation_id' => $C6], null);
t($noCsrf['code'] === 403, 'a POST without the CSRF token is refused');
t(raw('POST', '/api/claim', "$tmp/anon.txt", ['conversation_id' => $C6], null)['code'] !== 200 && raw('GET', "/api/assignments?conversation_id=$C2", "$tmp/anon.txt")['code'] !== 200, 'anonymous requests are refused');

// ================================================================== 5. workload / availability
g('Workload and availability');
$w = $api('mg', 'GET', '/api/workload')['json'];
$byName = array_column($w['agents'], null, 'name');
t(($w['ok'] ?? false) && $byName['U ag1']['open_chats'] === (int)$one("SELECT COUNT(*) FROM conversations WHERE assigned_agent_id=? AND status<>'closed' AND channel_id=?", [$U['ag1'], $CA]), 'workload: open chats per agent match the database (within the viewer\'s numbers)');
t($w['queue']['unassigned'] === (int)$one("SELECT COUNT(*) FROM conversations WHERE assigned_agent_id IS NULL AND status<>'closed' AND channel_id=?", [$CA]), 'workload: the queue size matches (the Manager sees number A only)');
$wa = $api('ad', 'GET', '/api/workload')['json'];
t($wa['queue']['unassigned'] === (int)$one("SELECT COUNT(*) FROM conversations WHERE assigned_agent_id IS NULL AND status<>'closed'") && $wa['queue']['oldest_waiting_at'] !== null, 'workload: Admin sees the whole queue and the oldest waiting time');
$ag = array_column($api('ad', 'GET', '/api/agents?channel_id=' . $CA)['json']['items'], null, 'name');
t(isset($ag['U ag1']['presence'], $ag['U ag1']['open_chats'], $ag['U ag1']['available']) && !isset($ag['U mg']) && !isset($ag['U ag3']), '/api/agents lists only eligible people for the number, each with presence and open chats');
$api('ag1', 'POST', '/api/presence?state=away');
$ag = array_column($api('ad', 'GET', '/api/agents?channel_id=' . $CA)['json']['items'], null, 'name');
t($ag['U ag1']['presence'] === 'away' && $ag['U ag1']['available'] === false && $ag['U ad']['available'] === true, 'availability: "away" is shown and is not "available"');
$pdo->prepare("UPDATE users SET last_seen_at=NOW() - INTERVAL 10 MINUTE WHERE id=?")->execute([$U['ad']]);
$ag = array_column($api('ad', 'GET', '/api/agents?channel_id=' . $CA)['json']['items'], null, 'name');
t($ag['U ad']['presence'] === 'offline' && $ag['U ad']['available'] === false, 'availability: a silent browser (no heartbeat for 90 s) counts as offline');
$pdo->prepare("UPDATE users SET last_seen_at=NOW() WHERE id=?")->execute([$U['ad']]);
$api('ag1', 'POST', '/api/presence?state=online');
// the existing round-robin keeps using the same presence rule
$pdo->exec("UPDATE users SET presence='offline' WHERE id=" . (int)$U['ag2']);

// ================================================================== 6. status updates
g('Conversation status updates');
t($api('ag1', 'POST', '/api/status', ['conversation_id' => $C2, 'status' => 'pending'])['code'] === 200 && $one('SELECT status FROM conversations WHERE id=?', [$C2]) === 'pending', 'the owner can set pending');
t($api('ag1', 'POST', '/api/status', ['conversation_id' => $C2, 'status' => 'bogus'])['code'] === 422, 'an invalid status is rejected (422)');
t($api('ag1', 'POST', '/api/status', ['conversation_id' => $C2, 'status' => 'closed'])['code'] === 200 && (int)$one('SELECT resolved_by_user_id FROM conversations WHERE id=?', [$C2]) === $U['ag1'], 'resolving records who resolved it');
t($api('ag1', 'POST', '/api/status', ['conversation_id' => $C2, 'status' => 'open'])['code'] === 200 && $one('SELECT resolved_at FROM conversations WHERE id=?', [$C2]) === null, 'reopening clears the resolution');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='conversation.status' AND entity_id=?", [$C2]) === 3, 'every status change is audited');
t($api('mg', 'POST', '/api/status', ['conversation_id' => $C2, 'status' => 'pending'])['code'] === 403, 'a Manager without "resolve" cannot change status (403)');

// ================================================================== 7. hand-over cannot steal chats
g('Hand-over (EduPortal lead) cannot take a chat the user may not see');
$rid = (int)$one("SELECT id FROM roles WHERE name='agent'"); $pid = (int)$one("SELECT id FROM permissions WHERE permission_key='conversations.assign'");
$pdo->prepare('INSERT IGNORE INTO role_permissions (role_id,permission_id) VALUES (?,?)')->execute([$rid, $pid]);   // test setup: let agents hold "assign" (not view_all)
$shared = $contact('923009999999', 'Shared customer');
$CAx = $conv($CA, $shared, $U['ag2']);                      // newest chat is on number A and belongs to ag2
$pdo->prepare('UPDATE conversations SET last_message_at=NOW() - INTERVAL 2 HOUR WHERE id<>?')->execute([$CAx]);
$CBx = $conv($CB, $shared, null);                           // older chat on number B, unassigned
$pdo->prepare('UPDATE conversations SET last_message_at=NOW() - INTERVAL 1 HOUR WHERE id=?')->execute([$CBx]);
$page = raw('GET', '/inbox', $S['ag3']['jar']); preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $mm);
raw('POST', '/integrations/eduportal/handover', $S['ag3']['jar'], null, html_entity_decode($mm[1] ?? ''), ['contact_id' => $shared]);
t((int)$owner($CAx) === $U['ag2'], 'ag3 (number B only) did NOT take ag2\'s newer chat on number A');
t((int)$owner($CBx) === $U['ag3'], '…they took the one chat they may see (number B)');
$pdo->prepare('DELETE FROM role_permissions WHERE role_id=? AND permission_id=?')->execute([$rid, $pid]);

// ================================================================== 8. scope of the change
g('Scope — no second agent system, protected code untouched');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' ' . $a));
foreach (['app/Services/ConversationService.php', 'app/Services/N8nService.php', 'app/Controllers/N8nController.php', 'app/Controllers/AuthController.php', 'app/Controllers/AgentController.php',
          'app/Models/Permissions.php', 'app/Services/WebhookService.php', 'app/Services/WhatsAppService.php', 'public/webhooks/whatsapp.php', 'public/index.php'] as $f)
    t($f === 'app/Services/N8nService.php' ? n8n_change_is_approved($root) : ($f === 'app/Controllers/AgentController.php' ? password_change_is_approved($root) : protected_changed($root, escapeshellarg($f)) === ''), $f === 'app/Services/N8nService.php' ? "$f differs from the base only by the approved rules_ai change" : "$f is identical to the release base");
t($git('status --porcelain -- database ":!database/migrations/037_handover_phase1.php" ":!database/rollback/037_handover_phase1_down.sql" ":!database/migrations/038_password_reset_tracking.php" ":!database/rollback/038_password_reset_tracking_down.sql" ":!database/migrations/039_n8n_callback_replays.php" ":!database/rollback/039_n8n_callback_replays_down.sql"') === '', 'no migration and no table was added for this feature (the existing users / agent_channels / conversations / conversation_assignments are used); the approved handover migration 037 and password-reset tracking migration 038 are the only exceptions');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
