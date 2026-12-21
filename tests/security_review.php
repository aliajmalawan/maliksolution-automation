<?php
/**
 * Reliability & security review of the Customer Support inbox: injection, XSS, CSRF, sessions, authorization, webhook / API authentication,
 * uploads, idempotency, logging and credential exposure — against a throw-away database, a local app and the Graph API test double.
 *
 *   php tests/security_review.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8299; $PM = 8298;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_security')) . '_security_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/security_' . $rand(4); mkdir($tmp . '/mock', 0775, true);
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
echo "Security & reliability review\n  database: $dbName (throw-away) · app :$PA · Graph API test double :$PM\n";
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
function hx(string $method, string $url, array $o = []): array   // like http() but also returns the response headers
{
    $ch = curl_init($url); $h = $o['headers'] ?? [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method]);
    if (isset($o['jar'])) curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $o['jar'], CURLOPT_COOKIEFILE => $o['jar']]);
    if (isset($o['cookie'])) curl_setopt($ch, CURLOPT_COOKIE, $o['cookie']);
    if (isset($o['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json'])); $h[] = 'Content-Type: application/json'; }
    if (isset($o['raw'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $o['raw']); $h[] = 'Content-Type: application/json'; }
    if (isset($o['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['form']));
    if (isset($o['multipart'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $o['multipart']);
    if ($h) curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $head = substr((string)$r, 0, $size); $body = substr((string)$r, $size);
    return ['code' => $code, 'head' => $head, 'body' => $body, 'json' => json_decode($body, true)];
}
$pass = 0; $fail = 0; $group = ''; $info = [];
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }
$A = $CH['A']; $B = $CH['B'];
$sends = fn() => array_values(array_filter($mock('log') ?? [], fn($e) => ($e['kind'] ?? '') === 'message' || ($e['kind'] ?? '') === 'upload'));
$logFile = $root . '/storage/logs/app-' . date('Y-m-d') . '.log';
$logSize = fn() => is_file($logFile) ? filesize($logFile) : 0;
$logTail = function (int $from) use ($logFile) { return is_file($logFile) ? (string)file_get_contents($logFile, false, null, $from) : ''; };
$log0 = $logSize();

// ---- fixtures: a real inbound message from a customer on each number (signed webhooks, like Meta sends them) ------------------------
$waValue = fn(array $ch, array $extra) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => $ch['waba'], 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => $ch['display'], 'phone_number_id' => $ch['pnid']]] + $extra]]]]];
$signed = function (array|string $payload, ?string $secret = null) use ($APP, $APPSECRET): array {
    $raw = is_array($payload) ? json_encode($payload) : $payload;
    return http('POST', "$APP/webhooks/whatsapp.php", ['raw' => $raw, 'headers' => ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $raw, $secret ?? $APPSECRET)]]);
};
$XSS1 = '<img src=x onerror=alert(1)>'; $XSS2 = '<script>alert(2)</script>"><svg onload=alert(3)>';
$in = fn(array $ch, string $from, string $name, string $wamid, string $text) => $waValue($ch, ['contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]], 'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string)time(), 'type' => 'text', 'text' => ['body' => $text]]]]);
$signed($in($A, '923335550001', $XSS1, 'wamid.SEC.A1', $XSS2));
$signed($in($B, '923335550002', 'Plain Customer B', 'wamid.SEC.B1', 'hello B'));
$run([$php, 'cron/process_webhooks.php']);
$convA = (int)$one('SELECT id FROM conversations WHERE channel_id=?', [$A['id']]); $convB = (int)$one('SELECT id FROM conversations WHERE channel_id=?', [$B['id']]);
$ctA = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$convA]);
t($convA > 0 && $convB > 0, 'fixtures: one conversation on each number, created through the signed webhook path');

$routes = require $root . '/routes/web.php';
$PUBLIC = ['/login', '/setup', '/logout', '/branding/logo'];
$MACHINE = ['/api/n8n/reply', '/api/n8n/action', '/api/n8n/agent-task'];
$SIGNED = ['/api/n8n/command-audio']; // signed-link endpoint (no session, no header secret): checked separately below
$sess = fn(string $who) => ['jar' => $S[$who]['jar'], 'headers' => ['X-CSRF-Token: ' . $S[$who]['csrf'], 'X-Requested-With: XMLHttpRequest', 'Accept: application/json']];

// =================================================================== 1. authentication on every route
g('Authentication: no route works without signing in');
$bad = []; $n = 0;
foreach ($routes as $r) {
    [$m, $uri] = $r; if (in_array($uri, $PUBLIC, true) || in_array($uri, $MACHINE, true) || in_array($uri, $SIGNED, true)) continue;
    $n++;
    $x = hx($m, $APP . $uri, ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], 'json' => $m === 'POST' ? [] : null]);
    if (!in_array($x['code'], [301, 302, 303, 401, 403], true) || str_contains($x['body'], '"conversations"') ) $bad[] = "$m $uri → {$x['code']}";
}
t(!$bad, "all $n protected routes refuse an anonymous request (302/401/403)" . ($bad ? ': ' . implode('; ', array_slice($bad, 0, 5)) : ''));
t(hx('GET', "$APP/setup")['code'] !== 200 || !str_contains(hx('GET', "$APP/setup")['body'], 'name="password"'), 'the first-run /setup form is not offered once a Super Admin exists');
t(hx('GET', "$APP/media?id=1")['code'] !== 200 && hx('GET', "$APP/branding/logo")['code'] < 500, 'anonymous /media is refused; the public logo route does not fail');

// =================================================================== 2. CSRF
g('CSRF: every state-changing request needs the token');
$bad = []; $n = 0;
foreach ($routes as $r) {
    [$m, $uri] = $r; if ($m !== 'POST' || in_array($uri, $MACHINE, true)) continue;
    $n++;
    $x = hx('POST', $APP . $uri, ['jar' => $S['adm']['jar'], 'form' => ['x' => '1'], 'headers' => ['Accept: application/json']]);   // signed in, NO token
    if ($x['code'] !== 403) $bad[] = "$uri → {$x['code']}";
}
t(!$bad, "all $n POST routes answer 403 to a signed-in request without a CSRF token" . ($bad ? ': ' . implode('; ', array_slice($bad, 0, 5)) : ''));
$x = hx('POST', "$APP/api/send", ['jar' => $S['adm']['jar'], 'json' => ['conversation_id' => $convA, 'text' => 'forged'], 'headers' => ['X-CSRF-Token: wrong-token', 'Accept: application/json']]);
t($x['code'] === 403 && (int)$one("SELECT COUNT(*) FROM messages WHERE message_body='forged'") === 0, 'a wrong token is refused as well, and nothing is sent');
$sessId = $one('SELECT 1');   // (keep $one in use)
$state = []; foreach ($routes as $r) if ($r[0] === 'GET' && preg_match('#(delete|clear|save|send|assign|claim|disconnect|import/start|sync)$#', $r[1])) $state[] = $r[1];
t(!$state, 'no GET route has a state-changing name (delete/clear/save/send/assign/claim/disconnect/sync)' . ($state ? ': ' . implode(', ', $state) : ''));

// =================================================================== 3. role-based authorization
g('Authorization: roles are enforced on the server');
$denied = []; $checked = 0;
foreach ($routes as $r) {
    $m = $r[0]; $uri = $r[1]; $mw = $r[3] ?? []; $keys = null;
    foreach ($mw ?? [] as $x) if (is_array($x) && $x[0] === \App\Middleware\PermissionMiddleware::class) $keys = (string)$x[1];
    if ($keys === null) continue;
    $holds = false; foreach (explode('|', $keys) as $k) if (\App\Models\Permissions::can('agent', $k)) $holds = true;
    if ($holds) continue;
    $checked++;
    $x = hx($m, $APP . $uri, $sess('agA') + ['json' => $m === 'POST' ? [] : null]);
    if ($x['code'] !== 403) $denied[] = "$m $uri ($keys) → {$x['code']}";
}
t(!$denied && $checked > 40, "an agent is refused (403) on all $checked routes guarded by a permission an agent does not hold" . ($denied ? ': ' . implode('; ', array_slice($denied, 0, 5)) : ''));
t(hx('POST', "$APP/api/conversations/delete", $sess('agA') + ['json' => ['conversation_id' => $convA]])['code'] === 403 && hx('POST', "$APP/api/conversations/clear", $sess('agA') + ['json' => ['conversation_id' => $convA]])['code'] === 403
    && (int)$one('SELECT COUNT(*) FROM conversations WHERE id=?', [$convA]) === 1 && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$convA]) > 0, 'deleting / clearing a chat is Admin-only (checked inside the controller): the agent gets 403 and the chat is intact');
t(hx('POST', "$APP/api/assign", $sess('agA') + ['json' => ['conversation_id' => $convA, 'agent_id' => $U['agB']]])['code'] === 403, 'an agent cannot assign a chat to someone else');
t(hx('POST', "$APP/api/send", $sess('agA') + ['json' => ['conversation_id' => $convB, 'text' => 'x']])['code'] === 404 && hx('GET', "$APP/api/messages?conversation_id=$convB", $sess('agA'))['code'] === 404, 'another number\'s chat (IDOR by id): 404 for read and write');
$pdo->prepare("INSERT INTO message_media (message_id,storage_path,mime_type,file_name,file_size) SELECT id,'x/none.png','image/png','none.png',10 FROM messages WHERE conversation_id=? LIMIT 1")->execute([$convB]);
$mid = (int)$one('SELECT mm.message_id FROM message_media mm JOIN messages m ON m.id=mm.message_id WHERE m.conversation_id=? LIMIT 1', [$convB]);
t($mid > 0 && hx('GET', "$APP/media?id=$mid", $sess('agA'))['code'] === 404 && hx('POST', "$APP/api/media-retry", $sess('agA') + ['json' => ['id' => $mid]])['code'] === 404, 'another number\'s media file is not served or re-fetched for an agent without access (404)');
$x = hx('POST', "$APP/settings/password", $sess('agA') + ['json' => ['current' => 'x', 'password' => 'Short1']]);
t($x['code'] !== 200 || ($x['json']['ok'] ?? false) !== true, 'changing the password needs the current password and a strong new one');
$pdo->prepare('UPDATE users SET status=? WHERE id=?')->execute(['inactive', $U['agB']]);
t(hx('GET', "$APP/api/conversations?filter=all", $sess('agB'))['code'] !== 200, 'a deactivated account\'s open session stops working at its next request');
$pdo->prepare('UPDATE users SET status=? WHERE id=?')->execute(['active', $U['agB']]);

// =================================================================== 4. SQL injection
g('SQL injection: hostile input everywhere, no error, no data leak, tables intact');
$payloads = ["' OR '1'='1' -- -", "1 UNION SELECT 1,2,3,4,5 -- -", "1); DROP TABLE users; -- ", "\\' OR 1=1 #"];
$keys = ['q', 'filter', 'id', 'channel_id', 'status', 'action', 'user_id', 'source', 'conversation_id', 'from', 'to', 'date', 'page', 'type', 'group', 'agent_id', 'days', 'search', 'name'];
$logMark = $logSize(); $errors = []; $reqs = 0;
foreach ($routes as $r) {
    if ($r[0] !== 'GET' || in_array($r[1], ['/media', '/branding/logo', '/login', '/setup'], true)) continue;
    foreach ($payloads as $p) {
        $qs = http_build_query(array_fill_keys($keys, $p)); $reqs++;
        $x = hx('GET', $APP . $r[1] . '?' . $qs, $sess('adm'));
        if ($x['code'] >= 500 || stripos($x['body'], 'SQLSTATE') !== false || stripos($x['body'], 'SQL syntax') !== false) $errors[] = $r[1] . ' → ' . $x['code'];
    }
}
t(!$errors, "$reqs hostile GET requests over every route (4 payloads × " . count($keys) . ' parameters) caused no 5xx and no SQL error text' . ($errors ? ': ' . implode('; ', array_slice(array_unique($errors), 0, 5)) : ''));
t(stripos($logTail($logMark), 'SQLSTATE') === false, 'and no SQL error was written to the application log (the injected text never reached the SQL grammar)');
t((int)$one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('users','messages','conversations','whatsapp_channels')") === 4 && (int)$one("SELECT COUNT(*) FROM users") >= 4, 'users, messages, conversations and channels tables are intact');
$all0 = count($web('adm', 'GET', '/api/search?q=zzzz-no-match-zzzz')['json']['items'] ?? $web('adm', 'GET', '/api/search?q=zzzz-no-match-zzzz')['json']['results'] ?? []);
$inj = $web('adm', 'GET', '/api/search?q=' . rawurlencode("' OR '1'='1' -- -"));
t(!str_contains($inj['body'], 'Plain Customer B') && $all0 === 0, 'a search for "\' OR \'1\'=\'1\' --" matches nothing (it is treated as text, not as SQL)');
$sqlText = "x'); DROP TABLE messages; -- \"";
$r = $web('agA', 'POST', '/api/send', ['conversation_id' => $convA, 'text' => $sqlText]);
t((int)$one('SELECT COUNT(*) FROM messages WHERE message_body=?', [$sqlText]) === 1, 'message text containing SQL is stored verbatim as data (one row) and the table survives');
$lg = http('POST', "$APP/login", ['jar' => "$tmp/jar_sqli.txt", 'form' => ['email' => "adm@example.test' OR '1'='1", 'password' => "x' OR '1'='1"]]);
t($lg['code'] !== 302 || !str_contains((string)@file_get_contents("$tmp/jar_sqli.txt"), 'AWANSESSID') || hx('GET', "$APP/inbox", ['jar' => "$tmp/jar_sqli.txt"])['code'] !== 200, 'login with an injection string does not sign anyone in');

// =================================================================== 5. XSS
g('XSS: customer-controlled text is escaped everywhere it is rendered');
$pdo->prepare('UPDATE users SET name=? WHERE id=?')->execute(['<b onmouseover=alert(4)>Agent</b>', $U['agB']]);
$pdo->prepare('UPDATE whatsapp_channels SET channel_name=? WHERE id=?')->execute(['<i onclick=alert(5)>Campus B</i>', $B['id']]);
$pdo->prepare('UPDATE contacts SET notes=?, email=? WHERE id=?')->execute(['<script>alert(6)</script>', '"><script>alert(7)</script>@x.test', $ctA]);
$pages = ['/', '/inbox', '/contacts', "/contacts/view?id=$ctA", '/agents', '/reports', '/channels', '/logs/webhooks', '/logs/api', '/logs/audit', '/templates', '/automation', '/ai-employees', '/system'];
$sinks = ['<script>alert(2)', '<img src=x onerror', '<svg onload', '<b onmouseover', '<i onclick', '<script>alert(6)', '<script>alert(7)'];
$hit = [];
foreach ($pages as $p) { $x = hx('GET', $APP . $p, $sess('adm') + ['headers' => ['Accept: text/html']]); foreach ($sinks as $s) if (str_contains($x['body'], $s)) $hit[] = "$p has raw `$s`"; }
t(!$hit, 'in ' . count($pages) . ' admin pages the payloads (contact name, message text, notes, e-mail, agent name, number name) never appear as live markup' . ($hit ? ': ' . implode('; ', array_slice($hit, 0, 4)) : ''));
$cp = hx('GET', "$APP/contacts/view?id=$ctA", $sess('adm') + ['headers' => ['Accept: text/html']])['body'];
t(str_contains($cp, '&lt;img src=x onerror') || str_contains($cp, '&lt;script&gt;alert(6)'), 'control: the hostile contact name / note IS on the page, but as harmless escaped text (&lt;img …)');
$j = hx('GET', "$APP/api/messages?conversation_id=$convA", $sess('adm'));
t(str_contains($j['head'], 'application/json') && stripos($j['head'], 'X-Content-Type-Options: nosniff') !== false && str_contains($j['body'], 'alert(2)'), 'the JSON that feeds the chat carries the raw text, but is served as application/json with nosniff; the browser script escapes it before display (inbox.js esc/linkify)');
$js = (string)file_get_contents($root . '/public/assets/js/inbox.js');
t(preg_match('/const linkify = s => esc\(s\)/', $js) === 1 && !preg_match('/\$\{c\.(name|preview|wa_id)\}/', $js), 'inbox.js escapes the contact name, preview and phone, and linkify() escapes before it adds links');
$h = hx('GET', "$APP/login");
t(stripos($h['head'], 'X-Frame-Options') !== false && stripos($h['head'], 'X-Content-Type-Options: nosniff') !== false && stripos($h['head'], 'Content-Security-Policy') !== false && stripos($h['head'], 'Referrer-Policy') !== false, 'security headers are sent: X-Frame-Options, nosniff, Referrer-Policy, Content-Security-Policy');
if (!preg_match("/script-src/i", $h['head'])) $info[] = 'HARDENING: the Content-Security-Policy has no script-src. XSS is prevented by escaping, but a CSP would add a second layer (needs the inline scripts to be moved or given nonces first).';

// =================================================================== 6. sessions
g('Sessions');
$jar = "$tmp/jar_fix.txt"; $x = hx('GET', "$APP/login", ['jar' => $jar]); preg_match('/AWANSESSID=([^;\s]+)/', $x['head'], $m0); preg_match('/name="_csrf" value="([^"]+)"/', $x['body'], $mc);
$x1 = hx('POST', "$APP/login", ['jar' => $jar, 'form' => ['_csrf' => html_entity_decode($mc[1] ?? ''), 'email' => 'adm@example.test', 'password' => $PW]]);
$jarTxt = (string)file_get_contents($jar); preg_match('/AWANSESSID\s+(\S+)/', $jarTxt, $m1);
t(($m0[1] ?? 'a') !== ($m1[1] ?? 'a') && ($m1[1] ?? '') !== '', 'the session id changes at sign-in (no session fixation)');
t(preg_match('/Set-Cookie: AWANSESSID=[^\r\n]*HttpOnly/i', $x['head'] . $x1['head']) === 1 && preg_match('/Set-Cookie: AWANSESSID=[^\r\n]*SameSite=Lax/i', $x['head'] . $x1['head']) === 1, 'the session cookie is HttpOnly and SameSite=Lax (Secure is added automatically over HTTPS)');
t(hx('GET', "$APP/inbox", ['cookie' => 'AWANSESSID=forged0123456789abcdef'])['code'] !== 200, 'a made-up session id is not accepted (strict mode)');
$stolen = (string)($m1[1] ?? ''); $pg = hx('GET', "$APP/inbox", ['jar' => $jar]); preg_match('/name="csrf-token" content="([^"]+)"/', $pg['body'], $mt);
t($pg['code'] === 200 && hx('GET', "$APP/inbox", ['cookie' => "AWANSESSID=$stolen", 'headers' => ['User-Agent: SomeOtherBrowser/1.0']])['code'] !== 200, 'the same session id presented by a different browser (user agent) is rejected');
hx('POST', "$APP/logout", ['jar' => $jar, 'form' => ['_csrf' => html_entity_decode($mt[1] ?? '')], 'headers' => ['X-CSRF-Token: ' . html_entity_decode($mt[1] ?? '')]]);
t(hx('GET', "$APP/inbox", ['cookie' => "AWANSESSID=$stolen"])['code'] !== 200, 'after sign-out the old session id no longer works');
$pdo->prepare('UPDATE users SET role_id=(SELECT id FROM roles WHERE name=?) WHERE id=?')->execute(['agent', $U['adm']]);
t(hx('GET', "$APP/agents", $sess('adm'))['code'] === 403, 'a demotion applies at the very next request (permissions are re-read, not cached in the session)');
$pdo->prepare('UPDATE users SET role_id=(SELECT id FROM roles WHERE name=?) WHERE id=?')->execute(['admin', $U['adm']]);

// =================================================================== 7. webhook + API authentication
g('Webhook and machine-API authentication');
$n0 = (int)$one('SELECT COUNT(*) FROM messages');
$body = json_encode($in($A, '923335559999', 'Forged', 'wamid.FORGED', 'forged'));
t(http('POST', "$APP/webhooks/whatsapp.php", ['raw' => $body, 'headers' => ['X-Hub-Signature-256: sha256=']])['code'] === 401 && http('POST', "$APP/webhooks/whatsapp.php", ['raw' => $body, 'headers' => ['X-Hub-Signature-256: ' . hash_hmac('sha256', $body, $APPSECRET)]])['code'] === 401, 'an empty signature, and a correct HMAC without the "sha256=" form, are refused');
t($signed('{not json', $APPSECRET)['code'] < 500 && $signed(str_repeat('A', 2 * 1024 * 1024), $APPSECRET)['code'] < 500, 'a signed but malformed or very large body is handled without a server error');
$run([$php, 'cron/process_webhooks.php']);
t((int)$one('SELECT COUNT(*) FROM messages') === $n0 && (int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.FORGED'") === 0, 'forged deliveries created no message');
$bad = [];
foreach ($MACHINE as $u) foreach ([[], ['X-Awan-Signature: '], ['X-Awan-Signature: guess'], ['Authorization: Bearer guess']] as $hd) {
    $x = hx('POST', $APP . $u, ['raw' => json_encode(['reply_id' => 'r1', 'conversation_id' => $convA, 'text' => 'hi', 'action' => 'list_actions']), 'headers' => $hd]);
    if (!in_array($x['code'], [401, 403, 503], true)) $bad[] = "$u [" . ($hd[0] ?? 'no header') . '] → ' . $x['code'];
}
t(!$bad, 'the three n8n machine endpoints refuse a missing, empty or wrong secret — including when no secret is configured at all (an empty header never matches an empty secret)' . ($bad ? ': ' . implode('; ', $bad) : ''));
$au = [hx('GET', $APP . '/api/n8n/command-audio'), hx('GET', $APP . '/api/n8n/command-audio?id=1&exp=' . (time() + 600) . '&sig=' . str_repeat('0', 64)), hx('GET', $APP . '/api/n8n/command-audio?id=1&exp=1&sig=' . str_repeat('a', 64))];
t(!array_filter($au, fn($x) => $x['code'] !== 404 || $x['body'] !== '' && stripos($x['body'], 'audio') !== false), 'the signed audio link endpoint serves nothing without a valid, unexpired signature (always 404, so a guess reveals nothing)');
$srcN8n = (string)file_get_contents($root . '/app/Services/N8nService.php') . (string)file_get_contents($root . '/public/webhooks/whatsapp.php');
t(substr_count($srcN8n, 'hash_equals') >= 3, 'secrets and signatures are compared with hash_equals (constant time)');

// =================================================================== 8. uploads
g('File / media upload validation');
$up = function (string $name, string $type, string $bytes) use ($APP, $S, $convA, $tmp) {
    $f = "$tmp/up_" . bin2hex(random_bytes(3)); file_put_contents($f, $bytes);
    $x = hx('POST', "$APP/api/send-media", ['jar' => $S['agA']['jar'], 'multipart' => ['conversation_id' => $convA, 'file' => new CURLFile($f, $type, $name)], 'headers' => ['X-CSRF-Token: ' . $S['agA']['csrf'], 'Accept: application/json']]);
    @unlink($f); return $x;
};
$pdo->prepare('UPDATE conversations SET last_inbound_at=NOW() WHERE id=?')->execute([$convA]);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$m0 = (int)$one('SELECT COUNT(*) FROM messages');
foreach ([['shell.php', 'image/jpeg', '<?php system($_GET["c"]); ?>'], ['page.jpg', 'image/jpeg', '<html><script>alert(1)</script></html>'], ['logo.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'],
          ['x.exe', 'application/octet-stream', "MZ\x90\x00\x03" . str_repeat("\0", 64)], ['empty.png', 'image/png', ''], ['x.html', 'text/html', '<script>alert(1)</script>'], ['x.php.png', 'image/png', '<?php echo 1;']] as [$nm, $ty, $by]) {
    $x = $up($nm, $ty, $by);
    t($x['code'] === 422 || $x['code'] === 400, "$nm ($ty, " . strlen($by) . ' bytes) is refused (' . $x['code'] . ')');
}
t((int)$one('SELECT COUNT(*) FROM messages') === $m0 && !array_filter($sends(), fn($e) => ($e['kind'] ?? '') === 'upload'), 'no refused file created a message or reached Meta');
$big = $png . str_repeat("\0", 6 * 1024 * 1024);
t($up('big.png', 'image/png', $big)['code'] === 422, 'an image over the WhatsApp 5 MB limit is refused');
$mock('inbound', ['pnid' => $A['pnid'], 'to' => '923335550001']);
$ok = $up('../../evil.php.png', 'image/png', $png);
t($ok['code'] === 200 && ($ok['json']['ok'] ?? false) === true, 'a real PNG is accepted (even with a hostile file name)');
$row = $pdo->query("SELECT mm.storage_path, mm.file_name, mm.mime_type FROM message_media mm ORDER BY mm.id DESC LIMIT 1")->fetch();
$full = $row ? $root . '/storage/' . ltrim((string)$row['storage_path'], '/') : '';
t($row && $row['mime_type'] === 'image/png' && !str_contains((string)$row['file_name'], '..') && !str_contains((string)$row['file_name'], '/') && !preg_match('/\.php/i', (string)$row['storage_path']), 'it is stored with a sanitised name, the verified type, and no .php in the stored path' . ($row ? '' : ' (no row)'));
t($row && !str_starts_with(str_replace('\\', '/', (string)realpath(dirname($full))), str_replace('\\', '/', (string)realpath($root . '/public'))), 'the stored file is outside the public web root (reachable only through the permission-checked /media route)');
$mm = (int)$one('SELECT message_id FROM message_media ORDER BY id DESC LIMIT 1');
$srv = hx('GET', "$APP/media?id=$mm&download=1", $sess('agA'));
t(stripos($srv['head'], 'X-Content-Type-Options: nosniff') !== false && stripos($srv['head'], 'application/octet-stream') !== false && stripos($srv['head'], 'attachment') !== false, 'a download is served as an attachment, application/octet-stream, nosniff');

// =================================================================== 9. idempotency / duplicates / transactions
g('Idempotency, duplicate processing, transactions');
$dup = json_encode($in($B, '923335550002', 'Plain Customer B', 'wamid.SEC.DUP', 'once'));
$signed($dup); $signed($dup); $signed($dup); $run([$php, 'cron/process_webhooks.php']); $run([$php, 'cron/process_webhooks.php']);
t((int)$one("SELECT COUNT(*) FROM messages WHERE wamid='wamid.SEC.DUP'") === 1, 'a webhook delivered 3 times and processed by 2 worker runs produces one message (event hash + UNIQUE wamid + atomic claim)');
$st = (string)$one("SELECT processing_status FROM webhook_events ORDER BY id DESC LIMIT 1");
t(in_array($st, ['processed', 'ignored', 'duplicate'], true), 'every stored webhook ends in a final state (' . $st . ')');
$fk = $pdo->query("SELECT COUNT(*) FROM messages m LEFT JOIN conversations c ON c.id=m.conversation_id WHERE c.id IS NULL")->fetchColumn();
t((int)$fk === 0, 'no message points at a missing conversation');
$srcChat = (string)file_get_contents($root . '/app/Controllers/ChatController.php') . (string)file_get_contents($root . '/app/Services/ConversationService.php') . (string)file_get_contents($root . '/app/Services/N8nService.php');
t(substr_count($srcChat, 'db_transaction(') >= 6, 'multi-row changes (delete / clear / n8n reply / inbound handling) run inside db_transaction (' . substr_count($srcChat, 'db_transaction(') . ' uses)');
$c0 = (int)$one("SELECT COUNT(*) FROM messages WHERE direction='out' AND message_body='double-click'");
$web('agA', 'POST', '/api/send', ['conversation_id' => $convA, 'text' => 'double-click']); $web('agA', 'POST', '/api/send', ['conversation_id' => $convA, 'text' => 'double-click']);
if ((int)$one("SELECT COUNT(*) FROM messages WHERE direction='out' AND message_body='double-click'") - $c0 === 2) $info[] = 'GAP (known, Phase 1): /api/send has no client token, so the same text sent twice (a double click or a retry after a timeout) is sent to the customer twice. n8n replies are protected (reply_id); agent sends are not. Fix = a client_token column + unique index (new migration) — not applied.';

// =================================================================== 10. brute force + enumeration
g('Sign-in hardening');
$a = http('POST', "$APP/login", ['form' => ['_csrf' => 'x', 'email' => 'nobody@example.test', 'password' => 'whatever12345']]);
$jarX = "$tmp/jar_x.txt"; $pg = hx('GET', "$APP/login", ['jar' => $jarX]); preg_match('/name="_csrf" value="([^"]+)"/', $pg['body'], $mc2); $tok = html_entity_decode($mc2[1] ?? '');
$msg = function (string $email) use ($APP, $jarX, &$tok) { $x = hx('POST', "$APP/login", ['jar' => $jarX, 'form' => ['_csrf' => $tok, 'email' => $email, 'password' => 'definitely-wrong-1']]); $pg = hx('GET', "$APP/login", ['jar' => $jarX]); preg_match('/name="_csrf" value="([^"]+)"/', $pg['body'], $m); $tok = html_entity_decode($m[1] ?? ''); return preg_replace('/\s+/', ' ', strip_tags($pg['body'])); };
$m1 = $msg('nobody@example.test'); $m2 = $msg('agB@example.test');
preg_match('/(invalid|incorrect|wrong)[^.]*\./i', $m1, $e1); preg_match('/(invalid|incorrect|wrong)[^.]*\./i', $m2, $e2);
t(($e1[0] ?? 'a') === ($e2[0] ?? 'b') && !empty($e1[0]), 'the error for an unknown e-mail and for a wrong password is the same sentence (no account enumeration)');
$locked = false; for ($i = 0; $i < 14 && !$locked; $i++) { $m = $msg('agB@example.test'); if (preg_match('/too many|locked|try again/i', $m)) $locked = true; }
t($locked, 'repeated wrong passwords lock the account/IP out for a while (throttle stored in the database)');
$pg = hx('GET', "$APP/login", ['jar' => $jarX]); preg_match('/name="_csrf" value="([^"]+)"/', $pg['body'], $m3);
hx('POST', "$APP/login", ['jar' => $jarX, 'form' => ['_csrf' => html_entity_decode($m3[1] ?? ''), 'email' => 'agB@example.test', 'password' => $PW]]);
t(hx('GET', "$APP/inbox", ['jar' => $jarX])['code'] !== 200, 'while locked out even the correct password is refused');

// =================================================================== 11. secrets in output and logs
g('Secrets never appear in logs, pages or this report');
$secrets = ['token A' => $A['token'], 'token B' => $B['token'], 'app secret' => $APPSECRET, 'verify token' => $VERIFY, 'app key' => $APPKEY, 'password' => $PW];
$hay = $logTail(0);
foreach (['api_logs' => 'SELECT GROUP_CONCAT(CONCAT_WS(" ", endpoint, response_summary) SEPARATOR " ") FROM api_logs', 'webhook_events' => 'SELECT GROUP_CONCAT(COALESCE(error_message,"") SEPARATOR " ") FROM webhook_events',
          'audit_logs' => 'SELECT GROUP_CONCAT(CONCAT_WS(" ", action, details) SEPARATOR " ") FROM audit_logs', 'messages' => 'SELECT GROUP_CONCAT(COALESCE(error_message,"") SEPARATOR " ") FROM messages'] as $k => $q) { try { $hay .= ' ' . (string)$one($q); } catch (\Throwable $e) {} }
$leak = array_keys(array_filter($secrets, fn($v) => $v !== '' && str_contains($hay, $v)));
t(!$leak, 'the application log, API log, webhook log, audit log and message errors contain no token, secret, app key or password (' . count($secrets) . ' values searched)' . ($leak ? ': ' . implode(', ', $leak) : ''));
$pagesAll = ['/', '/inbox', '/channels', '/integrations/whatsapp', '/integrations/n8n', '/logs/api', '/logs/webhooks', '/logs/audit', '/system', '/agents', '/automation'];
$leaks = [];
foreach (['root', 'adm'] as $who) foreach ($pagesAll as $p) { $b = hx('GET', $APP . $p, $sess($who))['body']; foreach ($secrets as $k => $v) if ($k !== 'password' && str_contains($b, $v)) $leaks[] = "$k in $who $p"; }
t(!$leaks, 'none of the credentials is in any page an admin or super admin can open' . ($leaks ? ': ' . implode('; ', $leaks) : ''));
$envEx = (string)@file_get_contents($root . '/.env.example');
t(!preg_match('/(APP_KEY|SECRET|TOKEN|PASS)\w*=\S{8,}/i', $envEx), '.env.example holds no real-looking secret value');
t(trim((string)shell_exec("git -C " . escapeshellarg($root) . " ls-files .env \"storage/logs/*.log\" 2>&1")) === "", '.env and log files are not tracked by git');
$ign = (string)@file_get_contents($root . '/.gitignore');
t(str_contains($ign, '.env') && str_contains($ign, 'storage'), '.gitignore excludes .env and storage');

$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
g('Scope');
t(protected_changed($root, 'app/Services/ConversationService.php app/Controllers/N8nController.php app/Controllers/AuthController.php app/Services/WebhookService.php public/webhooks public/index.php app/Middleware/PermissionMiddleware.php') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'this review modified no protected security / webhook / n8n file');
foreach ($info as $i) echo "\n  INFO $i\n";
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
