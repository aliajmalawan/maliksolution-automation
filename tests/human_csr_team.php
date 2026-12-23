<?php
/**
 * Human CSR team (local setup): bin/local_human_csr_setup.php (report-only default, idempotent, never resets or edits existing users, no credentials in code),
 * the three Agent accounts, team membership, mandatory password change, activation, number access, Hira as preferred agent, handover and AI-resume rules.
 * Throw-away DB, mock Graph and n8n test doubles; nothing real is contacted.
 *
 *   php tests/human_csr_team.php          (DB_PORT may point at a temporary local MariaDB)
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8384; $PM = 8383; $PN = 8385;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_csrteam_test';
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
echo "Human CSR team (local setup)\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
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

// ---- helpers for this suite -------------------------------------------------------------------------------------------------------
$prefsApi = fn(string $who, array $f) => $w2($who, 'POST', '/handover/settings', $f);
$HIRAU = $U['agA'];   // a pre-existing agent that is NOT the human CSR "Hira Anwar" (it must stay untouched)
$cli = function (array $args, array $extra = [], bool $stdinNull = true) use ($root, $env): array {
    $e = array_merge($env, ['CSR_HIRA_EMAIL' => '', 'CSR_AMINA_EMAIL' => '', 'CSR_HAMMAD_EMAIL' => '', 'CSR_HIRA_PASSWORD' => '', 'CSR_AMINA_PASSWORD' => '', 'CSR_HAMMAD_PASSWORD' => ''], $extra);
    $p = proc_open(array_merge([PHP_BINARY, 'bin/local_human_csr_setup.php'], $args), [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $e);
    $o = stream_get_contents($pipes[1]); $er = stream_get_contents($pipes[2]); $code = proc_close($p); @unlink($root . '/storage/setup.key');
    return ['code' => $code, 'out' => $o, 'err' => $er, 'all' => $o . $er];
};
$snap = fn(string $sql) => md5(json_encode($all($sql)));
$state = fn() => ['users' => (int)$one('SELECT COUNT(*) FROM users'), 'teams' => (int)$one('SELECT COUNT(*) FROM teams'), 'members' => (int)$one('SELECT COUNT(*) FROM team_members'),
    'ac' => (int)$one('SELECT COUNT(*) FROM agent_channels'), 'settings' => $snap('SELECT skey, svalue FROM settings ORDER BY skey'), 'roles' => $snap('SELECT * FROM role_permissions ORDER BY role_id, permission_id'),
    'ai' => $snap('SELECT id,slug,name,role,description,responsibilities,model,platform,workflow_url,callback_url,source,status,sort FROM ai_agents ORDER BY id'), 'ch' => $snap('SELECT * FROM whatsapp_channels ORDER BY id')];
$P = ['HIRA' => 'Tmp-' . $rand(5) . '-H1x', 'AMINA' => 'Tmp-' . $rand(5) . '-A1x', 'HAMMAD' => 'Tmp-' . $rand(5) . '-M1x'];
$E = ['HIRA' => 'hira.anwar.csr@example.test', 'AMINA' => 'amina.sajjad.csr@example.test', 'HAMMAD' => 'hammad.alam.csr@example.test'];
$full = [];
foreach ($P as $k => $v) { $full["CSR_{$k}_EMAIL"] = $E[$k]; $full["CSR_{$k}_PASSWORD"] = $v; }
$TEAM = 'Customer Support - Human CSR';
$aiBefore = $one('SELECT COUNT(*) FROM ai_agents');
$loginAs = function (string $key, string $email, string $pw) use (&$S, $APP, $tmp): array {
    $jar = "$tmp/jar_$key.txt"; @unlink($jar);
    $r = http('GET', "$APP/login", ['jar' => $jar]); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    $p = http('POST', "$APP/login", ['jar' => $jar, 'form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => $email, 'password' => $pw]]);
    $page = http('GET', "$APP/settings", ['jar' => $jar]); preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $m2);
    $S[$key] = ['jar' => $jar, 'csrf' => html_entity_decode($m2[1] ?? '')];
    return ['code' => $page['code'], 'login' => $p['code']];
};
$form = function (string $who, string $path, array $f) use (&$S, $APP) { return http('POST', "$APP$path", ['jar' => $S[$who]['jar'], 'form' => $f + ['_csrf' => $S[$who]['csrf']]]); };

g('Report-only mode and local-only guards');
$before = $state();
$r = $cli([]);
t($r['code'] === 0 && str_contains($r['out'], 'REPORT ONLY') && str_contains($r['out'], 'MISSING') && str_contains($r['out'], 'not created yet'), 'without inputs it only reports: e-mails missing, team not created');
t($state() === $before, 'report mode changed nothing (users, teams, access, settings, roles, AI agents, channels)');
t(str_contains($r['out'], $CH['A']['name']) && str_contains($r['out'], 'no access is granted'), 'local numbers are listed by name and id, no access granted');
$r = $cli(['--apply']);
t($r['code'] !== 0 && str_contains($r['all'], 'e-mail is required') && $state() === $before, '--apply without e-mails stops and creates nothing');
$r = $cli(['--apply'], ['CSR_HIRA_EMAIL' => $E['HIRA'], 'CSR_AMINA_EMAIL' => $E['AMINA'], 'CSR_HAMMAD_EMAIL' => $E['HAMMAD']]);
t($r['code'] !== 0 && str_contains($r['all'], 'no temporary password') && $state() === $before, '--apply with e-mails but without passwords stops: no password is invented');
$r = $cli(['--apply'], array_merge($full, ['CSR_AMINA_PASSWORD' => 'short1']));
t($r['code'] !== 0 && $state() === $before, 'a weak temporary password is refused and nothing is half-created');
$r = $cli(['--apply'], array_merge($full, ['DB_HOST' => 'db.example.com']));
t($r['code'] !== 0 && str_contains($r['all'], 'local-only') && $state() === $before, 'refuses a database that is not on this machine');
$r = $cli(['--apply'], array_merge($full, ['APP_ENV' => 'production']));
t($r['code'] !== 0 && str_contains($r['all'], 'production') && $state() === $before, 'refuses APP_ENV=production');
$web404 = http('GET', "$APP/bin/local_human_csr_setup.php");
t($web404['code'] === 404 || !str_contains($web404['body'], 'Customer Support'), 'the script is not reachable from the web');

g('Creating the team and the three accounts');
$r = $cli(['--apply'], $full);
t($r['code'] === 0 && preg_match_all('/^\s+created /m', $r['out']) === 3 && str_contains($r['out'], 'Team created'), 'one run creates the team and three accounts');
t(!str_contains($r['all'], $P['HIRA']) && !str_contains($r['all'], $P['AMINA']) && !str_contains($r['all'], $P['HAMMAD']), 'no temporary password is printed');
$teamId = (int)$one('SELECT id FROM teams WHERE name=?', [$TEAM]);
t($teamId > 0 && (int)$one('SELECT COUNT(*) FROM team_members WHERE team_id=?', [$teamId]) === 3, 'team "' . $TEAM . '" exists with exactly three members');
$u = [];
foreach ($E as $k => $em) $u[$k] = $all('SELECT u.*, r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=?', [$em])[0] ?? null;
t(count(array_filter($u)) === 3 && count(array_unique(array_column($u, 'id'))) === 3, 'three separate accounts, three unique e-mails');
t(array_unique(array_column($u, 'role')) === ['agent'] && array_unique(array_column($u, 'status')) === ['active'] && array_unique(array_map('intval', array_column($u, 'must_change_password'))) === [1], 'all are Agent, active, and must change the password at first sign-in');
t(array_column($u, 'name') === ['Hira Anwar', 'Amina Sajjad', 'Hammad Alam'], 'names are exactly Hira Anwar, Amina Sajjad, Hammad Alam');
t(password_verify($P['HIRA'], $u['HIRA']['password']) && $u['HIRA']['password'] !== $P['HIRA'] && password_verify($P['AMINA'], $u['AMINA']['password']) && password_verify($P['HAMMAD'], $u['HAMMAD']['password']), 'passwords are stored hashed and each account has its own');
$after = $state();
t($after['ac'] === $before['ac'] && $after['settings'] === $before['settings'] && $after['roles'] === $before['roles'] && $after['ai'] === $before['ai'] && $after['ch'] === $before['ch'],
    'no number access granted; settings, role permissions, AI agents (the existing AI Hira included) and channels are unchanged');
t(\App\Models\Permissions::can('agent', 'conversations.reply') && !\App\Models\Permissions::can('agent', 'users.manage') && !\App\Models\Permissions::can('agent', 'conversations.view_all'), 'the existing Agent role is used: it can reply, cannot manage users, cannot see all chats');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='user.create' AND details LIKE '%local_human_csr_setup%'") === 3 && !str_contains(json_encode($all('SELECT details FROM audit_logs')), $P['HIRA']), 'creation is audit-logged without any password');

g('Idempotent: running it again changes nothing');
$hashes = $snap('SELECT id, password, role_id, status, must_change_password, name FROM users ORDER BY id');
$s1 = $state();
$r = $cli(['--apply'], ['CSR_HIRA_EMAIL' => $E['HIRA'], 'CSR_AMINA_EMAIL' => $E['AMINA'], 'CSR_HAMMAD_EMAIL' => $E['HAMMAD'], 'CSR_HIRA_PASSWORD' => 'Another-' . $rand(4) . '-9Zz', 'CSR_AMINA_PASSWORD' => 'Another-' . $rand(4) . '-9Zz', 'CSR_HAMMAD_PASSWORD' => 'Another-' . $rand(4) . '-9Zz']);
t($r['code'] === 0 && substr_count($r['out'], 'already complete') === 3 && substr_count($r['out'], 'EXISTS') === 3, 'a second run reports the three accounts as existing and complete');
t($state() === $s1 && $snap('SELECT id, password, role_id, status, must_change_password, name FROM users ORDER BY id') === $hashes, 'no duplicate user or team; no password reset; no role/status change');
t((int)$one('SELECT COUNT(*) FROM users WHERE email IN (?,?,?)', array_values($E)) === 3 && (int)$one('SELECT COUNT(*) FROM teams WHERE name=?', [$TEAM]) === 1, 'still exactly three accounts and one team');

g('An existing account is reported, never overwritten; linking needs the explicit flag');
$pdo->prepare('DELETE FROM team_members WHERE team_id=? AND user_id=?')->execute([$teamId, $u['AMINA']['id']]);
$pdo->prepare("UPDATE users SET status='disabled' WHERE id=?")->execute([$u['AMINA']['id']]);
$h2 = $snap('SELECT id, password, role_id, status, name FROM users ORDER BY id');
$r = $cli(['--apply'], $full);
t(str_contains($r['out'], 'NOT added to the team') && !(int)$one('SELECT COUNT(*) FROM team_members WHERE team_id=? AND user_id=?', [$teamId, $u['AMINA']['id']]), 'an existing account that is not in the team is reported, not silently added');
t($snap('SELECT id, password, role_id, status, name FROM users ORDER BY id') === $h2 && $one('SELECT status FROM users WHERE id=?', [$u['AMINA']['id']]) === 'disabled', 'its status (disabled by an admin) and password are untouched');
$r = $cli(['--apply', '--link-existing'], $full);
t((int)$one('SELECT COUNT(*) FROM team_members WHERE team_id=? AND user_id=?', [$teamId, $u['AMINA']['id']]) === 1 && $snap('SELECT id, password, role_id, status, name FROM users ORDER BY id') === $h2, 'with --link-existing only the team link is added; the account itself is not changed');
$pdo->prepare("UPDATE users SET status='active' WHERE id=?")->execute([$u['AMINA']['id']]);
$pdo->prepare("INSERT INTO users (name,email,password,role_id,status) VALUES ('Hammad Alam','other.hammad@example.test',?, (SELECT id FROM roles WHERE name='manager'),'active')")->execute([password_hash($rand(8) . 'Aa1', PASSWORD_DEFAULT)]);
$r = $cli([], ['CSR_HIRA_EMAIL' => $E['HIRA'], 'CSR_AMINA_EMAIL' => $E['AMINA'], 'CSR_HAMMAD_EMAIL' => 'new.hammad@example.test']);
t(str_contains($r['out'], 'another account with this NAME exists') && str_contains($r['out'], 'will be created'), 'a same-name account with another e-mail is flagged for your decision');

g('Agents & Teams screen shows the team');
$page = $html('adm', '/agents')['body'];
t(str_contains($page, 'Hira Anwar') && str_contains($page, 'Amina Sajjad') && str_contains($page, 'Hammad Alam'), 'all three accounts appear under Agents & Teams');
$tp = $html('adm', '/agents?tab=teams')['body'];
t(str_contains($tp, 'Customer Support - Human CSR') && str_contains($tp, 'Hira Anwar'), 'the team appears on the Teams tab');
$ids = array_map('intval', array_column($all('SELECT user_id FROM team_members WHERE team_id=?', [$teamId]), 'user_id'));
sort($ids); $exp = array_map('intval', array_column($u, 'id')); sort($exp);
t($ids === $exp, 'team membership equals the three accounts exactly');

g('Sign-in and the mandatory password change');
foreach (['HIRA' => 'csrH', 'AMINA' => 'csrA', 'HAMMAD' => 'csrM'] as $k => $key) {
    $r = $loginAs($key, $E[$k], $P[$k]);
    $api = $w2($key, 'GET', '/api/conversations');
    t($api['code'] === 403 && str_contains(json_encode($api['json']), 'change your password'), "$k signs in independently and is blocked from the inbox until the password is changed");
}
$bad = $form('csrH', '/settings/password', ['current_password' => $P['HIRA'], 'new_password' => 'short', 'new_password2' => 'short']);
t((int)$one('SELECT must_change_password FROM users WHERE id=?', [$u['HIRA']['id']]) === 1, 'a weak new password is refused');
$NEW = [];
foreach (['HIRA' => 'csrH', 'AMINA' => 'csrA', 'HAMMAD' => 'csrM'] as $k => $key) {
    $NEW[$k] = 'Fresh-' . $rand(5) . '-' . substr($k, 0, 1) . '7q';
    $form($key, '/settings/password', ['current_password' => $P[$k], 'new_password' => $NEW[$k], 'new_password2' => $NEW[$k]]);
    $loginAs($key, $E[$k], $NEW[$k]);
    t((int)$one('SELECT must_change_password FROM users WHERE id=?', [$u[$k]['id']]) === 0 && $w2($key, 'GET', '/api/conversations')['code'] === 200 && !password_verify($P[$k], (string)$one('SELECT password FROM users WHERE id=?', [$u[$k]['id']])), "$k changed the temporary password and can now use the inbox; the old one no longer works");
}

g('Activation and deactivation');
$form('adm', '/agents/toggle', ['id' => $u['HAMMAD']['id']]);
t($one('SELECT status FROM users WHERE id=?', [$u['HAMMAD']['id']]) === 'disabled' && $w2('csrM', 'GET', '/api/conversations')['code'] !== 200, 'deactivating signs Hammad out on the next request');
$r = $loginAs('csrM2', $E['HAMMAD'], $NEW['HAMMAD']);
t($w2('csrM2', 'GET', '/api/conversations')['code'] !== 200, 'a deactivated account cannot sign in again');
$form('adm', '/agents/toggle', ['id' => $u['HAMMAD']['id']]);
$loginAs('csrM', $E['HAMMAD'], $NEW['HAMMAD']);
t($one('SELECT status FROM users WHERE id=?', [$u['HAMMAD']['id']]) === 'active' && $w2('csrM', 'GET', '/api/conversations')['code'] === 200, 'reactivating restores access');
t($form('csrH', '/agents/toggle', ['id' => $u['AMINA']['id']])['code'] === 403 && $one('SELECT status FROM users WHERE id=?', [$u['AMINA']['id']]) === 'active', 'an agent cannot deactivate anybody');
t($html('csrH', '/agents')['code'] === 403 && $form('csrH', '/agents', ['name' => 'X', 'email' => 'x@example.test', 'password' => 'Abcdef12345', 'role' => 'admin'])['code'] === 403, 'an agent cannot open Agents & Teams or create users');

g('Number access: nothing is granted by the setup');
$cvA = $mkConv('Visible on A', '923005550001'); $cvB = $exec("INSERT INTO conversations (channel_id,contact_id,status,created_at) VALUES (?,?, 'open', NOW())", [$CH['B']['id'], $cvA['contact']]);
$pdo->exec("UPDATE conversations SET last_inbound_at=NOW() WHERE id IN ({$cvA['conv']}, $cvB)");
$pdo->exec("UPDATE conversations SET assigned_agent_id={$u['HIRA']['id']} WHERE id IN ({$cvA['conv']}, $cvB)");
$mock('inbound', ['pnid' => $CH['A']['pnid'], 'to' => '923005550001']);
$list = fn(string $who) => array_column($w2($who, 'GET', '/api/conversations')['json']['items'] ?? $w2($who, 'GET', '/api/conversations')['json']['conversations'] ?? [], 'id');
t($list('csrH') === [] && $w2('csrH', 'POST', '/api/send', ['conversation_id' => $cvA['conv'], 'text' => 'hello'])['code'] >= 400, 'before any grant Hira sees no chats and cannot reply, even to a chat assigned to her');
$r = $form('adm', '/agents/update', ['id' => $u['HIRA']['id'], 'name' => 'Hira Anwar', 'email' => $E['HIRA'], 'role' => 'agent', 'status' => 'active', 'channels' => [$CH['A']['id']]]);
t($all('SELECT channel_id FROM agent_channels WHERE user_id=?', [$u['HIRA']['id']]) === [['channel_id' => (string)$CH['A']['id']]] || array_column($all('SELECT channel_id FROM agent_channels WHERE user_id=?', [$u['HIRA']['id']]), 'channel_id') == [$CH['A']['id']], 'granting one number through the existing Edit user screen gives exactly that number');
$ids2 = array_map('intval', $list('csrH'));
t(in_array($cvA['conv'], $ids2, true) && !in_array($cvB, $ids2, true), 'Hira now sees her chat on the permitted number and not the one on the other number');
t($w2('csrH', 'POST', '/api/send', ['conversation_id' => $cvA['conv'], 'text' => 'Test reply from local suite'])['code'] === 200, 'she can reply on the permitted number (mock WhatsApp only)');
t($w2('csrH', 'POST', '/api/send', ['conversation_id' => $cvB, 'text' => 'Should be refused'])['code'] >= 400 && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction='out'", [$cvB]) === 0, 'she cannot reply on the number she has no access to');
t($list('csrA') === [] && $list('csrM') === [], 'Amina and Hammad, with no grant, see nothing');

g('Hira Anwar as the preferred Human CSR agent');
$hp = $html('adm', '/handover')['body'];
t(str_contains($hp, 'Preferred human CSR agent') && str_contains($hp, 'Hira Anwar') && str_contains($hp, 'Amina Sajjad') && str_contains($hp, 'Hammad Alam'), 'the existing /handover dropdown lists the three accounts');
t($prefsApi('csrH', ['preferred_user_id' => $u['HIRA']['id']])['code'] >= 400 && $setting('handover_preferred_user_id') !== (string)$u['HIRA']['id'], 'an agent cannot choose the preferred agent');
$sv = $prefsApi('adm', ['preferred_user_id' => $u['HIRA']['id'], 'sla_urgent' => 5, 'sla_normal' => 30]);
t($setting('handover_preferred_user_id') === (string)$u['HIRA']['id'], 'an admin selects Hira Anwar in the dropdown; her id is stored in the setting, not in code');
t($state()['ai'] === $before['ai'] && $state()['ch'] === $before['ch'], 'the existing AI agents and channels are untouched by the selection');
$pdo->exec("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=" . (int)$CH['A']['id']);
foreach (['csrA' => 'AMINA'] as $_ => $k) $form('adm', '/agents/update', ['id' => $u[$k]['id'], 'name' => $u[$k]['name'], 'email' => $E[$k], 'role' => 'agent', 'status' => 'active', 'channels' => [$CH['A']['id']]]);

g('Handover reaches Hira first and nobody else is auto-assigned');
$online = fn(array $ids2) => $pdo->exec("UPDATE users SET presence='offline', last_seen_at=NOW() - INTERVAL 1 DAY") + $pdo->exec('UPDATE users SET presence="online", last_seen_at=NOW() WHERE id IN (' . implode(',', array_map('intval', $ids2 ?: [0])) . ')');
$esc = fn(array $c, array $p = []) => $act('escalate', ['conversation_id' => $c['conv']] + $p);
$mkc = function (string $n, string $wa) use ($mkConv, $msg, $pdo): array { $c = $mkConv($n, $wa); $msg($c, 'in', 'customer', 'I need a person please'); $pdo->exec('UPDATE conversations SET last_inbound_at=NOW() WHERE id=' . (int)$c['conv']); return $c; };
$online([$u['HIRA']['id'], $u['AMINA']['id']]);
$c1 = $mkc('To Hira', '923005551001'); $esc($c1, ['reason_code' => 'customer_asked', 'priority' => 'urgent']);
t((int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c1['conv']]) === (int)$u['HIRA']['id'] && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 1, 'Hira online: the chat is assigned to her and the AI is paused');
$online([$u['AMINA']['id']]);
$c2 = $mkc('Hira offline', '923005551002'); $esc($c2, ['reason_code' => 'other']);
t($one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$c2['conv']]) === null && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c2['conv']]) === 1, 'Hira offline: the chat waits unassigned; Amina (online, eligible) is NOT auto-assigned; the AI is paused');
$hv2 = $all('SELECT * FROM handover_events WHERE conversation_id=?', [$c2['conv']])[0] ?? [];
t(($hv2['assignment'] ?? '') === 'queued', 'recorded as waiting in the queue');
t($w2('csrA', 'POST', '/api/ai/resume', ['conversation_id' => $c1['conv']])['code'] >= 400 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 1, 'Amina cannot resume the AI on Hira\'s chat');
t($w2('csrA', 'POST', '/api/ai/resume', ['conversation_id' => $c2['conv']])['code'] >= 400 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c2['conv']]) === 1, 'and cannot resume a chat nobody holds (supervisor only)');
$rr = $w2('csrH', 'POST', '/api/ai/resume', ['conversation_id' => $c1['conv']]);
t($rr['code'] === 422 && !empty($rr['json']['needs_confirmation']) && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 1, 'Hira needs to confirm before resuming a customer-asked handover');
$rr = $w2('csrH', 'POST', '/api/ai/resume', ['conversation_id' => $c1['conv'], 'confirm' => '1']);
t($rr['code'] === 200 && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$c1['conv']]) === 0 && $one("SELECT status FROM handover_events WHERE conversation_id=?", [$c1['conv']]) === 'closed', 'after confirming, Hira (the holder) resumes the AI and the handover closes');

g('Existing integrations untouched');
t($state()['ai'] === $before['ai'] && (int)$one('SELECT COUNT(*) FROM ai_agents') === (int)$aiBefore, 'AI employee records (including the existing AI Hira and Nora) are unchanged by this work');
$prot = trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- public/webhooks docs/n8n app/Services/WebhookService.php app/Services/N8nService.php app/Services/ConversationService.php'));
t($prot === '' || !preg_match('/\S+\s+(public\/webhooks|app\/Services\/WebhookService|app\/Services\/N8nService|app\/Services\/ConversationService)/', $prot), 'webhook, n8n and conversation services are unchanged');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
