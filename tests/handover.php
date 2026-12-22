<?php
/**
 * Human handover: escalation record, assignment or queue, summary, claim and resume.
 * Throw-away DB; no Meta, no n8n and no Claude is contacted (the actions are called the way n8n calls them, with the shared secret).
 *
 *   php tests/handover.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8314; $PM = 8313; $PN = 8315;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_handover_test';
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
echo "AI Employees · Human handover\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '033_')) exit("Migrations failed:\n$mig\n");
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

g('Install');
t((int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events'") === 1, 'migration 033 created handover_events');
$la = $act('list_actions');
t($la['code'] === 200 && str_contains($la['json']['actions']['escalate'], 'reason_code') && str_contains($la['json']['actions']['escalate'], 'summary'), 'list_actions tells n8n about reason_code and summary on escalate');

g('Escalation creates a handover record and assigns an online agent');
$presence([$U['agA']]);
$c1 = $mkConv('Angry Customer', '923001110001');
$msg($c1, 'in', 'customer', 'I was charged twice for the same month'); $msg($c1, 'out', 'ai', 'Sorry to hear that. Let me check.'); $msg($c1, 'in', 'customer', 'Nobody helps me, I want my money back');
$r = $act('escalate', ['conversation_id' => $c1['conv'], 'reason' => 'Customer is angry about a double charge', 'reason_code' => 'complaint', 'summary' => 'Double charge for one month; wants a refund; already tried the AI twice.']);
$e1 = $ev($c1['conv']);
t($r['code'] === 200 && $r['json']['escalated'] === true && $r['json']['handover']['assignment'] === 'assigned' && count($e1) === 1, 'escalate answers: escalated, handover recorded, assigned');
t($e1[0]['reason_code'] === 'complaint' && $e1[0]['reason_detail'] === 'Customer is angry about a double charge' && $e1[0]['status'] === 'open' && $e1[0]['handover_at'] !== null && (int)$e1[0]['responsible_agent_id'] === $U['agA'] && str_contains($e1[0]['summary'], 'Double charge'), 'the record keeps the reason, the summary, the handover time and the responsible agent');
t((int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c1['conv']]) === $U['agA'] && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 1, 'the chat is assigned to the online agent (confirmed in the database) and the AI is paused');
t(str_contains($notes($c1['conv']), 'Handover to the support team') && str_contains($notes($c1['conv']), 'Double charge') && str_starts_with((string)$one('SELECT follow_up_reason FROM conversations WHERE id=?', [$c1['conv']]), 'Handover: Complaint'), 'staff are told through the existing internal note and the follow-up flag');
t((int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=? AND agent_id=?', [$c1['conv'], $U['agA']]) === 1, 'the assignment went through the existing assign mechanism (history row written)');
$r2 = $act('escalate', ['conversation_id' => $c1['conv'], 'reason' => 'again']);
t($r2['json']['already_with_human'] === true && $r2['json']['handover'] === null && count($ev($c1['conv'])) === 1, 'escalating the same chat again creates no second record (idempotent)');
$dup = false; try { $pdo->exec("INSERT INTO handover_events (conversation_id,reason_code,status,open_key,handover_at) VALUES ({$c1['conv']},'other','open',{$c1['conv']},NOW())"); } catch (PDOException $x) { $dup = true; }
t($dup, 'the database refuses a second OPEN handover for one conversation');
t($act('escalate', ['conversation_id' => 99999999])['code'] === 404, 'an unknown conversation is a 404');

g('No agent available: the chat waits in the queue');
$presence([]);
$c2 = $mkConv('Queued Customer', '923001110002'); $msg($c2, 'in', 'customer', 'The login page shows error 500 every time'); $msg($c2, 'in', 'customer', 'Authorization: Bearer abcdef0123456789abcdef0123456789abcdef01');
$r = $act('escalate', ['conversation_id' => $c2['conv'], 'reason_code' => 'not-a-real-code']);
$e2 = $ev($c2['conv'])[0] ?? [];
t($r['json']['handover']['assignment'] === 'queued' && $r['json']['handover']['agent_assigned'] === false && $e2['responsible_agent_id'] === null && $one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c2['conv']]) === null, 'no online agent: the chat stays unassigned and is queued');
t($e2['reason_code'] === 'other', 'an unknown reason code becomes "other"');
t(str_contains($e2['summary'], 'Recent messages') && !str_contains($e2['summary'], 'abcdef0123456789abcdef0123456789'), 'without an AI summary one is built from the chat, and a token in the chat is masked');
t(str_contains($notes($c2['conv']), 'waiting in the handover queue') && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c2['conv']]) === 1, 'the note says it is waiting, and the AI is paused');
$c3 = $mkConv('Has Owner', '923001110003'); $msg($c3, 'in', 'customer', 'Please call me about my invoice');
$pdo->exec('UPDATE conversations SET assigned_agent_id=' . (int)$U['mgrA'] . ' WHERE id=' . (int)$c3['conv']); $presence([$U['agA']]);
$r = $act('escalate', ['conversation_id' => $c3['conv'], 'reason_code' => 'customer_asked']);
t($r['json']['handover']['assignment'] === 'kept' && (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c3['conv']]) === $U['mgrA'] && (int)$ev($c3['conv'])[0]['responsible_agent_id'] === $U['mgrA'], 'a chat that already has an agent is never reassigned: that agent stays responsible');
$pdo->exec("UPDATE settings SET svalue='0' WHERE skey='handover_auto_assign'"); $pdo->exec("INSERT INTO settings (skey,svalue) VALUES ('handover_auto_assign','0') ON DUPLICATE KEY UPDATE svalue='0'");
$c3b = $mkConv('No Auto', '923001110033'); $msg($c3b, 'in', 'customer', 'help');
$r = $act('escalate', ['conversation_id' => $c3b['conv']]);
t($r['json']['handover']['assignment'] === 'queued', 'with automatic assignment switched off the chat is queued even when an agent is online');
$pdo->exec("UPDATE settings SET svalue='1' WHERE skey='handover_auto_assign'");

g('The handover queue page respects who may see which chat');
$pg = $web('agA', 'GET', '/handover');
t($pg['code'] === 200 && str_contains($pg['body'], 'Queued Customer') && str_contains($pg['body'], 'Waiting for an agent'), 'an agent with access to the number sees the queued case');
$pgB = $web('agB', 'GET', '/handover');
t($pgB['code'] === 200 && !str_contains($pgB['body'], 'Queued Customer') && !str_contains($pgB['body'], 'Angry Customer'), 'an agent without access to that number sees none of those customers');
t(str_contains($pg['body'], 'Waiting for an agent') && str_contains($pg['body'], 'All open') && str_contains($pg['body'], 'Mine'), 'the page shows the tabs: all open, waiting, mine, closed');
t(str_contains($web('adm', 'GET', '/handover?tab=queued')['body'], 'Queued Customer') && !str_contains($web('adm', 'GET', '/handover?tab=queued')['body'], 'Angry Customer'), 'the "waiting" tab lists only unassigned cases');
t($web('mgrA', 'GET', '/handover')['code'] === 200, 'a manager can open the queue');

g('Claiming a case');
$ev2 = (int)$ev($c2['conv'])[0]['id'];
t($post('agB', '/handover/claim', ['id' => $ev2])['code'] === 409 && $one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c2['conv']]) === null, 'an agent without access cannot claim it');
$cl = $post('agA', '/handover/claim', ['id' => $ev2]);
$e = $ev($c2['conv'])[0];
t($cl['code'] === 200 && (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c2['conv']]) === $U['agA'] && (int)$e['claimed_by'] === $U['agA'] && $e['claimed_at'] !== null && (int)$e['responsible_agent_id'] === $U['agA'], 'an agent can take a waiting case: the chat is assigned to them and the time is recorded');
t((int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c2['conv']]) === 1, 'claiming does not resume the AI');
t($post('agA', '/handover/claim', ['id' => (int)$ev($c3['conv'])[0]['id']])['code'] === 409 && (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c3['conv']]) === $U['mgrA'], 'a case whose chat belongs to another agent cannot be claimed (never reassigned)');

g('Resuming the AI: only authorised staff, and only deliberately');
$ev1 = (int)$ev($c1['conv'])[0]['id'];
t($post('agB', '/handover/resume', ['id' => $ev1, 'confirm' => '1'])['code'] !== 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 1, 'an agent without access cannot resume the AI on that chat');
$x = $post('agA', '/handover/resume', ['id' => $ev1]);
t($x['code'] === 422 && ($x['json']['needs_confirmation'] ?? false) === true && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 1, 'a complaint needs an explicit confirmation before the AI answers again (nothing changes without it)');
$x = $post('agA', '/handover/resume', ['id' => $ev1, 'confirm' => '1', 'note' => 'Refund promised, customer happy']);
$e = $ev($c1['conv'])[0];
t($x['code'] === 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 0 && $e['status'] === 'closed' && (int)$e['closed_by'] === $U['agA'] && $e['closed_at'] !== null && $e['open_key'] === null && $e['close_note'] === 'Refund promised, customer happy', 'the assigned agent resumes: AI pause lifted, the record closed with who, when and why');
t(str_contains($notes($c1['conv']), 'resumed the AI assistant') && $one('SELECT follow_up_at FROM conversations WHERE id=?', [$c1['conv']]) === null, 'a note records it and the handover follow-up flag is cleared');
t($post('agA', '/handover/resume', ['id' => $ev1, 'confirm' => '1'])['code'] === 409, 'resuming a closed handover again is refused');
t($post('agA', '/handover/resume', ['id' => (int)$ev($c3['conv'])[0]['id'], 'confirm' => '1'])['code'] !== 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c3['conv']]) === 1, 'an agent cannot resume a chat that belongs to a colleague');
$ok = $post('adm', '/handover/resume', ['id' => (int)$ev($c3['conv'])[0]['id'], 'confirm' => '1']);
t($ok['code'] === 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c3['conv']]) === 0, 'an administrator (supervisor) can resume any chat');
$x = $post('agA', '/handover/resume', ['id' => $ev2]);
t($x['code'] === 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c2['conv']]) === 0, 'a technical/other case does not need the extra confirmation');
$closed = $web('agA', 'GET', '/handover?tab=closed')['body'];
t(str_contains($closed, 'Angry Customer') && str_contains($closed, 'Refund promised'), 'the closed tab shows who closed it and the note');

g('Resuming through the normal Inbox button still works and is reflected');
$presence([$U['agA']]); $c4 = $mkConv('Inbox Resume', '923001110004'); $msg($c4, 'in', 'customer', 'need help with setup');
$act('escalate', ['conversation_id' => $c4['conv'], 'reason_code' => 'technical']);
$rs = $web('adm', 'POST', '/api/ai/resume', ['conversation_id' => $c4['conv']]);
$web('adm', 'GET', '/handover');
$e = $ev($c4['conv'])[0];
t($rs['code'] === 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c4['conv']]) === 0 && $e['status'] === 'closed' && $e['close_note'] === 'AI resumed from the inbox', 'the existing Resume AI button is unchanged; the handover record closes itself');
$act('escalate', ['conversation_id' => $c4['conv'], 'reason_code' => 'technical']);
t(count($ev($c4['conv'])) === 2 && (int)$one("SELECT COUNT(*) FROM handover_events WHERE conversation_id=? AND status='open'", [$c4['conv']]) === 1, 'a later escalation of the same chat creates a new record (history is kept)');

g('Failure handling');
$c5 = $mkConv('Table Missing', '923001110005'); $msg($c5, 'in', 'customer', 'hello');
$pdo->exec('RENAME TABLE handover_events TO handover_events_x');
$r = $act('escalate', ['conversation_id' => $c5['conv'], 'reason_code' => 'other']);
$pdo->exec('RENAME TABLE handover_events_x TO handover_events');
t($r['code'] === 200 && $r['json']['escalated'] === true && $r['json']['handover'] === null && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c5['conv']]) === 1, 'if the handover record cannot be written the AI is still paused and the chat still reaches a human (escalation never fails because of it)');
t($act('escalate', ['conversation_id' => $c5['conv']], 'wrong-secret')['code'] === 401, 'escalation needs the n8n shared secret');
$cj = json_encode($act('escalate', ['conversation_id' => $mkConv('Another', '923001110006')['conv'], 'summary' => 'x y z'])['json']);
t(!str_contains($cj, 'Angry') && !str_contains($cj, '9230011'), 'the escalate answer contains ids and states only, no customer data');

g('Scope of this change');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Controllers/N8nController.php app/Services/ConversationService.php app/Services/WebhookService.php app/Controllers/AuthController.php public/webhooks public/index.php') === '' && password_change_is_approved($root) && chat_change_is_approved($root) && n8n_change_is_approved($root), 'protected pause/resume, assignment, webhook and auth code is unchanged (N8nService, ChatController, ConversationService, ...)');
t(!str_contains((string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"), substr($SECRET, 0, 14)), 'the shared secret never appears in the app server output');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
