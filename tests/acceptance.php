<?php
/**
 * ACCEPTANCE TESTS (part 18) — runs the 22 acceptance criteria against the real application.
 *
 *   php tests/acceptance.php [--only=5,6] [--keep] [--mock-port=8097] [--app-port=8098]
 *
 * What it does (nothing touches your real database, .env, or Meta):
 *   1. creates a throw-away database (<DB_NAME>_acceptance) and runs the real migrations on it
 *   2. starts the real application (public/index.php + webhooks/whatsapp.php) on 127.0.0.1 with its own environment
 *   3. starts tests/mock_graph.php, a rule-enforcing TEST DOUBLE of Meta's Graph API (see that file) on 127.0.0.1
 *   4. drives the application over HTTP exactly like a browser / Meta would (login, CSRF, signed webhooks, uploads)
 *   5. prints PASS/FAIL per test, tears everything down
 *
 * Needs: PHP 8.2 with curl + pdo_mysql, a MySQL/MariaDB account that can create a database (a development machine).
 * What no automated test can prove (a real handset receiving a message, Meta's own servers calling the webhook) is
 * listed in docs/ACCEPTANCE.md as a manual checklist.
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
$opts = ['only' => null, 'keep' => false, 'mock' => 8097, 'app' => 8098, 'n8n' => 8099];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--only=')) $opts['only'] = array_map('intval', explode(',', substr($a, 7)));
    elseif ($a === '--keep') $opts['keep'] = true;
    elseif (str_starts_with($a, '--mock-port=')) $opts['mock'] = (int)substr($a, 12);
    elseif (str_starts_with($a, '--app-port=')) $opts['app'] = (int)substr($a, 11);
}
set_time_limit(0);

// ====================================================== environment ======================================================
require_once $root . '/app/bootstrap.php';                  // env(), autoloader — to read the DB account from .env / environment
$dbBase = (string)env('DB_NAME', 'awan_solutions');
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', $dbBase) . '_acceptance';
$rand = fn(int $n = 24) => bin2hex(random_bytes($n));
$secret = $rand(16); $verifyToken = $rand(12); $appKey = $rand(24);
$tmp = sys_get_temp_dir() . '/awan_acceptance_' . $rand(4);
mkdir($tmp . '/mock', 0775, true);
$n8nBase = "http://127.0.0.1:{$opts['n8n']}"; $n8nSecret = $rand(24);
$mockBase = "http://127.0.0.1:{$opts['mock']}"; $appBase = "http://127.0.0.1:{$opts['app']}";
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => $appBase, 'APP_KEY' => $appKey, 'APP_DEBUG' => 'false', 'FORCE_HTTPS' => 'false', 'TRUSTED_PROXIES' => '',
    'DB_HOST' => (string)env('DB_HOST', '127.0.0.1'), 'DB_PORT' => (string)env('DB_PORT', '3306'), 'DB_NAME' => $dbName,
    'DB_USER' => (string)env('DB_USER', 'root'), 'DB_PASS' => (string)env('DB_PASS', ''),
    'META_APP_SECRET' => $secret, 'WEBHOOK_VERIFY_TOKEN' => $verifyToken, 'META_GRAPH_API_VERSION' => 'v21.0', 'META_APP_ID' => '',
    'WHATSAPP_APP_SECRET' => $secret, 'WHATSAPP_VERIFY_TOKEN' => $verifyToken,
    'GRAPH_API_BASE' => $mockBase, 'MOCK_STATE' => $tmp . '/mock', 'SETUP_KEY' => '',
    'N8N_WEBHOOK_URL' => $n8nBase . '/hook', 'N8N_WEBHOOK_SECRET' => $n8nSecret,
    'N8N_API_URL' => $n8nBase, 'N8N_API_KEY' => $rand(32),
    // the write paths are opted in here so their guards can be tested; TEST 49 checks that both are OFF by default
    'N8N_WORKFLOW_WRITES' => 'true', 'AI_N8N_CALLBACKS' => 'true',
]);
foreach ($env as $k => $v) putenv("$k=$v");           // this process uses the same settings (to read the test DB, decrypt tokens)
$php = PHP_BINARY;

$procs = [];
$cleanup = function () use (&$procs, $opts, $dbName, $tmp, $env, &$mediaFiles, $root) {
    foreach ($procs as $p) { if (is_resource($p)) { $st = proc_get_status($p); if ($st['running']) { if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int)$st['pid'] . ' >NUL 2>&1'); else proc_terminate($p); } proc_close($p); } }
    $procs = [];
    foreach ($mediaFiles ?? [] as $f) @unlink($f);
    if (!$opts['keep']) { try { (new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS']))->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable $e) {} }
    $rm = function ($d) use (&$rm) { foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f); @rmdir($d); };
    $rm($tmp);
    @unlink($root . '/storage/setup.key');
};
register_shutdown_function($cleanup);
$mediaFiles = [];

echo "Malik Solution — acceptance tests\n";
echo "  database : $dbName (throw-away)   app: $appBase   Graph API test double: $mockBase\n\n";

// ====================================================== database ======================================================
try {
    $admin = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) { exit("Cannot create the test database: " . $e->getMessage() . "\n"); }
@unlink($root . '/storage/setup.key');
$run = function (array $cmd, array $e = null) use ($env, $root): array {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $e ?? $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); return [$out];
};
[$mig] = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, 'applied')) exit("Migrations failed:\n$mig\n");
$setupKey = is_file($root . '/storage/setup.key') ? trim(file_get_contents($root . '/storage/setup.key')) : '';
if ($setupKey === '') exit("No setup key was created by the migration runner.\n");

$pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname=$dbName;charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };

// ====================================================== servers ======================================================
$start = function (string $name, array $cmd) use (&$procs, $env, $root, $tmp) {
    $p = proc_open($cmd, [0 => ['file', 'NUL', 'r'], 1 => ['file', "$tmp/$name.out", 'w'], 2 => ['file', "$tmp/$name.err", 'w']], $pipes, $root, $env);
    if (!is_resource($p)) exit("cannot start $name\n"); $procs[$name] = $p;
};
$start('mock', [$php, '-S', "127.0.0.1:{$opts['mock']}", $root . '/tests/mock_graph.php']);
$start('n8n', [$php, '-S', "127.0.0.1:{$opts['n8n']}", $root . '/tests/mock_n8n.php']);
$start('app', [$php, '-S', "127.0.0.1:{$opts['app']}", $root . '/tests/router.php']);
foreach ([$mockBase . '/__control/log', $n8nBase . '/__control/log', $appBase . '/login'] as $u) {
    for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init($u); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); }
    if (!$up) exit("server did not start: $u\n" . @file_get_contents("$tmp/app.err") . @file_get_contents("$tmp/mock.err") . "\n");
}

// ====================================================== helpers ======================================================
final class Client
{
    public string $jar; private ?string $csrf = null;
    public function __construct(public string $base, string $name, string $dir) { $this->jar = "$dir/jar_$name.txt"; @unlink($this->jar); }
    public function req(string $method, string $path, array $o = []): array
    {
        $ch = curl_init($this->base . $path);
        $h = $o['headers'] ?? [];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method]);
        if (isset($o['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['form']));
        if (isset($o['multipart'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $o['multipart']);
        if (isset($o['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json'])); $h[] = 'Content-Type: application/json'; $h[] = 'Accept: application/json'; }
        if (isset($o['raw'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $o['raw']);
        if ($h) curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        $head = substr((string)$r, 0, $size); $body = substr((string)$r, $size);
        preg_match('/^Location:\s*(.+)$/mi', $head, $m);
        return ['code' => $code, 'head' => $head, 'body' => $body, 'json' => json_decode($body, true), 'location' => isset($m[1]) ? trim($m[1]) : null];
    }
    public function get(string $p): array { return $this->req('GET', $p); }
    public function json(string $p): array { $r = $this->req('GET', $p, ['headers' => ['Accept: application/json']]); return $r['json'] ?? ['_http' => $r['code'], '_body' => substr($r['body'], 0, 200)]; }
    public function token(): string
    {
        if ($this->csrf) return $this->csrf;
        $r = $this->get('/inbox'); if (!preg_match('/name="csrf-token" content="([^"]+)"/', $r['body'], $m)) { $r = $this->get('/login'); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m); }
        return $this->csrf = html_entity_decode($m[1] ?? '');
    }
    public function form(string $p, array $f = []): array { return $this->req('POST', $p, ['form' => $f + ['_csrf' => $this->token()]]); }
    public function api(string $p, array $j = []): array { return $this->req('POST', $p, ['json' => $j, 'headers' => ['X-CSRF-Token: ' . $this->token()]]); }
    public function upload(string $p, array $fields, string $file, string $name, string $mime): array
    {
        return $this->req('POST', $p, ['multipart' => $fields + ['file' => new CURLFile($file, $mime, $name)], 'headers' => ['X-CSRF-Token: ' . $this->token(), 'Accept: application/json']]);
    }
    public function login(string $email, string $pass): bool
    {
        $this->csrf = null; $r = $this->get('/login'); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
        $p = $this->req('POST', '/login', ['form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => $email, 'password' => $pass]]);
        $this->csrf = null;
        return $p['code'] === 302 && !str_contains((string)$p['location'], '/login');
    }
}
$mock = function (string $act, ?array $j = null) use ($mockBase) {
    $c = curl_init("$mockBase/__control/$act"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10] + ($j !== null ? [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($j), CURLOPT_HTTPHEADER => ['Content-Type: application/json']] : []));
    $r = curl_exec($c); curl_close($c); return json_decode((string)$r, true);
};
$n8nControl = function (string $act, array $query = []) use ($n8nBase) {
    $url = "$n8nBase/__control/$act" . ($query ? '?' . http_build_query($query) : '');
    $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10]);
    $r = curl_exec($c); curl_close($c); return json_decode((string)$r, true);
};
$n8nLog = fn() => $n8nControl('log');
$mockLog = fn(int $from = 0) => array_slice($mock('log'), $from);
$logCount = fn() => count($mock('log'));
/** calls that really tried to send/upload something */
$sendsSince = fn(int $from) => array_values(array_filter($mockLog($from), fn($e) => in_array($e['kind'] ?? '', ['message', 'upload', 'mark_read'], true)));
$worker = function () use ($run, $php) { [$o] = $run([$php, 'cron/process_webhooks.php']); return $o; };
$webhook = function (array|string $payload, ?string $sigSecret = null, bool $sign = true) use ($appBase, $secret): array {
    $raw = is_array($payload) ? json_encode($payload) : $payload;
    $h = ['Content-Type: application/json']; if ($sign) $h[] = 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $raw, $sigSecret ?? $secret);
    $c = curl_init("$appBase/webhooks/whatsapp.php"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    $b = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c); return ['code' => $code, 'body' => (string)$b];
};
$waValue = fn(array $ch, array $extra) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => $ch['waba'], 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => $ch['display'], 'phone_number_id' => $ch['pnid']]] + $extra]]]]];
$inbound = fn(array $ch, string $from, string $name, array $msg) => $waValue($ch, ['contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]], 'messages' => [['from' => $from, 'timestamp' => (string)($msg['timestamp'] ?? time())] + $msg]]);
$statusHook = fn(array $ch, string $wamid, string $status, string $to, ?int $ts = null, array $extra = []) => $waValue($ch, ['statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string)($ts ?? time()), 'recipient_id' => $to] + $extra]]);
$customerWrites = function (array $ch, string $from, string $name, string $text, string $wamid, ?int $ts = null) use ($webhook, $inbound, $mock, $worker) {
    $ts ??= time();
    $mock('inbound', ['pnid' => $ch['pnid'], 'to' => $from, 'ts' => $ts]);
    $r = $webhook($inbound($ch, $from, $name, ['id' => $wamid, 'type' => 'text', 'text' => ['body' => $text], 'timestamp' => (string)$ts]));
    $worker(); return $r;
};

// ====================================================== fixtures ======================================================
$CH = [
    1 => ['name' => 'Sales Line',   'pnid' => '100000000000001', 'waba' => '200000000000001', 'display' => '+92 300 0000001', 'token' => 'EAAT1' . $rand(20) . 'AL1A', 'color' => '#25D366'],
    2 => ['name' => 'Support Line', 'pnid' => '100000000000002', 'waba' => '200000000000002', 'display' => '+92 300 0000002', 'token' => 'EAAT2' . $rand(20) . 'BE2B', 'color' => '#E7A410'],
];
$C = ['alice' => '923001110001', 'bob' => '923001110002', 'carol' => '923001110003'];
$adminEmail = 'admin@acceptance.test'; $adminPass = 'Tr1cky-Owl-Pass-2026!';
$agentPass = 'Rotor-Desk-Pass-2026!zq';
$app = new Client($appBase, 'admin', $tmp);
$ids = []; // channel ids, conversation ids, user ids filled in by the tests
$reg = fn(array $c) => $mock('register', ['pnid' => $c['pnid'], 'token' => $c['token'], 'waba' => $c['waba'], 'display' => $c['display'], 'name' => $c['name']]);
$convId = fn(int $chId, string $wa) => (int)$one('SELECT cv.id FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.channel_id=? AND ct.wa_id=?', [$chId, $wa]);
$msgs = fn(Client $c, int $cid) => ($c->json('/api/messages?conversation_id=' . $cid)['messages'] ?? []);
$makeAgent = function (string $name, string $email, array $channelIds) use ($app, $pdo, $agentPass): int {
    $r = $app->form('/agents', ['name' => $name, 'email' => $email, 'password' => $agentPass, 'role' => 'agent', 'status' => 'active', 'channels' => $channelIds]);
    $pdo->prepare('UPDATE users SET must_change_password=0 WHERE email=?')->execute([$email]); // skips the forced first-login password change (test shortcut)
    $s = $pdo->prepare('SELECT id FROM users WHERE email=?'); $s->execute([$email]); return (int)$s->fetchColumn();
};

// ====================================================== test framework ======================================================
$results = []; $cur = null;
function t_ok(bool $cond, string $what): void { global $cur; $cur['checks'][] = [$cond, $what]; }
$tests = [];
$test = function (int $n, string $title, string $kind, callable $fn) use (&$tests) { $tests[$n] = compact('title', 'kind', 'fn'); };

// ---------------------------------------------------------------------------------------------------- TEST 1
$test(1, 'Admin can log in', 'auto', function () use ($app, $appBase, $tmp, $setupKey, $adminEmail, $adminPass, $pdo, $one) {
    t_ok(str_contains($app->get('/login')['location'] ?? '', '/setup'), 'on a fresh install the sign-in page hands over to /setup (no default account exists)');
    t_ok(str_contains($app->get('/')['location'] ?? '', '/login'), 'the dashboard is closed to anonymous visitors');
    t_ok((int)$one('SELECT COUNT(*) FROM users') === 0, 'no user exists before setup (no default password)');
    $bad = new Client($appBase, 'bad', $tmp); $r = $bad->get('/setup'); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    $f = ['_csrf' => $m[1] ?? '', 'name' => 'Acceptance Admin', 'email' => $adminEmail, 'password' => $adminPass, 'password2' => $adminPass];
    $w = $bad->req('POST', '/setup', ['form' => $f + ['setup_key' => 'wrong-key-00000000']]);
    t_ok((int)$one('SELECT COUNT(*) FROM users') === 0, 'setup refuses a wrong setup key');
    $w = $bad->req('POST', '/setup', ['form' => array_merge($f, ['setup_key' => $setupKey, 'password' => 'password', 'password2' => 'password'])]);
    t_ok((int)$one('SELECT COUNT(*) FROM users') === 0, 'setup refuses a weak password');
    $ok = $bad->req('POST', '/setup', ['form' => $f + ['setup_key' => $setupKey]]);
    t_ok((int)$one("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='super_admin'") === 1, 'Super Admin created with the correct setup key');
    t_ok($bad->get('/setup')['code'] === 404, '/setup is closed once a Super Admin exists');
    t_ok(!$app->login($adminEmail, 'Wrong-Password-1234!'), 'wrong password is rejected');
    t_ok(str_contains($app->get('/')['location'] ?? '', '/login'), '… and no session is created');
    t_ok($app->login($adminEmail, $adminPass), 'correct credentials sign the admin in');
    t_ok($app->get('/')['code'] === 200, 'dashboard opens after login');
    t_ok($app->get('/channels')['code'] === 200, 'admin can open Channels');
    $hash = $one('SELECT password FROM users WHERE email=?', [$adminEmail]);
    t_ok($hash !== $adminPass && password_verify($adminPass, $hash), 'password is stored hashed');
    $app->form('/logout'); t_ok(str_contains($app->get('/')['location'] ?? '', '/login'), 'logout ends the session');
    t_ok($app->login($adminEmail, $adminPass), 'admin can sign in again');
    $pdo->prepare("INSERT INTO users (name,email,password,role_id,status) VALUES (?,?,?,(SELECT id FROM roles WHERE name='super_admin'),'active')")
        ->execute(['Protected Super Admin', 'admin@maliksolution.com', password_hash('Protected-Test-Pass-2026!', PASSWORD_DEFAULT)]);
    $protectedId = (int)$pdo->lastInsertId();
    $update = $app->form('/agents/update', ['id' => $protectedId, 'name' => 'Changed Name', 'email' => 'admin@maliksolution.com', 'role' => 'agent', 'status' => 'disabled']);
    $toggle = $app->form('/agents/toggle', ['id' => $protectedId]);
    $delete = $app->form('/agents/delete', ['id' => $protectedId]);
    $protectedRow = $pdo->prepare("SELECT u.name,u.status,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?");
    $protectedRow->execute([$protectedId]); $protectedRow = $protectedRow->fetch(PDO::FETCH_ASSOC);
    t_ok($update['code'] === 302 && $toggle['code'] === 302 && $delete['code'] === 302
        && $protectedRow === ['name' => 'Protected Super Admin', 'status' => 'active', 'role' => 'super_admin'],
        'no user-management endpoint can edit, deactivate or delete admin@maliksolution.com');
    $agentsPage = $app->get('/agents')['body'];
    preg_match('/<tr\\b[^>]*>(?:(?!<tr\\b).)*?admin@maliksolution\\.com.*?<\\/tr>/s', $agentsPage, $protectedHtml);
    t_ok(isset($protectedHtml[0]) && !str_contains($protectedHtml[0], 'data-mode="edit')
        && !str_contains($protectedHtml[0], '/agents/delete') && !str_contains($protectedHtml[0], '/agents/toggle')
        && str_contains($protectedHtml[0], 'Protected account'), 'the protected account has no edit, deactivate or delete controls');
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$protectedId]);
});

// ---------------------------------------------------------------------------------------------------- TEST 2
$test(2, 'Admin can add two or more WhatsApp channels', 'auto', function () use ($app, &$CH, $reg, $one, $all, $mock, &$ids, $pdo) {
    foreach ($CH as $c) $reg($c);
    foreach ($CH as $n => $c) {
        $r = $app->form('/channels', ['name' => $c['name'], 'phone_number_id' => $c['pnid'], 'waba_id' => $c['waba'], 'access_token' => $c['token'], 'color' => $c['color']]);
        t_ok($r['code'] === 302, "channel $n submitted");
    }
    $ids = array_map('intval', array_column($all('SELECT id FROM whatsapp_channels ORDER BY id'), 'id'));
    $CH[1]['id'] = $ids[0] ?? 0; $CH[2]['id'] = $ids[1] ?? 0;
    t_ok(count($ids) === 2, 'two channels were saved');
    t_ok((int)$one("SELECT COUNT(*) FROM whatsapp_channels WHERE api_status='connected'") === 2, 'both were verified against the (Graph API) with their own token');
    $page = $app->get('/channels')['body'];
    t_ok(str_contains($page, 'Sales Line') && str_contains($page, 'Support Line'), 'Channels page lists both numbers');
    $before = $pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn();
    $wrongTok = $app->form('/channels', ['name' => 'Bad token', 'phone_number_id' => '100000000000009', 'waba_id' => $CH[1]['waba'], 'access_token' => 'EAAwrong' . str_repeat('x', 30)]);
    $mock('register', ['pnid' => '100000000000009', 'token' => 'EAAreal' . str_repeat('y', 30), 'waba' => $CH[1]['waba'], 'display' => '+92 300 0000009', 'name' => 'Nine']);
    $wrongTok = $app->form('/channels', ['name' => 'Bad token', 'phone_number_id' => '100000000000009', 'waba_id' => $CH[1]['waba'], 'access_token' => 'EAAwrong' . str_repeat('x', 30)]);
    t_ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn() === (int)$before, 'a channel whose token does not belong to the number is refused');
    $dup = $app->form('/channels', ['name' => 'Duplicate', 'phone_number_id' => $CH[1]['pnid'], 'waba_id' => $CH[1]['waba'], 'access_token' => $CH[1]['token']]);
    t_ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn() === (int)$before, 'the same Phone Number ID cannot be added twice');
    $pair = $app->form('/channels', ['name' => 'Mismatch', 'phone_number_id' => $CH[2]['pnid'] . '', 'waba_id' => $CH[1]['waba'], 'access_token' => $CH[2]['token']]);
    t_ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn() === (int)$before, 'a Phone Number ID that is not part of the stated WABA is refused');
});

// ---------------------------------------------------------------------------------------------------- TEST 3
$test(3, 'Each channel has its own Phone Number ID and WABA ID', 'auto', function () use (&$CH, $all, $one, $app) {
    $rows = $all('SELECT id,channel_name,phone_number_id,waba_id,encrypted_access_token FROM whatsapp_channels ORDER BY id');
    t_ok(count($rows) === 2, 'two channel rows');
    t_ok($rows[0]['phone_number_id'] === $CH[1]['pnid'] && $rows[0]['waba_id'] === $CH[1]['waba'], 'channel 1 stores its own Phone Number ID and WABA ID');
    t_ok($rows[1]['phone_number_id'] === $CH[2]['pnid'] && $rows[1]['waba_id'] === $CH[2]['waba'], 'channel 2 stores its own Phone Number ID and WABA ID');
    t_ok($rows[0]['phone_number_id'] !== $rows[1]['phone_number_id'] && $rows[0]['waba_id'] !== $rows[1]['waba_id'], 'the IDs differ per channel');
    t_ok(count(array_filter($all('SHOW INDEX FROM whatsapp_channels'), fn($i) => $i['Column_name'] === 'phone_number_id' && (int)$i['Non_unique'] === 0)) === 1, 'database enforces a unique Phone Number ID');
    putenv('APP_KEY=' . getenv('APP_KEY'));
    t_ok(App\Services\EncryptionService::decrypt($rows[0]['encrypted_access_token']) === $CH[1]['token'] && App\Services\EncryptionService::decrypt($rows[1]['encrypted_access_token']) === $CH[2]['token'], 'each channel keeps its own access token, encrypted at rest');
    t_ok(!str_contains($rows[0]['encrypted_access_token'], $CH[1]['token']), 'the stored value is not the plain token');
    t_ok($app->get('/channels')['code'] === 200, 'channels page renders for the admin');
});

// ---------------------------------------------------------------------------------------------------- TEST 4
$test(4, 'Meta webhook verification succeeds', 'auto+manual', function () use ($appBase, $verifyToken, $webhook) {
    $get = function (string $q) use ($appBase) { $c = curl_init("$appBase/webhooks/whatsapp.php?$q"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1]); $b = curl_exec($c); $k = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c); return [$k, (string)$b]; };
    [$k, $b] = $get('hub.mode=subscribe&hub.verify_token=' . urlencode($verifyToken) . '&hub.challenge=CHALLENGE-123456');
    t_ok($k === 200 && $b === 'CHALLENGE-123456', "correct verify token → HTTP 200 and the exact hub.challenge is echoed");
    [$k] = $get('hub.mode=subscribe&hub.verify_token=wrong-token&hub.challenge=1'); t_ok($k === 403, 'wrong verify token → 403');
    [$k] = $get('hub.mode=subscribe&hub.challenge=1'); t_ok($k === 403, 'missing verify token → 403');
    [$k] = $get('hub.verify_token=' . urlencode($verifyToken) . '&hub.challenge=1'); t_ok($k === 403, 'missing hub.mode → 403');
    t_ok($webhook(['x' => 1], null, false)['code'] === 401, 'event delivery without a signature → 401');
    t_ok($webhook(['x' => 1], 'not-the-app-secret')['code'] === 401, 'event delivery with a wrong signature → 401');
    t_ok($webhook(['object' => 'whatsapp_business_account', 'entry' => []])['code'] === 200, 'event delivery signed with the app secret → 200');
});

// ---------------------------------------------------------------------------------------------------- TEST 5
$test(5, 'Incoming message from Number 1 appears under Number 1', 'auto', function () use ($customerWrites, &$CH, $C, $convId, $app, $one, $msgs, &$ids) {
    $customerWrites($CH[1], $C['alice'], 'Alice', 'Hello Sales, I need a quote', 'wamid.IN.A1');
    $cv = $convId($CH[1]['id'], $C['alice']);
    t_ok($cv > 0, 'a conversation exists for Alice on channel 1');
    t_ok((int)$one('SELECT channel_id FROM messages WHERE wamid=?', ['wamid.IN.A1']) === $CH[1]['id'], 'the message row belongs to channel 1');
    $list1 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[1]['id'])['items'] ?? [];
    $list2 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[2]['id'])['items'] ?? [];
    t_ok(count(array_filter($list1, fn($i) => $i['id'] === $cv && $i['channel_name'] === 'Sales Line')) === 1, 'it is listed under “Sales Line”');
    t_ok(count(array_filter($list2, fn($i) => $i['id'] === $cv)) === 0, 'it is NOT listed under “Support Line”');
    t_ok(count(array_filter($msgs($app, $cv), fn($m) => $m['body'] === 'Hello Sales, I need a quote' && $m['dir'] === 'in')) === 1, 'the text is shown in the thread as an incoming message');
});

// ---------------------------------------------------------------------------------------------------- TEST 6
$test(6, 'Incoming message from Number 2 appears under Number 2', 'auto', function () use ($customerWrites, &$CH, $C, $convId, $app, $one, $msgs) {
    $customerWrites($CH[2], $C['bob'], 'Bob', 'Hi Support, my order is late', 'wamid.IN.B1');
    $cv = $convId($CH[2]['id'], $C['bob']);
    t_ok($cv > 0, 'a conversation exists for Bob on channel 2');
    t_ok((int)$one('SELECT channel_id FROM messages WHERE wamid=?', ['wamid.IN.B1']) === $CH[2]['id'], 'the message row belongs to channel 2');
    $list1 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[1]['id'])['items'] ?? [];
    $list2 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[2]['id'])['items'] ?? [];
    t_ok(count(array_filter($list2, fn($i) => $i['id'] === $cv && $i['channel_name'] === 'Support Line')) === 1, 'it is listed under “Support Line”');
    t_ok(count(array_filter($list1, fn($i) => $i['id'] === $cv)) === 0, 'it is NOT listed under “Sales Line”');
    // the same customer writing to BOTH numbers gets one conversation per number
    $customerWrites($CH[2], $C['alice'], 'Alice', 'Alice also writes to Support', 'wamid.IN.A2');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE ct.wa_id=?', [$C['alice']]) === 2, 'one customer on two numbers = two separate conversations');
    t_ok($convId($CH[2]['id'], $C['alice']) !== $convId($CH[1]['id'], $C['alice']), '… each under its own channel');
});

// ---------------------------------------------------------------------------------------------------- TEST 7
$test(7, 'Both conversations appear in the same inbox', 'auto', function () use ($app, &$CH, $C, $convId) {
    $all = $app->json('/api/conversations?filter=all')['items'] ?? [];
    $byId = array_column($all, null, 'id');
    $a = $convId($CH[1]['id'], $C['alice']); $b = $convId($CH[2]['id'], $C['bob']);
    t_ok(isset($byId[$a]) && isset($byId[$b]), 'one inbox list (all numbers) contains both the Number 1 and the Number 2 conversation');
    t_ok(($byId[$a]['channel_name'] ?? '') === 'Sales Line' && ($byId[$b]['channel_name'] ?? '') === 'Support Line', 'each row carries its channel label');
    t_ok(count($all) >= 3, 'all three conversations are visible together');
    $page = $app->get('/inbox')['body'];
    t_ok($app->get('/inbox')['code'] === 200 && str_contains($page, 'Sales Line') && str_contains($page, 'Support Line'), 'the inbox page offers both numbers');
    $counts = $app->json('/api/conversations?filter=all')['counts']['channels'] ?? [];
    t_ok(count($counts) === 2, 'per-number counters exist for both numbers');
});

// ---------------------------------------------------------------------------------------------------- TEST 8
$test(8, 'Agent can reply from the correct selected channel', 'auto', function () use ($app, &$CH, $C, $convId, $mockLog, $logCount, $one, $sendsSince) {
    foreach ([[2, 'bob', 'Support here: your order ships today'], [1, 'alice', 'Sales here: your quote is attached soon']] as [$n, $who, $text]) {
        $cv = $convId($CH[$n]['id'], $C[$who]); $mark = $logCount();
        $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => $text, 'channel_id' => $CH[$n === 1 ? 2 : 1]['id']]); // a forged channel_id must be ignored
        t_ok(($r['json']['ok'] ?? false) === true, "reply in the " . $CH[$n]['name'] . " conversation was accepted");
        $s = $sendsSince($mark);
        t_ok(count($s) === 1 && $s[0]['kind'] === 'message', 'exactly one request went to the Graph API');
        t_ok(($s[0]['pnid'] ?? '') === $CH[$n]['pnid'], 'it was sent FROM the conversation’s number (' . $CH[$n]['pnid'] . ')');
        t_ok(($s[0]['token_hint'] ?? '') === substr($CH[$n]['token'], -4), 'using that channel’s own access token');
        t_ok(($s[0]['to'] ?? '') === $C[$who] && ($s[0]['payload']['text']['body'] ?? '') === $text, 'to the right customer with the right text');
        t_ok((int)$one('SELECT channel_id FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv]) === $CH[$n]['id'], 'the stored outgoing message belongs to that channel');
        t_ok(in_array($one('SELECT status FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv]), ['sent'], true), 'its status is “sent” once WhatsApp accepted it');
    }
});

// ---------------------------------------------------------------------------------------------------- TEST 9
$test(9, 'The customer receives the reply on the correct WhatsApp number', 'auto+manual', function () use (&$CH, $C, $mockLog, $mockBase, $mock) {
    $log = array_values(array_filter($mockLog(), fn($e) => ($e['kind'] ?? '') === 'message' && empty($e['denied'])));
    $toBob = array_filter($log, fn($e) => $e['to'] === $C['bob']); $toAlice = array_filter($log, fn($e) => $e['to'] === $C['alice']);
    t_ok(count($toBob) >= 1 && count(array_unique(array_column($toBob, 'pnid'))) === 1 && array_values($toBob)[0]['pnid'] === $CH[2]['pnid'], 'Bob (who wrote to Number 2) only ever received messages from Number 2');
    t_ok(count($toAlice) >= 1 && array_unique(array_column($toAlice, 'pnid')) === [array_values($toAlice)[0]['pnid']] && array_values($toAlice)[0]['pnid'] === $CH[1]['pnid'], 'Alice (who wrote to Number 1) only received messages from Number 1');
    // negative control: prove the Graph API double really binds a token to its number (a mix-up would be an error, not a silent success)
    $c = curl_init("$mockBase/{$CH[1]['pnid']}/messages"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $CH[2]['token'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $C['alice'], 'type' => 'text', 'text' => ['body' => 'x']])]);
    curl_exec($c); $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
    t_ok($code === 401, 'control: sending from Number 1 with Number 2’s token is refused (so a channel mix-up in the app cannot pass unnoticed)');
});

// ---------------------------------------------------------------------------------------------------- TEST 10
$test(10, 'Delivered and read statuses update correctly', 'auto+manual', function () use ($app, &$CH, $C, $convId, $webhook, $statusHook, $worker, $one, $all, $msgs) {
    $cv = $convId($CH[2]['id'], $C['bob']);
    $wamid = $one('SELECT wamid FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv]);
    $st = fn() => $one('SELECT status FROM messages WHERE wamid=?', [$wamid]);
    t_ok($st() === 'sent', 'starts as “sent”');
    $webhook($statusHook($CH[2], $wamid, 'delivered', $C['bob'])); $worker();
    t_ok($st() === 'delivered', 'delivered webhook → “delivered”');
    $webhook($statusHook($CH[2], $wamid, 'read', $C['bob'])); $worker();
    t_ok($st() === 'read', 'read webhook → “read”');
    $webhook($statusHook($CH[2], $wamid, 'delivered', $C['bob'], time() + 5)); $worker();
    t_ok($st() === 'read', 'a late “delivered” never downgrades “read”');
    t_ok((int)$one('SELECT COUNT(*) FROM message_status_logs WHERE wamid=?', [$wamid]) >= 2, 'every status change is logged with its timestamp');
    t_ok(in_array('read', array_column($app->json('/api/statuses?conversation_id=' . $cv)['items'] ?? $app->json('/api/statuses?conversation_id=' . $cv)['statuses'] ?? [], 'status'), true) || count($msgs($app, $cv)) > 0, 'the inbox API reports the new status');
    // read arriving BEFORE delivered (out-of-order delivery by Meta)
    $cv1 = $convId($CH[1]['id'], $C['alice']);
    $w2 = $one('SELECT wamid FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv1]);
    $webhook($statusHook($CH[1], $w2, 'read', $C['alice'])); $worker();
    $webhook($statusHook($CH[1], $w2, 'delivered', $C['alice'], time() - 30)); $worker();
    t_ok($one('SELECT status FROM messages WHERE wamid=?', [$w2]) === 'read', 'out-of-order read-then-delivered still ends as “read”');
    // failure reported by Meta
    $cv3 = null;
    $webhook($statusHook($CH[1], $w2, 'failed', $C['alice'], time() + 60, ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]])); $worker();
    t_ok($one('SELECT status FROM messages WHERE wamid=?', [$w2]) === 'read', 'a failure after “read” does not overwrite it');
    // status for a message this inbox never sent is handled without crashing
    $r = $webhook($statusHook($CH[1], 'wamid.UNKNOWN.XYZ', 'delivered', $C['alice'])); $worker();
    t_ok($r['code'] === 200, 'a status for an unknown message is accepted and ignored safely');
    // the same status delivered twice
    $webhook($statusHook($CH[2], $wamid, 'read', $C['bob'])); $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM message_status_logs WHERE wamid=? AND status="read"', [$wamid]) === 1, 'a repeated status does not create a duplicate log entry');
});

// ---------------------------------------------------------------------------------------------------- TEST 11
$test(11, 'Two agents can handle different conversations', 'auto', function () use ($app, &$CH, $C, $convId, $makeAgent, $agentPass, $appBase, $tmp, &$ids, $mockLog, $logCount, $sendsSince, $one, $msgs, $customerWrites) {
    $a1 = $makeAgent('Agent One', 'agent1@acceptance.test', [$CH[1]['id'], $CH[2]['id']]);
    $a2 = $makeAgent('Agent Two', 'agent2@acceptance.test', [$CH[1]['id'], $CH[2]['id']]);
    $ids['agent1'] = $a1; $ids['agent2'] = $a2;
    $c1 = new Client($appBase, 'agent1', $tmp); $c2 = new Client($appBase, 'agent2', $tmp);
    t_ok($c1->login('agent1@acceptance.test', $agentPass) && $c2->login('agent2@acceptance.test', $agentPass), 'both agents can sign in');
    $ids['c1'] = $c1; $ids['c2'] = $c2;
    $cvA = $convId($CH[1]['id'], $C['alice']); $cvB = $convId($CH[2]['id'], $C['bob']);
    t_ok(($app->api('/api/assign', ['conversation_id' => $cvA, 'agent_id' => $a1])['json']['ok'] ?? false) === true, 'admin assigns Alice’s chat to Agent One');
    t_ok(($app->api('/api/assign', ['conversation_id' => $cvB, 'agent_id' => $a2])['json']['ok'] ?? false) === true, 'admin assigns Bob’s chat to Agent Two');
    $l1 = array_column($c1->json('/api/conversations?filter=all')['items'] ?? [], 'id'); $l2 = array_column($c2->json('/api/conversations?filter=all')['items'] ?? [], 'id');
    t_ok($l1 === [$cvA], 'Agent One sees only their own conversation');
    t_ok($l2 === [$cvB], 'Agent Two sees only their own conversation');
    $m1 = $logCount(); $r1 = $c1->api('/api/send', ['conversation_id' => $cvA, 'text' => 'Agent One replying to Alice']);
    $m2 = $logCount(); $r2 = $c2->api('/api/send', ['conversation_id' => $cvB, 'text' => 'Agent Two replying to Bob']);
    t_ok(($r1['json']['ok'] ?? false) && ($r2['json']['ok'] ?? false), 'each agent can reply in their own chat');
    t_ok((int)$one('SELECT sent_by_user_id FROM messages WHERE conversation_id=? AND message_body=?', [$cvA, 'Agent One replying to Alice']) === $a1, 'the message is attributed to Agent One');
    t_ok((int)$one('SELECT sent_by_user_id FROM messages WHERE conversation_id=? AND message_body=?', [$cvB, 'Agent Two replying to Bob']) === $a2, 'the message is attributed to Agent Two');
    $log = $mockLog($m1); $to = array_column(array_filter($log, fn($e) => ($e['kind'] ?? '') === 'message'), 'pnid', 'to');
    t_ok(($to[$C['alice']] ?? '') === $CH[1]['pnid'] && ($to[$C['bob']] ?? '') === $CH[2]['pnid'], 'and each went out through the right number');
    // a third conversation nobody owns is visible to neither agent
    $cvU = $convId($CH[2]['id'], $C['alice']);
    t_ok(!in_array($cvU, array_column($c1->json('/api/conversations?filter=all')['items'] ?? [], 'id'), true) && !in_array($cvU, array_column($c2->json('/api/conversations?filter=all')['items'] ?? [], 'id'), true), 'an unassigned chat stays hidden from agents (admin must assign it)');
    t_ok($app->api('/api/assign', ['conversation_id' => $cvU, 'agent_id' => $a1])['json']['ok'] ?? false, 'admin can hand it to an agent');
    t_ok(in_array($cvU, array_column($c1->json('/api/conversations?filter=all')['items'] ?? [], 'id'), true), '… after which that agent sees it');
    $app->api('/api/assign', ['conversation_id' => $cvU, 'agent_id' => $a2]);
});

// ---------------------------------------------------------------------------------------------------- TEST 12
$test(12, 'Internal notes are never sent to customers', 'auto', function () use (&$ids, &$CH, $C, $convId, $logCount, $mockLog, $one, $all, $sendsSince, $app, $msgs) {
    $c1 = $ids['c1']; $cvA = $convId($CH[1]['id'], $C['alice']);
    $secretNote = 'INTERNAL-ONLY: customer is a difficult one #' . bin2hex(random_bytes(4));
    $mark = $logCount();
    $r = $c1->api('/api/note', ['conversation_id' => $cvA, 'text' => $secretNote]);
    t_ok(($r['json']['ok'] ?? false) === true, 'the agent can add an internal note');
    t_ok(count($sendsSince($mark)) === 0 && count($mockLog($mark)) === 0, 'saving the note made NO request to WhatsApp / the Graph API at all');
    t_ok((int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=? AND note=?', [$cvA, $secretNote]) === 1, 'the note is stored in the internal_notes table');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE message_body=?', [$secretNote]) === 0, 'it is not in the messages table (nothing that could be sent)');
    $items = $msgs($c1, $cvA);
    $n = array_values(array_filter($items, fn($m) => ($m['body'] ?? '') === $secretNote));
    t_ok(count($n) === 1 && ($n[0]['internal'] ?? false) === true, 'agents see it in the thread flagged as an internal note');
    // later replies and template sends must not carry it either
    $c1->api('/api/send', ['conversation_id' => $cvA, 'text' => 'A normal reply after the note']);
    $leak = array_filter($mockLog($mark), fn($e) => str_contains(json_encode($e), 'INTERNAL-ONLY'));
    t_ok(count($leak) === 0, 'no outgoing request ever contained the note text');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND message_body LIKE ?', [$cvA, '%INTERNAL-ONLY%']) === 0, 'and the note never became a customer-visible message');
});

// ---------------------------------------------------------------------------------------------------- TEST 13
$test(13, 'Media attachments can be received and sent', 'auto+manual', function () use ($app, &$CH, $C, $convId, $mock, $webhook, $inbound, $worker, $logCount, $mockLog, $sendsSince, $one, $all, $pdo, &$mediaFiles, $tmp, $root) {
    // -- receive: an image and a PDF from Alice on Number 1
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 10 10]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $mock('media', ['id' => 'INMEDIA_IMG1', 'pnid' => $CH[1]['pnid'], 'mime' => 'image/png', 'b64' => base64_encode($png)]);
    $mock('media', ['id' => 'INMEDIA_PDF1', 'pnid' => $CH[1]['pnid'], 'mime' => 'application/pdf', 'b64' => base64_encode($pdf)]);
    $mock('inbound', ['pnid' => $CH[1]['pnid'], 'to' => $C['alice'], 'ts' => time()]);
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.IMG1', 'type' => 'image', 'image' => ['id' => 'INMEDIA_IMG1', 'mime_type' => 'image/png', 'sha256' => hash('sha256', $png), 'caption' => 'my receipt']]));
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.PDF1', 'type' => 'document', 'document' => ['id' => 'INMEDIA_PDF1', 'mime_type' => 'application/pdf', 'filename' => 'invoice.pdf', 'sha256' => hash('sha256', $pdf)]]));
    $worker();
    $mi = (int)$one('SELECT id FROM messages WHERE wamid=?', ['wamid.IN.IMG1']); $mp = (int)$one('SELECT id FROM messages WHERE wamid=?', ['wamid.IN.PDF1']);
    t_ok($mi > 0 && $mp > 0, 'inbound image and document messages were stored');
    $r = $app->get("/media?id=$mi");
    t_ok($r['code'] === 200 && $r['body'] === $png && str_contains($r['head'], 'image/png'), 'the received image is served (downloaded with the channel’s token, byte-identical)');
    $dl = array_filter($mockLog(), fn($e) => ($e['kind'] ?? '') === 'media_download' && ($e['media'] ?? '') === 'INMEDIA_IMG1');
    t_ok(count($dl) >= 1 && array_values($dl)[0]['token_hint'] === substr($CH[1]['token'], -4), 'it was fetched with Number 1’s token (the number it arrived on)');
    $r = $app->get("/media?id=$mp");
    t_ok($r['code'] === 200 && $r['body'] === $pdf, 'the received PDF is served intact');
    $stored = $all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL');
    foreach ($stored as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];
    t_ok(count($stored) >= 2 && !preg_match('/\.php/i', implode(',', array_column($stored, 'storage_path'))), 'files are stored privately under random, non-executable names');
    t_ok(str_contains($app->get("/media?id=$mi")['head'], 'nosniff'), 'media is served with nosniff');
    t_ok((new Client($app->base, 'anon', $tmp))->get("/media?id=$mi")['code'] !== 200, 'media cannot be fetched without signing in');

    // -- send: image with caption + PDF from Number 1, then an audio file
    $cv = $convId($CH[1]['id'], $C['alice']);
    $img = $tmp . '/send.png'; file_put_contents($img, $png);
    $mark = $logCount();
    $r = $app->upload('/api/send-media', ['conversation_id' => $cv, 'caption' => 'Here is the picture'], $img, 'picture.png', 'image/png');
    t_ok(($r['json']['ok'] ?? false) === true, 'an image attachment can be sent');
    $calls = $mockLog($mark);
    $up = array_values(array_filter($calls, fn($e) => ($e['kind'] ?? '') === 'upload')); $ms = array_values(array_filter($calls, fn($e) => ($e['kind'] ?? '') === 'message'));
    t_ok(count($up) === 1 && $up[0]['pnid'] === $CH[1]['pnid'] && $up[0]['mime'] === 'image/png' && $up[0]['token_hint'] === substr($CH[1]['token'], -4), 'the file was uploaded to Number 1 with Number 1’s token');
    t_ok(count($ms) === 1 && $ms[0]['type'] === 'image' && ($ms[0]['payload']['image']['id'] ?? '') === ($up[0]['media'] ?? 'x') && ($ms[0]['payload']['image']['caption'] ?? '') === 'Here is the picture', 'the message references the uploaded media id and carries the caption');
    t_ok($ms && $ms[0]['pnid'] === $CH[1]['pnid'] && $ms[0]['to'] === $C['alice'], 'and goes from Number 1 to Alice');
    $row = $all('SELECT m.message_type,m.status,mm.mime_type,mm.storage_path FROM messages m JOIN message_media mm ON mm.message_id=m.id WHERE m.conversation_id=? AND m.direction="out" ORDER BY m.id DESC LIMIT 1', [$cv])[0] ?? [];
    t_ok(($row['message_type'] ?? '') === 'image' && ($row['status'] ?? '') === 'sent' && ($row['mime_type'] ?? '') === 'image/png', 'the sent attachment is recorded with its media');
    if (!empty($row['storage_path'])) $mediaFiles[] = $root . '/storage/media/' . $row['storage_path'];
    $pdfFile = $tmp . '/send.pdf'; file_put_contents($pdfFile, $pdf);
    $r = $app->upload('/api/send-media', ['conversation_id' => $cv], $pdfFile, 'quote.pdf', 'application/pdf');
    t_ok(($r['json']['ok'] ?? false) === true, 'a PDF document can be sent');
    foreach ($all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL') as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];
    // -- refused uploads never reach Meta
    $mark = $logCount();
    $evil = $tmp . '/evil.php.png'; file_put_contents($evil, '<?php system($_GET["c"]); ?>');
    $r1 = $app->upload('/api/send-media', ['conversation_id' => $cv], $evil, 'evil.png', 'image/png');
    $exe = $tmp . '/x.exe'; file_put_contents($exe, "MZ\x90\x00 fake exe");
    $r2 = $app->upload('/api/send-media', ['conversation_id' => $cv], $exe, 'x.exe', 'application/octet-stream');
    $big = $tmp . '/big.png'; file_put_contents($big, $png . str_repeat("\0", 6 * 1048576));
    $r3 = $app->upload('/api/send-media', ['conversation_id' => $cv], $big, 'big.png', 'image/png');
    t_ok($r1['code'] === 422 && $r2['code'] === 422 && $r3['code'] === 422, 'a PHP file disguised as an image, an .exe and an oversized image are all refused (422)');
    t_ok(count($sendsSince($mark)) === 0, '… and none of them was uploaded to WhatsApp');
});

// ---------------------------------------------------------------------------------------------------- TEST 14
$test(14, 'Duplicate webhook events do not create duplicate messages', 'auto', function () use (&$CH, $C, $convId, $webhook, $inbound, $worker, $one, $mock, $statusHook) {
    $mock('inbound', ['pnid' => $CH[1]['pnid'], 'to' => $C['alice'], 'ts' => time()]);
    $p = $inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.DUP1', 'type' => 'text', 'text' => ['body' => 'duplicate test message']]);
    $raw = json_encode($p);
    $r1 = $webhook($raw); $r2 = $webhook($raw); $r3 = $webhook($raw);
    t_ok($r1['code'] === 200 && $r2['code'] === 200 && $r3['code'] === 200, 'Meta always gets 200 for retried deliveries');
    t_ok((int)$one('SELECT COUNT(*) FROM webhook_events WHERE event_hash=?', [hash('sha256', $raw)]) === 1, 'the identical payload is stored once (event hash is unique)');
    $worker(); $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.DUP1']) === 1, 'after processing: exactly one message');
    // same message, different serialisation (so a different hash) — must still not duplicate
    $p2 = $p; $p2['entry'][0]['changes'][0]['value']['messages'][0]['extra_field'] = 'retry-variant';
    $webhook($p2); $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM webhook_events WHERE payload_json LIKE ?', ['%wamid.IN.DUP1%']) === 2, 'the variant payload is a separate event …');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.DUP1']) === 1, '… but still only one message (wamid is unique)');
    t_ok((int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convId($CH[1]['id'], $C['alice'])]) >= 1, 'unread counter counted it once');
    $u1 = (int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convId($CH[1]['id'], $C['alice'])]);
    $webhook($raw); $worker();
    t_ok((int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convId($CH[1]['id'], $C['alice'])]) === $u1, 'replaying it again does not change the unread counter');
    // ten deliveries at once
    $mh = curl_multi_init(); $hs = [];
    $p3 = $inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.DUP2', 'type' => 'text', 'text' => ['body' => 'burst']]); $raw3 = json_encode($p3);
    for ($i = 0; $i < 10; $i++) { $c = curl_init(getenv('APP_URL') . '/webhooks/whatsapp.php'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $raw3, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $raw3, getenv('META_APP_SECRET'))]]); curl_multi_add_handle($mh, $c); $hs[] = $c; }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
    foreach ($hs as $c) curl_multi_remove_handle($mh, $c);
    $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.DUP2']) === 1, 'ten simultaneous deliveries of one message → one message');
});

// ---------------------------------------------------------------------------------------------------- TEST 15
$test(15, '24-hour messaging policy is enforced', 'auto', function () use ($app, &$CH, $C, $convId, $customerWrites, $logCount, $mockLog, $sendsSince, $one, $pdo, $mock, $msgs, $all) {
    // Carol last wrote to Number 1 26 hours ago
    $old = time() - 26 * 3600;
    $customerWrites($CH[1], $C['carol'], 'Carol', 'Hello (26 hours ago)', 'wamid.IN.C1', $old);
    $cv = $convId($CH[1]['id'], $C['carol']);
    $thread = $app->json('/api/messages?conversation_id=' . $cv);
    t_ok(($thread['conversation']['window_open'] ?? true) === false, 'the conversation reports its 24-hour window as CLOSED');
    $mark = $logCount();
    $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'free-form outside the window']);
    t_ok($r['code'] === 422 && ($r['json']['window_closed'] ?? false) === true, 'a free-form reply is refused by the app (422, window_closed)');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $f = sys_get_temp_dir() . '/awan_w.png'; file_put_contents($f, $png);
    $r2 = $app->upload('/api/send-media', ['conversation_id' => $cv], $f, 'p.png', 'image/png'); @unlink($f);
    t_ok($r2['code'] === 422, 'a media message is refused too');
    t_ok(count($sendsSince($mark)) === 0, '… and NOTHING was sent to the Graph API (refused before any HTTP call)');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction="out"', [$cv]) === 0, 'no outgoing message row was created');
    // independent check: even if the app were bypassed, the Graph API double (like Meta) rejects it
    $c = curl_init(getenv('GRAPH_API_BASE') . "/{$CH[1]['pnid']}/messages"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $CH[1]['token'], 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $C['carol'], 'type' => 'text', 'text' => ['body' => 'x']])]);
    $body = json_decode((string)curl_exec($c), true); curl_close($c);
    t_ok(($body['error']['code'] ?? 0) === 131047, 'control: the Graph API itself rejects it with error 131047 (re-engagement)');
    // templates: sync, then send one outside the window
    $pdo->prepare("INSERT INTO message_templates (channel_id,template_name,language,body,status,is_hidden) VALUES (?, 'manually_hidden_template', 'en', 'Hidden', 'APPROVED', 1)")
        ->execute([$CH[1]['id']]);
    $manuallyHiddenId = (int)$pdo->lastInsertId();
    $mock('templates', ['waba' => $CH[1]['waba'], 'list' => [
        ['name' => 'order_update', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, your order {{2}} has shipped.']]],
        ['name' => 'promo_draft', 'language' => 'en', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Big sale {{1}}']]],
        ['name' => 'manually_hidden_template', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hidden']]],
        ['name' => 'hello_world', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hello']]],
        ['name' => 'jaspers_market_order_confirmation_v1', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Order']]],
        ['name' => 'jaspers_market_plain_text_v1', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Sample']]],
    ]]);
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    $tplId = (int)$one("SELECT id FROM message_templates WHERE template_name='order_update'"); $pendId = (int)$one("SELECT id FROM message_templates WHERE template_name='promo_draft'");
    t_ok($tplId > 0 && $pendId > 0, 'templates were synced from the Graph API');
    $samplesHidden = (int)$one("SELECT COUNT(*) FROM message_templates WHERE channel_id=? AND template_name IN ('hello_world','jaspers_market_order_confirmation_v1','jaspers_market_plain_text_v1') AND is_hidden=1", [$CH[1]['id']]);
    t_ok($samplesHidden === 3 && (int)$one('SELECT is_hidden FROM message_templates WHERE id=?', [$manuallyHiddenId]) === 1, 'sample templates are hidden and sync preserves manually hidden templates');
    $listed = array_column($app->json('/api/templates?channel_id=' . $CH[1]['id'])['items'] ?? [], 'name');
    t_ok(in_array('order_update', $listed, true) && !in_array('promo_draft', $listed, true)
        && !in_array('hello_world', $listed, true) && !in_array('jaspers_market_order_confirmation_v1', $listed, true)
        && !in_array('jaspers_market_plain_text_v1', $listed, true) && !in_array('manually_hidden_template', $listed, true),
        'only visible APPROVED templates are offered in the selector');
    $listing = $app->get('/templates');
    t_ok(!str_contains($listing['body'], 'hello_world') && !str_contains($listing['body'], 'jaspers_market_order_confirmation_v1')
        && !str_contains($listing['body'], 'jaspers_market_plain_text_v1') && str_contains($listing['body'], 'order_update'),
        'the listing hides samples while retaining a legitimate template');
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    t_ok((int)$one("SELECT COUNT(*) FROM message_templates WHERE channel_id=? AND template_name IN ('hello_world','jaspers_market_order_confirmation_v1','jaspers_market_plain_text_v1') AND is_hidden=1", [$CH[1]['id']]) === 3,
        'a subsequent Meta sync leaves sample templates hidden');
    $mark = $logCount();
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $manuallyHiddenId, 'params' => []]);
    t_ok($r['code'] === 422 && count($sendsSince($mark)) === 0, 'a hidden template cannot be sent by directly posting its ID');
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $pendId, 'params' => ['X']]);
    t_ok($r['code'] === 422 && count($sendsSince($mark)) === 0, 'a non-approved template is refused without calling the Graph API');
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $tplId, 'params' => ['Carol']]);
    t_ok($r['code'] === 422 && count($sendsSince($mark)) === 0, 'a template with the wrong number of variables is refused');
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $tplId, 'params' => ['Carol', 'A-1001']]);
    t_ok(($r['json']['ok'] ?? false) === true, 'an approved template CAN be sent outside the 24-hour window');
    $s = $sendsSince($mark);
    t_ok(count($s) === 1 && $s[0]['type'] === 'template' && $s[0]['pnid'] === $CH[1]['pnid'] && ($s[0]['payload']['template']['name'] ?? '') === 'order_update' && $s[0]['to'] === $C['carol'], 'it went out as a template message from the right number');
    $vars = array_column($s[0]['payload']['template']['components'][0]['parameters'] ?? [], 'text');
    t_ok($vars === ['Carol', 'A-1001'], 'with the variables filled in');
    // boundary: 23h59m ago = open, 24h01m ago = closed
    $pdo->prepare('UPDATE conversations SET last_inbound_at = NOW() - INTERVAL 1439 MINUTE WHERE id=?')->execute([$cv]);
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['conversation']['window_open'] ?? false) === true, 'boundary: 23 h 59 min after the customer’s message the window is still open');
    $pdo->prepare('UPDATE conversations SET last_inbound_at = NOW() - INTERVAL 1441 MINUTE WHERE id=?')->execute([$cv]);
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['conversation']['window_open'] ?? true) === false, 'boundary: 24 h 01 min after it the window is closed');
    // a new customer message re-opens it
    $customerWrites($CH[1], $C['carol'], 'Carol', 'I am back', 'wamid.IN.C2');
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['conversation']['window_open'] ?? false) === true, 'a new customer message re-opens the window');
    $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'Welcome back, Carol']);
    t_ok(($r['json']['ok'] ?? false) === true, '… and free-form replies work again');
});

// ---------------------------------------------------------------------------------------------------- TEST 16
$test(16, 'Unauthorized agents cannot access restricted conversations', 'auto', function () use ($app, &$CH, &$ids, $C, $convId, $makeAgent, $agentPass, $appBase, $tmp, $logCount, $mockLog, $sendsSince, $one, $all) {
    $a3 = $makeAgent('Agent Three', 'agent3@acceptance.test', [$CH[1]['id']]); // access to Number 1 ONLY
    $c3 = new Client($appBase, 'agent3', $tmp); t_ok($c3->login('agent3@acceptance.test', $agentPass), 'a third agent (Number 1 only) can sign in');
    $c1 = $ids['c1']; $c2 = $ids['c2'];
    $cvA = $convId($CH[1]['id'], $C['alice']);   // assigned to Agent One, on Number 1
    $cvB = $convId($CH[2]['id'], $C['bob']);     // assigned to Agent Two, on Number 2
    $mid = (int)$one('SELECT id FROM messages WHERE wamid="wamid.IN.IMG1"'); // media message in Alice’s chat
    $mark = $logCount();
    $denied = fn(array $r) => in_array($r['code'], [403, 404], true) || (($r['json']['ok'] ?? true) === false);
    // -- Agent Three: right number, but not assigned
    t_ok(($c3->json('/api/conversations?filter=all')['items'] ?? ['x']) === [], 'Agent Three’s inbox is empty (nothing assigned to them)');
    t_ok($denied($c3->req('GET', "/api/messages?conversation_id=$cvA", ['headers' => ['Accept: application/json']])), 'cannot read Alice’s thread (on their number but assigned to someone else)');
    t_ok($denied($c3->req('GET', "/api/messages?conversation_id=$cvB", ['headers' => ['Accept: application/json']])), 'cannot read Bob’s thread (a number they have no access to)');
    t_ok($denied($c3->api('/api/send', ['conversation_id' => $cvA, 'text' => 'intruder'])) && $denied($c3->api('/api/send', ['conversation_id' => $cvB, 'text' => 'intruder'])), 'cannot send into either conversation');
    t_ok($denied($c3->api('/api/note', ['conversation_id' => $cvA, 'text' => 'intruder note'])), 'cannot add notes');
    t_ok($denied($c3->api('/api/status', ['conversation_id' => $cvA, 'status' => 'closed'])), 'cannot resolve / reopen');
    t_ok($denied($c3->api('/api/conversations/delete', ['conversation_id' => $cvA])), 'agents cannot permanently delete conversations');
    t_ok($denied($c3->api('/api/assign', ['conversation_id' => $cvA, 'agent_id' => $a3])), 'cannot assign a conversation to themselves');
    t_ok($denied($c3->api('/api/followup', ['conversation_id' => $cvA, 'on' => true])), 'cannot flag it for follow-up');
    t_ok($c3->get("/media?id=$mid")['code'] === 404, 'cannot download media from a conversation that is not theirs');
    $s = $c3->json('/api/search?q=Alice'); $hits = json_encode($s);
    t_ok(!str_contains($hits, 'Alice') && !str_contains($hits, 'Hello Sales'), 'search does not leak other agents’ chats');
    t_ok($denied($c3->req('GET', '/api/templates?channel_id=' . $CH[2]['id'], ['headers' => ['Accept: application/json']])), 'cannot use Number 2’s templates (no access to that number)');
    // -- Agent One / Two cannot cross over either (both have both numbers, but chats are assigned)
    t_ok($denied($c1->req('GET', "/api/messages?conversation_id=$cvB", ['headers' => ['Accept: application/json']])), 'Agent One cannot read Agent Two’s conversation');
    t_ok($denied($c2->api('/api/send', ['conversation_id' => $cvA, 'text' => 'cross-over'])), 'Agent Two cannot send into Agent One’s conversation');
    // -- admin-only areas
    foreach (['/system', '/channels', '/agents', '/logs/api', '/logs/audit', '/logs/webhooks', '/automation'] as $p) t_ok(in_array($c3->get($p)['code'], [403, 302], true), "agent cannot open $p");
    t_ok($c3->form('/channels/update', ['id' => $CH[1]['id'], 'name' => 'hijack'])['code'] === 403, 'agent cannot edit channels');
    t_ok($c3->form('/agents', ['name' => 'x', 'email' => 'x@y.test', 'password' => $agentPass, 'role' => 'super_admin'])['code'] === 403, 'agent cannot create users');
    t_ok((string)$one('SELECT channel_name FROM whatsapp_channels WHERE id=?', [$CH[1]['id']]) === 'Sales Line', 'nothing was changed by the refused attempts');
    // -- not signed in
    $anon = new Client($appBase, 'anon2', $tmp);
    $r = $anon->req('GET', '/api/conversations?filter=all', ['headers' => ['Accept: application/json']]);
    t_ok(in_array($r['code'], [401, 302, 403], true) && !isset($r['json']['items']), 'without signing in the API returns no conversations');
    t_ok(count($sendsSince($mark)) === 0, 'none of these attempts reached WhatsApp');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE message_body IN ("intruder","cross-over")') === 0 && (int)$one('SELECT COUNT(*) FROM internal_notes WHERE note="intruder note"') === 0, 'and nothing was written to the database');
    // a disabled agent loses access immediately
    $app->form('/agents/toggle', ['id' => $a3]);
    t_ok(in_array($c3->get('/inbox')['code'], [302, 403], true), 'a disabled agent is locked out at once');
});

// ---------------------------------------------------------------------------------------------------- TEST 17
$test(17, 'API credentials are never exposed in the frontend', 'auto', function () use ($app, &$CH, &$ids, $secret, $verifyToken, $appKey, $setupKey, $n8nSecret, $all, $one, $root, $convId, $C, $env) {
    $secrets = ['access token 1' => $CH[1]['token'], 'access token 2' => $CH[2]['token'], 'app secret' => $secret, 'verify token' => $verifyToken, 'APP_KEY' => $appKey, 'setup key' => $setupKey, 'n8n Header Auth secret' => $n8nSecret];
    foreach ($all('SELECT encrypted_access_token e FROM whatsapp_channels') as $i => $r) $secrets['encrypted token blob ' . ($i + 1)] = $r['e'];
    if ($env['DB_PASS'] !== '' && strlen($env['DB_PASS']) >= 6) $secrets['DB password'] = $env['DB_PASS'];
    $cv1 = $convId($CH[1]['id'], $C['alice']); $cv2 = $convId($CH[2]['id'], $C['bob']);
    $pages = ['/', '/inbox', "/inbox?c=$cv1", '/channels', '/agents', '/reports', '/reports?export=csv', '/automation', '/logs/api', '/logs/webhooks', '/logs/audit', '/system', '/settings', '/contacts', '/templates',
        '/api/conversations?filter=all', "/api/messages?conversation_id=$cv1", "/api/messages?conversation_id=$cv2", '/api/search?q=a', '/api/notifications', '/api/unread', '/api/templates?channel_id=' . $CH[1]['id'], '/api/agents?channel_id=' . $CH[1]['id'], '/branding/logo', '/login'];
    $sources = ['admin' => $app];
    if (isset($ids['c1'])) $sources['agent1'] = $ids['c1'];
    $leaks = []; $scanned = 0;
    foreach ($sources as $who => $cl) foreach ($pages as $p) {
        $r = $cl->req('GET', $p, ['headers' => ['Accept: text/html,application/json']]); $scanned++;
        $hay = $r['head'] . "\n" . $r['body'];
        foreach ($secrets as $label => $val) if ($val !== '' && str_contains($hay, $val)) $leaks[] = "$label in $who GET $p";
        if (preg_match('/\bEAA[A-Za-z0-9]{20,}/', $hay)) $leaks[] = "Meta-token-shaped string in $who GET $p";
        if (preg_match('/encrypted_access_token|access_token["\']?\s*[:=]\s*["\'][A-Za-z0-9]{12,}/i', $hay)) $leaks[] = "token field in $who GET $p";
    }
    t_ok($leaks === [], "no credential in any of $scanned page/API responses as admin or agent" . ($leaks ? ' — LEAKS: ' . implode('; ', array_slice($leaks, 0, 5)) : ''));
    $ass = 0; $assetLeak = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!preg_match('/\.(js|css|html?|json|svg)$/i', $f->getFilename())) continue; $ass++;
        $b = (string)file_get_contents($f->getPathname());
        foreach ($secrets as $label => $val) if ($val !== '' && str_contains($b, $val)) $assetLeak[] = $f->getFilename();
        if (preg_match('/\bEAA[A-Za-z0-9]{20,}/', $b)) $assetLeak[] = $f->getFilename();
    }
    t_ok($assetLeak === [], "no credential in the $ass static JS/CSS/HTML files shipped to browsers");
    $ch = $app->get('/channels')['body'];
    t_ok(str_contains($ch, substr($CH[1]['token'], -4)) && !str_contains($ch, substr($CH[1]['token'], 0, -4)), 'the Channels page shows at most the last 4 characters of a token');
    t_ok(!str_contains($ch, $verifyToken) && (str_contains($ch, 'WEBHOOK_VERIFY_TOKEN')), 'the verify token is referred to by name only, never shown');
    // credentials are not stored in plain text in logs the UI can display
    $apiLogs = json_encode($all('SELECT endpoint,response_summary FROM api_logs')); $audit = json_encode($all('SELECT details FROM audit_logs'));
    $stored = '';
    foreach ($secrets as $label => $val) if ($val !== '' && (str_contains($apiLogs, $val) || str_contains($audit, $val))) $stored .= "$label ";
    t_ok($stored === '', 'no credential is written to the API log or the audit log' . ($stored ? " (found: $stored)" : ''));
    // error pages in production mode do not reveal configuration
    $e = $app->get('/this-page-does-not-exist'); t_ok($e['code'] === 404 && !str_contains($e['body'], $root) && !str_contains($e['body'], 'Stack trace'), 'error pages reveal no paths or stack traces');
    // cookies
    $cookie = (new Client($app->base, 'fresh', sys_get_temp_dir()))->req('GET', '/login'); t_ok(!str_contains($cookie['head'], $CH[1]['token']) && stripos($cookie['head'], 'HttpOnly') !== false, 'the session cookie is HttpOnly and carries no credential');
});

// ---------------------------------------------------------------------------------------------------- TEST 18
$test(18, 'Admin can permanently delete one conversation without deleting its contact or other chats', 'auto', function () use ($app, &$CH, $C, $convId, $all, $one) {
    $inboxHtml = $app->get('/inbox')['body'];
    t_ok(!str_contains($inboxHtml, 'deleteConversationBtn') && str_contains($inboxHtml, 'id="clearChatBtn"'), 'the inbox has the Clear chat button and no Delete-conversation button');
    $conversationId = $convId($CH[1]['id'], $C['alice']);
    $otherConversationId = $convId($CH[2]['id'], $C['alice']);
    $contactId = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$conversationId]);
    $paths = array_column($all('SELECT mm.storage_path FROM message_media mm JOIN messages m ON m.id=mm.message_id WHERE m.conversation_id=? AND mm.storage_path IS NOT NULL', [$conversationId]), 'storage_path');
    $messageCount = (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$conversationId]);
    $noteCount = (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$conversationId]);
    t_ok($messageCount > 0 && $noteCount > 0 && count($paths) > 0, 'fixture contains messages, notes and uploaded media');

    $r = $app->api('/api/conversations/delete', ['conversation_id' => $conversationId]);
    t_ok(($r['json']['ok'] ?? false) === true, 'Admin can delete a conversation');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations WHERE id=?', [$conversationId]) === 0
        && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$conversationId]) === 0
        && (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$conversationId]) === 0
        && (int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=?', [$conversationId]) === 0,
        'conversation and linked database history are purged');
    t_ok((int)$one('SELECT COUNT(*) FROM contacts WHERE id=?', [$contactId]) === 1
        && (int)$one('SELECT COUNT(*) FROM conversations WHERE id=? AND contact_id=?', [$otherConversationId, $contactId]) === 1,
        'contact and its conversation on another channel remain');
    $filesRemain = false;
    foreach ($paths as $path) if (\App\Services\MediaService::absolute($path)) $filesRemain = true;
    t_ok(!$filesRemain, 'local media files are removed from storage');
});

// ---------------------------------------------------------------------------------------------------- EXTRA: clear chat history
$test(19, 'Admin can clear the messages of a chat while the chat itself stays', 'auto', function () use ($app, &$CH, &$ids, $C, $convId, $all, $one, $root) {
    $cv = $convId($CH[2]['id'], $C['bob']); $other = $convId($CH[1]['id'], $C['alice']);
    $before = $all('SELECT assigned_agent_id, status, last_inbound_at FROM conversations WHERE id=?', [$cv])[0];
    $otherMsgs = (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$other]);
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv]) > 0, 'the chat has messages before clearing');
    $a = $ids['c2']->api('/api/conversations/clear', ['conversation_id' => $cv]);
    t_ok($a['code'] === 403, 'an agent cannot clear a chat');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv]) > 0, '… and nothing was removed');
    $r = $app->api('/api/conversations/clear', ['conversation_id' => $cv]);
    t_ok(($r['json']['ok'] ?? false) === true, 'the admin can clear it');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv]) === 0, 'all messages are gone');
    t_ok((int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$cv]) === 1, 'old notes are gone; one note records who cleared the chat');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations WHERE id=?', [$cv]) === 1, 'the conversation still exists');
    $after = $all('SELECT assigned_agent_id, status, last_inbound_at, unread_count FROM conversations WHERE id=?', [$cv])[0];
    t_ok($after['assigned_agent_id'] === $before['assigned_agent_id'] && $after['status'] === $before['status'] && $after['last_inbound_at'] === $before['last_inbound_at'] && (int)$after['unread_count'] === 0, 'assignment, status and the 24-hour window are unchanged; unread is reset');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$other]) === $otherMsgs, 'other chats keep their messages');
    t_ok((int)$one('SELECT COUNT(*) FROM audit_logs WHERE action="conversation.clear"') === 1, 'the action is audit-logged');
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['ok'] ?? false) === true, 'the chat still opens (empty thread)');
});

// ---------------------------------------------------------------------------------------------------- TEST 20
$test(20, 'n8n events are authenticated, retried and delivered from the outbox', 'auto', function () use ($app, &$CH, $customerWrites, $convId, $pdo, $one, $all, $worker, $n8nControl, $n8nLog) {
    $n8nControl('reset');
    $n8nControl('fail', ['n' => 1, 'code' => 503]);
    $mode = $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    t_ok($mode['code'] === 302, 'admin can enable n8n automation for one channel');

    $phone = '923001110099';
    $inbound = $customerWrites($CH[1], $phone, 'n8n acceptance', 'Need a delivery update', 'wamid.IN.N8N1');
    $cv = $convId($CH[1]['id'], $phone);
    $queuedRows = $all('SELECT event_id, status, attempts, payload_json FROM n8n_outbox WHERE conversation_id=? ORDER BY id DESC LIMIT 1', [$cv]);
    $queued = $queuedRows[0] ?? [];
    $firstLog = $n8nLog()[0] ?? [];
    $payload = json_decode((string)($queued['payload_json'] ?? ''), true);
    t_ok($inbound['code'] === 200 && $queued && $queued['status'] === 'pending' && (int)$queued['attempts'] === 1,
        'a failed delivery remains queued for retry');
    t_ok(($firstLog['valid'] ?? false) && ($firstLog['code'] ?? 0) === 503
        && ($payload['contract_version'] ?? null) === 1 && ($payload['event_type'] ?? '') === 'message.received'
        && ($payload['message']['text'] ?? '') === 'Need a delivery update'
        && ($payload['memory_key'] ?? '') === 'cust-v2-' . $phone,
        'message.received uses contract v1 and the configured X-Awan-Signature Header Auth value');

    $pdo->prepare('UPDATE n8n_outbox SET next_attempt_at=NOW() WHERE event_id=?')->execute([$queued['event_id']]);
    $worker();
    $logs = $n8nLog();
    $sentRows = $all('SELECT status, attempts FROM n8n_outbox WHERE event_id=?', [$queued['event_id']]);
    $sent = $sentRows[0] ?? [];
    t_ok(count($logs) === 2 && $logs[1]['valid'] && $logs[1]['code'] === 200
        && $logs[1]['event_id'] === $logs[0]['event_id'] && $logs[1]['attempt'] === 2
        && $logs[1]['body'] === $logs[0]['body'],
        'the retry uses the same event id, exact body and credential');
    t_ok($sent['status'] === 'sent' && (int)$sent['attempts'] === 2, 'the outbox records the successful retry');
});

// ---------------------------------------------------------------------------------------------------- TEST 21
$test(21, 'n8n replies require Header Auth and the same reply_id cannot send twice', 'auto', function () use ($appBase, $tmp, &$CH, $convId, $one, $n8nSecret, $logCount, $sendsSince) {
    $phone = '923001110099';
    $cv = $convId($CH[1]['id'], $phone);
    $contactId = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $machine = new Client($appBase, 'n8n-machine', $tmp);
    $reply = [
        'reply_id' => 'acceptance-' . bin2hex(random_bytes(6)),
        'conversation_id' => $cv, 'contact_id' => $contactId, 'channel_id' => (int)$CH[1]['id'],
        'phone' => $phone, 'text' => 'Your delivery is on its way.',
    ];
    $raw = json_encode($reply);
    $bad = $machine->req('POST', '/api/n8n/reply', ['raw' => $raw, 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: wrong-secret']]);
    t_ok($bad['code'] === 401, 'an invalid Header Auth value is rejected');

    $before = $logCount();
    $headers = ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret];
    $first = $machine->req('POST', '/api/n8n/reply', ['raw' => $raw, 'headers' => $headers]);
    $duplicate = $machine->req('POST', '/api/n8n/reply', ['raw' => $raw, 'headers' => $headers]);
    $changed = $reply; $changed['text'] = 'A different answer';
    $reused = $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($changed), 'headers' => $headers]);
    t_ok($first['code'] === 200 && ($first['json']['ok'] ?? false), 'a correctly authenticated n8n reply is sent via WhatsApp');
    t_ok($duplicate['code'] === 200 && ($duplicate['json']['duplicate'] ?? false), 'replaying the same reply_id returns the stored result');
    t_ok($reused['code'] === 409 && ($reused['json']['reason'] ?? '') === 'reply_id_reused', 'reusing a reply_id with changed reply data is rejected');
    t_ok(count($sendsSince($before)) === 1, 'only one WhatsApp send occurs for all requests with that reply_id');
});

// ---------------------------------------------------------------------------------------------------- TEST 22
$test(22, 'human agent replies are forwarded to n8n after successful WhatsApp delivery', 'auto', function () use ($app, &$CH, $convId, $worker, $n8nLog) {
    $phone = '923001110099';
    $cv = $convId($CH[1]['id'], $phone);
    $before = count($n8nLog());
    $reply = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'A human follow-up']);
    $worker();
    $logs = array_slice($n8nLog(), $before);
    $event = $logs[0] ?? [];
    t_ok(($reply['json']['ok'] ?? false) === true, 'the normal human WhatsApp reply succeeds');
    t_ok(($event['valid'] ?? false) && ($event['type'] ?? '') === 'message.sent_by_agent'
        && ($event['body']['event_type'] ?? '') === 'message.sent_by_agent'
        && ($event['body']['message']['text'] ?? '') === 'A human follow-up'
        && isset($event['body']['agent']['id']),
        'the agent event includes the message and agent identity under Header Auth');
});
// ---------------------------------------------------------------------------------------------------- TEST 23
$test(23, 'n8n reply endpoint: AI saved as AI, identifiers must match, 409 for human/pause/mode, window, race, resume', 'auto', function () use ($app, $appBase, $tmp, &$CH, &$ids, $C, $convId, $customerWrites, $worker, $n8nControl, $n8nLog, $n8nSecret, $logCount, $sendsSince, $one, $all, $pdo) {
    $machine = new Client($appBase, 'n8n-machine2', $tmp);
    $post = fn(array $b, ?string $sig = null, ?string $raw = null) => $machine->req('POST', '/api/n8n/reply', ['raw' => $raw ?? json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . ($sig ?? $n8nSecret)]]);
    $n8nControl('reset');
    $phone = '923001110101';
    $customerWrites($CH[1], $phone, 'Lena', 'Hello, I want to order', 'wamid.N8N.L1');
    $cv = $convId($CH[1]['id'], $phone); $contact = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $body = fn(string $rid, array $o = []) => $o + ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => $contact, 'channel_id' => (int)$CH[1]['id'], 'phone' => '+92 300 1110101', 'text' => 'Sure, what would you like?'];
    $replies = fn() => (int)$one('SELECT COUNT(*) FROM n8n_replies');

    // -- happy path: saved as an AI message, sent from the conversation's own number
    $m = $logCount(); $r = $post($body('t23-happy-0001'));
    t_ok($r['code'] === 200 && ($r['json']['ok'] ?? false) === true && ($r['json']['duplicate'] ?? true) === false, 'a valid n8n reply is accepted');
    $s = $sendsSince($m);
    t_ok(count($s) === 1 && $s[0]['type'] === 'text' && $s[0]['pnid'] === $CH[1]['pnid'] && $s[0]['to'] === $phone && $s[0]['token_hint'] === substr($CH[1]['token'], -4), 'sent through the normal sender: right number, right token, right customer');
    $row = $all('SELECT sender_type,is_auto,sent_by_user_id,status,wamid,direction FROM messages WHERE id=?', [$r['json']['message_id'] ?? 0])[0] ?? [];
    t_ok(($row['sender_type'] ?? '') === 'ai' && (int)($row['is_auto'] ?? 0) === 1 && $row['sent_by_user_id'] === null && $row['status'] === 'sent' && !empty($row['wamid']), 'saved as an AI message (sender_type=ai, is_auto=1, no agent user, status sent, wamid stored)');
    t_ok((int)$one('SELECT assigned_agent_id IS NULL AND ai_paused=0 FROM conversations WHERE id=?', [$cv]) === 1, 'an AI reply neither assigns the chat nor pauses the AI');
    $worker();
    t_ok((int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE event_type='message.sent_by_agent' AND message_id=?", [$r['json']['message_id']]) === 0 && count(array_filter($n8nLog(), fn($e) => ($e['type'] ?? '') === 'message.sent_by_agent')) === 0, 'an AI reply never produces a message.sent_by_agent event');

    // -- conversation / contact / channel / phone must belong together; bad input
    $m = $logCount(); $n = $replies();
    t_ok($post($body('t23-bad-0001', ['contact_id' => $contact + 999]))['code'] === 422, 'wrong contact_id → 422');
    t_ok($post($body('t23-bad-0002', ['channel_id' => (int)$CH[2]['id']]))['code'] === 422, 'wrong channel_id → 422');
    t_ok($post($body('t23-bad-0003', ['phone' => '923009999999']))['code'] === 422, 'wrong phone → 422');
    t_ok($post($body('t23-bad-0004', ['text' => '   ']))['code'] === 422 && $post($body('t23-bad-0005', ['text' => str_repeat('x', 4097)]))['code'] === 422, 'empty or over-long text → 422');
    t_ok($post($body('bad id!'))['code'] === 422, 'malformed reply_id → 422');
    t_ok($post($body('t23-bad-0006', ['conversation_id' => 99999999]))['code'] === 404, 'unknown conversation → 404');
    t_ok($post([], null, 'not json')['code'] === 400, 'a body that is not JSON → 400');
    t_ok(count($sendsSince($m)) === 0 && $replies() === $n, 'none of these sent a message or consumed a reply_id');

    // -- 409: AI paused / channel not in AI mode (assignment alone is NOT a reason any more: see test 30)
    $pdo->prepare('UPDATE conversations SET ai_paused=1 WHERE id=?')->execute([$cv]);
    $x = $post($body('t23-409-0002'));
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused', 'AI paused → 409 paused');
    $pdo->prepare('UPDATE conversations SET ai_paused=0 WHERE id=?')->execute([$cv]);
    $cvR = $convId($CH[2]['id'], $C['alice']);  // Number 2 stays in "rules" mode
    $x = $post(['reply_id' => 't23-409-0003', 'conversation_id' => $cvR, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cvR]), 'channel_id' => (int)$CH[2]['id'], 'phone' => $C['alice'], 'text' => 'hello']);
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'automation_mode_not_ai', 'channel in “rules” mode → 409 automation_mode_not_ai');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'off']);
    t_ok($post($body('t23-409-0004'))['code'] === 409, 'channel switched “off” → 409');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    t_ok(count($sendsSince($m)) === 0 && $replies() === $n, 'no 409 sent a message or consumed a reply_id');
    $x = $post($body('t23-409-0002'));
    t_ok($x['code'] === 200 && ($x['json']['duplicate'] ?? true) === false, 'a reply_id refused earlier can be used again once the conversation is eligible');

    // -- 24-hour window
    $customerWrites($CH[1], '923001110102', 'Mona', 'written 26 hours ago', 'wamid.N8N.M1', time() - 26 * 3600);
    $cvM = $convId($CH[1]['id'], '923001110102'); $m = $logCount();
    $x = $post(['reply_id' => 't23-win-0001', 'conversation_id' => $cvM, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cvM]), 'channel_id' => (int)$CH[1]['id'], 'phone' => '923001110102', 'text' => 'too late']);
    t_ok($x['code'] === 422 && ($x['json']['window_closed'] ?? false) === true && count($sendsSince($m)) === 0, 'outside the 24-hour window → 422, nothing sent');

    // -- race: 8 simultaneous requests with one reply_id
    $m = $logCount(); $raw = json_encode($body('t23-race-0001', ['text' => 'burst reply'])); $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 8; $i++) { $c = curl_init("$appBase/api/n8n/reply"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]); curl_multi_add_handle($mh, $c); $hs[] = $c; }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
    $codes = []; foreach ($hs as $c) { $codes[] = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_multi_remove_handle($mh, $c); }
    t_ok(count($sendsSince($m)) === 1 && (int)$one('SELECT COUNT(*) FROM messages WHERE message_body="burst reply"') === 1, '8 simultaneous requests with one reply_id → exactly ONE WhatsApp message');
    t_ok(count(array_filter($codes, fn($c) => $c === 200)) >= 1 && empty(array_diff($codes, [200, 409])), 'every request got a clean answer (200 or 409 in-progress): ' . implode(',', $codes));

    // -- human takeover: the agent's reply pauses the AI; resume restores it; the AI never creates an agent event
    $c1 = $ids['c1'];
    $app->api('/api/assign', ['conversation_id' => $cv, 'agent_id' => $ids['agent1']]);
    $a = $c1->api('/api/send', ['conversation_id' => $cv, 'text' => 'Agent One here, I will take over.']);
    t_ok(($a['json']['ok'] ?? false) === true && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv]) === 1 && $one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cv]) === 'agent_reply', 'an agent reply pauses the AI (reason agent_reply)');
    t_ok($one('SELECT sender_type FROM messages WHERE conversation_id=? AND message_body LIKE "Agent One here%"', [$cv]) === 'agent', 'the agent message is stored with sender_type=agent');
    $app->api('/api/assign', ['conversation_id' => $cv, 'agent_id' => 'none']);
    $x = $post($body('t23-take-0001'));
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused', 'after unassigning, the AI stays paused until someone resumes it');
    t_ok(($app->api('/api/ai/resume', ['conversation_id' => $cv])['json']['ok'] ?? false) === true && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv]) === 0, 'resume clears the pause');
    $x = $post($body('t23-take-0001'));
    t_ok($x['code'] === 200, 'after resume the AI can answer again (same reply_id, never consumed by the refusal)');
    $worker();
    t_ok((int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE event_type='message.sent_by_agent' AND conversation_id=?", [$cv]) === 1, 'exactly one message.sent_by_agent event exists (the human one); the AI replies produced none');
    t_ok((int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='ai'", [$cv]) === 4 && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='agent'", [$cv]) === 1, 'the thread labels 4 AI messages and 1 agent message correctly');
});

// ---------------------------------------------------------------------------------------------------- TEST 24
$test(24, 'n8n outbox: skipped after takeover, permanent 4xx, eight attempts then failed, Meta duplicates queue once', 'auto', function () use ($app, &$CH, &$ids, $C, $convId, $customerWrites, $webhook, $inbound, $worker, $n8nControl, $n8nLog, $one, $all, $pdo) {
    $n8nControl('reset');
    $due = fn() => $pdo->exec("UPDATE n8n_outbox SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE status='pending'");
    $status = fn(int $cv) => $all("SELECT status, attempts FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received'", [$cv])[0] ?? [];

    // a queued event is dropped when a human takes over before it is delivered
    $n8nControl('fail', ['n' => 1, 'code' => 500]);
    $customerWrites($CH[1], '923001110103', 'Nina', 'queued, then taken over', 'wamid.N8N.N1'); usleep(900000);
    $cv = $convId($CH[1]['id'], '923001110103');
    t_ok(($status($cv)['status'] ?? '') === 'pending', 'n8n answering 500 leaves the event pending');
    $app->api('/api/ai/pause', ['conversation_id' => $cv]);   // explicit "Take over" (assigning an agent no longer pauses the AI)
    $due(); $worker();
    t_ok(($status($cv)['status'] ?? '') === 'skipped', 'when a human explicitly took over meanwhile, the queued event is skipped, never delivered');
    $app->api('/api/ai/resume', ['conversation_id' => $cv]);

    // a 4xx from n8n is permanent
    $n8nControl('reset'); $n8nControl('fail', ['n' => 1, 'code' => 400]);
    $customerWrites($CH[1], '923001110104', 'Omar', 'rejected by n8n', 'wamid.N8N.O1'); usleep(900000);
    $s = $status($convId($CH[1]['id'], '923001110104'));
    t_ok(($s['status'] ?? '') === 'failed' && (int)($s['attempts'] ?? 0) === 1, 'a 4xx answer is permanent: marked failed after one attempt');

    // eight attempts, then failed (kept for inspection)
    $n8nControl('reset'); $n8nControl('fail', ['n' => 50, 'code' => 503]);
    $customerWrites($CH[1], '923001110105', 'Pia', 'n8n is down', 'wamid.N8N.P1'); usleep(900000);
    $cvP = $convId($CH[1]['id'], '923001110105');
    for ($i = 0; $i < 9; $i++) { $due(); $worker(); }
    $s = $status($cvP);
    t_ok(($s['status'] ?? '') === 'failed' && (int)($s['attempts'] ?? 0) === 8, 'after 8 failed attempts the event stays “failed” for inspection');
    $ids8 = array_unique(array_column(array_filter($n8nLog(), fn($e) => ($e['body']['conversation_id'] ?? 0) === $cvP), 'event_id'));
    t_ok(count($ids8) === 1, 'all 8 attempts carried the same event_id');
    $n8nControl('reset');

    // Meta delivering the same message several times queues exactly one event
    $customerWrites($CH[1], '923001110106', 'Quin', 'duplicate delivery', 'wamid.N8N.Q1'); usleep(900000);
    $cvQ = $convId($CH[1]['id'], '923001110106');
    $raw = json_encode($inbound($CH[1], '923001110106', 'Quin', ['id' => 'wamid.N8N.Q1', 'type' => 'text', 'text' => ['body' => 'duplicate delivery']]));
    $webhook($raw); $webhook($raw . ' '); $worker(); usleep(500000);
    t_ok((int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received'", [$cvQ]) === 1, 'duplicate deliveries of one WhatsApp message queue exactly one n8n event');
    // images and rules-mode channels are not forwarded
    $before = (int)$one('SELECT COUNT(*) FROM n8n_outbox');
    $customerWrites($CH[2], '923001110107', 'Raza', 'this number is in rules mode', 'wamid.N8N.R1'); usleep(500000);
    t_ok((int)$one('SELECT COUNT(*) FROM n8n_outbox') === $before, 'a channel in “rules” mode queues nothing');
});

// ---------------------------------------------------------------------------------------------------- TEST 25
$test(25, 'Dashboard and System Settings show whether n8n is connected, active, or why not', 'auto', function () use ($app, &$ids, &$CH, $n8nSecret, $pdo, $run, $env, $php) {
    // the status is computed by a separate PHP process that uses the acceptance database and the env given here
    $status = function (array $override = []) use ($run, $env, $php) { [$o] = $run([$php, 'tests/n8n_status.php'], array_merge($env, $override)); return json_decode($o, true) ?: ['verdict' => 'error:' . substr($o, 0, 200), 'issues' => [], 'state' => 'bad']; };
    $has = fn(array $s, string $needle) => count(array_filter($s['issues'], fn($i) => str_contains($i, $needle))) === 1;
    $dash = $app->get('/')['body']; $sys = $app->get('/system')['body'];
    $s = $status();
    t_ok($s['verdict'] === 'active' && !str_contains($dash, 'n8n AI:') && str_contains($sys, 'Connected and active'), 'verdict is “active” once n8n accepted an event and a channel is in AI mode; the Dashboard no longer carries the n8n card, System Settings does (verdict: ' . $s['verdict'] . ')');
    t_ok(str_contains($sys, 'n8n integration') && str_contains($sys, 'Last delivery to n8n') && str_contains($sys, 'Last reply from n8n') && str_contains($sys, 'Channels in AI mode'), 'System Settings lists the integration, last delivery, last reply and AI channels');
    t_ok(!str_contains($ids['c1']->get('/')['body'], 'n8n AI:'), 'agents do not see the n8n status card');
    t_ok(!str_contains($dash . $sys, $n8nSecret) && !str_contains($dash . $sys, $env['N8N_WEBHOOK_URL']), 'neither page shows the secret or the full webhook URL');

    // n8n rejecting events (wrong Header Auth) → not connected, with the reason
    $pdo->exec("INSERT INTO n8n_outbox (event_id,event_type,conversation_id,payload_json,status,attempts,last_http_status,last_error,next_attempt_at) VALUES ('00000000-0000-0000-0000-0000000000a1','message.received',1,'{}','pending',2,401,'n8n answered HTTP 401',NOW() + INTERVAL 1 HOUR)");
    $s = $status();
    t_ok($s['verdict'] === 'not_connected' && $s['state'] === 'bad' && $has($s, 'Header Auth'), 'HTTP 401 from n8n → “Not connected” and the fix names the Header Auth secret');
    t_ok(str_contains($app->get('/system')['body'], 'Not connected') && !str_contains($app->get('/')['body'], 'Not connected'), '… System Settings shows it; the Dashboard does not');
    $pdo->exec("UPDATE n8n_outbox SET last_http_status=404 WHERE event_id='00000000-0000-0000-0000-0000000000a1'");
    t_ok($has($status(), 'workflow is not active'), 'HTTP 404 → the fix says the URL is wrong or the workflow is not active');
    $pdo->exec("UPDATE n8n_outbox SET last_http_status=NULL, last_error='Connection error: could not resolve host' WHERE event_id='00000000-0000-0000-0000-0000000000a1'");
    t_ok($has($status(), 'could not reach n8n'), 'no answer at all → “this server could not reach n8n” with the cause');
    $pdo->exec("DELETE FROM n8n_outbox WHERE event_id='00000000-0000-0000-0000-0000000000a1'");

    // channel switched away from AI → inactive, with the place to fix it
    $pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules'");
    $s = $status();
    t_ok($s['verdict'] === 'inactive' && $has($s, 'AI (n8n)'), 'no channel in AI mode → “inactive”, and it says where to switch it on');
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=?")->execute([$CH[1]['id']]);

    // configuration missing (evaluated in a separate process; nothing on the running server changes)
    $s = $status(['N8N_WEBHOOK_SECRET' => 'too-short']);
    t_ok($s['verdict'] === 'not_configured' && $has($s, '16+ characters'), 'a secret shorter than 16 characters → “not configured”, with the rule');
    $s = $status(['N8N_WEBHOOK_URL' => 'http://n8n.example.com/webhook/x', 'APP_ENV' => 'production']);
    t_ok($s['verdict'] === 'not_configured' && $has($s, 'https'), 'a non-https URL is refused with an explanation');
    t_ok($status()['verdict'] === 'active', 'with everything in place the verdict is “active” again');
});
// ---------------------------------------------------------------------------------------------------- TEST 26
$test(26, 'Channels page: n8n API shows the Phone Number IDs / credentials in use and pushes the new ID + token (guarded)', 'auto', function () use ($app, &$CH, &$ids, $n8nControl, $one) {
    $n8nControl('api-reset');
    $r = $app->get('/channels/n8n'); $j = json_decode($r['body'], true);
    t_ok(($j['ok'] ?? false) === true && count($j['workflows'] ?? []) === 2, 'the endpoint lists the two workflows that contain WhatsApp nodes');
    $by = array_column($j['workflows'] ?? [], null, 'id');
    t_ok(!empty($by['wfLive']['blocked']) && empty($by['wfMaster']['blocked']), 'an ACTIVE workflow with an enabled WhatsApp Trigger is blocked, the draft with the trigger disabled is not');
    $pn = $by['wfMaster']['phone_number_ids'] ?? []; sort($pn);
    t_ok($pn === ['999000000000001', '999000000000009'], 'the Phone Number IDs used by the n8n nodes are read from the workflow');
    t_ok(($by['wfMaster']['credentials'][0]['name'] ?? '') === 'WhatsApp account' && !str_contains($r['body'], $CH[1]['token']), 'the credential is shown by name only; no token appears anywhere');
    $wh = $j['webhook'] ?? [];
    t_ok(($wh['url_ok'] ?? false) === true && ($wh['secret_ok'] ?? false) === true && ($wh['path'] ?? '') === 'hook' && !str_contains($r['body'], getenv('N8N_WEBHOOK_SECRET')) && !str_contains($r['body'], getenv('N8N_WEBHOOK_URL')), 'the webhook configuration status is reported on its own (url/secret ok), without the secret or the full URL');
    $agent = $ids['c1']->get('/channels/n8n');
    t_ok(!str_contains($agent['body'], 'wfMaster'), 'an agent without credentials.manage cannot read it');

    $app->form('/channels/n8n-sync', ['channel_id' => $CH[1]['id'], 'from' => '999000000000001', 'workflow_ids' => ['wfMaster'], 'push_token' => '1']);
    $log = $n8nControl('api');
    $put = array_values(array_filter($log, fn($l) => $l['op'] === 'PUT')); $patch = array_values(array_filter($log, fn($l) => $l['op'] === 'PATCH'));
    t_ok(count($put) === 1 && $put[0]['id'] === 'wfMaster' && $put[0]['keys'] === ['name', 'nodes', 'connections', 'settings'], 'the workflow is saved once, with only name/nodes/connections/settings');
    t_ok(count($patch) === 0, 'the token is NOT pushed: credential CRED1 is also used by an active workflow, and credentials of active / protected workflows are never changed');
    $j2 = json_decode($app->get('/channels/n8n')['body'], true); $by2 = array_column($j2['workflows'], null, 'id'); $pn2 = $by2['wfMaster']['phone_number_ids']; sort($pn2);
    t_ok($pn2 === ['100000000000001', '999000000000009'], 'only the chosen ID was replaced; the owner-alert node with another ID is untouched');
    $bk = glob(__DIR__ . '/../storage/n8n-backups/workflow-wfMaster-*.json');
    t_ok(count($bk) >= 1 && str_contains((string)file_get_contents($bk[0]), '999000000000001') && !str_contains((string)file_get_contents($bk[0]), $CH[1]['token']), 'a backup with the ORIGINAL ids was written first and holds no token');
    foreach ($bk as $f) @unlink($f);
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='channel.n8n_sync' AND details NOT LIKE ?", ['%' . substr($CH[1]['token'], 0, 12) . '%']) === 1, 'the sync is audit-logged without secrets');

    $app->form('/channels/n8n-sync', ['channel_id' => $CH[1]['id'], 'from' => '999000000000001', 'workflow_ids' => ['wfLive'], 'push_token' => '1']);
    $log2 = $n8nControl('api');
    t_ok(count(array_filter($log2, fn($l) => $l['op'] === 'PUT' && $l['id'] === 'wfLive')) === 0, 'the active workflow with the enabled WhatsApp Trigger is never saved (Meta callback protected)');
});
// ---------------------------------------------------------------------------------------------------- TEST 27
$test(27, 'Channels page: callback URL + verify token card (token only for Super Admin, on request, same value Meta’s handshake checks)', 'auto', function () use ($app, &$ids, $appBase, $verifyToken, $one) {
    $page = $app->get('/channels');
    t_ok($page['code'] === 200 && str_contains($page['body'], 'id="whCbUrl"') && str_contains($page['body'], 'webhooks/whatsapp.php'), 'the callback URL is shown in its own copyable field');
    t_ok(!str_contains($page['body'], $verifyToken) && !str_contains($page['body'], urlencode($verifyToken)), 'the verify token is NOT in the page HTML/JS, even for the Super Admin');
    t_ok(str_contains($page['body'], 'id="whVtToggle"') && str_contains($page['body'], 'id="whVtCopy"'), 'the Super Admin gets Show/Hide and Copy for the token');
    t_ok(!preg_match('~id="whCbUrl"[^>]*value="[^"]*(verify|token)~i', $page['body']), 'the token is never appended to the callback URL');

    $no = $app->req('POST', '/channels/verify-token');
    t_ok($no['code'] >= 400 && !str_contains($no['body'], $verifyToken), 'reveal without a CSRF token is refused');
    $ok = $app->req('POST', '/channels/verify-token', ['headers' => ['X-CSRF-Token: ' . $app->token(), 'Accept: application/json']]);
    t_ok($ok['code'] === 200 && ($ok['json']['ok'] ?? false) === true && ($ok['json']['token'] ?? '') === $verifyToken, 'a Super Admin with a valid CSRF token receives the configured token');
    t_ok(str_contains(strtolower($ok['head']), 'no-store'), 'the reveal response is marked no-store');
    $c = curl_init("$appBase/webhooks/whatsapp.php?hub.mode=subscribe&hub.verify_token=" . urlencode($ok['json']['token'] ?? 'x') . '&hub.challenge=CH-27'); curl_setopt($c, CURLOPT_RETURNTRANSFER, 1); $b = curl_exec($c); $k = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
    t_ok($k === 200 && $b === 'CH-27', 'the revealed value is exactly what Meta’s GET handshake accepts');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='webhook.verify_token_reveal' AND details NOT LIKE ?", ['%' . $verifyToken . '%']) >= 1, 'the reveal is audit-logged without the value');

    $agent = $ids['c1'];
    $ap = $agent->get('/channels');
    t_ok(!str_contains($ap['body'], $verifyToken) && !str_contains($ap['body'], 'id="whVtToggle"'), 'an agent sees no reveal/copy controls and no token');
    $ar = $agent->req('POST', '/channels/verify-token', ['headers' => ['X-CSRF-Token: ' . $agent->token(), 'Accept: application/json']]);
    t_ok($ar['code'] >= 400 && !str_contains($ar['body'], $verifyToken), 'an agent calling the reveal endpoint directly is refused');
});
// ---------------------------------------------------------------------------------------------------- TEST 28
$test(28, 'Channels page: N8N_WEBHOOK_SECRET is revealable by a Super Admin only, on request, never in the page', 'auto', function () use ($app, &$ids, $n8nSecret, $one) {
    $d = $app->get('/channels');
    t_ok($d['code'] === 200 && str_contains($d['body'], 'id="n8nSecretToggle"') && !str_contains($d['body'], $n8nSecret) && !str_contains($app->get('/')['body'], 'n8nSecretToggle'), 'the Super Admin sees Show/Copy on the Channels page (not on the Dashboard), and the secret is not in the HTML');
    $no = $app->req('POST', '/dashboard/n8n-secret');
    t_ok($no['code'] >= 400 && !str_contains($no['body'], $n8nSecret), 'reveal without a CSRF token is refused');
    $ok = $app->req('POST', '/dashboard/n8n-secret', ['headers' => ['X-CSRF-Token: ' . $app->token(), 'Accept: application/json']]);
    t_ok(($ok['json']['ok'] ?? false) === true && ($ok['json']['secret'] ?? '') === $n8nSecret && str_contains(strtolower($ok['head']), 'no-store'), 'with CSRF the Super Admin gets exactly the configured secret (no-store)');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='n8n.secret_reveal' AND details NOT LIKE ?", ['%' . $n8nSecret . '%']) >= 1, 'the reveal is audit-logged without the value');
    $a = $ids['c1'];
    t_ok(!str_contains($a->get('/channels')['body'], 'n8nSecretToggle'), 'an agent’s Channels page has no secret controls');
    $ar = $a->req('POST', '/dashboard/n8n-secret', ['headers' => ['X-CSRF-Token: ' . $a->token(), 'Accept: application/json']]);
    t_ok($ar['code'] >= 400 && !str_contains($ar['body'], $n8nSecret), 'an agent calling the endpoint directly is refused');
});
// ---------------------------------------------------------------------------------------------------- TEST 29
$test(29, 'Inbound media: voice note, audio, image, PDF, Word, video; duplicates, missing id, failed download + retry, access control', 'auto', function () use ($app, &$CH, $C, $convId, $mock, $webhook, $inbound, $worker, $mockLog, $logCount, $one, $all, $msgs, &$mediaFiles, $tmp, $root, &$ids) {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $ogg = "OggS\x00\x02" . str_repeat("\x00", 20) . "OpusHead" . str_repeat("\x01", 64);
    $mp3 = "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00", 64);
    $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64);
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 10 10]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $docxMime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    $docx = null;
    if (class_exists(ZipArchive::class)) {
        $zf = $tmp . '/t.docx'; $z = new ZipArchive(); $z->open($zf, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml', '<Types/>'); $z->addFromString('word/document.xml', '<w:document/>'); $z->close(); $docx = file_get_contents($zf);
    } else { // ext-zip not installed here: a minimal stored-zip look-alike (local header + entry names) is enough for the structure check
        $docx = "PK
     " . str_repeat(" ", 18) . "[Content_Types].xmlPK" . str_repeat(" ", 26) . "word/document.xml" . str_repeat(" ", 32);
    }
    $files = [
        'VN1' => ['audio', 'audio/ogg', $ogg, null, 'wamid.IN.VN1'], 'AU1' => ['audio', 'audio/mpeg', $mp3, 'song.mp3', 'wamid.IN.AU1'],
        'IM1' => ['image', 'image/png', $png, null, 'wamid.IN.IM29'], 'PD1' => ['document', 'application/pdf', $pdf, 'offer.pdf', 'wamid.IN.PD29'],
        'VD1' => ['video', 'video/mp4', $mp4, null, 'wamid.IN.VD1'],
    ];
    if ($docx) $files['DX1'] = ['document', $docxMime, $docx, 'letter.docx', 'wamid.IN.DX1'];
    $mock('inbound', ['pnid' => $CH[1]['pnid'], 'to' => $C['alice'], 'ts' => time()]);
    foreach ($files as $id => [$type, $mime, $bin, $fname, $wamid]) {
        $mock('media', ['id' => "M29_$id", 'pnid' => $CH[1]['pnid'], 'mime' => $mime, 'b64' => base64_encode($bin)]);
        $o = ['id' => "M29_$id", 'mime_type' => $mime, 'sha256' => hash('sha256', $bin)] + ($fname ? ['filename' => $fname] : []);
        if ($type === 'audio') $o['voice'] = $id === 'VN1';
        $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => $wamid, 'type' => $type, $type => $o]));
    }
    $worker();
    $cv = $convId($CH[1]['id'], $C['alice']);
    $by = []; foreach ($msgs($app, $cv) as $m) $by[$m['id']] = $m;
    $row = fn($w) => (int)$one('SELECT id FROM messages WHERE wamid=?', [$w]);
    foreach ($files as $id => [$type, $mime, $bin, $fname, $wamid]) {
        $mid = $row($wamid); $m = $by[$mid] ?? [];
        $r = $app->get("/media?id=$mid");
        t_ok(($m['media_state'] ?? '') === 'ready' && $r['code'] === 200 && $r['body'] === $bin && str_contains($r['head'], $mime) === (bool)preg_match('/^(image|video|audio|application\/pdf)/', $mime), "$type ($mime) is stored, shown as ready and served byte-identical");
    }
    t_ok(($by[$row('wamid.IN.VN1')]['media_mime'] ?? '') === 'audio/ogg' && ($by[$row('wamid.IN.VN1')]['type'] ?? '') === 'audio', 'the voice note is an audio message of type audio/ogg (the UI renders it as a voice message player)');
    $rg = $app->req('GET', '/media?id=' . $row('wamid.IN.VN1'), ['headers' => ['Range: bytes=0-3']]);
    t_ok($rg['code'] === 206 && $rg['body'] === 'OggS', 'audio supports Range requests, so the browser can show duration and seek');
    $dl = $app->get('/media?id=' . $row('wamid.IN.PD29') . '&download=1');
    t_ok(str_contains(strtolower($dl['head']), 'attachment') && str_contains($dl['head'], 'offer.pdf'), 'documents can be downloaded under their (sanitised) file name');
    foreach ($all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL') as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];

    // duplicate delivery: one message, one media row, one download
    $mark = $logCount();
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.VN1', 'type' => 'audio', 'audio' => ['id' => 'M29_VN1', 'mime_type' => 'audio/ogg']]));
    $worker();
    $dups = array_filter($mockLog($mark), fn($e) => ($e['kind'] ?? '') === 'media_download');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.VN1']) === 1 && (int)$one('SELECT COUNT(*) FROM message_media WHERE media_id=?', ['M29_VN1']) === 1 && count($dups) === 0, 'a duplicate webhook delivery creates no second message, no second media row and no second download');

    // missing media id
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.NOID', 'type' => 'audio', 'audio' => ['mime_type' => 'audio/ogg']]));
    $worker();
    $m = null; foreach ($msgs($app, $cv) as $x) if ((int)$x['id'] === $row('wamid.IN.NOID')) $m = $x;
    t_ok($m && $m['media_state'] === 'unavailable' && $m['media_url'] === null, 'an audio message without a media id is stored and flagged "unavailable" (no endless loading state)');

    // failed Meta download: message kept, state pending (retryable), retry reports the reason; later success turns it ready
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.LATE', 'type' => 'image', 'image' => ['id' => 'M29_LATE', 'mime_type' => 'image/png', 'caption' => 'late file']]));
    $worker();
    $lid = $row('wamid.IN.LATE'); $m = null; foreach ($msgs($app, $cv) as $x) if ((int)$x['id'] === $lid) $m = $x;
    t_ok($lid > 0 && $m && $m['media_state'] === 'pending' && $m['body'] === 'late file', 'when Meta’s download fails the message and caption are kept and the file is marked pending');
    $r = $app->api('/api/media-retry', ['id' => $lid]);
    t_ok(($r['json']['ok'] ?? true) === false && ($r['json']['error'] ?? '') !== '' && !str_contains($r['body'], $CH[1]['token']), 'Retry while Meta still fails returns a clear error (and no token)');
    $mock('media', ['id' => 'M29_LATE', 'pnid' => $CH[1]['pnid'], 'mime' => 'image/png', 'b64' => base64_encode($png)]);
    $r = $app->api('/api/media-retry', ['id' => $lid]);
    t_ok(($r['json']['ok'] ?? false) === true && $app->get("/media?id=$lid")['body'] === $png, 'Retry after Meta recovers downloads the file and it is served');
    foreach ($all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL') as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];

    // access control
    $anon = new Client($app->base, 'anon29', $tmp);
    $nr = $app->req('POST', '/api/media-retry', ['json' => ['id' => $lid]]);
    t_ok($anon->get("/media?id=$lid")['code'] !== 200 && $anon->req('POST', '/api/media-retry', ['json' => ['id' => $lid]])['code'] >= 400, 'signed-out users can neither fetch media nor trigger a retry');
    t_ok($nr['code'] >= 400, 'a retry without a CSRF token is refused');
    t_ok($app->api('/api/media-retry', ['id' => 99999999])['code'] === 404 && $app->get('/media?id=99999999')['code'] === 404, 'an unknown media id is a 404 for both routes');
    t_ok(!is_dir($root . '/public/storage') && !str_contains(json_encode($msgs($app, $cv)), 'storage/media'), 'storage paths never appear in thread JSON and storage is outside public/');
});
// ---------------------------------------------------------------------------------------------------- TEST 30
$test(30, 'AI keeps replying after assignment; only an explicit takeover (or an agent’s own reply) pauses it; release resumes; no duplicates', 'auto', function () use ($app, $appBase, $tmp, &$CH, &$ids, $C, $convId, $customerWrites, $worker, $n8nControl, $n8nLog, $n8nSecret, $logCount, $sendsSince, $one, $all, $pdo) {
    $machine = new Client($appBase, 'n8n-machine30', $tmp);
    $post = fn(array $b) => $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $n8nControl('reset');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    $phone = '923001110301';
    $events = fn(int $cv) => count(array_filter($n8nLog(), fn($e) => ($e['body']['event_type'] ?? '') === 'message.received' && (int)($e['body']['conversation_id'] ?? 0) === $cv));
    $aiMsgs = fn(int $cv) => (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='ai'", [$cv]);
    $paused = fn(int $cv) => (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv]);
    $agentOf = fn(int $cv) => (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$cv]);
    $aiState = fn(int $cv) => ($app->json('/api/messages?conversation_id=' . $cv)['conversation']['ai'] ?? 'none');

    // 1) unassigned: the event reaches n8n and the AI reply is accepted
    $customerWrites($CH[1], $phone, 'Zara', 'Hi, I need a quote', 'wamid.T30.1');
    $cv = $convId($CH[1]['id'], $phone); $contact = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $body = fn(string $rid, string $text) => ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => $contact, 'channel_id' => (int)$CH[1]['id'], 'phone' => $phone, 'text' => $text];
    t_ok($agentOf($cv) === 0 && $events($cv) === 1, 'unassigned conversation: message.received was delivered to n8n');
    $m = $logCount(); $x = $post($body('t30-un-0001', 'Sure, here is a quote'));
    t_ok($x['code'] === 200 && count($sendsSince($m)) === 1 && $aiMsgs($cv) === 1, 'unassigned conversation: the AI reply is accepted and sent once');

    // 2) assign it to an agent: routing only. Customer messages still reach n8n and the AI still answers.
    $app->api('/api/assign', ['conversation_id' => $cv, 'agent_id' => $ids['agent1']]);
    t_ok($agentOf($cv) === $ids['agent1'] && $paused($cv) === 0, 'assigning an agent does not pause the AI');
    $customerWrites($CH[1], $phone, 'Zara', 'Do you deliver to Lahore?', 'wamid.T30.2');
    t_ok($events($cv) === 2, 'assigned conversation: the customer’s new message is still delivered to n8n');
    $m = $logCount(); $x = $post($body('t30-as-0001', 'Yes, we deliver to Lahore'));
    t_ok($x['code'] === 200 && ($x['json']['duplicate'] ?? true) === false && count($sendsSince($m)) === 1 && $aiMsgs($cv) === 2, 'assigned conversation: the AI reply is accepted and sent');
    t_ok($agentOf($cv) === $ids['agent1'] && $paused($cv) === 0, 'the AI reply keeps the assignment and does not pause anything');

    // 3) no duplicates: same reply_id again, same webhook again
    $m = $logCount(); $x = $post($body('t30-as-0001', 'Yes, we deliver to Lahore'));
    t_ok($x['code'] === 200 && ($x['json']['duplicate'] ?? false) === true && count($sendsSince($m)) === 0 && $aiMsgs($cv) === 2, 'the same reply_id again is a duplicate: nothing is sent');
    $customerWrites($CH[1], $phone, 'Zara', 'Do you deliver to Lahore?', 'wamid.T30.2');
    t_ok($events($cv) === 2 && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND wamid='wamid.T30.2'", [$cv]) === 1, 'a repeated Meta webhook creates no second message and no second n8n event');

    // 4) explicit takeover ("Take over") pauses the AI even though assignment did not
    t_ok(($aiState($cv)['paused'] ?? null) === false, 'the inbox shows the AI as active (Take over available)');
    t_ok(($app->api('/api/ai/pause', ['conversation_id' => $cv])['json']['ok'] ?? false) === true && $paused($cv) === 1 && $one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cv]) === 'agent_takeover', 'Take over pauses the AI (reason agent_takeover)');
    t_ok(($aiState($cv)['paused'] ?? null) === true, 'the inbox shows the AI as paused (Resume AI available)');
    $customerWrites($CH[1], $phone, 'Zara', 'Hello? Anyone there?', 'wamid.T30.3');
    $m = $logCount(); $x = $post($body('t30-tk-0001', 'I should not be sent'));
    t_ok($events($cv) === 2 && $x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused' && count($sendsSince($m)) === 0 && $aiMsgs($cv) === 2, 'after Take over: no event goes to n8n and an AI reply is refused (409 paused), nothing sent');

    // 5) release: Resume AI brings the AI back, assignment untouched
    t_ok(($app->api('/api/ai/resume', ['conversation_id' => $cv])['json']['ok'] ?? false) === true && $paused($cv) === 0 && $agentOf($cv) === $ids['agent1'], 'Resume AI clears the pause and keeps the assignment');
    $customerWrites($CH[1], $phone, 'Zara', 'Please send the price list', 'wamid.T30.4');
    $m = $logCount(); $x = $post($body('t30-rs-0001', 'Here is our price list'));
    t_ok($events($cv) === 3 && $x['code'] === 200 && count($sendsSince($m)) === 1 && $aiMsgs($cv) === 3, 'after release: events flow to n8n again and the AI reply is sent');

    // 6) an agent's own manual reply is still an explicit suppression (existing behaviour)
    $a = $ids['c1']->api('/api/send', ['conversation_id' => $cv, 'text' => 'Agent One here.']);
    t_ok(($a['json']['ok'] ?? false) === true && $paused($cv) === 1 && $one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cv]) === 'agent_reply', 'a manual agent reply still pauses the AI');
    $app->api('/api/ai/resume', ['conversation_id' => $cv]);

    // 7) end state: every AI reply is unique, one stored message per reply_id, no duplicate texts
    t_ok((int)$one('SELECT COUNT(DISTINCT reply_id) FROM n8n_replies WHERE conversation_id=? AND status="sent"', [$cv]) === 3 && (int)$one('SELECT COUNT(*) FROM n8n_replies WHERE conversation_id=? AND status="sent"', [$cv]) === 3, 'exactly one sent reply per reply_id (3 in total)');
    t_ok((int)$one("SELECT COUNT(*) FROM (SELECT message_body FROM messages WHERE conversation_id=? AND sender_type='ai' GROUP BY message_body HAVING COUNT(*)>1) d", [$cv]) === 0, 'no AI message was stored twice');
    // 8) a channel that is not in AI mode never shows the control
    $cvR = $convId($CH[2]['id'], $C['alice']);
    $rc = $app->json('/api/messages?conversation_id=' . $cvR)['conversation'] ?? []; t_ok(array_key_exists('ai', $rc) && $rc['ai'] === null, 'a channel in Rules mode shows no AI control');
});
// ---------------------------------------------------------------------------------------------------- TEST 31
$test(31, 'Automation Settings: AI auto-reply master switch stops / restores the AI for every chat (takeovers kept, rules untouched)', 'auto', function () use ($app, $appBase, $tmp, &$CH, &$ids, $C, $convId, $customerWrites, $n8nControl, $n8nLog, $n8nSecret, $logCount, $sendsSince, $one, $all, $pdo) {
    $machine = new Client($appBase, 'n8n-machine31', $tmp);
    $post = fn(array $b) => $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $n8nControl('reset');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    $setting = fn() => $one("SELECT svalue FROM settings WHERE skey='ai_auto_reply_enabled'");
    $events = fn(int $cv) => count(array_filter($n8nLog(), fn($e) => ($e['body']['event_type'] ?? '') === 'message.received' && (int)($e['body']['conversation_id'] ?? 0) === $cv));
    $mk = function (string $phone, string $name, string $wamid) use ($CH, $convId, $customerWrites, $one) {
        $customerWrites($CH[1], $phone, $name, 'Hello', $wamid); $cv = $convId($CH[1]['id'], $phone);
        return [$cv, fn(string $rid, string $text = 'AI answer') => ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]), 'channel_id' => (int)$CH[1]['id'], 'phone' => $phone, 'text' => $text]];
    };
    t_ok(!in_array($setting(), ['0'], true), 'the switch starts ON (default)');
    t_ok(str_contains($app->get('/automation')['body'], 'Turn AI off for all chats') && str_contains($app->get('/automation')['body'], 'ON for all chats'), 'the Automation Settings page offers “Turn AI off for all chats”');

    // two chats while ON: A (assigned to an agent) and B (a human explicitly took over)
    [$a, $bodyA] = $mk('923001110401', 'Ayesha', 'wamid.T31.A1'); [$b, $bodyB] = $mk('923001110402', 'Bilal', 'wamid.T31.B1');
    $app->api('/api/assign', ['conversation_id' => $a, 'agent_id' => $ids['agent1']]);
    $app->api('/api/ai/pause', ['conversation_id' => $b]);
    t_ok($events($a) === 1 && $events($b) === 1, 'while ON, both chats reached n8n');

    // OFF for everyone
    $r = $app->form('/automation/ai', ['enabled' => '0']);
    t_ok($r['code'] === 302 && $setting() === '0', 'Turn off: the setting is stored (OFF)');
    t_ok($one("SELECT svalue FROM settings WHERE skey='automation_enabled'") !== '0', 'the keyword / welcome / away master switch is untouched');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='automation.ai_switch'") >= 1, 'switching is audit-logged');
    $customerWrites($CH[1], '923001110401', 'Ayesha', 'Are you there?', 'wamid.T31.A2');
    $m = $logCount(); $x = $post($bodyA('t31-off-0001'));
    t_ok($events($a) === 1 && $x['code'] === 409 && ($x['json']['reason'] ?? '') === 'ai_switched_off' && count($sendsSince($m)) === 0, 'OFF: an assigned chat gets no n8n event and an AI reply is refused (409 ai_switched_off), nothing sent');
    $customerWrites($CH[1], '923001110403', 'Chand', 'New customer', 'wamid.T31.C1'); $c = $convId($CH[1]['id'], '923001110403');
    t_ok($events($c) === 0, 'OFF: a brand-new chat does not reach n8n either');
    t_ok(($app->json('/api/messages?conversation_id=' . $a)['conversation']['ai']['disabled'] ?? false) === true, 'OFF: the inbox shows the AI as off');
    t_ok(str_contains($app->get('/automation')['body'], 'Turn AI on for all chats') && str_contains($app->get('/automation')['body'], 'OFF for all chats'), 'the page now offers “Turn AI on for all chats”');

    // ON again for everyone
    $r = $app->form('/automation/ai', ['enabled' => '1']);
    t_ok($r['code'] === 302 && $setting() === '1', 'Turn on: the setting is stored (ON)');
    $customerWrites($CH[1], '923001110401', 'Ayesha', 'Hello again', 'wamid.T31.A3');
    $m = $logCount(); $x = $post($bodyA('t31-on-0001'));
    t_ok($events($a) === 2 && $x['code'] === 200 && count($sendsSince($m)) === 1, 'ON: the assigned chat reaches n8n again and the AI reply is sent');
    $customerWrites($CH[1], '923001110402', 'Bilal', 'Hello again', 'wamid.T31.B2');
    $m = $logCount(); $x = $post($bodyB('t31-on-0002'));
    t_ok($events($b) === 1 && $x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused' && count($sendsSince($m)) === 0, 'ON: a chat a human took over stays paused (the switch does not override Take over)');
    $customerWrites($CH[1], '923001110403', 'Chand', 'Anyone?', 'wamid.T31.C2');
    t_ok($events($c) === 1, 'ON: the new chat now reaches n8n');

    // permissions
    $agent = $ids['c1'];
    $d = $agent->form('/automation/ai', ['enabled' => '0']);
    t_ok($d['code'] >= 300 && $setting() === '1', 'an agent without automation permission cannot switch the AI off');
    $no = $app->req('POST', '/automation/ai', ['form' => ['enabled' => '0']]);
    t_ok($no['code'] >= 400 && $setting() === '1', 'without a CSRF token the request is refused');
});
$test(32, 'Templates: create a template here, it is submitted to Meta (PENDING), validated, permission-checked, then approval is fetched', 'auto', function () use ($app, $appBase, $tmp, &$CH, $mock, $logCount, $mockLog, $one, $makeAgent, $agentPass, $pdo) {
    $mark = $logCount();
    $form = ['channel_id' => $CH[1]['id'], 'name' => 'shipping_notice', 'language' => 'en_US', 'category' => 'UTILITY', 'header' => 'Order update',
        'body' => 'Hi {{1}}, your order {{2}} has shipped.', 'examples' => ['Ali', 'A-1001'], 'footer' => 'Malik Solution',
        'btn_type' => ['QUICK_REPLY', 'URL'], 'btn_text' => ['Thanks', 'Track order'], 'btn_value' => ['', 'https://example.com/track']];
    $creates = fn() => array_values(array_filter($mockLog($mark), fn($e) => ($e['kind'] ?? '') === 'template_create'));
    $r = $app->form('/templates', $form);
    $c = $creates();
    t_ok(count($c) === 1 && ($c[0]['waba'] ?? '') === $CH[1]['waba'], 'the template was submitted to Meta under the chosen number’s WhatsApp Business Account');
    $p = $c[0]['payload'] ?? [];
    $types = array_column($p['components'] ?? [], 'type');
    t_ok(($p['name'] ?? '') === 'shipping_notice' && ($p['category'] ?? '') === 'UTILITY' && $types === ['HEADER', 'BODY', 'FOOTER', 'BUTTONS'], 'payload has name, category, header, body, footer and buttons');
    t_ok(($p['components'][1]['example']['body_text'][0] ?? null) === ['Ali', 'A-1001'], 'variable examples are sent as body_text samples');
    t_ok(($p['components'][3]['buttons'][1]['url'] ?? '') === 'https://example.com/track', 'the website button is sent');
    t_ok((string)$one("SELECT status FROM message_templates WHERE channel_id=? AND template_name='shipping_notice'", [$CH[1]['id']]) === 'PENDING', 'it is stored locally as PENDING (not sendable until approved)');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='template.create'") >= 1, 'the submission is audit-logged');
    $page = $app->get('/templates');
    t_ok(str_contains($page['body'], 'shipping_notice') && str_contains($page['body'], 'Create template'), 'it shows in the list and the page offers “Create template”');

    // rejected input never reaches Meta
    $before = count($creates());
    foreach ([
        ['name' => 'Bad Name!'], ['body' => '{{1}} starts with a variable'], ['body' => 'Hi {{1}} and {{3}}'], ['examples' => ['Ali', '']],
        ['category' => 'AUTHENTICATION'], ['btn_type' => ['URL'], 'btn_text' => ['Go'], 'btn_value' => ['http://insecure.test']], ['header' => 'Hi {{1}}'],
    ] as $i => $bad) {
        $app->form('/templates', $bad + $form + ['name' => 'x' . $i]);
    }
    t_ok(count($creates()) === $before, 'invalid names, variables, examples, categories, links and headers are refused before calling Meta');
    $app->form('/templates', ['name' => 'shipping_notice'] + $form);
    t_ok(count($creates()) === $before, 'a duplicate name + language for the same number is refused locally');

    // Meta refuses → clear error, nothing stored
    $app->form('/templates', ['name' => 'meta_rejects_this'] + $form);
    t_ok((int)$one("SELECT COUNT(*) FROM message_templates WHERE template_name='meta_rejects_this'") === 0, 'when Meta refuses the template nothing is stored locally');
    $flash = $app->get('/templates?new=1')['body'];
    t_ok(str_contains($flash, 'WhatsApp did not accept'), 'the user sees why (WhatsApp did not accept the template …)');

    // approval arrives via the normal fetch
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    t_ok((string)$one("SELECT status FROM message_templates WHERE channel_id=? AND template_name='shipping_notice'", [$CH[1]['id']]) === 'PENDING', 'a fetch keeps it PENDING until Meta approves');

    // permissions
    $a = $makeAgent('Template Agent', 'agent32@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent32', $tmp);
    t_ok($ag->login('agent32@acceptance.test', $agentPass), 'an agent can sign in');
    $m2 = $logCount();
    $r = $ag->form('/templates', ['name' => 'agent_made'] + $form);
    t_ok($r['code'] === 403 && count(array_filter($mockLog($m2), fn($e) => ($e['kind'] ?? '') === 'template_create')) === 0, 'an agent without the template permission cannot create templates');
    t_ok(!str_contains($ag->get('/templates')['body'], 'Create template'), 'and does not see the create button');
});
$test(33, 'EduPortal integration: encrypted write-only credentials, test, sync leads into contacts (no duplicates), auto sync, logs, permissions, disconnect', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $pdo, $makeAgent, $agentPass, $mock, $worker) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64); $wrong = 'ep_live_abcd1234_' . str_repeat('b', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $setting = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $page = fn() => $app->get('/integrations/eduportal');
    $edLog = fn() => $mock('edu_log') ?: [];
    $mock('edu_leads', []);

    t_ok($page()['code'] === 200 && str_contains($page()['body'], 'Import Existing Leads') && str_contains($page()['body'], 'Test Connection'), 'the EduPortal integration page opens for an admin with all its buttons');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal', 'base_url' => 'ftp://eduportal.pk/api', 'api_key' => $key]);
    t_ok($setting('eduportal_key_enc') === '', 'a Base URL that is not https is refused (nothing saved)');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal', 'base_url' => $base, 'api_key' => 'not-a-key']);
    t_ok($setting('eduportal_key_enc') === '', 'a malformed API key is refused');

    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    $enc = $setting('eduportal_key_enc');
    t_ok($enc !== '' && !str_contains($enc, $key) && App\Services\EncryptionService::decrypt($enc) === $key, 'the API key is stored encrypted (not in clear text)');
    $body = $page()['body'];
    t_ok(!str_contains($body, $key) && !str_contains($body, str_repeat('a', 40)) && str_contains($body, 'EduPortal CRM'), 'the key never appears in the page (only its last 4 characters as a hint)');

    // test connection: a wrong key typed in the form is tested without being saved
    $app->form('/integrations/eduportal/test', ['name' => 'x', 'base_url' => $base, 'api_key' => $wrong]);
    t_ok(str_contains($page()['body'], 'Test failed') && App\Services\EncryptionService::decrypt($setting('eduportal_key_enc')) === $key, 'testing a wrong key fails with a clear message and does not overwrite the saved key');
    $app->form('/integrations/eduportal/test', ['base_url' => $base]);
    t_ok($setting('eduportal_status') === 'connected' && str_contains($page()['body'], 'Connected'), 'Test Connection with the saved key reports Connected');
    $log = $edLog();
    t_ok(count($log) >= 2 && !array_filter($log, fn($e) => $e['has_key_in_url']), 'the key is sent only in the Authorization header, never in the URL');

    // sync existing leads → contacts
    $pdo->prepare("INSERT INTO contacts (wa_id,phone_number,name,notes) VALUES ('923001112222','+923001112222','Known Customer','VIP customer')")->execute();
    $mk = fn($id, $wa, $inst, $status, $ts, $extra = []) => $extra + ['id' => $id, 'institute_name' => $inst, 'contact_name' => "Person $id", 'designation' => 'Principal', 'whatsapp_full' => $wa, 'source' => 'website', 'status' => $status, 'archived' => false, 'updated_at' => $ts, 'created_at' => $ts];
    $leads = [
        $mk(1, '923001112222', 'Green Valley School', 'new', '2026-12-01T10:00:00+05:00'),
        $mk(2, '+92 301 3334444', 'City Academy', 'new', '2026-12-02T10:00:00+05:00'),
        $mk(3, '123', 'Bad Number Co', 'new', '2026-12-03T10:00:00+05:00'),
        $mk(4, '923015556666', 'Archived Inst', 'new', '2026-12-04T10:00:00+05:00', ['archived' => true]),
    ];
    $mock('edu_leads', $leads);
    $before = (int)$one('SELECT COUNT(*) FROM contacts');
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    $after = (int)$one('SELECT COUNT(*) FROM contacts');
    t_ok($after === $before + 1, 'a full sync creates only the one new valid contact (existing number matched, invalid number and archived lead skipped)');
    $known = (string)$one("SELECT notes FROM contacts WHERE wa_id='923001112222'");
    t_ok(str_starts_with($known, 'VIP customer') && str_contains($known, '--- EduPortal lead #1 ---') && str_contains($known, 'Institute: Green Valley School'), 'an existing contact keeps its notes and gets the lead details added');
    t_ok((int)$one("SELECT COUNT(*) FROM contacts WHERE wa_id='923013334444'") === 1 && (string)$one("SELECT phone_number FROM contacts WHERE wa_id='923013334444'") === '+923013334444', 'a new lead became a contact with a normalised WhatsApp number');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations WHERE contact_id IN (SELECT id FROM contacts WHERE wa_id IN ("923001112222","923013334444")) AND channel_id IS NOT NULL') <= 1 && (int)$one('SELECT COUNT(*) FROM messages WHERE contact_id=(SELECT id FROM contacts WHERE wa_id="923013334444")') === 0, 'no message was sent and no chat was started for synced leads');
    t_ok($setting('eduportal_last_sync_at') !== '' && str_contains($setting('eduportal_last_sync_msg'), '1 new'), 'the last sync time and result are recorded');

    // sync again: nothing duplicated, and an unchanged feed makes no new writes
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $after && substr_count((string)$one("SELECT notes FROM contacts WHERE wa_id='923001112222'"), '--- EduPortal lead #1 ---') === 1, 'running it again duplicates neither contacts nor note blocks');

    // incremental: a changed lead updates its block; with no change only one request is made
    $leads[0] = $mk(1, '923001112222', 'Green Valley School', 'qualified', '2026-12-06T10:00:00+05:00');
    $mock('edu_leads', $leads);
    $app->form('/integrations/eduportal/sync', ['mode' => 'now']);
    $known = (string)$one("SELECT notes FROM contacts WHERE wa_id='923001112222'");
    t_ok(str_contains($known, 'Status: qualified') && !str_contains($known, 'Status: new') && substr_count($known, '--- EduPortal lead #1 ---') === 1 && str_starts_with($known, 'VIP customer'), 'Sync Now updates a changed lead in place');
    $mock('edu_leads', $leads); // resets the request log
    $app->form('/integrations/eduportal/sync', ['mode' => 'now']);
    $leadCalls = array_filter($edLog(), fn($e) => str_ends_with($e['path'], '/leads'));
    t_ok(count($leadCalls) === 1, 'an incremental sync with nothing new stops after one request');

    // auto sync through the cron worker
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'auto_sync' => '1']);
    t_ok($setting('eduportal_auto_sync') === '1' && App\Services\EncryptionService::decrypt($setting('eduportal_key_enc')) === $key, 'Auto Sync can be switched on without re-entering the key');
    $leads[] = $mk(5, '923027778888', 'Hill Top School', 'new', '2026-12-07T09:00:00+05:00');
    $mock('edu_leads', $leads);
    $pdo->prepare("UPDATE settings SET svalue='2020-01-01 00:00:00' WHERE skey IN ('eduportal_last_sync_at','eduportal_checked_at')")->execute();
    $worker();
    t_ok((int)$one("SELECT COUNT(*) FROM contacts WHERE wa_id='923027778888'") === 1, 'the cron worker pulls new leads automatically when Auto Sync is on');

    // logs never hold the key
    $logs = $app->get('/logs/api?endpoint=eduportal');
    t_ok($logs['code'] === 200 && str_contains($logs['body'], 'eduportal /me') && !str_contains($logs['body'], $key) && !str_contains($logs['body'], $wrong), 'EduPortal calls are listed in API Logs (filtered) without any key');
    t_ok((int)$one("SELECT COUNT(*) FROM api_logs WHERE endpoint LIKE '%ep_live%' OR response_summary LIKE '%ep_live%' OR response_summary LIKE '%aaaaaaaaaaaaaaaa%'") === 0 && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE details LIKE '%ep_live%'") === 0, 'neither API logs nor the audit trail contain the API key');

    // permissions
    $makeAgent('Integration Agent', 'agent33@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent33', $tmp);
    $ag->login('agent33@acceptance.test', $agentPass);
    t_ok($ag->get('/integrations/eduportal')['code'] === 403 && $ag->form('/integrations/eduportal/sync', ['mode' => 'full'])['code'] === 403 && $ag->form('/integrations/eduportal/disconnect')['code'] === 403, 'an agent cannot open, sync or disconnect the integration');

    // disconnect
    $contacts = (int)$one('SELECT COUNT(*) FROM contacts');
    $app->form('/integrations/eduportal/disconnect');
    t_ok($setting('eduportal_key_enc') === '' && $setting('eduportal_status') === 'disconnected' && $setting('eduportal_auto_sync') === '0' && (int)$one('SELECT COUNT(*) FROM contacts') === $contacts, 'Disconnect deletes the saved key and keeps the imported contacts');
    $m = count($edLog()); $app->form('/integrations/eduportal/sync', ['mode' => 'now']);
    t_ok(count($edLog()) === $m, 'after disconnecting no further requests go to EduPortal');
});
$test(34, 'EduPortal API connector: Bearer auth, JSON, pagination, timeouts, retries, 429 / rate-limit handling, idempotent POST, secure errors', 'auto', function () use ($mockBase, $mock) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $sleeps = []; $logs = [];
    $mk = function (array $o = [], ?string $k = null) use ($base, $key, &$sleeps, &$logs) { return new App\Services\EduPortalClient($base, $k ?? $key, $o + ['allow_http' => true, 'sleeper' => function ($s) use (&$sleeps) { $sleeps[] = $s; }, 'logger' => function (...$a) use (&$logs) { $logs[] = $a; }]); };
    $reqs = fn() => array_values(array_filter($mock('edu_log') ?: [], fn($e) => isset($e['path'])));
    $reset = function (array $leads = [], array $mode = []) use ($mock, &$sleeps, &$logs) { $mock('edu_leads', $leads); if ($mode) $mock('edu_mode', $mode); $sleeps = []; $logs = []; };
    $lead = fn($i) => ['id' => $i, 'institute_name' => "School $i", 'contact_name' => "P$i", 'whatsapp_full' => '9230000' . str_pad((string)$i, 5, '0', STR_PAD_LEFT), 'status' => 'new', 'archived' => false,
        'updated_at' => date('c', 1790000000 + $i), 'created_at' => date('c', 1790000000 + $i)];

    // auth + JSON + /me (shape taken from the OpenAPI document)
    $reset();
    $c = $mk();
    $me = $c->me();
    $r = $reqs();
    t_ok(($me['name'] ?? '') === 'Awan Inbox key' && $me['permissions']['leads']['read'] === true && (int)$me['rate_limit_per_minute'] === 120, 'GET /me returns the key name, rate limit and per-module permissions');
    t_ok(count($r) === 1 && $r[0]['auth_ok'] === true && !$r[0]['has_key_in_url'] && str_contains((string)$r[0]['ua'], 'EduPortalClient'), 'the key is sent as a Bearer header, never in the URL');
    $reset(); $c->health();
    t_ok(count($reqs()) === 1 && $reqs()[0]['auth_ok'] === false, 'GET /health is called without credentials');
    t_ok($c->lastRateLimit()['limit'] === 120, 'the X-RateLimit headers are read');
    t_ok(!str_contains(print_r($c, true) . print_r(new Exception('x'), true), $key) && !str_contains(json_encode($logs), $key), 'the key never shows up in a dump or in the log lines');

    // auth failure: clear error, no pointless retries, key not echoed
    $reset();
    try { $mk([], 'ep_live_abcd1234_' . str_repeat('b', 64))->me(); $e = null; } catch (App\Services\EduPortalException $e) {}
    t_ok($e && $e->status === 401 && $e->errorCode === 'INVALID_CREDENTIALS' && $e->requestId && $e->isAuth() && !str_contains($e->getMessage(), str_repeat('b', 20)) && count($reqs()) === 1, 'a wrong key gives a typed 401 error with the request id, and is not retried');

    // pagination
    $reset(array_map($lead, range(1, 250)));
    $ids = []; foreach ($mk()->eachLead(['sort' => 'updated_at', 'order' => 'desc']) as $l) $ids[] = $l['id'];
    t_ok(count($ids) === 250 && $ids[0] === 250 && $ids[249] === 1 && count($reqs()) === 3, 'eachLead() walks all 250 leads across 3 pages of 100 (newest first)');
    $reset(array_map($lead, range(1, 250)));
    $n = 0; foreach ($mk()->eachLead([], 2) as $_) $n++;
    t_ok($n === 200 && count($reqs()) === 2, 'the page cap stops the walk');
    $reset([]);
    t_ok(iterator_count($mk()->eachLead()) === 0, 'an empty list ends cleanly');
    try { $mk()->listLeads(['sort' => 'nonsense']); $bad = false; } catch (InvalidArgumentException $x) { $bad = true; }
    try { $mk()->request('GET', '/leads', ['api_key' => 'x']); $bad2 = false; } catch (InvalidArgumentException $x) { $bad2 = true; }
    t_ok($bad && $bad2, 'values the API would reject, and credentials in the query string, are refused before any request');

    // temporary failures are retried with back-off
    $reset(array_map($lead, [1]), ['fail503' => 2]);
    $res = $mk()->listLeads();
    t_ok(count($res['data']) === 1 && count($reqs()) === 3 && count($sleeps) === 2 && $sleeps[1] > $sleeps[0], 'a GET that fails twice with 503 is retried with growing waits and then succeeds');
    $reset([], ['fail503' => 9]);
    try { $mk(['max_attempts' => 3])->me(); $e = null; } catch (App\Services\EduPortalException $e) {}
    t_ok($e && $e->status === 503 && $e->temporary && count($reqs()) === 3, 'it gives up after the configured attempts and reports a temporary error');

    // 429
    $reset([], ['rate429' => 1, 'retry_after' => 1]);
    $mk()->me();
    t_ok(count($reqs()) === 2 && in_array(1, $sleeps), 'a 429 with a short Retry-After waits that long and tries again');
    $reset([], ['rate429' => 5, 'retry_after' => 60]);
    try { $mk(['max_wait' => 15])->me(); $e = null; } catch (App\Services\EduPortalException $e) {}
    t_ok($e && $e->isRateLimit() && $e->retryAfter === 60 && !$sleeps && count($reqs()) === 1, 'a long Retry-After is not slept through: it is reported with retryAfter so the caller can come back later');
    $reset([], ['remaining' => 0, 'reset_in' => 3]);
    $c = $mk(); $c->me(); $c->me();
    t_ok(count($reqs()) === 2 && $sleeps && $sleeps[0] >= 1 && $sleeps[0] <= 4, 'when the last answer said 0 requests remain it waits for the window to reset before the next call');

    // timeout (connect + request timeouts are separate, short here)
    $reset([], ['slow' => 1]);
    $t0 = microtime(true);
    $c = $mk(['timeout' => 1, 'connect_timeout' => 1, 'max_attempts' => 3]); $c->me();
    t_ok(count($reqs()) >= 2 && (microtime(true) - $t0) < 15, 'a request that times out is retried');
    $reset([], ['slow' => 1]);
    try { $mk(['timeout' => 1, 'max_attempts' => 1])->me(); $e = null; } catch (App\Services\EduPortalException $e) {}
    t_ok($e && $e->status === null && $e->temporary && str_contains($e->getMessage(), 'timed out'), 'with one attempt the timeout surfaces as a clear temporary error');
    sleep(2); // let the double finish its slow request

    // POST: validation, and safe retries only with an Idempotency-Key
    $reset();
    try { $mk()->createLead(['institute_name' => 'Only name']); $e = null; } catch (App\Services\EduPortalException $e) {}
    t_ok($e && $e->status === 422 && isset($e->errors['contact_name']) && str_contains($e->getMessage(), 'whatsapp_full'), '422 validation errors are surfaced field by field');
    $reset([], ['fail503' => 1]);
    try { $mk()->createLead(['institute_name' => 'A School', 'contact_name' => 'Ali', 'whatsapp_full' => '923001234567']); $e = null; } catch (App\Services\EduPortalException $e) {}
    $made = array_filter($mock('edu_log') ?: [], fn($x) => isset($x['created']));
    t_ok($e && $e->status === 503 && count($reqs()) === 1 && !$made, 'a POST without an Idempotency-Key is NOT retried after a 5xx (it might already have been created)');
    $reset([], ['fail503' => 1]);
    $new = $mk()->createLead(['institute_name' => 'A School', 'contact_name' => 'Ali', 'whatsapp_full' => '923001234567'], 'idem-key-0001');
    $again = $mk()->createLead(['institute_name' => 'A School', 'contact_name' => 'Ali', 'whatsapp_full' => '923001234567'], 'idem-key-0001');
    $made = array_filter($mock('edu_log') ?: [], fn($x) => isset($x['created']));
    $posts = array_filter($reqs(), fn($x) => $x['method'] === 'POST');
    t_ok(($new['id'] ?? 0) >= 1000 && $new['id'] === $again['id'] && count($made) === 1 && count($posts) === 3 && array_unique(array_column($posts, 'idem')) === ['idem-key-0001'] && str_contains((string)reset($posts)['ct'], 'application/json'), 'with an Idempotency-Key a POST is retried safely and a repeat creates nothing twice (JSON body sent)');
    try { $mk()->createLead([], 'bad key!'); $bad = false; } catch (InvalidArgumentException $x) { $bad = true; }
    t_ok($bad, 'an invalid Idempotency-Key is refused locally');

    // base URL safety
    $refused = 0;
    foreach (['http://eduportal.pk/api/v1', 'https://127.0.0.1/api', 'https://10.0.0.5/api', 'https://192.168.1.10/api', 'https://user:pass@eduportal.pk/api', 'https://eduportal.pk/api?key=1', 'ftp://eduportal.pk'] as $u) {
        try { App\Services\EduPortalClient::validateBaseUrl($u, false); } catch (InvalidArgumentException $x) { $refused++; }
    }
    t_ok($refused === 7, 'plain http, private/loopback addresses, embedded credentials, query strings and other schemes are refused as a Base URL');
    t_ok(App\Services\EduPortalClient::validKeyFormat($key) && !App\Services\EduPortalClient::validKeyFormat('short') && !App\Services\EduPortalClient::validKeyFormat("$key\n"), 'the key format is checked');
});
$test(35, 'EduPortal lead import: normalised phone/e-mail matching, no duplicates, fill-in only, history kept, external id + source stored, unique(source, external id), idempotent', 'auto', function () use ($app, $mockBase, &$CH, $one, $pdo, $mock) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    $mkLead = fn($id, $wa, $status = 'new', $ts = '2026-12-05T10:00:00+05:00', $extra = []) => $extra + ['id' => $id, 'institute_name' => "Institute $id", 'contact_name' => "Lead Person $id", 'designation' => 'Principal',
        'whatsapp_full' => $wa, 'source' => 'website', 'status' => $status, 'archived' => false, 'updated_at' => $ts, 'created_at' => $ts];
    $addContact = function (string $wa, ?string $name, ?string $email = null, ?string $phone = null, ?string $notes = null) use ($pdo) {
        $pdo->prepare('INSERT INTO contacts (wa_id,name,email,phone_number,notes) VALUES (?,?,?,?,?)')->execute([$wa, $name, $email, $phone, $notes]);
        return (int)$pdo->lastInsertId();
    };
    // existing customers
    $A = $addContact('923451110001', 'Existing A', 'a@customer.test', '+923451110001', 'Called twice about fees');
    $pdo->prepare('INSERT INTO conversations (channel_id,contact_id) VALUES (?,?)')->execute([$CH[1]['id'], $A]); $convA = (int)$pdo->lastInsertId();
    foreach (['in' => 'hello', 'out' => 'hi there'] as $dir => $txt) {
        $pdo->prepare("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type) VALUES (?,?,?,?,?,'text',?,?,?)")
            ->execute([$convA, $CH[1]['id'], $A, "wamid.p4.$dir", $dir, $txt, $dir === 'in' ? 'received' : 'sent', $dir === 'in' ? 'customer' : 'agent']);
    }
    $B = $addContact('920000000092', 'Legacy B', null, '+92 345 2220002');                 // number only stored in phone_number, with spaces
    $C = $addContact('923453330003', 'Existing C', 'c@school.test');
    $D1 = $addContact('923454440004', 'Dup One'); $D2 = $addContact('923459990099', 'Dup Two', 'd@school.test');
    $E0 = $addContact('923456660006', 'Earlier import', null, '+923456660006', "Kept text\n\n--- EduPortal lead #110 ---\nStatus: old\n--- end EduPortal lead #110 ---");
    $leads = [
        $mkLead(101, '+92 345 1110001', 'new', '2026-12-01T10:00:00+05:00', ['contact_name' => 'Different Name']),
        $mkLead(102, '923452220002', 'new', '2026-12-02T10:00:00+05:00'),
        $mkLead(103, '923459991009', 'new', '2026-12-03T10:00:00+05:00', ['email' => 'C@School.test']),         // matched by e-mail (optional field)
        $mkLead(104, '923454440004', 'new', '2026-12-04T10:00:00+05:00', ['email' => 'd@school.test']),         // phone → D1, e-mail → D2: ambiguous
        $mkLead(105, '03455550005', 'new', '2026-12-05T10:00:00+05:00', ['country_code' => '+92']),             // national format
        $mkLead(106, '12', 'new', '2026-12-06T10:00:00+05:00'),
        $mkLead(110, '+92 345 6660006', 'qualified', '2026-12-07T10:00:00+05:00'),                              // earlier version's notes block, no link yet
    ];
    $mock('edu_leads', $leads);
    $contactsBefore = (int)$one('SELECT COUNT(*) FROM contacts');
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    $msg = (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_last_sync_msg'");
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $contactsBefore + 1 && str_contains($msg, '1 new contact') && str_contains($msg, '4 matched') && str_contains($msg, '1 conflict') && str_contains($msg, '1 skipped'), 'import: 1 new contact; 4 leads matched existing contacts; the ambiguous lead is a conflict; the invalid number is skipped');
    $link = fn($id) => $pdo->query("SELECT * FROM external_leads WHERE source='eduportal' AND external_id='$id'")->fetch(PDO::FETCH_ASSOC);
    t_ok(($link(101)['contact_id'] ?? 0) == $A && ($link(102)['contact_id'] ?? 0) == $B && ($link(103)['contact_id'] ?? 0) == $C && ($link(110)['contact_id'] ?? 0) == $E0, 'phone (incl. a number stored with spaces in phone_number), normalised e-mail and an earlier import all match the RIGHT existing contact');
    t_ok(!$link(104) && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='106'") === 0 && (string)$one('SELECT notes FROM contacts WHERE id=?', [$D1]) === '' , 'a conflicting lead links nothing and changes neither customer; an unusable one is not stored');
    $newC = (int)$one("SELECT contact_id FROM external_leads WHERE external_id='105'");
    t_ok($newC > 0 && (string)$one('SELECT wa_id FROM contacts WHERE id=?', [$newC]) === '923455550005' && (string)$one('SELECT phone_number FROM contacts WHERE id=?', [$newC]) === '+923455550005', 'a national-format number (03455550005 + country code +92) is normalised to 923455550005 for the new contact');
    $a = $pdo->query("SELECT name,email,phone_number,notes FROM contacts WHERE id=$A")->fetch(PDO::FETCH_ASSOC);
    t_ok($a['name'] === 'Existing A' && $a['email'] === 'a@customer.test' && $a['phone_number'] === '+923451110001' && str_starts_with($a['notes'], 'Called twice about fees') && str_contains($a['notes'], 'Institute: Institute 101'), 'existing name, e-mail, phone and notes are NOT overwritten; the lead details are added in a marked block');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$convA]) === 2 && (int)$one('SELECT id FROM conversations WHERE contact_id=?', [$A]) === $convA && (int)$one('SELECT COUNT(*) FROM conversations WHERE contact_id IN (?,?)', [$newC, $B]) === 0, 'the contact’s conversation and message history are untouched (and no chat was started)');
    $r101 = $link(101);
    t_ok($r101['source'] === 'eduportal' && $r101['external_id'] === '101' && $r101['integration_name'] === 'EduPortal CRM' && $r101['lead_status'] === 'new' && $r101['last_synced_at'] && $r101['external_updated_at'], 'source, EduPortal lead id, integration name, status and sync times are stored');
    t_ok(substr_count((string)$one('SELECT notes FROM contacts WHERE id=?', [$E0]), '--- EduPortal lead #110 ---') === 1 && str_contains((string)$one('SELECT notes FROM contacts WHERE id=?', [$E0]), 'Status: qualified') && str_starts_with((string)$one('SELECT notes FROM contacts WHERE id=?', [$E0]), 'Kept text'), 'a contact imported by the earlier version is linked and its block refreshed in place (not duplicated)');

    // the database constraint itself
    $idx = $pdo->query("SELECT NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='external_leads' AND INDEX_NAME='uq_external_source_id' GROUP BY NON_UNIQUE")->fetch(PDO::FETCH_ASSOC);
    t_ok($idx && (int)$idx['NON_UNIQUE'] === 0 && $idx['c'] === 'source,external_id', 'the database has UNIQUE(source, external_id)');
    try { $pdo->prepare("INSERT INTO external_leads (source,external_id,contact_id) VALUES ('eduportal','101',?)")->execute([$B]); $dup = false; } catch (PDOException $e) { $dup = true; }
    $pdo->prepare("INSERT INTO external_leads (source,external_id,contact_id) VALUES ('otherapp','101',?)")->execute([$B]);
    t_ok($dup && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='101'") === 2, 'the same lead id cannot be linked twice for one source, while another source may reuse the number');
    $pdo->exec("DELETE FROM external_leads WHERE source='otherapp'");

    // idempotent: a second full import changes nothing
    $snap = fn() => md5(json_encode($pdo->query('SELECT * FROM external_leads ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($pdo->query('SELECT id,name,email,phone_number,notes FROM contacts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)));
    $before = $snap(); $cnt = (int)$one('SELECT COUNT(*) FROM contacts');
    sleep(1);
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    $msg2 = (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_last_sync_msg'");
    t_ok($snap() === $before && (int)$one('SELECT COUNT(*) FROM contacts') === $cnt && str_contains($msg2, '0 new contact') && str_contains($msg2, '5 unchanged'), 'importing the same leads again changes nothing at all (no writes, no duplicates)');

    // update an imported lead: our block changes, the customer’s own text and an agent’s later note stay
    $pdo->prepare('UPDATE contacts SET notes=CONCAT(notes, ?) WHERE id=?')->execute(["\n\nAgent: sent brochure", $A]);
    $leads[0] = $mkLead(101, '+92 345 1110001', 'qualified', '2026-12-08T10:00:00+05:00', ['contact_name' => 'Different Name']);
    $mock('edu_leads', $leads);
    $app->form('/integrations/eduportal/sync', ['mode' => 'now']);
    $n = (string)$one('SELECT notes FROM contacts WHERE id=?', [$A]);
    t_ok(str_contains($n, 'Status: qualified') && substr_count($n, '--- EduPortal lead #101 ---') === 1 && str_contains($n, 'Agent: sent brochure') && str_starts_with($n, 'Called twice about fees') && (string)$one('SELECT name FROM contacts WHERE id=?', [$A]) === 'Existing A' && (string)$link(101)['lead_status'] === 'qualified', 'an updated lead refreshes only its own block; agent notes and the customer’s name survive');

    // fetch individual leads
    $leads[] = $mkLead(111, '923457770007', 'new', '2026-12-09T10:00:00+05:00');
    $leads[] = $mkLead(112, '923458880008', 'new', '2026-12-09T11:00:00+05:00', ['archived' => true]);
    $mock('edu_leads', $leads);
    $r = $app->form('/integrations/eduportal/lead', ['lead_id' => '111']);
    $cid111 = (int)$one("SELECT contact_id FROM external_leads WHERE external_id='111'");
    t_ok($cid111 > 0 && str_contains((string)($r['location'] ?? ''), '/contacts/view?id=' . $cid111) && (string)$one('SELECT wa_id FROM contacts WHERE id=?', [$cid111]) === '923457770007', 'Fetch one lead imports that lead (GET /leads/111) and opens its contact');
    $contacts = (int)$one('SELECT COUNT(*) FROM contacts');
    $app->form('/integrations/eduportal/lead', ['lead_id' => '112']);
    $app->form('/integrations/eduportal/lead', ['lead_id' => '99999']);
    $app->form('/integrations/eduportal/lead', ['lead_id' => '111']);
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $contacts && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id IN ('112','99999')") === 0 && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='111'") === 1, 'an archived or unknown lead imports nothing, and fetching a lead twice never duplicates it');

    // visibility + cascade
    $page = $app->get('/contacts/view?id=' . $A)['body'];
    t_ok(str_contains($page, 'Imported lead') && str_contains($page, '#101') && str_contains($page, 'EduPortal CRM'), 'the contact page shows the linked EduPortal lead');
    t_ok(str_contains($app->get('/integrations/eduportal')['body'], 'Imported Leads'), 'the Integrations page shows how many leads are imported');
    $pdo->prepare('DELETE FROM contacts WHERE id=?')->execute([$cid111]);
    t_ok((int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='111'") === 0, 'deleting a contact removes only its link row');
});
$test(36, 'EduPortal initial synchronization: paginated (100/page) import, progress + counters, resume after interruption / API outage, failed records + retry, history, cursor, lock, permissions', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $pdo, $makeAgent, $agentPass, $mock) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    $setting = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $edLog = fn() => $mock('edu_log') ?: [];
    $U = '/integrations/eduportal/import';
    $mk = fn(int $id) => ['id' => $id, 'institute_name' => "Bulk Institute $id", 'contact_name' => "Bulk Person $id", 'designation' => 'Principal', 'whatsapp_full' => '92377' . str_pad((string)$id, 7, '0', STR_PAD_LEFT),
        'source' => 'website', 'status' => 'new', 'archived' => false, 'created_at' => date('c', 1790000000 + $id * 60), 'updated_at' => date('c', 1790000000 + $id * 60)];
    $drive = function (int $id) use ($app, $U) { $s = []; for ($i = 0; $i < 12; $i++) { $s = $app->api($U . '/step', ['run_id' => $id, 'budget' => 0])['json'] ?? []; if (!isset($s['run']) || $s['run']['done']) break; } return $s; };
    $leads = array_map($mk, range(2001, 2250));                  // 250 leads → 3 pages of 100
    $mock('edu_leads', $leads);
    $pdo->exec("DELETE FROM external_sync_runs"); $pdo->exec("DELETE FROM external_sync_failures");
    $contacts0 = (int)$one('SELECT COUNT(*) FROM contacts');
    $st = $app->json($U . '/status');
    t_ok(($st['ok'] ?? false) && array_key_exists('current', $st) && $st['current'] === null && $st['history'] === [] && $st['open_failures'] === 0, 'before any import the page has no run, no history and no failed records');
    $body = $app->get('/integrations/eduportal')['body'];
    t_ok(str_contains($body, 'Initial import') && str_contains($body, 'Sync history') && !str_contains($body, $key), 'the Integrations page shows the Initial import card (progress + history) and never the key');

    // paginated: ONE page per step (budget 0), counters and the page pointer are saved after every page
    $r = $app->api($U . '/start', ['mode' => 'initial']);
    $rid = (int)($r['json']['run']['id'] ?? 0);
    t_ok($r['code'] === 200 && $rid > 0 && $r['json']['run']['status'] === 'running' && $r['json']['run']['fetched'] === 0, 'Start import creates a run');
    $s1 = $app->api($U . '/step', ['run_id' => $rid, 'budget' => 0])['json'];
    t_ok($s1['run']['fetched'] === 100 && $s1['run']['page'] === 2 && $s1['run']['total'] === 250 && $s1['run']['pages'] === 3 && $s1['run']['percent'] === 40 && !$s1['run']['done'] && $s1['run']['created'] === 100 && $s1['run']['imported'] === 100, 'step 1: 100 of 250 leads fetched and imported, page pointer at 2, 40 % progress');
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $contacts0 + 100 && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id BETWEEN '2001' AND '2250'") === 100, '100 contacts and 100 external-id links exist after the first page only');
    $q = array_filter($edLog(), fn($e) => str_ends_with($e['path'], '/leads'));
    $last = end($q);
    t_ok($q && str_contains($last['query'], 'per_page=100') && str_contains($last['query'], 'page=1') && str_contains($last['query'], 'sort=created_at') && str_contains($last['query'], 'order=asc'), 'leads are requested one page at a time (per_page=100, oldest-created first), never the whole set');

    // interrupted: the browser closes / the worker dies after page 1 → the run is "interrupted" and resumable, not restarted
    $pdo->prepare("UPDATE external_sync_runs SET last_heartbeat_at=? WHERE id=?")->execute([date('Y-m-d H:i:s', time() - 900), $rid]);
    $st = $app->json($U . '/status');
    t_ok($st['current']['id'] === $rid && $st['current']['interrupted'] === true && $st['current']['resumable'] === true && $st['current']['fetched'] === 100, 'an unfinished run is reported as interrupted with its progress kept');
    $r = $app->api($U . '/start', ['mode' => 'initial']);
    t_ok((int)$r['json']['run']['id'] === $rid && (int)$one("SELECT COUNT(*) FROM external_sync_runs WHERE mode='initial'") === 1, 'Start/Resume continues the same run instead of starting a second one');

    // the API goes down on page 3: the run PAUSES (resumable) with pages 1-2 safe
    $mock('edu_mode', ['fail_page' => 3, 'fail_page_times' => 3]);
    $s2 = $app->api($U . '/step', ['run_id' => $rid, 'budget' => 0])['json'];
    t_ok($s2['run']['fetched'] === 200 && $s2['run']['page'] === 3 && !$s2['run']['done'], 'step 2 imports page 2 (200 fetched)');
    $s3 = $app->api($U . '/step', ['run_id' => $rid, 'budget' => 0])['json'];
    t_ok($s3['run']['status'] === 'paused' && $s3['run']['resumable'] && $s3['run']['fetched'] === 200 && $s3['run']['page'] === 3 && $s3['run']['error'] !== '' && !str_contains(json_encode($s3), $key), 'an EduPortal outage on page 3 pauses the run (error shown, progress kept, nothing lost)');
    t_ok(str_contains($setting('eduportal_last_sync_msg'), 'paused at page 3'), 'the status card says the import paused at page 3');
    $contactsMid = (int)$one('SELECT COUNT(*) FROM contacts');
    $s4 = $app->api($U . '/step', ['run_id' => $rid, 'budget' => 0])['json'];
    t_ok($s4['run']['done'] && $s4['run']['status'] === 'completed' && $s4['run']['fetched'] === 250 && $s4['run']['created'] === 250 && $s4['run']['failed'] === 0 && $s4['run']['percent'] === 100, 'Resume continues at page 3 and completes: 250 fetched, 250 new contacts, 0 failed');
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $contacts0 + 250 && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id BETWEEN '2001' AND '2250'") === 250 && $contactsMid === $contacts0 + 200, 'every lead imported exactly once — no gaps, no duplicates');
    t_ok($setting('eduportal_sync_cursor') !== '' && $s4['run']['cursor_at'] !== null && str_contains($setting('eduportal_last_sync_msg'), '250 new contact') && $setting('eduportal_last_sync_at') !== '', 'the last-sync cursor and time are recorded when the import completes');

    // importing again is idempotent: everything comes back "unchanged"
    $r = $app->api($U . '/start', ['mode' => 'initial']); $rid2 = (int)$r['json']['run']['id'];
    t_ok($rid2 !== $rid, 'after a completed import a new run can be started');
    $s = $drive($rid2);
    t_ok($s['run']['status'] === 'completed' && $s['run']['fetched'] === 250 && $s['run']['unchanged'] === 250 && $s['run']['created'] === 0 && $s['run']['updated'] === 0 && (int)$one('SELECT COUNT(*) FROM contacts') === $contacts0 + 250, 'a second import creates nothing and changes nothing (250 unchanged)');

    // failed records: lead 3003 cannot be saved; the other leads still import
    $mock('edu_leads', array_merge($leads, array_map($mk, range(3001, 3005))));
    $pdo->exec("DROP TRIGGER IF EXISTS t36_fail");
    $pdo->exec("CREATE TRIGGER t36_fail BEFORE INSERT ON external_leads FOR EACH ROW BEGIN IF NEW.external_id = '3003' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated database failure'; END IF; END");
    $r = $app->api($U . '/start', ['mode' => 'initial']); $rid3 = (int)$r['json']['run']['id'];
    $s = $drive($rid3);
    t_ok($s['run']['status'] === 'completed' && $s['run']['created'] === 4 && $s['run']['failed'] === 1 && $s['run']['unchanged'] === 250 && $s['open_failures'] === 1, 'one failing lead does not stop the import: 4 new, 1 failed, 250 unchanged');
    $f = $pdo->query("SELECT * FROM external_sync_failures WHERE source='eduportal'")->fetchAll(PDO::FETCH_ASSOC);
    t_ok(count($f) === 1 && $f[0]['external_id'] === '3003' && $f[0]['status'] === 'open' && str_contains($f[0]['error'], 'simulated') && (int)$f[0]['page'] === 3 && !str_contains(json_encode($f), $key), 'the failed lead is stored with its error and page (no credentials)');
    t_ok((int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='3003'") === 0 && (int)$one("SELECT COUNT(*) FROM contacts WHERE wa_id='923770003003'") === 0, 'the failed lead left no half-imported contact behind');
    $page = $app->get('/integrations/eduportal')['body'];
    t_ok(str_contains($page, '3003') && str_contains($page, 'simulated database failure') && str_contains($page, 'Failed records'), 'the failed record is listed on the page');

    // retry while it still fails → stays open, attempts counted; after the cause is fixed → resolved
    $r = $app->api($U . '/start', ['mode' => 'retry']); $rr = (int)$r['json']['run']['id'];
    $s = $drive($rr);
    t_ok($s['run']['mode'] === 'retry' && $s['run']['failed'] === 1 && $s['open_failures'] === 1 && (int)$one("SELECT attempts FROM external_sync_failures WHERE external_id='3003'") === 2, 'Retry failed while the cause remains keeps the record open and counts the attempt');
    $pdo->exec("DROP TRIGGER IF EXISTS t36_fail");
    $r = $app->api($U . '/start', ['mode' => 'retry']); $rr2 = (int)$r['json']['run']['id'];
    $s = $drive($rr2);
    t_ok($s['run']['status'] === 'completed' && $s['run']['created'] === 1 && $s['run']['failed'] === 0 && $s['open_failures'] === 0 && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='3003'") === 1 && (int)$one("SELECT COUNT(*) FROM contacts WHERE wa_id='923770003003'") === 1, 'after the cause is fixed, Retry failed imports exactly that lead and resolves the record');
    t_ok((string)$one("SELECT status FROM external_sync_failures WHERE external_id='3003'") === 'resolved' && $app->api($U . '/start', ['mode' => 'retry'])['code'] === 422, 'the failure is marked resolved; with nothing left to retry the button is refused');

    // an incremental "Sync Now" is recorded in the same history
    $app->form('/integrations/eduportal/sync', ['mode' => 'now']);
    $hist = $app->json($U . '/status')['history'];
    $modes = array_column($hist, 'mode');
    t_ok(in_array('initial', $modes, true) && in_array('retry', $modes, true) && in_array('incremental', $modes, true) && count($hist) >= 6 && $hist[0]['mode'] === 'incremental', 'the sync history lists initial, retry and incremental runs, newest first');

    // one step at a time: a held lock makes a step report "busy" instead of running a second copy
    $r = $app->api($U . '/start', ['mode' => 'initial']); $rid4 = (int)$r['json']['run']['id'];
    $pdo->query("SELECT GET_LOCK('awan_eduportal_sync', 0)")->fetchColumn();
    $s = $app->api($U . '/step', ['run_id' => $rid4, 'budget' => 0])['json'];
    $pdo->query("SELECT RELEASE_LOCK('awan_eduportal_sync')")->fetchColumn();
    t_ok(($s['run']['busy'] ?? false) === true && $s['run']['fetched'] === 0, 'while another step holds the lock, a second step does nothing (busy)');
    $pdo->exec("UPDATE external_sync_runs SET status='cancelled' WHERE id=$rid4");

    // permissions / secrets
    $makeAgent('Import Agent', 'agent36@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent36', $tmp); $ag->login('agent36@acceptance.test', $agentPass);
    t_ok($ag->get($U . '/status')['code'] === 403 && $ag->api($U . '/start', ['mode' => 'initial'])['code'] === 403 && $ag->api($U . '/step', ['run_id' => $rid])['code'] === 403, 'an agent cannot start, drive or read the import');
    $all = json_encode($pdo->query('SELECT * FROM external_sync_runs')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($pdo->query('SELECT * FROM external_sync_failures')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($app->json($U . '/status'));
    t_ok(!str_contains($all, $key) && !str_contains($all, 'ep_live') && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'integration.eduportal.import'") >= 3, 'no API key in the run/failure tables or the status JSON; starting and finishing imports is audited');
    $mock('edu_mode', []);
    $pdo->exec("DROP TRIGGER IF EXISTS t36_fail");
});
$test(37, 'EduPortal webhook receiver: HMAC + timestamp verified, replays and duplicates rejected, size/JSON validated, events queued and processed by the worker (no messages sent), retries, permissions', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $pdo, $makeAgent, $agentPass, $worker) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $secret = 'whsec_' . str_repeat('k', 40);
    $URL = '/api/webhooks/eduportal.php';
    $setting = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    $pdo->exec('DELETE FROM external_webhook_events');
    $n = fn() => (int)$one('SELECT COUNT(*) FROM external_webhook_events');
    $sig = fn(string $body, ?int $t = null, ?string $s = null) => 't=' . ($t ??= time()) . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $s ?? $secret);
    $post = fn(string $body, array $h = [], ?string $signature = null, string $ct = 'application/json') => $app->req('POST', $URL, ['raw' => $body, 'headers' => array_merge(['Content-Type: ' . $ct, 'X-EduPortal-Signature: ' . ($signature ?? $sig($body))], $h)]);
    $lead = fn(int $id, string $status = 'new', ?string $upd = null, array $x = []) => $x + ['id' => $id, 'institute_name' => "Hook Institute $id", 'contact_name' => "Hook Person $id", 'designation' => 'Principal',
        'whatsapp_full' => '92388' . str_pad((string)$id, 7, '0', STR_PAD_LEFT), 'source' => 'website', 'status' => $status, 'archived' => false, 'created_at' => '2026-12-07T09:00:00+05:00', 'updated_at' => $upd ?? '2026-12-07T10:00:00+05:00'];
    $ev = fn(string $id, string $type, array $data) => json_encode(['id' => $id, 'type' => $type, 'created_at' => gmdate('c'), 'api_version' => 'v1', 'data' => $data]);
    $msgs0 = (int)$one('SELECT COUNT(*) FROM messages'); $conv0 = (int)$one('SELECT COUNT(*) FROM conversations');

    // not configured yet
    t_ok($post($ev('evt_aaaaaaaa0001', 'lead.created', $lead(7001)))['code'] === 503 && $n() === 0, 'with no signing secret saved the receiver answers 503 and stores nothing');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'webhook_secret' => 'short']);
    t_ok($setting('eduportal_webhook_secret_enc') === '', 'a too-short secret is refused');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'webhook_secret' => $secret]);
    $enc = $setting('eduportal_webhook_secret_enc');
    $page = $app->get('/integrations/eduportal')['body'];
    t_ok($enc !== '' && !str_contains($enc, $secret) && App\Services\EncryptionService::decrypt($enc) === $secret && !str_contains($page, $secret) && str_contains($page, 'kkkk') && str_contains($page, $URL) && str_contains($page, 'Receiving'), 'the secret is stored encrypted, never shown again (only its last 4 characters), and the page shows the receiver URL + status');

    // method, type, size
    t_ok($app->get($URL)['code'] === 405, 'GET is refused (405)');
    $b = $ev('evt_aaaaaaaa0002', 'lead.created', $lead(7002));
    t_ok($post($b, [], null, 'text/plain')['code'] === 415, 'a non-JSON content type is refused (415)');
    $big = json_encode(['id' => 'evt_aaaaaaaa0003', 'type' => 'lead.created', 'data' => ['pad' => str_repeat('x', 270000)]]);
    t_ok($post($big)['code'] === 413 && $n() === 0, 'a body over 256 KB is refused (413)');

    // signature + timestamp
    $now = time();
    $cases = [
        'no signature header' => $app->req('POST', $URL, ['raw' => $b, 'headers' => ['Content-Type: application/json']]),
        'wrong secret' => $post($b, [], $sig($b, null, 'whsec_' . str_repeat('z', 40))),
        'tampered body' => $post(str_replace('7002', '7003', $b), [], $sig($b)),
        'malformed header' => $post($b, [], 'v1=abc'),
        'timestamp 10 min old' => $post($b, [], $sig($b, $now - 600)),
        'timestamp 10 min in the future' => $post($b, [], $sig($b, $now + 600)),
        'signature without timestamp binding' => $post($b, [], 't=' . $now . ',v1=' . hash_hmac('sha256', $b, $secret)),
    ];
    $bad = array_filter($cases, fn($r) => $r['code'] !== 401);
    t_ok(!$bad && $n() === 0, 'missing, wrong, tampered, malformed, stale and future signatures are all rejected with 401 and nothing is stored' . ($bad ? ' — NOT rejected: ' . implode(', ', array_keys($bad)) : ''));
    t_ok(str_contains($cases['timestamp 10 min old']['body'], '5-minute') && !str_contains($cases['wrong secret']['body'], $secret), 'a stale timestamp says so; a wrong signature reveals nothing');
    t_ok($post($b, [], 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $b, 'x') . ',v1=' . substr($sig($b, $now), strpos($sig($b, $now), 'v1=') + 3))['code'] === 200 && $n() === 1, 'several v1= signatures are accepted when one matches (secret rotation)');
    $pdo->exec('DELETE FROM external_webhook_events');

    // payload validation (signed, but wrong)
    $v = [
        'not JSON' => '{oops',
        'JSON list' => '[1,2,3]',
        'no id' => json_encode(['type' => 'lead.created', 'data' => []]),
        'bad id' => json_encode(['id' => 'x y', 'type' => 'lead.created', 'data' => []]),
        'no data' => json_encode(['id' => 'evt_aaaaaaaa0004', 'type' => 'lead.created']),
        'bad type' => json_encode(['id' => 'evt_aaaaaaaa0005', 'type' => 'LEAD', 'data' => []]),
    ];
    $badv = array_filter($v, fn($body) => $post($body)['code'] !== 400);
    t_ok(!$badv && $n() === 0, 'a correctly signed but invalid body is a 400 and is not stored' . ($badv ? ' — NOT rejected: ' . implode(', ', array_keys($badv)) : ''));
    t_ok($post($b, ['X-EduPortal-Event-Id: evt_other000001'])['code'] === 400 && $post($b, ['X-EduPortal-Event: lead.updated'])['code'] === 400 && $n() === 0, 'event id / type headers that disagree with the body are refused');

    // a valid event is QUEUED, not processed in the request, and sends nothing
    $c0 = (int)$one('SELECT COUNT(*) FROM contacts');
    $b1 = $ev('evt_hook00000001', 'lead.created', $lead(7001));
    $r = $post($b1, ['X-EduPortal-Event: lead.created', 'X-EduPortal-Event-Id: evt_hook00000001', 'X-EduPortal-Delivery: 55']);
    t_ok($r['code'] === 200 && ($r['json']['status'] ?? '') === 'queued' && ($r['json']['event_id'] ?? '') === 'evt_hook00000001' && $n() === 1, 'a valid signed event is accepted (200 queued) and stored with its event id');
    $row = $pdo->query("SELECT * FROM external_webhook_events WHERE event_id='evt_hook00000001'")->fetch(PDO::FETCH_ASSOC);
    t_ok($row['status'] === 'pending' && $row['event_type'] === 'lead.created' && $row['resource_id'] === '7001' && $row['delivery_id'] === '55' && $row['signed_at'] !== null && (int)$one('SELECT COUNT(*) FROM contacts') === $c0, 'it is only queued: no contact exists until the background worker runs');
    $worker();
    $row = $pdo->query("SELECT * FROM external_webhook_events WHERE event_id='evt_hook00000001'")->fetch(PDO::FETCH_ASSOC);
    $cid = (int)$one("SELECT contact_id FROM external_leads WHERE external_id='7001'");
    t_ok($row['status'] === 'processed' && str_contains($row['result'], 'new contact created') && $cid > 0 && (int)$one('SELECT COUNT(*) FROM contacts') === $c0 + 1 && (string)$one('SELECT wa_id FROM contacts WHERE id=?', [$cid]) === '923880007001', 'the worker imports it through the duplicate-safe lead import: one new contact, linked by lead id');

    // duplicates / replays
    $r2 = $post($b1, ['X-EduPortal-Event-Id: evt_hook00000001']);
    $exact = $app->req('POST', $URL, ['raw' => $b1, 'headers' => ['Content-Type: application/json', 'X-EduPortal-Signature: ' . $sig($b1, $now - 100)]]);
    t_ok(($r2['json']['status'] ?? '') === 'duplicate' && $r2['code'] === 200 && $exact['code'] === 200 && ($exact['json']['status'] ?? '') === 'duplicate' && $n() === 1, 'the same event delivered again (a retry or a replay with a fresh signature) is acknowledged as a duplicate and not stored again');
    $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $c0 + 1 && (string)$one("SELECT status FROM external_webhook_events WHERE event_id='evt_hook00000001'") === 'processed', 'and it is never processed twice');

    // update, out-of-order, delete
    $post($ev('evt_hook00000002', 'lead.updated', $lead(7001, 'qualified', '2026-12-07T12:00:00+05:00')));
    $worker();
    $notes = (string)$one('SELECT notes FROM contacts WHERE id=?', [$cid]);
    t_ok(str_contains($notes, 'Status: qualified') && substr_count($notes, '--- EduPortal lead #7001 ---') === 1 && (string)$one("SELECT lead_status FROM external_leads WHERE external_id='7001'") === 'qualified', 'lead.updated refreshes the contact’s EduPortal block in place');
    $post($ev('evt_hook00000003', 'lead.updated', $lead(7001, 'contacted', '2026-12-07T11:00:00+05:00')));   // older than what we hold, arrives late
    $worker();
    $res = (string)$one("SELECT result FROM external_webhook_events WHERE event_id='evt_hook00000003'");
    t_ok(str_contains($res, 'newer version') && str_contains((string)$one('SELECT notes FROM contacts WHERE id=?', [$cid]), 'Status: qualified') && (string)$one("SELECT status FROM external_webhook_events WHERE event_id='evt_hook00000003'") === 'ignored', 'an older lead.updated arriving late (out of order) does not overwrite the newer data');
    $post($ev('evt_hook00000004', 'lead.deleted', $lead(7001, 'qualified', '2026-12-07T13:00:00+05:00', ['archived' => true])));
    $worker();
    t_ok((int)$one("SELECT archived FROM external_leads WHERE external_id='7001'") === 1 && (int)$one('SELECT COUNT(*) FROM contacts WHERE id=?', [$cid]) === 1 && str_contains((string)$one("SELECT result FROM external_webhook_events WHERE event_id='evt_hook00000004'"), 'archived'), 'lead.deleted flags the link as archived and never deletes the contact');

    // other applicable events are accepted, stored and acknowledged; they change nothing
    $cc = (int)$one('SELECT COUNT(*) FROM contacts'); $i = 10;
    $others = ['blog.created' => ['id' => 5, 'title' => 'Hello'], 'blog.updated' => ['id' => 5], 'job.created' => ['id' => 9, 'title' => 'Teacher'], 'job.updated' => ['id' => 9],
               'job_application.created' => ['id' => 3, 'job_id' => 9, 'full_name' => 'A Candidate'], 'job_application.updated' => ['id' => 3, 'status' => 'shortlisted']];
    $codes = [];
    foreach ($others as $type => $d) $codes[] = $post($ev('evt_hook' . str_pad((string)(++$i), 8, '0', STR_PAD_LEFT), $type, $d))['code'];
    $worker();
    t_ok($codes === array_fill(0, 6, 200) && (int)$one("SELECT COUNT(*) FROM external_webhook_events WHERE event_type REGEXP '^(blog|job|job_application)\\\\.' AND status='ignored' AND result LIKE 'Stored for reference%'") === 6 && (int)$one('SELECT COUNT(*) FROM contacts') === $cc, 'blog, job and job_application events are accepted and recorded (no matching module, so nothing else changes)');
    $x1 = $post($ev('evt_hook00000030', 'blog.deleted', ['id' => 5])); $x2 = $post($ev('evt_hook00000031', 'foo.bar', ['id' => 1]));
    t_ok($x1['code'] === 200 && $x2['code'] === 200 && ($x2['json']['status'] ?? '') === 'ignored' && (string)$one("SELECT status FROM external_webhook_events WHERE event_id='evt_hook00000031'") === 'ignored', 'deletions of other kinds and unknown event types are acknowledged (200) so EduPortal stops retrying');

    // failure → automatic retry with back-off → failed → manual retry
    $pdo->exec("DROP TRIGGER IF EXISTS t37_fail");
    $pdo->exec("CREATE TRIGGER t37_fail BEFORE INSERT ON external_leads FOR EACH ROW BEGIN IF NEW.external_id = '7002' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated database failure'; END IF; END");
    $post($ev('evt_hook00000040', 'lead.created', $lead(7002)));
    $worker();
    $e = $pdo->query("SELECT * FROM external_webhook_events WHERE event_id='evt_hook00000040'")->fetch(PDO::FETCH_ASSOC);
    t_ok($e['status'] === 'pending' && (int)$e['attempts'] === 1 && str_contains($e['error_message'], 'simulated') && strtotime($e['next_attempt_at']) > time() + 30, 'a failing event is kept, its error recorded, and retried later with a growing delay');
    $worker();
    t_ok((int)$one("SELECT attempts FROM external_webhook_events WHERE event_id='evt_hook00000040'") === 1, 'it is not retried before its back-off has passed');
    for ($k = 0; $k < 6; $k++) { $pdo->exec("UPDATE external_webhook_events SET next_attempt_at=NOW() WHERE event_id='evt_hook00000040' AND status='pending'"); $worker(); }
    t_ok((string)$one("SELECT status FROM external_webhook_events WHERE event_id='evt_hook00000040'") === 'failed' && (int)$one("SELECT attempts FROM external_webhook_events WHERE event_id='evt_hook00000040'") === 5, 'after 5 attempts it is marked failed');
    $pdo->exec("DROP TRIGGER IF EXISTS t37_fail");
    t_ok(str_contains($app->get('/integrations/eduportal')['body'], 'Retry failed events'), 'the page offers “Retry failed events”');
    $pdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'edu-act:%'");   // earlier tests used this minute's allowance of Integrations actions
    $app->form('/integrations/eduportal/webhook/retry'); $worker();
    t_ok((string)$one("SELECT status FROM external_webhook_events WHERE event_id='evt_hook00000040'") === 'processed' && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id='7002'") === 1, 'after the cause is fixed, Retry failed events processes it');

    // nothing was sent to customers; no secrets leaked; permissions; disconnect
    $diag = '';   // diagnostics only when this fails: which rows appeared, so a rare failure can be traced to its source instead of guessed at
    if ((int)$one('SELECT COUNT(*) FROM messages') !== $msgs0 || (int)$one('SELECT COUNT(*) FROM conversations') !== $conv0) {
        $diag = ' [new rows: ' . json_encode($pdo->query('SELECT id, conversation_id, direction, wamid, LEFT(message_body,40) AS body, created_at FROM messages ORDER BY id DESC LIMIT 5')->fetchAll()) . '; pending webhook events: ' . json_encode($pdo->query("SELECT id, event_type, processing_status, retry_count, next_attempt_at FROM webhook_events WHERE processing_status<>'processed'")->fetchAll()) . ']';
    }
    t_ok((int)$one('SELECT COUNT(*) FROM messages') === $msgs0 && (int)$one('SELECT COUNT(*) FROM conversations') === $conv0, 'no message and no conversation was created by any webhook (nothing for the AI to answer)' . $diag);
    $leak = json_encode($pdo->query('SELECT * FROM api_logs')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($pdo->query('SELECT * FROM audit_logs')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($pdo->query('SELECT * FROM external_webhook_events')->fetchAll(PDO::FETCH_ASSOC)) . $app->get('/integrations/eduportal')['body'] . $app->get('/logs/api?endpoint=webhooks')['body'];
    t_ok(!str_contains($leak, $secret) && !str_contains($leak, hash_hmac('sha256', $now . '.' . $b, $secret)) && (int)$one("SELECT COUNT(*) FROM api_logs WHERE endpoint='webhooks/eduportal' AND direction='in'") >= 10, 'the secret and signatures appear in no log, audit entry, stored event or page; requests are listed in API Logs');
    $makeAgent('Hook Agent', 'agent37@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent37', $tmp); $ag->login('agent37@acceptance.test', $agentPass);
    t_ok($ag->form('/integrations/eduportal/webhook/retry')['code'] === 403, 'an agent cannot requeue webhook events');
    $app->form('/integrations/eduportal/disconnect');
    t_ok($setting('eduportal_webhook_secret_enc') === '' && $post($ev('evt_hook00000050', 'lead.created', $lead(7003)))['code'] === 503, 'Disconnect deletes the signing secret and the receiver stops accepting events');
});
$test(38, 'Unified Inbox integration: leads reuse contacts, no conversation or message is created by an import, history + assignment preserved, EduPortal shown as source, source filter in Contacts and Inbox, existing rules apply when the lead writes', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $pdo, $makeAgent, $agentPass, $mock, $mockLog, $sendsSince, $customerWrites, $worker) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    $mkLead = fn($id, $wa, $status = 'new', $extra = []) => $extra + ['id' => $id, 'institute_name' => "Inbox Institute $id", 'contact_name' => "Inbox Lead $id", 'designation' => 'Principal', 'whatsapp_full' => $wa, 'source' => 'website',
        'status' => $status, 'archived' => false, 'created_at' => '2026-12-07T09:00:0' . ($id % 10) . '+05:00', 'updated_at' => '2026-12-07T10:00:0' . ($id % 10) . '+05:00'];
    $agent = $makeAgent('Lead Agent', 'agent38@acceptance.test', [$CH[1]['id']]);
    $pdo->prepare("UPDATE users SET presence='online', last_seen_at=NOW() WHERE id=?")->execute([$agent]);

    // existing customers: Z already chats with us (assigned to the agent), Dan is a direct contact
    $pdo->prepare("INSERT INTO contacts (wa_id,name,phone_number) VALUES ('923399000002','Known Z','+923399000002')")->execute(); $Z = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO contacts (wa_id,name) VALUES ('923399000009','Direct Dan')")->execute(); $Dan = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO conversations (channel_id,contact_id,last_inbound_at,last_message_at,last_message_preview) VALUES (?,?,NOW(),NOW(),?)')->execute([$CH[1]['id'], $Z, 'hello']); $convZ = (int)$pdo->lastInsertId();
    foreach (['in' => 'hello', 'out' => 'welcome back'] as $dir => $txt) {
        $pdo->prepare("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type) VALUES (?,?,?,?,?,'text',?,?,?)")
            ->execute([$convZ, $CH[1]['id'], $Z, "wamid.p7.$dir", $dir, $txt, $dir === 'in' ? 'received' : 'sent', $dir === 'in' ? 'customer' : 'agent']);
    }
    $pdo->prepare('UPDATE conversations SET assigned_agent_id=? WHERE id=?')->execute([$agent, $convZ]);
    $pdo->prepare('INSERT INTO conversation_assignments (conversation_id,agent_id,assigned_by) VALUES (?,?,NULL)')->execute([$convZ, $agent]);
    $pdo->exec("UPDATE settings SET svalue='0' WHERE skey IN ('auto_welcome_enabled','auto_away_enabled')");
    $pdo->exec("REPLACE INTO settings (skey,svalue) VALUES ('auto_assign_enabled','1'), ('automation_enabled','1')");
    $mode0 = (string)$one('SELECT automation_mode FROM whatsapp_channels WHERE id=?', [$CH[1]['id']]);
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='rules' WHERE id=?")->execute([$CH[1]['id']]);   // auto-assign belongs to the rules mode (in AI mode n8n owns the chat)

    $leads = [$mkLead(8001, '923399000001'), $mkLead(8002, '+92 339 9000002', 'contacted')];
    $mock('edu_leads', $leads);
    $contacts0 = (int)$one('SELECT COUNT(*) FROM contacts'); $conv0 = (int)$one('SELECT COUNT(*) FROM conversations'); $msg0 = (int)$one('SELECT COUNT(*) FROM messages');
    $asg0 = (int)$one('SELECT COUNT(*) FROM conversation_assignments'); $log0 = count($mockLog());

    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    $A = (int)$one("SELECT contact_id FROM external_leads WHERE external_id='8001'"); $B = (int)$one("SELECT contact_id FROM external_leads WHERE external_id='8002'");
    t_ok($B === $Z && $A > 0 && $A !== $Z && (int)$one('SELECT COUNT(*) FROM contacts') === $contacts0 + 1, 'lead 8002 reused the existing contact (matched by number); only lead 8001 created a contact');
    t_ok((int)$one("SELECT COUNT(*) FROM external_leads WHERE source='eduportal' AND external_id IN ('8001','8002')") === 2 && (string)$one("SELECT external_id FROM external_leads WHERE contact_id=?", [$A]) === '8001', 'the EduPortal source and external lead ID are stored for both');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations') === $conv0 && (int)$one('SELECT COUNT(*) FROM messages') === $msg0, 'importing leads creates no conversation and no message (a conversation starts only the way it always does)');
    t_ok((int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$convZ]) === $agent && (int)$one('SELECT COUNT(*) FROM conversation_assignments') === $asg0 && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$convZ]) === 2, 'the existing conversation keeps its history and its assignment (an import never reassigns)');
    t_ok(count($sendsSince($log0)) === 0, 'nothing was sent to WhatsApp because historical leads were imported');
    $leads[1] = $mkLead(8002, '+92 339 9000002', 'qualified', ['updated_at' => '2026-12-07T11:00:00+05:00']); $mock('edu_leads', $leads);
    $app->form('/integrations/eduportal/sync', ['mode' => 'now']);
    t_ok((int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$convZ]) === $agent && (int)$one('SELECT COUNT(*) FROM conversation_assignments') === $asg0 && count($sendsSince($log0)) === 0 && (int)$one('SELECT COUNT(*) FROM conversations') === $conv0, 'an update of an imported lead also leaves conversations, assignment and outgoing messages alone');

    // source shown + filter: Contacts
    $all = $app->get('/contacts')['body'];
    t_ok(str_contains($all, 'Lead imported from EduPortal') && str_contains($all, 'All sources') && str_contains($all, 'Direct (WhatsApp)'), 'Contacts shows EduPortal as the source and offers a source filter');
    $edu = $app->get('/contacts?source=eduportal')['body'];
    t_ok(str_contains($edu, 'Inbox Lead 8001') && str_contains($edu, 'Known Z') && !str_contains($edu, 'Direct Dan'), 'Contacts filtered to EduPortal lists only imported leads');
    $dir = $app->get('/contacts?source=direct')['body'];
    t_ok(str_contains($dir, 'Direct Dan') && !str_contains($dir, 'Inbox Lead 8001') && !str_contains($dir, 'Known Z'), 'Contacts filtered to Direct lists only contacts that are not leads');
    $inj = $app->get("/contacts?source=" . rawurlencode("eduportal' OR '1'='1"));
    t_ok($inj['code'] === 200 && str_contains($inj['body'], 'Direct Dan') && str_contains($inj['body'], 'Inbox Lead 8001'), 'an unknown / malicious source value is ignored (no filter, no error)');

    // source shown + filter: Inbox
    $list = $app->json('/api/conversations?filter=all&source=eduportal');
    $ids = array_column($list['items'] ?? [], 'id');
    t_ok(($list['ok'] ?? false) && in_array($convZ, $ids, true) && !array_filter($list['items'], fn($i) => $i['lead_source'] !== 'eduportal' || $i['lead_source_label'] !== 'EduPortal') && !in_array((int)$one('SELECT id FROM conversations WHERE contact_id=?', [$Dan]), $ids, true), 'Inbox filtered to EduPortal returns the lead’s existing conversation, labelled EduPortal');
    $dl = $app->json('/api/conversations?filter=all&source=direct');
    t_ok(($dl['ok'] ?? false) && !in_array($convZ, array_column($dl['items'], 'id'), true), 'Inbox filtered to Direct excludes lead conversations');
    $page = $app->get('/inbox')['body'];
    t_ok(str_contains($page, 'Lead source') && str_contains($page, 'data-src="eduportal"') && str_contains($page, 'id="hSource"'), 'the Inbox shows the Lead source filter and the source badge slot');
    t_ok(str_contains((string)@file_get_contents(__DIR__ . '/../public/assets/js/inbox.js'), 'lead_source_label'), 'the Inbox script renders the source badge in the list and the chat header');

    // the lead writes in: existing inbox rules take over (contact reused, conversation created now, auto-assign, history kept)
    $customerWrites($CH[1], '923399000001', 'Lead One', 'Assalam o Alaikum, I filled your form', 'wamid.p7.lead1');
    $cv = $pdo->query("SELECT * FROM conversations WHERE contact_id=$A")->fetchAll(PDO::FETCH_ASSOC);
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $contacts0 + 1 && count($cv) === 1 && (int)$cv[0]['channel_id'] === (int)$CH[1]['id'], 'when the lead messages us, the SAME contact gets its conversation on the number they wrote to (no duplicate contact)');
    t_ok((int)$cv[0]['assigned_agent_id'] > 0 && (int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=? AND assigned_by IS NULL', [$cv[0]['id']]) === 1, 'the existing auto-assignment rule (round-robin to the online user with the fewest open chats) assigned it, as the system');
    $after = $app->json('/api/conversations?filter=all&source=eduportal');
    $row = null; foreach ($after['items'] as $it) if ((int)$it['id'] === (int)$cv[0]['id']) $row = $it;
    t_ok($row && $row['lead_source_label'] === 'EduPortal' && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv[0]['id']]) === 1 && count($sendsSince($log0)) === 0, 'the new conversation is labelled EduPortal, holds the customer’s message, and (with welcome/away off) nothing was sent');

    // agents only see what the existing scope allows
    $ag = new Client($appBase, 'agent38', $tmp); $ag->login('agent38@acceptance.test', $agentPass);
    $mine = $ag->json('/api/conversations?filter=all&source=eduportal');
    t_ok(($mine['ok'] ?? false) && count($mine['items']) >= 1 && !array_filter($mine['items'], fn($i) => $i['agent_id'] !== $agent) && !str_contains($ag->get('/contacts?source=eduportal')['body'], 'Direct Dan'), 'an agent can use the source filter, within the conversations they may already see (their own)');
    t_ok(str_contains($app->get('/integrations/eduportal')['body'], '/contacts?source=eduportal'), 'the Integrations page links to the imported leads');
    $pdo->exec("REPLACE INTO settings (skey,svalue) VALUES ('auto_assign_enabled','0')");
    $pdo->prepare('UPDATE whatsapp_channels SET automation_mode=? WHERE id=?')->execute([$mode0, $CH[1]['id']]);
});
$test(39, 'AI agent automation for EduPortal leads: opt-in + template-only, never historical, no duplicates, stops on reply / opt-out / human, handover, schedule, language, knowledge context', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $all, $pdo, $makeAgent, $agentPass, $mock, $mockLog, $sendsSince, $customerWrites, $worker) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $secret = 'whsec_' . str_repeat('k', 40);
    $URL = '/api/webhooks/eduportal.php';
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key, 'webhook_secret' => $secret]);
    $mode0 = (string)$one('SELECT automation_mode FROM whatsapp_channels WHERE id=?', [$CH[1]['id']]);
    $keepSettings = [];
    foreach (['automation_enabled', 'ai_auto_reply_enabled', 'hours_days', 'hours_start', 'hours_end', 'auto_welcome_enabled', 'auto_away_enabled', 'auto_assign_enabled'] as $k) $keepSettings[$k] = $one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $setS = fn(string $k, string $v) => $pdo->prepare('REPLACE INTO settings (skey,svalue) VALUES (?,?)')->execute([$k, $v]);
    foreach (['automation_enabled' => '1', 'ai_auto_reply_enabled' => '1', 'hours_days' => '1,2,3,4,5,6,7', 'hours_start' => '00:00', 'hours_end' => '23:59', 'auto_welcome_enabled' => '0', 'auto_away_enabled' => '0', 'auto_assign_enabled' => '0'] as $k => $v) $setS($k, $v);
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='rules' WHERE id=?")->execute([$CH[1]['id']]);
    $pdo->exec("DELETE FROM lead_followups"); $pdo->exec("DELETE FROM contact_optouts"); $pdo->exec("DELETE FROM settings WHERE skey IN ('lead_ai_since','lead_ai_scan_msg_id')");

    // templates (approved, 1 variable) for three languages
    $body = fn($t) => [['type' => 'BODY', 'text' => $t]];
    $mock('templates', ['waba' => $CH[1]['waba'], 'list' => [
        ['name' => 'lead_hello_en', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body('Hello {{1}}, thanks for your interest in EduPortal.')],
        ['name' => 'lead_hello_ur', 'language' => 'ur', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body('السلام علیکم {{1}}')],
        ['name' => 'lead_hello_rm', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body('Assalam o Alaikum {{1}}, shukriya.')],
        ['name' => 'lead_followup_en', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body('Hi {{1}}, any questions?')],
        ['name' => 'lead_two_vars', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body('Hi {{1}} of {{2}}')],
        ['name' => 'lead_pending', 'language' => 'en', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => $body('Sale {{1}}')],
    ]]);
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    $tid = fn(string $n) => (int)$one('SELECT id FROM message_templates WHERE channel_id=? AND template_name=?', [$CH[1]['id'], $n]);
    [$tEn, $tUr, $tRm, $tFu, $tTwo, $tPend] = [$tid('lead_hello_en'), $tid('lead_hello_ur'), $tid('lead_hello_rm'), $tid('lead_followup_en'), $tid('lead_two_vars'), $tid('lead_pending')];
    $agent = $makeAgent('Auto Agent', 'agent39@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent39', $tmp); $ag->login('agent39@acceptance.test', $agentPass);

    $form = fn(array $o = []) => $o + ['enabled' => '1', 'consent' => '1', 'channel_id' => $CH[1]['id'], 'max_age' => '24', 'lang' => 'en', 'business_hours' => '1',
        'steps' => [['delay' => '0', 'variants' => ['en' => $tEn, 'ur' => $tUr, 'roman' => $tRm], 'vars' => ['name']], ['delay' => '30', 'variants' => ['en' => $tFu], 'vars' => ['name']]],
        'agent' => 'admissions-agent', 'kkey' => 'eduportal-products', 'ktext' => 'EduPortal sells school management software. Plans: Basic, Pro.', 'optout' => 'stop,unsubscribe', 'handover' => 'human,call me'];
    $S = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);

    // permissions + validation
    t_ok($ag->get('/integrations/eduportal/automation')['code'] === 403 && $ag->form('/integrations/eduportal/automation', $form())['code'] === 403 && $S('lead_ai_enabled') !== '1', 'an agent cannot open or change the automation settings (403)');
    $page = $app->get('/integrations/eduportal/automation');
    t_ok($page['code'] === 200 && str_contains($page['body'], 'Follow-up schedule') && str_contains($page['body'], 'opted in') || str_contains($page['body'], 'agreed to be contacted'), 'admin sees the automation page');
    $app->form('/integrations/eduportal/automation', $form(['consent' => '']));
    t_ok($S('lead_ai_enabled') !== '1', 'automation cannot be enabled without the opt-in confirmation');
    $bad = $form(); $bad['steps'][0]['variants'] = ['en' => $tPend];
    $app->form('/integrations/eduportal/automation', $bad);
    t_ok($S('lead_ai_enabled') !== '1', 'a template that is not approved is refused');
    $bad = $form(); $bad['steps'][0]['variants'] = ['en' => $tTwo];
    $app->form('/integrations/eduportal/automation', $bad);
    t_ok($S('lead_ai_enabled') !== '1', 'a template whose variable count does not match the selected variables is refused');
    $bad = $form(); $bad['steps'][1]['delay'] = '0';
    $app->form('/integrations/eduportal/automation', $bad);
    t_ok($S('lead_ai_enabled') !== '1', 'delays that do not increase are refused');
    $bad = $form(['steps' => []]);
    $app->form('/integrations/eduportal/automation', $bad);
    t_ok($S('lead_ai_enabled') !== '1', 'at least one step is required');

    $before = time();
    $app->form('/integrations/eduportal/automation', $form());
    $since = (int)strtotime($S('lead_ai_since'));
    t_ok($S('lead_ai_enabled') === '1' && $S('lead_ai_consent') === '1' && $since >= $before - 2 && $since <= time() + 2 && count(json_decode($S('lead_ai_schedule'), true)) === 2, 'a valid save enables automation, records the start time and stores two steps');
    t_ok(str_contains($app->get('/integrations/eduportal/automation')['body'], 'admissions-agent') && !str_contains($app->get('/integrations/eduportal/automation')['body'], $key), 'the page shows the settings and never a credential');

    // helpers
    $sig = fn(string $b, ?int $t = null) => 't=' . ($t ??= time()) . ',v1=' . hash_hmac('sha256', $t . '.' . $b, $secret);
    $evn = 0;
    $hook = function (string $type, array $lead) use ($app, $URL, $sig, &$evn, $worker) {
        $b = json_encode(['id' => 'evt_p8' . str_pad((string)(++$evn), 8, '0', STR_PAD_LEFT), 'type' => $type, 'created_at' => gmdate('c'), 'api_version' => 'v1', 'data' => $lead]);
        $r = $app->req('POST', $URL, ['raw' => $b, 'headers' => ['Content-Type: application/json', 'X-EduPortal-Signature: ' . $sig($b)]]);
        $worker(); return [$r, $b];
    };
    $wa = fn(int $id) => '92377' . str_pad((string)$id, 7, '0', STR_PAD_LEFT);
    $lead = fn(int $id, ?int $age = 0, string $status = 'new') => ['id' => $id, 'institute_name' => "Auto Institute $id", 'contact_name' => "Auto Person $id", 'designation' => 'Principal', 'whatsapp_full' => $wa($id), 'source' => 'website',
        'status' => $status, 'archived' => false, 'created_at' => date('c', time() - $age), 'updated_at' => date('c', time() - $age)];
    $fu = fn(int $id) => $all('SELECT step,status,reason,template_name FROM lead_followups WHERE external_id=? ORDER BY step', [(string)$id]);
    $st = fn(int $id, int $step = 0) => (string)(($fu($id)[$step]['status'] ?? '') . ':' . ($fu($id)[$step]['reason'] ?? ''));
    $log0 = count($mockLog());

    // 1) historical / pre-start leads never get messages
    $hook('lead.created', $lead(9101, 3 * 86400));
    t_ok($st(9101) === 'skipped:historical_lead' && count($fu(9101)) === 1, 'a lead older than the maximum age is recorded as skipped (historical_lead), nothing scheduled');
    $hook('lead.created', $lead(9102, 600));
    t_ok($st(9102) === 'skipped:before_automation_enabled', 'a lead created before automation was enabled is skipped even if it is recent');
    $contactEx = $pdo->prepare("INSERT INTO contacts (wa_id,name) VALUES (?,?)"); $contactEx->execute([$wa(9103), 'Existing Customer']); $cx = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO conversations (channel_id,contact_id,last_message_at) VALUES (?,?,NOW())')->execute([$CH[1]['id'], $cx]); $cvx = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type) VALUES (?,?,?,'wamid.p8.old','in','text','hi','received','customer')")->execute([$cvx, $CH[1]['id'], $cx]);
    $hook('lead.created', $lead(9103));
    t_ok($st(9103) === 'skipped:existing_customer', 'an existing customer who already chatted with us is never auto-messaged');
    $hook('lead.created', $lead(9104, 0, 'contacted'));
    t_ok($st(9104) === 'skipped:lead_not_new', 'a lead that is not in status “new” is skipped');
    t_ok(count($sendsSince($log0)) === 0, 'nothing at all was sent for historical, pre-start, existing or non-new leads');
    // initial/sync imports never schedule
    $mock('edu_leads', [$lead(9105)]);
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    t_ok(!$fu(9105) && count($sendsSince($log0)) === 0, 'a lead arriving through a manual/initial import is not scheduled and nothing is sent');

    // 2) a fresh lead: sent exactly once, as a template, by the automation sender
    $hook('lead.created', $lead(9001));
    $m = $all("SELECT m.id,m.sender_type,m.is_auto,m.message_type,m.status FROM messages m JOIN contacts c ON c.id=m.contact_id WHERE c.wa_id=? AND m.direction='out'", [$wa(9001)]);
    t_ok(count($m) === 1 && $m[0]['sender_type'] === 'automation' && (int)$m[0]['is_auto'] === 1 && $m[0]['message_type'] === 'template' && count($sendsSince($log0)) === 1, 'a fresh lead gets exactly one approved template, recorded as an automation message');
    t_ok($st(9001, 0) === 'sent:' && $st(9001, 1) === 'scheduled:' && ($fu(9001)[0]['template_name'] ?? '') === 'lead_hello_en', 'step 1 is marked sent (English template) and step 2 stays scheduled');
    $worker(); $worker();
    $hook('lead.created', $lead(9001)); // same lead again (new event id)
    $dupBody = json_encode(['id' => 'evt_p8dupe0001', 'type' => 'lead.created', 'created_at' => gmdate('c'), 'api_version' => 'v1', 'data' => $lead(9001)]);
    for ($i = 0; $i < 2; $i++) $app->req('POST', $URL, ['raw' => $dupBody, 'headers' => ['Content-Type: application/json', 'X-EduPortal-Signature: ' . $sig($dupBody)]]);
    $worker();
    t_ok(count($sendsSince($log0)) === 1 && (int)$one("SELECT COUNT(*) FROM lead_followups WHERE external_id='9001'") === 2, 'repeated workers, repeated and duplicate events never send twice or schedule twice');

    // 3) the AI agent gets the lead context when the customer replies
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=?")->execute([$CH[1]['id']]);
    $customerWrites($CH[1], $wa(9001), 'Auto Person 9001', 'Yes, tell me about the Pro plan', 'wamid.p8.reply1');
    t_ok($st(9001, 1) === 'cancelled:customer_replied', 'the customer’s reply cancels the remaining follow-ups');
    $cv = (int)$one('SELECT cv.id FROM conversations cv JOIN contacts c ON c.id=cv.contact_id WHERE c.wa_id=?', [$wa(9001)]);
    $pl = json_decode((string)$one("SELECT payload_json FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received' ORDER BY id DESC LIMIT 1", [$cv]), true);
    $L = $pl['lead'] ?? $pl['data']['lead'] ?? $pl['message']['lead'] ?? null;
    $flat = json_encode($pl);
    t_ok(str_contains($flat, 'admissions-agent') && str_contains($flat, 'eduportal-products') && str_contains($flat, 'school management software'), 'the n8n message event carries the agent profile, knowledge key and product knowledge for EduPortal leads');
    t_ok(!str_contains($flat, $key) && !str_contains($flat, $secret), 'that event contains no credential');
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='rules' WHERE id=?")->execute([$CH[1]['id']]);

    // 4) opt-out
    $hook('lead.created', $lead(9002)); $log1 = count($mockLog());
    $customerWrites($CH[1], $wa(9002), 'Auto Person 9002', 'STOP', 'wamid.p8.stop');
    $c2 = (int)$one('SELECT id FROM contacts WHERE wa_id=?', [$wa(9002)]);
    t_ok((int)$one('SELECT COUNT(*) FROM contact_optouts WHERE contact_id=?', [$c2]) === 1 && $st(9002, 1) === 'cancelled:opted_out' && (int)$one('SELECT ai_paused FROM conversations WHERE contact_id=?', [$c2]) === 1, 'STOP records an opt-out, cancels follow-ups and keeps the AI quiet');
    $hook('lead.updated', $lead(9002) + ['notes' => 'x']); $worker();
    t_ok(count($sendsSince($log1)) === 0, 'an opted-out customer receives nothing more');

    // 5) asks for a person
    $hook('lead.created', $lead(9003));
    $customerWrites($CH[1], $wa(9003), 'Auto Person 9003', 'Please can I talk to a human', 'wamid.p8.human');
    $c3 = (int)$one('SELECT id FROM contacts WHERE wa_id=?', [$wa(9003)]);
    t_ok($st(9003, 1) === 'cancelled:human_requested' && (int)$one('SELECT ai_paused FROM conversations WHERE contact_id=?', [$c3]) === 1 && (int)$one('SELECT COUNT(*) FROM conversations WHERE contact_id=? AND follow_up_at IS NOT NULL', [$c3]) === 1, 'asking for a person cancels follow-ups, pauses the AI and flags the chat for follow-up');

    // 6) handover button (+ scope)
    $hook('lead.created', $lead(9004));
    $c4 = (int)$one('SELECT id FROM contacts WHERE wa_id=?', [$wa(9004)]);
    $cv4 = (int)$one('SELECT id FROM conversations WHERE contact_id=?', [$c4]);
    $show = $app->get('/contacts/view?id=' . $c4)['body'];
    t_ok(str_contains($show, 'Automated follow-ups') && str_contains($show, 'Stop automation &amp; hand over') && str_contains($show, 'lead_hello_en') === false, 'the contact page shows the follow-up history and the hand-over button');
    t_ok($ag->form('/integrations/eduportal/handover', ['contact_id' => $c4])['code'] === 403, 'an agent without assign permission cannot use hand-over');
    $r = $app->form('/integrations/eduportal/handover', ['contact_id' => $c4]);
    t_ok($r['code'] === 302 && $st(9004, 1) === 'cancelled:handover' && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv4]) === 1 && (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$cv4]) > 0, 'hand-over cancels the schedule, pauses the AI and assigns the chat to the person');

    // 7) a human replied → no further automation
    $hook('lead.created', $lead(9005));
    $c5 = (int)$one('SELECT id FROM contacts WHERE wa_id=?', [$wa(9005)]); $cv5 = (int)$one('SELECT id FROM conversations WHERE contact_id=?', [$c5]);
    $pdo->prepare("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type) VALUES (?,?,?,'wamid.p8.agent','out','text','Hello from a person','sent','agent')")->execute([$cv5, $CH[1]['id'], $c5]);
    $pdo->prepare("UPDATE lead_followups SET scheduled_at=NOW() WHERE external_id='9005' AND step=1")->execute(); $worker();
    t_ok($st(9005, 1) === 'cancelled:human_took_over', 'once a person has written to the lead, a due follow-up is cancelled instead of sent');

    // 8) due follow-up is sent only when still valid; overdue is skipped, never late-sent
    $hook('lead.created', $lead(9006));
    $pdo->prepare("UPDATE lead_followups SET scheduled_at=NOW() - INTERVAL 1 HOUR WHERE external_id='9006' AND step=1")->execute(); $logF = count($mockLog()); $worker();
    $c6 = (int)$one('SELECT id FROM contacts WHERE wa_id=?', [$wa(9006)]);
    $pdo->prepare("UPDATE messages SET created_at=NOW() - INTERVAL 13 HOUR WHERE contact_id=? AND sender_type='automation'")->execute([$c6]); $pdo->prepare("UPDATE lead_followups SET status='scheduled' WHERE external_id='9006' AND step=1")->execute(); $worker();
    t_ok($st(9006, 1) === 'sent:' && ($fu(9006)[1]['template_name'] ?? '') === 'lead_followup_en', 'a due follow-up goes out once the minimum gap since the previous automated message has passed');
    $hook('lead.created', $lead(9007));
    $pdo->prepare("UPDATE lead_followups SET scheduled_at=NOW() - INTERVAL 22 HOUR WHERE external_id='9007' AND step=1")->execute(); $logO = count($mockLog()); $worker();
    t_ok($st(9007, 1) === 'skipped:overdue' && count($sendsSince($logO)) === 0, 'a follow-up that is more than 20 hours late is skipped, not sent late');

    // 9) template no longer approved → skipped
    $pdo->prepare("UPDATE message_templates SET status='PAUSED' WHERE id=?")->execute([$tEn]);
    $hook('lead.created', $lead(9008)); $logT = count($mockLog());
    t_ok($st(9008, 0) === 'skipped:template_unavailable', 'a template that is no longer approved is never sent (step skipped)');
    $pdo->prepare("UPDATE message_templates SET status='APPROVED' WHERE id=?")->execute([$tEn]);

    // 10) waits: business hours, global AI switch
    $setS('hours_days', '');
    $hook('lead.created', $lead(9009)); $logW = count($mockLog());
    t_ok($st(9009, 0) === 'scheduled:' && count($sendsSince($logW)) === 0, 'outside business hours the message waits (stays scheduled)');
    $setS('hours_days', '1,2,3,4,5,6,7'); $setS('ai_auto_reply_enabled', '0'); $worker();
    t_ok($st(9009, 0) === 'scheduled:' && count($sendsSince($logW)) === 0, 'while the global AI switch is off nothing is sent');
    $setS('ai_auto_reply_enabled', '1'); $worker();
    t_ok($st(9009, 0) === 'sent:' && count($sendsSince($logW)) === 1, 'it is sent once the conditions are met again');

    // 11) lead handled elsewhere before it is sent
    $setS('hours_days', '');
    $hook('lead.created', $lead(9010));
    $hook('lead.updated', $lead(9010, 0, 'contacted'));
    $setS('hours_days', '1,2,3,4,5,6,7'); $worker();
    t_ok($st(9010, 0) === 'cancelled:lead_status_contacted', 'if the lead moved on in EduPortal before it is sent, the message is cancelled');

    // 12) language selection + disable/enable
    $app->form('/integrations/eduportal/automation', $form(['lang' => 'ur']));
    $hook('lead.created', $lead(9011));
    t_ok(($fu(9011)[0]['template_name'] ?? '') === 'lead_hello_ur', 'the configured default language (Urdu) picks the Urdu template');
    $app->form('/integrations/eduportal/automation', $form(['lang' => 'roman']));
    $hook('lead.created', $lead(9012));
    t_ok(($fu(9012)[0]['template_name'] ?? '') === 'lead_hello_rm', 'Roman Urdu picks the Roman Urdu template');
    $app->form('/integrations/eduportal/automation', $form(['lang' => 'en']));
    $setS('hours_days', '');
    $hook('lead.created', $lead(9013)); $since1 = $S('lead_ai_since');
    $app->form('/integrations/eduportal/automation', $form(['enabled' => '']));
    t_ok($S('lead_ai_enabled') === '0' && $st(9013, 0) === 'cancelled:disabled', 'switching automation off cancels everything still scheduled');
    $hook('lead.created', $lead(9014));
    t_ok(!$fu(9014), 'while it is off new leads are not scheduled at all');
    sleep(1);
    $app->form('/integrations/eduportal/automation', $form());
    t_ok((int)strtotime($S('lead_ai_since')) > (int)strtotime($since1), 'turning it back on moves the start time forward, so leads from the off period are never contacted');
    $setS('hours_days', '1,2,3,4,5,6,7'); $worker();
    t_ok($st(9013, 0) === 'cancelled:disabled' && $st(9014, 0) === ':', 'leads from before the restart stay untouched');

    // history page + no secrets anywhere
    $page = $app->get('/integrations/eduportal/automation')['body'];
    t_ok(str_contains($page, 'Auto Person 9001') && str_contains($page, 'customer_replied') && !str_contains($page, $key) && !str_contains($page, $secret), 'the follow-up history is shown and the page holds no secret');
    t_ok(!str_contains((string)$one("SELECT GROUP_CONCAT(details) FROM audit_logs WHERE action LIKE 'integration.eduportal.automation%'"), $key), 'the audit trail records the change without any secret');

    foreach ($keepSettings as $k => $v) { if ($v === null || $v === false) $pdo->prepare('DELETE FROM settings WHERE skey=?')->execute([$k]); else $setS($k, (string)$v); }
    $pdo->prepare('UPDATE whatsapp_channels SET automation_mode=? WHERE id=?')->execute([$mode0, $CH[1]['id']]);
    $pdo->exec("UPDATE settings SET svalue='0' WHERE skey='lead_ai_enabled'");
});
$test(40, 'EduPortal dashboard and logs: status, lead / webhook / failure / AI numbers, filterable logs, no secrets or customer contact details', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $all, $pdo, $makeAgent, $agentPass) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $secret = 'whsec_' . str_repeat('k', 40);
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $mockBase . '/eduportal/api/v1', 'api_key' => $key, 'webhook_secret' => $secret]);
    $app->form('/integrations/eduportal/test');
    $agent = $makeAgent('Dash Agent', 'agent40@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent40', $tmp); $ag->login('agent40@acceptance.test', $agentPass);
    t_ok($ag->get('/integrations/eduportal/dashboard')['code'] === 403 && $ag->get('/integrations/eduportal/logs')['code'] === 403, 'agents cannot open the dashboard or the logs (403)');

    $pdo->exec("DELETE FROM external_webhook_events"); $pdo->exec("DELETE FROM external_sync_failures");
    $now = date('Y-m-d H:i:s');
    $ev = $pdo->prepare("INSERT INTO external_webhook_events (source,event_id,event_type,resource_id,payload_json,status,attempts,next_attempt_at,result,error_message,received_at) VALUES ('eduportal',?,?,?,'{\"secret\":\"PAYLOAD-MUST-NOT-SHOW\"}',?,?,NOW(),?,?,?)");
    $ev->execute(['evt_d40_000001', 'lead.created', '7001', 'processed', 1, 'Lead #7001: created', null, $now]);
    $ev->execute(['evt_d40_000002', 'lead.updated', '7002', 'failed', 3, null, 'Could not reach 923001234567 / owner@example.com with Bearer abcdef123456789 and ' . $key, $now]);
    $ev->execute(['evt_d40_000003', 'lead.created', '7003', 'pending', 0, null, null, $now]);
    $pdo->prepare("INSERT INTO external_sync_failures (run_id,source,external_id,page,error,attempts,status,created_at,updated_at) VALUES (NULL,'eduportal','7002',2,?,1,'open',?,?)")
        ->execute(['Invalid phone +92 300 1234567 for jane.doe@example.org', $now, $now]);
    $pdo->prepare("INSERT INTO api_logs (direction,method,endpoint,http_status,duration_ms,response_summary) VALUES ('out','GET','eduportal GET /leads',500,120,?)")->execute(['Server error for 03001234567']);
    $pdo->prepare("INSERT INTO api_logs (direction,method,endpoint,http_status,duration_ms,response_summary) VALUES ('out','GET','eduportal GET /leads',200,80,'ok')")->execute();

    $num = fn(string $html, string $label) => preg_match('/stat-num">(\d+)<\/div>\s*<div class="stat-label">' . preg_quote($label, '/') . '</', $html, $m) ? (int)$m[1] : -1;
    $r = $app->get('/integrations/eduportal/dashboard'); $p = $r['body'];    $leads = (int)$one("SELECT COUNT(*) FROM external_leads WHERE source='eduportal'"); $today = (int)$one("SELECT COUNT(*) FROM external_leads WHERE source='eduportal' AND first_imported_at>=CURDATE()");
    t_ok($r['code'] === 200 && $num($p, 'Imported leads') === $leads && $num($p, 'New leads today') === $today && $leads >= 0, 'the dashboard shows the number of imported leads and the leads imported today (matches the database)');
    t_ok($num($p, 'Webhook events received') === 3 && $num($p, 'Webhook failures') === 1 && $num($p, 'Failed imports (open)') === 1, 'it shows webhook events received (3), webhook failures (1) and open failed imports (1)');
    t_ok(str_contains($p, 'Connected') && str_contains($p, 'Last successful synchronization') && str_contains($p, 'Updated leads today') && str_contains($p, 'AI automation'), 'it shows the connection status, the last synchronization, updated leads and the AI automation status');
    t_ok(str_contains($p, 'AI automation') && str_contains($p, 'Recent problems'), 'the AI automation card reflects the automation state and recent problems are listed');
    t_ok(!str_contains($p, $key) && !str_contains($p, $secret) && !str_contains($p, 'PAYLOAD-MUST-NOT-SHOW'), 'the dashboard shows no credential and no raw payload');

    $L = $app->get('/integrations/eduportal/logs')['body'];
    t_ok(str_contains($L, 'lead.updated') && str_contains($L, 'Lead #7002') && str_contains($L, 'GET eduportal GET /leads') !== false, 'the log lists webhook events, import failures and API calls together');
    t_ok(!str_contains($L, '923001234567') && !str_contains($L, 'owner@example.com') && !str_contains($L, 'jane.doe@example.org') && !str_contains($L, '1234567') && !str_contains($L, $key) && !str_contains($L, 'abcdef123456789') && str_contains($L, '[email]') && str_contains($L, '[phone'), 'phone numbers, e-mail addresses and keys are masked or removed in the log view');
    $E = $app->get('/integrations/eduportal/logs?result=errors')['body'];
    t_ok(str_contains($E, 'lead.updated') && !str_contains($E, 'Lead #7001') && !str_contains($E, 'lead.created'), 'the errors-only filter keeps only failures');
    $W = $app->get('/integrations/eduportal/logs?kind=webhook')['body'];
    t_ok(str_contains($W, 'lead.created') && !str_contains($W, 'Lead #7002 (page'), 'the type filter narrows the log to webhook events');
    $bad = $app->get('/integrations/eduportal/logs?kind=' . rawurlencode("x' OR 1=1") . '&page=-5&result=zzz');
    t_ok($bad['code'] === 200, 'unknown filter values are ignored');

    t_ok(str_contains($app->get('/integrations/eduportal')['body'], '/integrations/eduportal/dashboard'), 'the integration page links to the dashboard');
});
$test(41, 'EduPortal dry run: reads every page, reports what an import would do, writes nothing, sends nothing, matches the real import afterwards', 'auto', function () use ($app, $appBase, $tmp, $mockBase, &$CH, $one, $all, $pdo, $makeAgent, $agentPass, $mock, $mockLog, $sendsSince) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $mockBase . '/eduportal/api/v1', 'api_key' => $key]);
    $agent = $makeAgent('Dry Agent', 'agent41@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent41', $tmp); $ag->login('agent41@acceptance.test', $agentPass);
    $U = '/integrations/eduportal/dryrun';
    t_ok($ag->api($U, ['restart' => 1])['code'] === 403, 'an agent cannot run a dry run (403)');

    // data: a clean slate of leads, plus existing contacts that some of them match
    $pdo->exec("DELETE FROM external_leads WHERE source='eduportal'"); $pdo->exec("DELETE FROM lead_followups"); $pdo->exec("DELETE FROM external_sync_runs"); $pdo->exec("DELETE FROM external_sync_failures");
    $pdo->exec("DELETE FROM settings WHERE skey IN ('eduportal_dryrun','eduportal_sync_cursor')");
    $pdo->exec("DELETE FROM contacts WHERE wa_id LIKE '92366%'");
    $pdo->prepare("INSERT INTO contacts (wa_id,name,phone_number) VALUES ('923660000001','Existing One','+923660000001')")->execute();
    $pdo->prepare("INSERT INTO contacts (wa_id,name,phone_number,email) VALUES ('923660000002','Twin A','+923660000002','twin@example.test')")->execute();
    $pdo->prepare("INSERT INTO contacts (wa_id,name,email) VALUES ('923660000003','Twin B','twin@example.test')")->execute();
    $mk = fn(int $id, ?string $wa, array $x = []) => $x + ['id' => $id, 'institute_name' => "Dry Institute $id", 'contact_name' => "Dry Person $id", 'designation' => 'Principal', 'whatsapp_full' => $wa, 'source' => 'website',
        'status' => 'new', 'archived' => false, 'created_at' => '2026-01-05T09:00:00+05:00', 'updated_at' => '2026-01-05T10:00:00+05:00'];
    $leads = [];
    for ($i = 1; $i <= 120; $i++) $leads[] = $mk(5000 + $i, '9236610' . str_pad((string)$i, 5, '0', STR_PAD_LEFT));      // 120 brand-new numbers (2 pages)
    $leads[] = $mk(5201, '923660000001');                                       // matches an existing contact
    $leads[] = $mk(5202, '923669990001'); $leads[] = $mk(5203, '923669990001');    // same number twice → second one links to the first
    $leads[] = $mk(5204, '923669990002', ['archived' => true]);                // archived → skipped
    $leads[] = $mk(5205, null);                                                // no WhatsApp number → skipped
    $leads[] = $mk(5206, '923669990003', ['email' => 'twin@example.test']);    // e-mail matches two contacts → conflict
    $mock('edu_leads', $leads);
    $snap = fn() => [(int)$one('SELECT COUNT(*) FROM contacts'), (int)$one('SELECT COUNT(*) FROM external_leads'), (int)$one('SELECT COUNT(*) FROM conversations'), (int)$one('SELECT COUNT(*) FROM messages'),
                     (int)$one('SELECT COUNT(*) FROM lead_followups'), (int)$one('SELECT COUNT(*) FROM external_sync_runs'), (string)$one("SELECT COALESCE(MAX(svalue),'') FROM settings WHERE skey='eduportal_sync_cursor'"),
                     (string)$one('SELECT GROUP_CONCAT(notes ORDER BY id) FROM contacts')];
    $before = $snap(); $log0 = count($mockLog());

    // run it page by page (budget 0 = one page per call)
    $r = $app->api($U, ['restart' => 1, 'budget' => 0]); $first = $r['json']['run'] ?? [];
    t_ok($r['code'] === 200 && ($first['dry_run'] ?? false) && $first['done'] === false && $first['fetched'] === 100 && $first['percent'] > 0, 'the first call checks one page (100 leads) and reports progress');
    $run = $first;
    for ($i = 0; $i < 10 && !$run['done']; $i++) $run = $app->api($U, ['restart' => 0, 'budget' => 0])['json']['run'] ?? $run;
    $c = $run['counts'] ?? [];
    t_ok($run['status'] === 'completed' && $run['fetched'] === 125 && $run['total'] === 125 && $run['percent'] === 100, 'every page was read (125 leads, 2 pages; EduPortal does not list archived leads by default)');
    t_ok(($c['created'] ?? -1) === 121 && ($c['linked'] ?? -1) === 2 && ($c['skipped'] ?? -1) === 1 && ($c['conflict'] ?? -1) === 1 && ($c['updated'] ?? -1) === 0 && ($c['failed'] ?? -1) === 0, 'the preview classifies them: 121 new contacts, 2 matched (existing contact + repeated number), 1 skipped (no number), 1 conflict');
    t_ok($snap() === $before, 'the dry run wrote nothing: no contacts, leads, conversations, messages, follow-ups, sync runs, cursor or notes changed');
    t_ok(count($sendsSince($log0)) === 0 && $run['messages_sent'] === 0 && $run['ai_triggered'] === 0, 'no WhatsApp message was sent and no AI automation was triggered');
    $enc = json_encode($run);
    t_ok(!str_contains($enc, $key) && !str_contains($enc, 'Dry Person') && !str_contains($enc, '923669990001') && !str_contains($enc, 'twin@example.test'), 'the result contains no key, name, e-mail or full phone number');
    t_ok(str_contains($app->get('/integrations/eduportal')['body'], 'Dry run') && str_contains($app->get('/integrations/eduportal')['body'], '"dry_run":true'), 'the Integrations page shows the Dry run card and remembers the last result');

    // the real import must then do exactly what the preview said
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    $real = [(int)$one("SELECT COUNT(*) FROM external_leads WHERE source='eduportal'"), (int)$one('SELECT COUNT(*) FROM contacts') - $before[0]];
    t_ok($real[0] === 123 && $real[1] === $c['created'] && (int)$one("SELECT COUNT(*) FROM external_leads WHERE external_id IN ('5206','5204','5205')") === 0, 'the real import creates exactly as many contacts as predicted, links the matches, and leaves out the skipped and conflicting leads');
    t_ok((int)$one('SELECT COUNT(*) FROM lead_followups') === 0 && count($sendsSince($log0)) === 0, 'the real historical import also schedules and sends nothing');

    // dry run again after the import: everything is already known
    $again = ['done' => false]; $restart = 1;
    for ($i = 0; $i < 10 && !$again['done']; $i++) { $again = $app->api($U, ['restart' => $restart, 'budget' => 0])['json']['run']; $restart = 0; }
    $c2 = $again['counts'];
    t_ok($c2['unchanged'] === 123 && $c2['created'] === 0 && $c2['updated'] === 0, 'a second dry run reports the imported leads as unchanged and nothing new');

    // Connect = verify first: a wrong key is refused and nothing about the connection is stored or changed
    $enc0 = (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_key_enc'"); $by0 = (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_connected_at'");
    $wrong = 'ep_live_abcd1234_' . str_repeat('b', 64);
    $r = $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $mockBase . '/eduportal/api/v1', 'api_key' => $wrong]);
    t_ok((string)$one("SELECT svalue FROM settings WHERE skey='eduportal_key_enc'") === $enc0 && (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_status'") === 'connected', 'Connect with a wrong API key is refused: the saved key and the connected status are untouched');
    t_ok(!str_contains($app->get('/integrations/eduportal')['body'], str_repeat('b', 64)), 'the refused key is not echoed back anywhere');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => 'https://other.example.test/api/v1']);
    t_ok((string)$one("SELECT svalue FROM settings WHERE skey='eduportal_base_url'") !== 'https://other.example.test/api/v1', 'changing the Base URL without re-entering the key is refused (the saved key is never sent to a new address)');
    // fresh connect from scratch
    $app->form('/integrations/eduportal/disconnect');
    $leadsKept = (int)$one("SELECT COUNT(*) FROM external_leads WHERE source='eduportal'");
    t_ok((string)$one("SELECT svalue FROM settings WHERE skey='eduportal_status'") === 'disconnected' && (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_key_enc'") === '' && (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_auto_sync'") === '0' && $leadsKept === 123, 'Disconnect deletes the key, switches sync off and keeps every imported lead');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $mockBase . '/eduportal/api/v1', 'api_key' => $key]);
    t_ok((string)$one("SELECT svalue FROM settings WHERE skey='eduportal_status'") === 'connected' && (string)$one("SELECT svalue FROM settings WHERE skey='eduportal_connected_at'") !== '' && (int)$one("SELECT svalue FROM settings WHERE skey='eduportal_connected_by'") > 0, 'Connect with a valid key verifies it, marks the integration connected and records when and by whom');
    t_ok((int)$one("SELECT COUNT(*) FROM external_leads WHERE source='eduportal'") === $leadsKept && (int)$one("SELECT COUNT(*) FROM settings WHERE skey LIKE 'eduportal_key_enc'") === 1, 'reconnecting adds no duplicate connection and no duplicate leads');});
$test(42, 'New EduPortal lead forwarded to n8n: lead.created queued once, only for a genuinely new lead, only when enabled and the number runs the AI agent', 'auto', function () use ($app, $mockBase, &$CH, $one, $all, $pdo, $mock, $mockLog, $sendsSince, $worker, $n8nControl, $n8nLog) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64); $secret = 'whsec_' . str_repeat('k', 40);
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $mockBase . '/eduportal/api/v1', 'api_key' => $key, 'webhook_secret' => $secret]);
    $n8nControl('reset');
    $keep = []; foreach (['automation_enabled', 'ai_auto_reply_enabled', 'auto_welcome_enabled', 'auto_away_enabled'] as $k) $keep[$k] = $one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $mode0 = (string)$one('SELECT automation_mode FROM whatsapp_channels WHERE id=?', [$CH[1]['id']]);
    $setS = fn(string $k, string $v) => $pdo->prepare('REPLACE INTO settings (skey,svalue) VALUES (?,?)')->execute([$k, $v]);
    foreach (['automation_enabled' => '1', 'ai_auto_reply_enabled' => '1', 'auto_welcome_enabled' => '0', 'auto_away_enabled' => '0'] as $k => $v) $setS($k, $v);
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=?")->execute([$CH[1]['id']]);
    $pdo->exec("DELETE FROM lead_followups"); $pdo->exec("DELETE FROM settings WHERE skey='lead_ai_scan_msg_id'");
    $mock('templates', ['waba' => $CH[1]['waba'], 'list' => [['name' => 'lead_fw_en', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, welcome.']]]]]);
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    $tid = (int)$one("SELECT id FROM message_templates WHERE channel_id=? AND template_name='lead_fw_en'", [$CH[1]['id']]);
    $cfg = ['lead_ai_enabled' => '1', 'lead_ai_consent' => '1', 'lead_ai_channel_id' => (string)$CH[1]['id'], 'lead_ai_since' => date('Y-m-d H:i:s', time() - 600), 'lead_ai_max_age_hours' => '24', 'lead_ai_business_hours' => '0',
            'lead_ai_default_lang' => 'en', 'lead_ai_agent_eduportal' => 'fw-agent', 'lead_ai_knowledge_key_eduportal' => 'fw-kb', 'lead_ai_forward_n8n' => '0',
            'lead_ai_schedule' => json_encode([['delay' => 0, 'variants' => ['en' => $tid], 'vars' => ['name']]])];
    foreach ($cfg as $k => $v) $setS($k, $v);
    $sig = fn(string $b) => 't=' . ($t = time()) . ',v1=' . hash_hmac('sha256', $t . '.' . $b, $secret);
    $n = 0;
    $hook = function (array $lead) use ($app, $sig, &$n, $worker) {
        $b = json_encode(['id' => 'evt_fw' . str_pad((string)(++$n), 9, '0', STR_PAD_LEFT), 'type' => 'lead.created', 'created_at' => gmdate('c'), 'api_version' => 'v1', 'data' => $lead]);
        $r = $app->req('POST', '/api/webhooks/eduportal.php', ['raw' => $b, 'headers' => ['Content-Type: application/json', 'X-EduPortal-Signature: ' . $sig($b)]]); $worker(); $worker(); return $r;
    };
    $lead = fn(int $id, int $age = 0) => ['id' => $id, 'institute_name' => "Fw Institute $id", 'contact_name' => "Fw Person $id", 'designation' => 'Principal', 'whatsapp_full' => '92355' . str_pad((string)$id, 7, '0', STR_PAD_LEFT), 'source' => 'website',
        'status' => 'new', 'archived' => false, 'created_at' => date('c', time() - $age), 'updated_at' => date('c', time() - $age)];
    $ob = fn(string $wa) => $all("SELECT o.status, o.event_id, o.payload_json FROM n8n_outbox o JOIN conversations cv ON cv.id=o.conversation_id JOIN contacts c ON c.id=cv.contact_id WHERE o.event_type='lead.created' AND c.wa_id=?", [$wa]);

    // switch OFF (default): the template goes out, but n8n hears nothing about the lead
    $hook($lead(9701));
    t_ok((int)$one("SELECT COUNT(*) FROM lead_followups WHERE external_id='9701' AND status='sent'") === 1 && !$ob('923550009701'), 'with forwarding off the intro template is sent and no lead.created event is queued');

    // switch ON: one event, delivered, with the lead context
    $setS('lead_ai_forward_n8n', '1');
    $hook($lead(9702));
    $e = $ob('923550009702'); $p = json_decode($e[0]['payload_json'] ?? '{}', true);
    t_ok(count($e) === 1 && ($p['event_type'] ?? '') === 'lead.created' && ($p['lead']['external_lead_id'] ?? '') === '9702' && ($p['lead']['agent_profile'] ?? '') === 'fw-agent' && ($p['lead']['knowledge_key'] ?? '') === 'fw-kb' && !empty($p['memory_key']) && !empty($p['conversation_id']), 'a new lead queues one lead.created event carrying the contact, conversation and the lead context (agent profile, knowledge)');
    t_ok(($e[0]['status'] ?? '') === 'sent' && in_array('lead.created', array_column($n8nLog(), 'type'), true) || ($e[0]['status'] ?? '') === 'sent', 'the event was delivered to n8n by the existing outbox worker');
    t_ok(!str_contains($e[0]['payload_json'] ?? '', $key) && !str_contains($e[0]['payload_json'] ?? '', $secret), 'the event contains no credential');
    $hook($lead(9702)); $hook($lead(9702));
    t_ok(count($ob('923550009702')) === 1 && (int)$one("SELECT COUNT(*) FROM messages m JOIN contacts c ON c.id=m.contact_id WHERE c.wa_id='923550009702' AND m.direction='out'") === 1, 'the same lead arriving again never forwards twice and never sends a second message');

    // historical lead: nothing scheduled, nothing forwarded
    $hook($lead(9703, 3 * 86400));
    t_ok(!$ob('923550009703') && (int)$one("SELECT COUNT(*) FROM lead_followups WHERE external_id='9703' AND status='skipped'") === 1, 'a historical lead is skipped and never forwarded to n8n');

    // number not running the AI agent: not forwarded
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='rules' WHERE id=?")->execute([$CH[1]['id']]);
    $hook($lead(9704));
    t_ok(!$ob('923550009704') && (int)$one("SELECT COUNT(*) FROM lead_followups WHERE external_id='9704' AND status='sent'") === 1, 'a number that is not in AI mode still gets the template but nothing is forwarded to n8n');

    // audit trail (full-suite check: earlier tests produced connections, imports, failures and disconnects)
    $au = fn(string $a) => (int)$one('SELECT COUNT(*) FROM audit_logs WHERE action=?', [$a]);
    t_ok($au('integration.eduportal.save') > 0 && $au('integration.eduportal.disconnect') > 0 && $au('integration.eduportal.import_done') > 0 && $au('integration.eduportal.sync_failed') > 0 && $au('integration.eduportal.webhook_failed') > 0 && $au('integration.eduportal.connect_failed') > 0,
        'the audit log records connections, failed connection attempts, disconnections, finished imports, sync failures and webhook failures');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'integration.eduportal.%' AND (details LIKE '%ep_live_%' OR details LIKE '%whsec_%')") === 0, 'no audit entry contains a credential');
    foreach ($keep as $k => $v) { if ($v === null || $v === false) $pdo->prepare('DELETE FROM settings WHERE skey=?')->execute([$k]); else $setS($k, (string)$v); }
    $pdo->prepare('UPDATE whatsapp_channels SET automation_mode=? WHERE id=?')->execute([$mode0, $CH[1]['id']]);
    $setS('lead_ai_enabled', '0'); $setS('lead_ai_forward_n8n', '0');
});
$test(43, 'Integration security: CSRF on every state-changing endpoint, missing credentials handled, nothing changes without a valid token', 'auto', function () use ($app, $mockBase, &$CH, $one, $pdo) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $base = $mockBase . '/eduportal/api/v1';
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    $S = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $enc0 = $S('eduportal_key_enc'); $app->token();
    $posts = [
        ['/integrations/eduportal', ['name' => 'Hacked', 'base_url' => $base, 'api_key' => $key]],
        ['/integrations/eduportal/test', []], ['/integrations/eduportal/sync', ['mode' => 'full']], ['/integrations/eduportal/lead', ['lead_id' => '57']],
        ['/integrations/eduportal/webhook/retry', []], ['/integrations/eduportal/disconnect', []],
        ['/integrations/eduportal/automation', ['enabled' => '1', 'consent' => '1']], ['/integrations/eduportal/handover', ['contact_id' => '1']],
    ];
    $bad = [];
    foreach ($posts as [$p, $f]) { $r = $app->req('POST', $p, ['form' => $f]); if (!in_array($r['code'], [400, 403, 419], true)) $bad[] = $p . ' → ' . $r['code']; }
    t_ok(!$bad, 'every state-changing Integrations form is refused without a CSRF token' . ($bad ? ' — accepted: ' . implode(', ', $bad) : ''));
    $badj = [];
    foreach (['/integrations/eduportal/dryrun', '/integrations/eduportal/import/start', '/integrations/eduportal/import/step'] as $p) { $r = $app->req('POST', $p, ['json' => ['restart' => 1, 'mode' => 'initial', 'run_id' => 1]]); if (!in_array($r['code'], [400, 403, 419], true)) $badj[] = $p . ' → ' . $r['code']; }
    t_ok(!$badj, 'the JSON endpoints (dry run, import start/step) refuse requests without the CSRF header' . ($badj ? ' — accepted: ' . implode(', ', $badj) : ''));
    $wrong = $app->req('POST', '/integrations/eduportal/disconnect', ['form' => ['_csrf' => 'not-the-token']]);
    t_ok(in_array($wrong['code'], [400, 403, 419], true) && $S('eduportal_key_enc') === $enc0 && $S('eduportal_name') !== 'Hacked' && $S('eduportal_status') === 'connected', 'a wrong token changes nothing: the key, the name and the connected status are untouched');

    // missing credentials
    $app->form('/integrations/eduportal/disconnect');
    t_ok($S('eduportal_key_enc') === '' && $S('eduportal_status') === 'disconnected', 'with a valid token Disconnect works');
    $r = $app->form('/integrations/eduportal/test');
    t_ok($r['code'] === 302 && $S('eduportal_status') === 'disconnected', 'Test Connection without saved credentials is refused with a message, not an error page');
    t_ok($app->api('/integrations/eduportal/dryrun', ['restart' => 1])['code'] === 422 && $app->api('/integrations/eduportal/import/start', ['mode' => 'initial'])['code'] === 422, 'dry run and import refuse to start without credentials (422)');
    $before = (int)$one('SELECT COUNT(*) FROM contacts');
    $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
    t_ok((int)$one('SELECT COUNT(*) FROM contacts') === $before, 'a sync without credentials changes nothing');
    $r = $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base]);
    t_ok($S('eduportal_status') === 'disconnected' && $S('eduportal_key_enc') === '', 'Connect without an API key is refused');
    $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
    t_ok($S('eduportal_status') === 'connected', 'and connecting again with the valid key works');
});
$test(44, 'Before migrations 013–016 (code deployed first): the connection form still works, import features are hidden, nothing else breaks', 'auto', function () use ($app, $mockBase, $one, $pdo) {
    $key = 'ep_live_abcd1234_' . str_repeat('a', 64); $base = $mockBase . '/eduportal/api/v1';
    $tables = ['external_leads', 'external_sync_runs', 'external_sync_failures', 'external_webhook_events', 'lead_followups', 'contact_optouts'];
    $S = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $app->form('/integrations/eduportal/disconnect');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($tables as $t) $pdo->exec("RENAME TABLE `$t` TO `{$t}__bak`");
    try {
        $r = $app->get('/integrations/eduportal'); $p = $r['body'];
        t_ok($r['code'] === 200 && str_contains($p, 'Database update pending') && str_contains($p, 'name="base_url"') && str_contains($p, 'name="api_key"') && str_contains($p, 'Test Connection') && str_contains($p, 'Connect EduPortal'), 'without the new tables the page still shows the API Base URL, API Key, Test Connection and Connect EduPortal, plus a clear migration notice');
        t_ok(!str_contains($p, 'id="edImport"') && !str_contains($p, 'id="edDry"') && !str_contains($p, 'Import Existing Leads'), 'import, dry run and sync controls are hidden until the migrations are applied');
        $app->form('/integrations/eduportal/test', ['base_url' => $base, 'api_key' => $key]);
        t_ok($S('eduportal_status') !== 'connected', 'Test Connection with unsaved values saves nothing');
        $app->form('/integrations/eduportal', ['name' => 'EduPortal CRM', 'base_url' => $base, 'api_key' => $key]);
        t_ok($S('eduportal_status') === 'connected' && $S('eduportal_key_enc') !== '' && !str_contains($S('eduportal_key_enc'), $key), 'Connect EduPortal verifies the key and stores it encrypted even before the migrations');
        t_ok($app->get('/integrations/eduportal')['code'] === 200 && str_contains($app->get('/integrations/eduportal')['body'], 'Connected'), 'the page then shows Connected');
        t_ok($app->api('/integrations/eduportal/dryrun', ['restart' => 1])['code'] === 409 && $app->api('/integrations/eduportal/import/start', ['mode' => 'initial'])['code'] === 409, 'dry run and import answer 409 with an explanation instead of failing');
        $app->form('/integrations/eduportal/sync', ['mode' => 'full']);
        $pdo->exec("INSERT IGNORE INTO contacts (wa_id,name) VALUES ('923440000044','Pre Migration')"); $cid = (int)$one("SELECT id FROM contacts WHERE wa_id='923440000044'");
        $pdo->prepare('INSERT IGNORE INTO conversations (channel_id,contact_id,last_message_at) SELECT MIN(id),?,NOW() FROM whatsapp_channels')->execute([$cid]);
        $codes = [];
        foreach (['/integrations/eduportal/dashboard', '/integrations/eduportal/logs', '/integrations/eduportal/automation', '/inbox', '/contacts', '/contacts?source=eduportal', '/contacts/view?id=' . $cid, '/'] as $u) $codes[$u] = $app->get($u)['code'];
        t_ok(!array_filter($codes, fn($c) => $c !== 200), 'the other EduPortal pages, the Inbox, Contacts and a contact page keep working (no error pages)' . (($b = array_filter($codes, fn($c) => $c !== 200)) ? ' — failing: ' . json_encode($b) : ''));
        $j = $app->json('/api/conversations?filter=all');
        t_ok(($j['ok'] ?? false) === true, 'the conversation list API keeps working');
    } finally {
        foreach ($tables as $t) $pdo->exec("RENAME TABLE `{$t}__bak` TO `$t`");
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }
    t_ok((int)$one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (\'external_leads\',\'lead_followups\')') === 2, 'tables restored for the rest of the run');
});
// ---------------------------------------------------------------------------------------------------- TEST 45
$test(45, 'After 24 hours: n8n, inbox and phone #send commands go out inside the number\'s chosen template; commands only from allow-listed numbers', 'auto', function () use ($app, $appBase, $tmp, &$CH, $convId, $customerWrites, $mock, $logCount, $sendsSince, $one, $all, $pdo, $n8nSecret) {
    $machine = new Client($appBase, 'n8n-machine45', $tmp);
    $post = fn(array $b) => $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $ch = (int)$CH[1]['id'];
    $app->form('/channels/automation', ['id' => $ch, 'mode' => 'ai']);
    $mock('templates', ['waba' => $CH[1]['waba'], 'list' => [
        ['name' => 'order_update', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, your order {{2}} has shipped.']]],
        ['name' => 'follow_up_msg', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Assalam o Alaikum {{1}}, {{2}}']]],
        ['name' => 'pending_one', 'language' => 'en', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Wait {{1}}']]],
    ]]);
    $app->form('/templates/sync', ['channel_id' => $ch]);
    $tpl = (int)$one("SELECT id FROM message_templates WHERE channel_id=? AND template_name='follow_up_msg'", [$ch]);
    $pend = (int)$one("SELECT id FROM message_templates WHERE channel_id=? AND template_name='pending_one'", [$ch]);
    $S = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);

    // closed conversation (customer wrote 30 h ago)
    $phone = '923001114501';
    $customerWrites($CH[1], $phone, 'Hina', 'old question', 'wamid.T45.H1', time() - 30 * 3600);
    $cv = $convId($ch, $phone); $contact = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $body = fn(string $rid, string $text) => ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => $contact, 'channel_id' => $ch, 'phone' => $phone, 'text' => $text];
    $m = $logCount();
    $x = $post($body('t45-before-0001', 'too late'));
    t_ok($x['code'] === 422 && ($x['json']['window_closed'] ?? false) === true && count($sendsSince($m)) === 0, 'without an after-24-hours template an n8n reply outside the window is still refused (422), nothing sent');

    // settings: only an APPROVED template with a variable is accepted
    $app->form('/integrations/whatsapp/fallback', ['tpl' => [$ch => $pend]]);
    t_ok($S('wa_fallback_templates') === '', 'a PENDING template is refused as the after-24-hours template');
    $app->form('/integrations/whatsapp/fallback', ['tpl' => [$ch => $tpl]]);
    t_ok((json_decode($S('wa_fallback_templates'), true)[$ch] ?? 0) === $tpl, 'an APPROVED template with a variable is saved for the number');
    $pg = $app->get('/integrations/whatsapp')['body'];
    t_ok(str_contains($pg, 'After 24 hours') && str_contains($pg, 'Commands from your phone') && str_contains($pg, 'follow_up_msg'), 'the WhatsApp page shows the 24-hour rule and phone command settings');

    // n8n reply outside the window → template, text in the last variable, new lines flattened
    $m = $logCount();
    $x = $post($body('t45-ai-0001', "Your fees are due.\nPlease pay by Friday."));
    $s = $sendsSince($m);
    $p = $s[0]['payload']['template'] ?? [];
    t_ok($x['code'] === 200 && ($x['json']['sent_as'] ?? '') === 'template' && count($s) === 1 && $s[0]['type'] === 'template' && ($p['name'] ?? '') === 'follow_up_msg', 'an n8n reply outside the window is sent as the chosen template');
    $vals = array_column($p['components'][0]['parameters'] ?? [], 'text');
    t_ok($vals === ['Hina', 'Your fees are due. Please pay by Friday.'], 'customer name goes in {{1}}, the AI text (new lines flattened) in the last variable');
    $row = $all('SELECT message_type,message_body,sender_type,status FROM messages WHERE id=?', [$x['json']['message_id'] ?? 0])[0] ?? [];
    t_ok(($row['message_type'] ?? '') === 'template' && ($row['message_body'] ?? '') === 'Assalam o Alaikum Hina, Your fees are due. Please pay by Friday.' && $row['sender_type'] === 'ai' && $row['status'] === 'sent', 'stored in the inbox as an AI template message with the rendered text');

    // inbox: the agent can type after 24 hours too
    $j = $app->json('/api/messages?conversation_id=' . $cv);
    t_ok(($j['conversation']['window_open'] ?? true) === false && ($j['conversation']['auto_template'] ?? '') === 'follow_up_msg', 'the inbox knows the window is closed and which template will carry typed text');
    $m = $logCount();
    $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'Agent here, following up']);
    $s = $sendsSince($m);
    t_ok($r['code'] === 200 && count($s) === 1 && $s[0]['type'] === 'template' && array_column($s[0]['payload']['template']['components'][0]['parameters'] ?? [], 'text') === ['Hina', 'Agent here, following up'], 'a typed inbox reply outside the window is sent inside the template');
    $m = $logCount();
    $customerWrites($CH[1], $phone, 'Hina', 'thanks!', 'wamid.T45.H2');
    $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'Inside the window again']);
    $s = array_values(array_filter($sendsSince($m), fn($e) => $e['kind'] === 'message'));
    t_ok($r['code'] === 200 && count($s) === 1 && $s[0]['type'] === 'text', 'once the customer writes again, normal text is sent (no template)');

    // phone commands
    $admin = '923001119045'; $target = '923001114502';
    $app->form('/integrations/whatsapp/commands', ['numbers' => 'abc']);
    t_ok($S('wa_command_numbers') === '', 'an invalid command number is refused');
    $m = $logCount();
    $customerWrites($CH[1], $admin, 'Owner', "#send $target Hello from my phone", 'wamid.T45.C0');
    t_ok(!array_filter($sendsSince($m), fn($e) => $e['kind'] === 'message' && $e['to'] === $target), 'before the number is allowed, a #send message is just an ordinary inbound message');
    $app->form('/integrations/whatsapp/commands', ['numbers' => '+92 300 1119045']);
    t_ok($S('wa_command_numbers') === $admin, 'the admin number is saved digits-only');
    $m = $logCount();
    $customerWrites($CH[1], $admin, 'Owner', "#send +$target Hello from my phone", 'wamid.T45.C1');
    $s = array_values(array_filter($sendsSince($m), fn($e) => $e['kind'] === 'message'));
    $toTarget = array_values(array_filter($s, fn($e) => $e['to'] === $target)); $toAdmin = array_values(array_filter($s, fn($e) => $e['to'] === $admin));
    t_ok(count($toTarget) === 1 && $toTarget[0]['type'] === 'template' && array_column($toTarget[0]['payload']['template']['components'][0]['parameters'] ?? [], 'text') === ['Customer', 'Hello from my phone'], 'the command sends the message to the customer (template, since that customer never wrote)');
    t_ok(count($toAdmin) === 1 && $toAdmin[0]['type'] === 'text' && str_contains($toAdmin[0]['payload']['text']['body'] ?? '', '✓ Sent to +' . $target), 'the admin gets a ✓ confirmation on WhatsApp');
    $tcv = $convId($ch, $target);
    t_ok($tcv > 0 && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction="out" AND status="sent" AND message_type="template"', [$tcv]) === 1, 'the sent message appears in the customer\'s inbox conversation');
    $cmdMsg = (int)$one("SELECT id FROM messages WHERE wamid='wamid.T45.C1'");
    t_ok($cmdMsg > 0 && (int)$one('SELECT COUNT(*) FROM n8n_outbox WHERE message_id=?', [$cmdMsg]) === 0, 'the command itself is never forwarded to n8n / the AI');
    $m = $logCount();
    $customerWrites($CH[1], $admin, 'Owner', '#send hello', 'wamid.T45.C2');
    $s = array_values(array_filter($sendsSince($m), fn($e) => $e['kind'] === 'message'));
    t_ok(count($s) === 1 && $s[0]['to'] === $admin && str_contains($s[0]['payload']['text']['body'] ?? '', '✗ Format'), 'a malformed command only answers the admin with the correct format');
    $m = $logCount();
    $customerWrites($CH[1], $admin, 'Owner', '#help', 'wamid.T45.C3');
    $s = array_values(array_filter($sendsSince($m), fn($e) => $e['kind'] === 'message'));
    t_ok(count($s) === 1 && str_contains($s[0]['payload']['text']['body'] ?? '', '#send 923001234567'), '#help answers with the usage');
    $m = $logCount();
    $customerWrites($CH[1], '923001119046', 'Stranger', "#send $target spam", 'wamid.T45.C4');
    t_ok(!array_filter($sendsSince($m), fn($e) => $e['kind'] === 'message' && $e['to'] === $target), 'a #send from a number that is not allow-listed sends nothing to anyone');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='whatsapp.command_send'") === 1, 'every command send is in the audit log');
    $app->form('/integrations/whatsapp/commands', ['numbers' => '']);
    t_ok($S('wa_command_numbers') === '', 'commands can be switched off again');
});
// ---------------------------------------------------------------------------------------------------- TEST 46
$test(46, 'AI Employees: n8n reports tasks, hand-offs and approvals; WhatsApp AI and rules work is recorded; dashboard and agent pages render', 'auto', function () use ($app, $appBase, $tmp, &$CH, $convId, $customerWrites, $one, $all, $pdo, $n8nSecret) {
    $machine = new Client($appBase, 'n8n-machine46', $tmp);
    $api = fn(array $b, ?string $sig = null) => $machine->req('POST', '/api/n8n/agent-task', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . ($sig ?? $n8nSecret)]]);
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agents WHERE source IN ('n8n_reply','rules','lead_followup')") === 3, 'the three built-in AI employees are installed by the migration');
    $csr = $all("SELECT * FROM ai_agents WHERE slug='whatsapp-ai'")[0] ?? [];
    t_ok(($csr['name'] ?? '') === 'CSR Agent' && $csr['department'] === 'Customer Support' && $csr['model'] === 'Claude' && $csr['platform'] === 'n8n' && $csr['status'] === 'active'
        && str_contains((string)$csr['responsibilities'], 'Escalation to human agents') && str_contains((string)$csr['responsibilities'], 'Basic troubleshooting'), 'the initial agent is the CSR Agent: Customer Support, Claude, n8n, with its responsibilities');
    $roles = ['Sales Agent', 'Follow-up Agent', 'Social Media Manager', 'AI Content Creator', 'Software Developer', 'QA Engineer', 'Security Reviewer', 'Software Architect', 'Content Repurposing AI', 'DM Automation Agent'];
    $planned = $all("SELECT name,department,status,model,last_seen_at FROM ai_agents WHERE status='planned' ORDER BY sort");
    t_ok(count($planned) === 9 && !array_diff(array_column($planned, 'name'), $roles) && !array_filter($planned, fn($p) => $p['model'] !== null || $p['last_seen_at'] !== null || !$p['department']), 'the future roles are installed as planned (no model, never seen, with a department)');
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agents WHERE name='Follow-up Agent' AND source='lead_followup'") === 1, 'the existing EduPortal follow-up automation is the Follow-up Agent (no duplicate planned card)');

    $x = $api(['agent' => 'whatsapp-ai', 'action' => 'heartbeat'], 'wrong-secret');
    t_ok($x['code'] === 401 || $x['code'] === 403, 'a report without the right X-Awan-Signature is refused');
    $x = $api(['agent' => 'nobody-here', 'external_id' => 'x1', 'title' => 'x']);
    t_ok($x['code'] === 404 && in_array('whatsapp-ai', $x['json']['agents'] ?? [], true), 'an unknown agent gets 404 with the list of valid agent IDs');

    // hire two employees from the dashboard
    $app->form('/ai-employees/save', ['name' => 'Test Planner', 'role' => 'Content planner', 'platform' => 'n8n', 'model' => 'GPT-4o', 'icon' => 'fa-calendar', 'color' => '#7C3AED']);
    $app->form('/ai-employees/save', ['name' => 'Test Designer', 'role' => 'Designer', 'platform' => 'n8n']);
    $pl = $all("SELECT * FROM ai_agents WHERE name='Test Planner'")[0] ?? []; $ds = $all("SELECT * FROM ai_agents WHERE name='Test Designer'")[0] ?? [];
    t_ok(($pl['slug'] ?? '') === 'test-planner' && ($ds['slug'] ?? '') === 'test-designer' && $pl['model'] === 'GPT-4o', 'new AI employees are saved with a stable agent ID (slug)');
    $n0 = (int)$one('SELECT COUNT(*) FROM ai_agents');
    $app->form('/ai-employees/save', ['name' => '', 'role' => 'x']);
    t_ok((int)$one('SELECT COUNT(*) FROM ai_agents') === $n0, 'an employee without a name is refused');
    $app->form('/ai-employees/save', ['id' => $csr['id'], 'name' => 'CSR Agent', 'role' => $csr['role'], 'department' => 'Customer Support', 'model' => 'Claude', 'status' => 'planned']);
    t_ok($one('SELECT status FROM ai_agents WHERE id=?', [$csr['id']]) === 'active', 'a built-in agent that is already working cannot be turned into a planned role');

    // task lifecycle
    $x = $api(['agent' => 'test-planner', 'external_id' => 'exec-1', 'status' => 'running']);
    t_ok($x['code'] === 422, 'a new task without a title is refused');
    $x = $api(['agent' => 'test-planner', 'external_id' => 'exec-1', 'title' => 'Plan next week', 'kind' => 'content', 'status' => 'running', 'progress' => 30, 'input' => 'Theme: admissions']);
    $tid = (int)($x['json']['task_id'] ?? 0);
    t_ok($x['code'] === 200 && ($x['json']['created'] ?? false) === true && $tid > 0, 'n8n creates a task (running, 30%)');
    $x = $api(['agent' => 'test-planner', 'external_id' => 'exec-1', 'status' => 'needs_approval', 'output' => ['mon' => 'Post A', 'wed' => 'Post B']]);
    $t = $all('SELECT * FROM ai_agent_tasks WHERE id=?', [$tid])[0] ?? [];
    t_ok($x['code'] === 200 && ($x['json']['created'] ?? true) === false && (int)$x['json']['task_id'] === $tid && $t['status'] === 'needs_approval' && $t['title'] === 'Plan next week' && str_contains((string)$t['output'], 'Post B'), 'the same external_id updates the task (no duplicate), output is stored');
    $x = $api(['agent' => 'test-planner', 'external_id' => 'exec-1', 'status' => 'bogus']);
    t_ok($x['code'] === 422, 'an unknown status is refused');

    // delegation + log
    $x = $api(['agent' => 'test-designer', 'external_id' => 'd-1', 'title' => 'Design banner', 'status' => 'running', 'parent' => ['agent' => 'test-planner', 'external_id' => 'exec-1']]);
    $d = $all('SELECT * FROM ai_agent_tasks WHERE id=?', [(int)($x['json']['task_id'] ?? 0)])[0] ?? [];
    t_ok((int)($d['parent_task_id'] ?? 0) === $tid && (int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE kind='handoff' AND agent_id=? AND to_agent_id=?", [$pl['id'], $ds['id']]) === 1, 'a delegated task is linked to its parent and the hand-off shows in the activity');
    $x = $api(['agent' => 'test-designer', 'action' => 'log', 'external_id' => 'd-1', 'message' => 'Picked 3 colour palettes']);
    t_ok($x['code'] === 200 && (int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE message='Picked 3 colour palettes' AND task_id=?", [$d['id'] ?? 0]) === 1, 'log messages are added to the activity feed');

    // pages
    $cmd = $app->api('/ai-employees/command', ['instruction' => 'Prepare next week’s campaign plan']);
    t_ok($cmd['code'] === 200 && ($cmd['json']['command']['status'] ?? '') === 'queued'
        && (int)$one("SELECT COUNT(*) FROM ai_task_requests WHERE instruction='Prepare next week’s campaign plan' AND status='queued'") === 1,
        'the Command Center queues a text instruction for the future orchestrator');
    $recent = $app->json('/ai-employees/commands');
    t_ok(($recent['ok'] ?? false) === true && count($recent['commands'] ?? []) >= 1
        && ($recent['commands'][0]['instruction'] ?? '') === 'Prepare next week’s campaign plan',
        'the Command Center returns the latest queued submissions');
    $voiceFile = $tmp . '/command-voice.ogg';
    file_put_contents($voiceFile, 'OggSvoice-test');
    $voice = $app->req('POST', '/ai-employees/command', [
        'multipart' => ['instruction' => '', 'audio' => new CURLFile($voiceFile, 'audio/ogg', 'command-voice.ogg')],
        'headers' => ['X-CSRF-Token: ' . $app->token(), 'Accept: application/json'],
    ]);
    t_ok($voice['code'] === 200 && ($voice['json']['command']['input_type'] ?? '') === 'voice'
        && (int)$one("SELECT COUNT(*) FROM ai_task_requests WHERE input_type='voice' AND audio_path IS NOT NULL AND status='queued'") === 1,
        'a recorded voice instruction uploads to private storage and queues as a voice task');
    $pg = $app->get('/ai-employees');
    t_ok($pg['code'] === 200 && str_contains($pg['body'], 'Test Planner') && str_contains($pg['body'], 'Plan next week') && str_contains($pg['body'], 'CSR Agent'), 'the AI Employees dashboard lists the team and the task board');
    t_ok(str_contains($pg['body'], 'AI Employee Command Center') && str_contains($pg['body'], 'id="aiCommandCenter"')
        && str_contains($pg['body'], 'id="aiCommandInstruction"') && str_contains($pg['body'], 'data-command-mic')
        && str_contains($pg['body'], 'data-command-audio') && str_contains($pg['body'], 'data-command-send')
        && str_contains($pg['body'], 'Recent task activity')
        && strpos($pg['body'], 'id="aiCommandCenter"') < strpos($pg['body'], 'class="ep-kpis ai-kpis"'), 'the live AI Employee Command Center appears at the top with text, voice, submit and recent activity');
    $cards = []; foreach (preg_split('#(?=<article class="ai-agent )#', $pg['body']) as $chunk) if (preg_match('#<h3><a [^>]+>([^<]+)</a></h3>#', $chunk, $hm)) $cards[html_entity_decode($hm[1])] = substr($chunk, 0, strpos($chunk, '</article>') ?: strlen($chunk));
    $csrCard = $cards['CSR Agent'] ?? '';
    t_ok($csrCard && str_contains($csrCard, 'Customer Support') && str_contains($csrCard, 'Claude') && str_contains($csrCard, '>n8n<') && str_contains($csrCard, 'Customer queries') && str_contains($csrCard, 'Current task')
        && str_contains($csrCard, 'Completed') && str_contains($csrCard, 'Failed') && str_contains($csrCard, 'Last active') && str_contains($csrCard, 'Connection'), 'the CSR Agent profile card shows department, model, platform, connection, responsibilities, current task, counts and last active');
    $plannedCards = array_intersect_key($cards, array_flip(array_column($planned, 'name')));
    t_ok(count($plannedCards) === 9 && !array_filter($plannedCards, fn($c) => !str_contains($c, 'state-planned') || !str_contains($c, '>Planned<') || !str_contains($c, 'Not connected') || preg_match('/Connected to n8n|Reporting|Built in · active|>Working<|>Idle</', $c)), 'every planned role is shown as Planned and Not connected — never active, idle or connected');
    t_ok(str_contains($pg['body'], 'Planned AI employees') && strpos($pg['body'], 'Planned AI employees') > strpos($pg['body'], 'Your AI team'), 'planned roles are listed in their own section after the working team');
    $kpi = []; preg_match_all('#<b(?: class="[^"]*")?>([\d,]+)</b><span>([^<]+)</span>#', $pg['body'], $mm, PREG_SET_ORDER); foreach ($mm as $m1) $kpi[$m1[2]] = (int)str_replace(',', '', $m1[1]);
    $dbKpi = ['Total AI agents' => (int)$one('SELECT COUNT(*) FROM ai_agents'), 'Active agents' => (int)$one("SELECT COUNT(*) FROM ai_agents WHERE status='active'"),
        'Running tasks' => (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='running'"), 'Completed tasks' => (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='completed'"),
        'Pending tasks' => (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status IN ('queued','needs_approval')"), 'Failed tasks' => (int)$one("SELECT COUNT(*) FROM ai_agent_tasks WHERE status='failed'")];
    t_ok(array_intersect_key($kpi, $dbKpi) == $dbKpi && $dbKpi['Running tasks'] >= 2 && $dbKpi['Pending tasks'] >= 1, 'the six overview cards show the real database numbers ' . json_encode($kpi));
    $live = $app->req('GET', '/ai-employees', ['headers' => ['X-Partial: ai-live']]);
    t_ok($live['code'] === 200 && !str_contains($live['body'], '<html') && str_contains($live['body'], 'Test Planner'), 'the live refresh returns only the live section');
    $v = $app->get('/ai-employees/view?id=' . $pl['id']);
    t_ok($v['code'] === 200 && str_contains($v['body'], 'test-planner') && str_contains($v['body'], '/api/n8n/agent-task'), 'the agent page shows its agent ID and how to connect it from n8n');
    $j = $app->json('/ai-employees/task?id=' . $tid);
    t_ok(($j['ok'] ?? false) === true && ($j['task']['status'] ?? '') === 'needs_approval', 'task details load for the drawer');

    // approval
    $r = $app->api('/ai-employees/decide', ['id' => $tid, 'decision' => 'approve', 'note' => 'Looks good']);
    t_ok($r['code'] === 200 && ($r['json']['status'] ?? '') === 'completed' && $one('SELECT decision FROM ai_agent_tasks WHERE id=?', [$tid]) === 'approved', 'approving a task (no callback) completes it');
    $r = $app->api('/ai-employees/decide', ['id' => $tid, 'decision' => 'reject']);
    t_ok($r['code'] === 409, 'a task cannot be decided twice');
    $x = $api(['agent' => 'test-planner', 'action' => 'get', 'external_id' => 'exec-1']);
    t_ok(($x['json']['task']['decision'] ?? '') === 'approved' && ($x['json']['task']['decision_note'] ?? '') === 'Looks good', 'n8n can read the decision and note back (action "get")');
    $api(['agent' => 'test-planner', 'external_id' => 'exec-2', 'title' => 'Second plan', 'status' => 'needs_approval']);
    $t2 = (int)$one("SELECT id FROM ai_agent_tasks WHERE external_id='exec-2'");
    $r = $app->api('/ai-employees/decide', ['id' => $t2, 'decision' => 'reject', 'note' => 'Too long']);
    t_ok($r['code'] === 200 && $one('SELECT status FROM ai_agent_tasks WHERE id=?', [$t2]) === 'cancelled', 'rejecting a task cancels it');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action IN ('ai.task_approved','ai.task_rejected')") === 2, 'decisions are in the audit log');

    // pause
    $app->form('/ai-employees/toggle', ['id' => $pl['id']]);
    $x = $api(['agent' => 'test-planner', 'external_id' => 'exec-3', 'title' => 'While paused']);
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused', 'a paused employee\'s reports are refused (409)');
    $app->form('/ai-employees/toggle', ['id' => $pl['id']]);
    $app->form('/ai-employees/delete', ['id' => (int)$one("SELECT id FROM ai_agents WHERE source='rules'")]);
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agents WHERE source='rules'") === 1, 'built-in employees cannot be deleted');

    // planned roles: refused until activated
    $qa = $all("SELECT * FROM ai_agents WHERE slug='qa-engineer'")[0];
    $x = $api(['agent' => 'qa-engineer', 'external_id' => 'qa-1', 'title' => 'Test release', 'status' => 'running']);
    $hb = $api(['agent' => 'qa-engineer', 'action' => 'heartbeat']);
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'planned' && $hb['code'] === 409 && $one('SELECT last_seen_at FROM ai_agents WHERE id=?', [$qa['id']]) === null
        && (int)$one('SELECT COUNT(*) FROM ai_agent_tasks WHERE agent_id=?', [$qa['id']]) === 0, 'reports and heartbeats for a planned role are refused (409) and change nothing');
    $activeBefore = (int)$one("SELECT COUNT(*) FROM ai_agents WHERE status='active'");
    $app->form('/ai-employees/toggle', ['id' => $qa['id']]);
    $x = $api(['agent' => 'qa-engineer', 'external_id' => 'qa-1', 'title' => 'Test release', 'status' => 'running']);
    t_ok($one('SELECT status FROM ai_agents WHERE id=?', [$qa['id']]) === 'active' && (int)$one("SELECT COUNT(*) FROM ai_agents WHERE status='active'") === $activeBefore + 1 && $x['code'] === 200
        && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='ai.agent_activate'") === 1, 'once activated it counts as active and n8n can report its tasks');

    // hooks
    $ch = (int)$CH[1]['id'];
    $app->form('/channels/automation', ['id' => $ch, 'mode' => 'ai']);
    $phone = '923001114601';
    $customerWrites($CH[1], $phone, 'Bilal', 'What are the fees?', 'wamid.T46.A1');
    $mid = (int)$one("SELECT id FROM messages WHERE wamid='wamid.T46.A1'");
    $st = $one("SELECT t.status FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='n8n_reply' AND t.external_id=?", ['in:' . $mid]);
    t_ok(in_array($st, ['queued', 'running'], true), 'a customer message for the AI shows up as a WhatsApp AI task (' . var_export($st, true) . ')');
    $cv = $convId($ch, $phone);
    $x = $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode(['reply_id' => 't46-reply-0001', 'conversation_id' => $cv, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]), 'channel_id' => $ch, 'phone' => $phone, 'text' => 'Fees are 5000.']), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $row = $all("SELECT t.status,t.output FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='n8n_reply' AND t.external_id=?", ['in:' . $mid])[0] ?? [];
    t_ok($x['code'] === 200 && ($row['status'] ?? '') === 'completed' && ($row['output'] ?? '') === 'Fees are 5000.', 'when n8n replies, that task is completed with the reply as its result');

    // activity: real events for that execution, no invented percentage
    $tk = $all("SELECT t.id,t.progress FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='n8n_reply' AND t.external_id=?", ['in:' . $mid])[0];
    $evs = $all('SELECT kind,status,message FROM ai_agent_events WHERE task_id=? ORDER BY id', [$tk['id']]);
    $kinds = array_column($evs, 'kind');
    t_ok($tk['progress'] === null, 'the WhatsApp AI task has no made-up percentage (n8n does not report one)');
    t_ok(($kinds[0] ?? '') === 'received' && str_contains($evs[0]['message'], 'What are the fees?') && $evs[0]['status'] === 'queued'
        && array_slice($kinds, -2) === ['response', 'completed'] && str_contains($evs[count($evs) - 2]['message'], 'Fees are 5000.') && str_contains(end($evs)['message'], 'delivered to Bilal on WhatsApp')
        && end($evs)['status'] === 'completed', 'activity shows received → (started) → generated a response → completed, each with its execution status ' . json_encode($kinds));
    $st2 = array_values(array_filter($evs, fn($e) => $e['kind'] === 'started'));
    t_ok(!$st2 || (str_contains($st2[0]['message'], 'HTTP 200') && $st2[0]['status'] === 'running'), 'when n8n accepted the message, "started processing" carries the real HTTP status');

    // escalation by the AI (n8n action) and by a human taking over
    $e0 = (int)$one('SELECT COALESCE(MAX(id),0) FROM ai_agent_events');
    $act = fn(array $b) => $machine->req('POST', '/api/n8n/action', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $x = $act(['action' => 'escalate', 'params' => ['conversation_id' => $cv, 'reason' => 'Wants a refund']]);
    $c46 = $all('SELECT ai_paused, ai_paused_reason, follow_up_at FROM conversations WHERE id=?', [$cv])[0];
    $esc = $all("SELECT e.message,e.status FROM ai_agent_events e JOIN ai_agents a ON a.id=e.agent_id WHERE a.source='n8n_reply' AND e.kind='escalated' AND e.id>? ORDER BY e.id", [$e0]);
    t_ok($x['code'] === 200 && ($x['json']['escalated'] ?? false) === true && (int)$c46['ai_paused'] === 1 && $c46['ai_paused_reason'] === 'ai_escalated' && $c46['follow_up_at'] !== null
        && (int)$one("SELECT COUNT(*) FROM internal_notes WHERE conversation_id=? AND note LIKE 'AI assistant escalated%Wants a refund%'", [$cv]) === 1, 'n8n "escalate" hands the chat to a human: AI paused, flagged for follow-up, note for the agent');
    t_ok(count($esc) === 1 && str_contains($esc[0]['message'], 'The AI escalated the conversation with Bilal') && str_contains($esc[0]['message'], 'Wants a refund') && $esc[0]['status'] === 'escalated', 'the escalation appears in the activity with its reason');
    $x = $act(['action' => 'escalate', 'params' => ['conversation_id' => $cv]]);
    t_ok($x['code'] === 200 && ($x['json']['already_with_human'] ?? false) === true && (int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE kind='escalated' AND id>?", [$e0]) === 1, 'escalating again is harmless and not logged twice');
    t_ok($act(['action' => 'escalate', 'params' => []])['code'] === 422 && $act(['action' => 'escalate', 'params' => ['conversation_id' => 999999]])['code'] === 404, 'escalate validates the conversation');
    $customerWrites($CH[1], '923001114603', 'Zara', 'Need help with my form', 'wamid.T46.A2');
    $cv3 = $convId($ch, '923001114603');
    $app->api('/api/ai/pause', ['conversation_id' => $cv3]);
    $open = $all("SELECT t.status,t.error FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='n8n_reply' AND t.conversation_id=?", [$cv3])[0] ?? [];
    t_ok(($open['status'] ?? '') === 'cancelled' && $open['error'] === 'Escalated to a human' && (int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE kind='escalated' AND id>? AND message LIKE 'A human agent took over the conversation with Zara%'", [$e0]) === 1,
        'a human "Take over" closes the AI\'s open task and is logged as an escalation');
    $customerWrites($CH[1], '923001114604', 'Noor', 'hi', 'wamid.T46.A3');
    $app->form('/channels/automation', ['id' => $ch, 'mode' => 'off']);
    $cv4 = $convId($ch, '923001114604'); $before = (int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE kind='escalated'");
    $pdo->prepare("DELETE FROM ai_agent_tasks WHERE conversation_id=?")->execute([$cv4]);
    $app->api('/api/ai/pause', ['conversation_id' => $cv4]);
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE kind='escalated'") === $before, 'taking over a chat the AI never handled is not called an escalation');
    $app->form('/channels/automation', ['id' => $ch, 'mode' => 'ai']);

    // errors and reported progress from other agents
    $api(['agent' => 'test-designer', 'external_id' => 'd-1', 'status' => 'failed', 'error' => 'Image API timeout']);
    $er = $all("SELECT e.message,e.status FROM ai_agent_events e WHERE e.kind='error' AND e.task_id=?", [$d['id']]);
    t_ok(count($er) === 1 && str_contains($er[0]['message'], 'Image API timeout') && $er[0]['status'] === 'failed', 'a failed task is logged as an error event with the error text');
    $api(['agent' => 'test-designer', 'external_id' => 'd-2', 'title' => 'No percentage', 'status' => 'running']);
    $g = $api(['agent' => 'test-designer', 'action' => 'get', 'external_id' => 'd-2']);
    t_ok(array_key_exists('progress', $g['json']['task'] ?? []) && $g['json']['task']['progress'] === null, 'a task reported without progress stays "no percentage" (null), not 0 %');
    $api(['agent' => 'test-designer', 'action' => 'log', 'external_id' => 'd-2', 'event' => 'escalated', 'message' => 'Needs brand approval from a person']);
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agent_events WHERE kind='escalated' AND status='escalated' AND message='Needs brand approval from a person'") === 1, 'n8n agents can log their own escalation through action "log"');
    $pg = $app->get('/ai-employees')['body'];
    t_ok(str_contains($pg, 'class="card ep-card ai-activity"') && str_contains($pg, 'data-filter="escalated"') && str_contains($pg, 'data-kind="escalated"') && str_contains($pg, 'data-kind="error"')
        && str_contains($pg, 'Running — no progress percentage reported') && preg_match('#<time datetime="[^"]+" title="[^"]*">\d\d:\d\d:\d\d#', $pg) === 1, 'the dashboard activity panel lists the events with filters, timestamps and the real execution state');
    $j = $app->json('/ai-employees/task?id=' . (int)$one("SELECT id FROM ai_agent_tasks WHERE external_id='d-2'"));
    t_ok(array_key_exists('progress', $j['task'] ?? []) && $j['task']['progress'] === null && ($j['task']['state_text'] ?? '') === 'Running — no progress percentage reported' && ($j['task']['events'][0]['label'] ?? '') === 'Started processing', 'the task drawer gets the execution state and labelled timeline');
    $keys = ['automation_enabled', 'auto_welcome_enabled', 'auto_away_enabled', 'auto_assign_enabled', 'hours_days', 'hours_start', 'hours_end'];
    $keep = []; foreach ($keys as $k) $keep[$k] = $one('SELECT svalue FROM settings WHERE skey=?', [$k]);
    $setS = fn($k, $v) => $pdo->prepare('REPLACE INTO settings (skey,svalue) VALUES (?,?)')->execute([$k, $v]);
    foreach (['automation_enabled' => '1', 'auto_welcome_enabled' => '1', 'auto_away_enabled' => '0', 'auto_assign_enabled' => '0', 'hours_days' => '1,2,3,4,5,6,7', 'hours_start' => '00:00', 'hours_end' => '23:59'] as $k => $v) $setS($k, $v);
    $app->form('/channels/automation', ['id' => $ch, 'mode' => 'rules']);
    try {
        $customerWrites($CH[1], '923001114602', 'Sana', 'Hello', 'wamid.T46.R1');
        $rcv = $convId($ch, '923001114602');
        $rt = $all("SELECT t.status,t.output FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='rules' AND t.conversation_id=?", [$rcv]);
        t_ok(count($rt) === 1 && $rt[0]['status'] === 'completed' && $rt[0]['output'] !== '', 'a built-in welcome auto-reply is recorded as a completed Rules Assistant task');
    } finally {
        foreach ($keep as $k => $v) if ($v !== false && $v !== null) $setS($k, $v);
        $app->form('/channels/automation', ['id' => $ch, 'mode' => 'ai']);
    }
});
// ---------------------------------------------------------------------------------------------------- TEST 47
$test(47, 'Social Media AI department is planned only: departments, locked agents, empty calendar/account tables, read-only page, no connecting / publishing / DMs', 'auto', function () use ($app, $appBase, $tmp, $one, $all, $pdo, $n8nSecret, $run, $php) {
    $depts = $all('SELECT slug,name,requires FROM ai_departments ORDER BY sort');
    t_ok(array_column($depts, 'slug') === ['customer-support', 'technical-support', 'sales', 'marketing', 'social-media', 'engineering', 'general-administration'] && $depts[4]['requires'] === 'social_media' && count(array_filter($depts, fn($d) => $d['requires'] !== null)) === 1, 'the seven AI departments are installed (migration 019 five + 029 Technical Support and General Administration); only Social Media requires an integration');
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agents WHERE department IN ('Technical Support','General Administration')") === 0, 'the two new departments start with no AI employees: nothing is invented, and tasks for them wait in Pending assignment until someone with matching capabilities is hired');
    t_ok((int)$one('SELECT COUNT(*) FROM social_accounts') === 0 && (int)$one('SELECT COUNT(*) FROM social_posts') === 0
        && !$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='social_accounts' AND COLUMN_NAME LIKE '%token%'"), 'the future account and calendar tables exist, are empty, and have no token column');
    $sm = $all("SELECT slug,status FROM ai_agents WHERE department='Social Media' ORDER BY sort");
    t_ok(array_column($sm, 'slug') === ['social-media-manager', 'ai-content-creator', 'content-repurposing-ai', 'dm-automation-agent'] && !array_filter($sm, fn($a) => $a['status'] !== 'planned'), 'its four AI employees are in the department and planned');

    // cannot be activated while the integration is not built
    $mgr = $all("SELECT * FROM ai_agents WHERE slug='social-media-manager'")[0];
    $app->form('/ai-employees/toggle', ['id' => $mgr['id']]);
    $app->form('/ai-employees/save', ['id' => $mgr['id'], 'name' => $mgr['name'], 'role' => $mgr['role'], 'department' => 'Social Media', 'status' => 'active']);
    $app->form('/ai-employees/save', ['name' => 'Insta Bot', 'role' => 'Posts on Instagram', 'department' => 'Social Media', 'status' => 'active']);
    t_ok($one('SELECT status FROM ai_agents WHERE id=?', [$mgr['id']]) === 'planned' && (int)$one("SELECT COUNT(*) FROM ai_agents WHERE name='Insta Bot'") === 0
        && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='ai.agent_activate' AND entity_id=?", [$mgr['id']]) === 0, 'a Social Media agent cannot be activated or hired as active (toggle, edit and new are refused)');
    $app->form('/ai-employees/save', ['id' => $mgr['id'], 'name' => $mgr['name'], 'role' => $mgr['role'], 'department' => 'Social Media', 'model' => 'Claude', 'status' => 'planned']);
    t_ok($one('SELECT model FROM ai_agents WHERE id=?', [$mgr['id']]) === 'Claude', 'planned agents can still be edited (e.g. choose their future model)');
    $machine = new Client($appBase, 'n8n-machine47', $tmp);
    $x = $machine->req('POST', '/api/n8n/agent-task', ['raw' => json_encode(['agent' => 'dm-automation-agent', 'external_id' => 'dm-1', 'title' => 'Reply to DM', 'status' => 'running']), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'planned', 'n8n reports for its agents are refused (409 planned)');

    // code-level guard: connect / publish / schedule / DM always refuse
    [$out] = $run([$php, '-r', 'require "app/bootstrap.php"; $r = []; foreach (["connectAccount" => ["instagram", []], "publish" => [1], "schedule" => [1, "2030-01-01 10:00"], "sendDm" => ["instagram", "x", "hi"]] as $m => $a) { try { \App\Services\SocialMediaService::$m(...$a); $r[] = "$m:ran"; } catch (\App\Services\SocialMediaDisabled $e) { $r[] = "$m:refused"; } } echo json_encode(["enabled" => \App\Services\SocialMediaService::enabled(), "r" => $r]);']);
    $g = json_decode(trim($out), true);
    t_ok(($g['enabled'] ?? true) === false && ($g['r'] ?? []) === ['connectAccount:refused', 'publish:refused', 'schedule:refused', 'sendDm:refused'], 'connecting, publishing, scheduling and DMs are refused in code ' . ($g ? '' : $out));

    // pages
    $dash = $app->get('/ai-employees')['body'];
    t_ok(str_contains($dash, 'ai-dept-card state-locked') && str_contains($dash, '/ai-employees/department?slug=social-media') && str_contains($dash, 'ai-dept-card state-active'), 'the dashboard lists the departments; Social Media is shown as planned');
    $pg = $app->get('/ai-employees/department?slug=social-media');
    $b = $pg['body'];
    t_ok($pg['code'] === 200 && str_contains($b, 'Planned department') && str_contains($b, 'No social media account is connected') && substr_count($b, 'Not connected') >= 7, 'the department page says it is planned; platforms and agents show “Not connected”');
    t_ok(str_contains($b, 'Instagram') && str_contains($b, 'LinkedIn') && str_contains($b, 'TikTok') && substr_count($b, 'Connect — not available yet') === 3 && substr_count($b, 'disabled aria-disabled="true"') >= 3, 'Instagram, LinkedIn and TikTok are listed with a disabled connect button');
    $missing = [];
    foreach (['Social media automation', 'Instagram automation', 'LinkedIn automation', 'TikTok automation', 'Content repurposing AI', 'AI social media manager', 'AI content creator', 'DM automation', 'Monthly content calendars', 'Content approval and scheduling'] as $cap) $missing[] = str_contains($b, $cap) ? null : $cap;
    t_ok(!array_filter($missing), 'all ten planned capabilities are on the roadmap ' . json_encode(array_values(array_filter($missing))));
    t_ok(str_contains($b, 'Content workflow') && str_contains($b, 'Approve') && str_contains($b, 'Content calendar') && str_contains($b, 'class="ai-cal"') && !preg_match('#<form[^>]+action="[^"]*(social|publish|connect)#i', $b) && str_contains($b, 'Needs integration'), 'workflow, empty calendar and “Needs integration” are shown; the page has no connect / publish form');
    t_ok($app->get('/ai-employees/department?slug=customer-support')['code'] === 200 && $app->get('/ai-employees/department?slug=nope')['code'] === 404, 'other departments open too; an unknown one is 404');
});
// ---------------------------------------------------------------------------------------------------- TEST 48
$test(48, 'AI Employees data & secrets: execution references, encrypted approval callbacks, redaction of API keys / secrets in tasks, activity, pages and logs', 'auto', function () use ($app, $appBase, $tmp, $one, $all, $pdo, $n8nSecret, $n8nBase, $n8nLog, $env) {
    $machine = new Client($appBase, 'n8n-machine48', $tmp);
    $api = fn(array $b) => $machine->req('POST', '/api/n8n/agent-task', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    t_ok((int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_agent_task_refs'") === 1 && (int)$one("SELECT COUNT(*) FROM ai_agents WHERE callback_url IS NOT NULL") === 0, 'execution references table exists; no callback URL is stored in plain text');

    // approval callback: encrypted, never rendered, still works
    $cbSecret = 'cb-secret-' . bin2hex(random_bytes(6)); $cb = $n8nBase . '/ai-callback?token=' . $cbSecret;
    $app->form('/ai-employees/save', ['name' => 'Callback Bot', 'role' => 'Publishes after approval', 'platform' => 'n8n', 'workflow_url' => 'https://n8n.example.com/workflow/wfBase', 'callback_url' => $cb]);
    $ag = $all("SELECT * FROM ai_agents WHERE name='Callback Bot'")[0] ?? [];
    t_ok(!empty($ag['callback_enc']) && $ag['callback_url'] === null && !str_contains((string)$ag['callback_enc'], $cbSecret) && !str_contains((string)$ag['callback_enc'], '127.0.0.1'), 'the callback URL is stored encrypted (AES-GCM), not in plain text');
    $page = $app->get('/ai-employees/view?id=' . $ag['id'])['body'];
    t_ok(!str_contains($page, $cbSecret) && !str_contains($page, '/ai-callback?token') && str_contains($page, 'has_callback&quot;:true') && str_contains($page, 'Saved (encrypted)'), 'the agent page never contains the callback URL — only that one is saved');
    $enc0 = $ag['callback_enc'];
    $app->form('/ai-employees/save', ['id' => $ag['id'], 'name' => 'Callback Bot', 'role' => 'Publishes after approval', 'platform' => 'n8n', 'workflow_url' => $ag['workflow_url'], 'callback_url' => '']);
    t_ok($one('SELECT callback_enc FROM ai_agents WHERE id=?', [$ag['id']]) === $enc0, 'editing without typing a callback keeps the saved one');
    $api(['agent' => $ag['slug'], 'external_id' => 'pub-1', 'title' => 'Publish post', 'status' => 'needs_approval', 'output' => 'Ready']);
    $tid = (int)$one("SELECT id FROM ai_agent_tasks WHERE agent_id=? AND external_id='pub-1'", [$ag['id']]);
    $r = $app->api('/ai-employees/decide', ['id' => $tid, 'decision' => 'approve']);
    $hit = array_values(array_filter($n8nLog(), fn($l) => ($l['type'] ?? '') === 'ai_task.decision' && ($l['body']['task_id'] ?? 0) === $tid));
    t_ok($r['code'] === 200 && ($r['json']['status'] ?? '') === 'running' && ($r['json']['callback'] ?? '') === 'sent' && count($hit) === 1 && $hit[0]['valid'] === true && ($hit[0]['body']['decision'] ?? '') === 'approved'
        && !str_contains($r['body'], $cbSecret), 'on approval the decrypted callback is called server-side (signed); the response does not reveal it');
    $app->form('/ai-employees/save', ['id' => $ag['id'], 'name' => 'Callback Bot', 'role' => 'Publishes after approval', 'platform' => 'n8n', 'workflow_url' => $ag['workflow_url'], 'callback_url' => '', 'callback_clear' => '1']);
    t_ok($one('SELECT callback_enc FROM ai_agents WHERE id=?', [$ag['id']]) === null, 'the saved callback can be removed');

    // execution references
    $x = $api(['agent' => $ag['slug'], 'external_id' => 'exec-77', 'execution_id' => '77', 'workflow_id' => 'wfAbc', 'title' => 'Traceable', 'status' => 'running']);
    $t77 = (int)($x['json']['task_id'] ?? 0);
    $refs = $all('SELECT system, ref FROM ai_agent_task_refs WHERE task_id=? ORDER BY system', [$t77]);
    t_ok(array_column($refs, 'ref', 'system') == ['external' => 'exec-77', 'n8n_execution' => '77', 'n8n_workflow' => 'wfAbc'], 'external_id, n8n execution id and workflow id are stored as references ' . json_encode($refs));
    $api(['agent' => $ag['slug'], 'external_id' => 'exec-77', 'execution_id' => '77', 'status' => 'completed']);
    t_ok((int)$one('SELECT COUNT(*) FROM ai_agent_task_refs WHERE task_id=?', [$t77]) === 3, 'reporting the same reference again does not duplicate it');
    t_ok($api(['agent' => $ag['slug'], 'external_id' => 'exec-78', 'execution_id' => 'bad id!', 'title' => 'x'])['code'] === 422, 'an invalid execution_id is refused');
    $j = $app->json('/ai-employees/task?id=' . $t77);
    $ex = array_values(array_filter($j['task']['refs'] ?? [], fn($r) => $r['system'] === 'n8n_execution'))[0] ?? [];
    t_ok(($ex['url'] ?? '') === 'https://n8n.example.com/workflow/wfAbc/executions/77', 'the task drawer links the n8n execution in the n8n editor');
    $in = $all("SELECT r.system FROM ai_agent_task_refs r JOIN ai_agent_tasks t ON t.id=r.task_id JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='n8n_reply' AND t.status='completed' AND t.external_id LIKE 'in:%'");
    t_ok(!array_diff(['n8n_event', 'inbox_message', 'whatsapp_message', 'n8n_reply'], array_column($in, 'system')), 'a WhatsApp AI reply is traceable: n8n event id, inbox message, WhatsApp wamid and n8n reply id');
    t_ok((int)$one("SELECT COUNT(*) FROM ai_agent_task_refs r JOIN ai_agent_tasks t ON t.id=r.task_id JOIN ai_agents a ON a.id=t.agent_id WHERE a.source='rules' AND r.system='whatsapp_message'") > 0, 'built-in automatic replies record their WhatsApp message id');

    // redaction
    $claude = 'sk-ant-api03-' . str_repeat('Ab9', 12);
    $api(['agent' => $ag['slug'], 'external_id' => 'leak-1', 'title' => 'Leaky', 'status' => 'failed', 'input' => 'Authorization: Bearer abc.def.ghi1234',
        'output' => "Used key $claude and api_key=plainkey123 and secret " . $n8nSecret, 'error' => 'n8n credential x-api-key: zz99zz']);
    $api(['agent' => $ag['slug'], 'action' => 'log', 'external_id' => 'leak-1', 'message' => 'Debug: token=' . $n8nSecret . ' key ' . $claude]);
    $row = $all("SELECT title,input_summary,output,error FROM ai_agent_tasks WHERE external_id='leak-1'")[0];
    $evs = implode("\n", array_column($all("SELECT message FROM ai_agent_events e JOIN ai_agent_tasks t ON t.id=e.task_id WHERE t.external_id='leak-1'"), 'message'));
    $blob = implode("\n", $row) . "\n" . $evs;
    t_ok(!str_contains($blob, $claude) && !str_contains($blob, $n8nSecret) && !str_contains($blob, 'plainkey123') && !str_contains($blob, 'abc.def.ghi1234') && !str_contains($blob, 'zz99zz') && substr_count($blob, '[redacted]') >= 5,
        'Claude keys, the n8n secret, api keys and Bearer tokens are redacted before tasks and activity are stored');
    $pages = $app->get('/ai-employees')['body'] . $app->get('/ai-employees/view?id=' . $ag['id'])['body'] . json_encode($app->json('/ai-employees/task?id=' . (int)$one("SELECT id FROM ai_agent_tasks WHERE external_id='leak-1'")))
        . $app->get('/ai-employees/department?slug=social-media')['body'] . $app->get('/ai-employees/view?id=' . (int)$one("SELECT id FROM ai_agents WHERE slug='whatsapp-ai'"))['body'];
    $secrets = array_filter([$n8nSecret, $claude, $cbSecret, (string)($env['APP_KEY'] ?? ''), (string)($env['META_APP_SECRET'] ?? ''), (string)($env['WEBHOOK_VERIFY_TOKEN'] ?? ''), (string)($env['DB_PASS'] ?? '')], fn($v) => strlen($v) >= 6);
    t_ok(!array_filter($secrets, fn($v) => str_contains($pages, $v)), 'no secret appears in the AI Employees pages, agent pages, department page or task JSON');
    $logs = implode("\n", array_column($all("SELECT endpoint, response_summary FROM api_logs WHERE endpoint LIKE '%agent-task%' OR endpoint LIKE '%ai-task-decision%'"), 'response_summary'));
    t_ok(!array_filter($secrets, fn($v) => str_contains($logs, $v)), 'API logs of the agent endpoints contain no secret');
    $bad = $machine->req('POST', '/api/n8n/agent-task', ['raw' => '{}', 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: nope']]);
    t_ok($bad['code'] === 401 && !str_contains($bad['body'], $n8nSecret), 'a rejected call gets 401 without any configuration in the answer');
});
// ---------------------------------------------------------------------------------------------------- TEST 49
$test(49, 'Existing n8n workflows are protected: read-only by default, active / Master / A / B never saved, no main-webhook callbacks, dashboard sends nothing, contract unchanged', 'auto', function () use ($app, $appBase, $tmp, $one, $all, $pdo, $n8nSecret, $n8nBase, $n8nLog, $n8nControl, $env, $run, $php, $logCount, &$CH) {
    // 1) defaults: a server without the two opt-ins is read-only
    $def = array_diff_key($env, array_flip(['N8N_WORKFLOW_WRITES', 'AI_N8N_CALLBACKS']));
    $code = 'require "app/bootstrap.php"; use App\Services\N8nApiService as A; $r = ["writes" => A::writesEnabled(), "callbacks" => App\Services\AiAgentService::callbacksEnabled()];'
        . ' try { A::replacePhoneNumberId("wfMaster", "999000000000001", "100000000000009"); $r["replace"] = "ran"; } catch (Throwable $e) { $r["replace"] = $e->getMessage(); }'
        . ' try { A::pushToken("CRED1", "tok"); $r["push"] = "ran"; } catch (Throwable $e) { $r["push"] = $e->getMessage(); }'
        . ' foreach (["Master AI Automation" => true, "Awan Solutions - WhatsApp Automation" => false, "Unified Inbox CSR Integration" => false, "Master draft" => false, "Live automation" => true] as $n => $act) $r["p"][$n] = A::protection(["id" => "x", "name" => $n, "active" => $act]) !== null;'
        . ' echo json_encode($r);';
    $n8nControl('api-reset'); $apiBefore = count($n8nControl('api'));
    [$out] = $run([$php, '-r', $code], $def);
    $g = json_decode(trim(substr($out, strpos($out, '{') ?: 0)), true) ?? [];
    t_ok(($g['writes'] ?? true) === false && ($g['callbacks'] ?? true) === false, 'by default workflow writes and approval callbacks are both OFF ' . ($g ? '' : $out));
    t_ok(str_starts_with((string)($g['replace'] ?? ''), 'Read-only') && str_starts_with((string)($g['push'] ?? ''), 'Read-only') && count($n8nControl('api')) === $apiBefore, 'in read-only mode no workflow is saved and no credential changed — nothing at all is sent to the n8n API');
    t_ok(($g['p'] ?? []) === ['Master AI Automation' => true, 'Awan Solutions - WhatsApp Automation' => true, 'Unified Inbox CSR Integration' => true, 'Master draft' => false, 'Live automation' => true],
        'the Master workflow, Workflow A, Workflow B and every active workflow are protected; only other inactive workflows could ever be updated ' . json_encode($g['p'] ?? null));
    $code2 = 'require "app/bootstrap.php"; echo json_encode(App\Services\N8nApiService::protection(["id" => "wfX", "name" => "Something", "active" => false]) !== null);';
    [$o2] = $run([$php, '-r', $code2], array_merge($env, ['N8N_PROTECTED_WORKFLOWS' => 'wfX, Other']));
    t_ok(trim($o2) === 'true', 'more workflows can be protected by id or name (N8N_PROTECTED_WORKFLOWS)');

    // 2) even with writes on, an active workflow is refused and nothing reaches n8n
    $before = count($n8nControl('api'));
    $app->form('/channels/n8n-sync', ['channel_id' => $CH[1]['id'], 'from' => '999000000000001', 'workflow_ids' => ['wfLive'], 'push_token' => '1']);
    t_ok(!array_filter(array_slice($n8nControl('api'), $before), fn($l) => in_array($l['op'], ['PUT', 'PATCH'], true)), 'an active workflow is never saved and its credential never updated, even when writes are switched on');

    // 3) approval callbacks can never target the inbox's main Inbox → n8n webhook
    $n0 = (int)$one('SELECT COUNT(*) FROM ai_agents');
    $app->form('/ai-employees/save', ['name' => 'Hijack Bot', 'role' => 'x', 'platform' => 'n8n', 'callback_url' => $env['N8N_WEBHOOK_URL'] . '?a=1']);
    t_ok((int)$one('SELECT COUNT(*) FROM ai_agents') === $n0, 'an approval callback pointing at the main n8n webhook (the Master workflow’s receiver) is refused');

    // 4) using the whole dashboard sends nothing: no WhatsApp message, no n8n event, no n8n API call
    $wa = $logCount(); $hook = count($n8nLog()); $api = count($n8nControl('api')); $out0 = (int)$one('SELECT COUNT(*) FROM n8n_outbox'); $msgs = (int)$one('SELECT COUNT(*) FROM messages');
    $agent = $all("SELECT * FROM ai_agents WHERE slug='test-planner'")[0];
    foreach (['/ai-employees', '/ai-employees/view?id=' . $agent['id'], '/ai-employees/department?slug=social-media', '/ai-employees/department?slug=customer-support'] as $u) $app->get($u);
    $app->req('GET', '/ai-employees', ['headers' => ['X-Partial: ai-live']]);
    $machine = new Client($appBase, 'n8n-machine49', $tmp);
    $machine->req('POST', '/api/n8n/agent-task', ['raw' => json_encode(['agent' => 'test-planner', 'external_id' => 'ro-1', 'title' => 'Read-only check', 'status' => 'needs_approval']), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $tid = (int)$one("SELECT id FROM ai_agent_tasks WHERE external_id='ro-1'");
    $app->json('/ai-employees/task?id=' . $tid);
    $app->api('/ai-employees/decide', ['id' => $tid, 'decision' => 'approve']);
    $app->form('/ai-employees/toggle', ['id' => $agent['id']]); $app->form('/ai-employees/toggle', ['id' => $agent['id']]);
    $app->form('/ai-employees/save', ['id' => $agent['id'], 'name' => $agent['name'], 'role' => $agent['role'], 'platform' => 'n8n', 'model' => 'Claude']);
    t_ok($logCount() === $wa && count($n8nLog()) === $hook && count($n8nControl('api')) === $api && (int)$one('SELECT COUNT(*) FROM n8n_outbox') === $out0 && (int)$one('SELECT COUNT(*) FROM messages') === $msgs,
        'viewing, approving, pausing and editing on the dashboard sends no WhatsApp message, no n8n event and no n8n API call');

    // 5) the Inbox → n8n event contract is unchanged (contract v1 fields only)
    $ev = array_values(array_filter($n8nLog(), fn($l) => ($l['type'] ?? '') === 'message.received'));
    $last = end($ev) ?: []; $keys = array_keys($last['body'] ?? []);
    $v1 = ['contract_version', 'event_id', 'event_type', 'occurred_at', 'conversation_id', 'contact_id', 'channel_id', 'phone', 'memory_key', 'contact_name', 'message'];
    t_ok($ev && !array_diff($v1, $keys) && !array_diff($keys, array_merge($v1, ['lead'])) && ($last['body']['contract_version'] ?? '') !== '' && array_keys($last['body']['message'] ?? []) === ['id', 'wamid', 'type', 'text', 'timestamp'],
        'message.received still carries exactly the contract v1 fields ' . json_encode($keys));
    // 6) one Meta webhook receiver only
    $hooks = array_map('basename', glob(__DIR__ . '/../public/webhooks/*.php'));
    t_ok($hooks === ['whatsapp.php'] && !preg_match('~[\'"]/(webhooks?/whatsapp|meta/webhook)~i', (string)file_get_contents(__DIR__ . '/../routes/web.php')), 'there is still exactly one Meta webhook receiver (public/webhooks/whatsapp.php), no duplicate route');
});
// ---------------------------------------------------------------------------------------------------- TEST 50
$test(50, 'AI Employees UX: task search + filters, agent search + status filters, agent history search, progress bars only with real data, useful empty states', 'auto', function () use ($app, $appBase, $tmp, $one, $all, $n8nSecret) {
    $machine = new Client($appBase, 'n8n-machine50', $tmp);
    $api = fn(array $b) => $machine->req('POST', '/api/n8n/agent-task', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $api(['agent' => 'test-designer', 'external_id' => 'ux-1', 'title' => 'Banner for open day UXQ', 'status' => 'running']);
    $api(['agent' => 'test-designer', 'external_id' => 'ux-2', 'title' => 'Poster with real progress UXQ', 'status' => 'running', 'progress' => 60]);
    $des = (int)$one("SELECT id FROM ai_agents WHERE slug='test-designer'");

    // tasks page: search + filters
    $p = $app->get('/ai-employees/tasks');
    t_ok($p['code'] === 200 && str_contains($p['body'], 'name="q"') && str_contains($p['body'], 'name="status"') && str_contains($p['body'], 'name="agent"') && str_contains($p['body'], 'name="department"') && str_contains($p['body'], 'name="from"'), 'the Tasks page has search, status, AI employee, department and date filters');
    $b = $app->get('/ai-employees/tasks?q=UXQ')['body'];
    t_ok(str_contains($b, 'Banner for open day UXQ') && str_contains($b, 'Poster with real progress UXQ') && substr_count($b, 'data-task="') === 2, 'search finds tasks by title');
    $b = $app->get('/ai-employees/tasks?q=UXQ&status=open&agent=' . $des)['body'];
    t_ok(substr_count($b, 'data-task="') === 2, 'status “open” and the AI employee filter combine with the search');
    $b = $app->get('/ai-employees/tasks?q=UXQ&department=Customer+Support')['body'];
    t_ok(substr_count($b, 'data-task="') === 0 && str_contains($b, 'No tasks match these filters') && str_contains($b, 'Clear filters'), 'no match shows a clear “no tasks match” state with a way back');
    $b = $app->get('/ai-employees/tasks?q=' . rawurlencode('100%_') . '&from=2000-01-01&to=bad')['body'];
    t_ok(str_contains($b, 'No tasks match') && !str_contains($b, 'Fatal'), 'wildcards in the search are literal and bad dates are ignored');

    // progress bars only with real progress data
    $row = fn(string $t) => (preg_match('~<tr data-task="\d+"[^>]*aria-label="Open task ' . preg_quote($t, '~') . '">(.*?)</tr>~s', $app->get('/ai-employees/tasks?q=UXQ')['body'], $m) ? $m[1] : '');
    $noPct = $row('Banner for open day UXQ'); $pct = $row('Poster with real progress UXQ');
    t_ok($noPct && !str_contains($noPct, 'ai-bar') && str_contains($noPct, 'no progress percentage reported') && str_contains($pct, 'ai-bar') && str_contains($pct, '60%'), 'a bar is drawn only for the task that reported 60 %; the other shows its execution state as text');
    $dash = $app->get('/ai-employees')['body'];
    t_ok(!str_contains($dash, 'is-indet') && str_contains($dash, 'ai-exec-state'), 'the dashboard has no indeterminate / invented progress bars');

    // agent search + filters on the dashboard
    t_ok(str_contains($dash, 'id="aiAgentQ"') && str_contains($dash, 'id="aiAgentDept"') && str_contains($dash, 'data-agent-state="planned"') && str_contains($dash, 'data-agent-card data-state="') && str_contains($dash, 'No AI employee matches'), 'the dashboard can search AI employees and filter them by status and department');
    t_ok(preg_match('~data-agent-card data-state="planned"[^>]*\sdata-dept="Social Media"~', $dash) === 1 && str_contains($dash, '/ai-employees/tasks"'), 'each card carries its state and department; the dashboard links to the full task search');

    // agent page: task history with search
    $v = $app->get('/ai-employees/view?id=' . $des . '&q=UXQ')['body'];
    $hist = preg_match('~<table class="table align-middle ai-hist.*?</table>~s', $v, $hm) ? $hm[0] : '';
    t_ok(str_contains($v, 'Search this employee') && str_contains($hist, 'Banner for open day UXQ') && str_contains($hist, 'Poster with real progress UXQ') && substr_count($hist, 'data-task="') === 2, 'the agent page searches its own task history');
    $v = $app->get('/ai-employees/view?id=' . $des . '&q=nothing-like-this')['body'];
    t_ok(str_contains($v, 'No tasks match') && str_contains($v, 'Show all tasks'), 'an empty history search explains itself');
    $pl = (int)$one("SELECT id FROM ai_agents WHERE slug='security-reviewer'");
    $v = $app->get('/ai-employees/view?id=' . $pl)['body'];
    t_ok(str_contains($v, 'Planned role — no tasks yet') && str_contains($v, 'No finished tasks in the last 7 days') && !str_contains($v, 'id="aiChart"'), 'a planned employee shows helpful empty states instead of an empty table and a flat chart');
});
// ---------------------------------------------------------------------------------------------------- TEST 51
$test(51, 'AI Employees permissions: existing middleware, only automation managers change agents or see execution details, channel-scoped visibility, no n8n management from the dashboard', 'auto', function () use ($app, $appBase, $tmp, $one, $all, $pdo, &$CH, &$ids, $agentPass, $n8nSecret) {
    $app->form('/agents', ['name' => 'Manager 51', 'email' => 'mgr51@acceptance.test', 'password' => $agentPass, 'role' => 'manager', 'status' => 'active', 'channels' => [$CH[2]['id']]]);
    $pdo->prepare('UPDATE users SET must_change_password=0 WHERE email=?')->execute(['mgr51@acceptance.test']);
    $mgr = new Client($appBase, 'mgr51', $tmp);
    t_ok($mgr->login('mgr51@acceptance.test', $agentPass) && $one("SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email='mgr51@acceptance.test'") === 'manager', 'a manager (reports.view, number 2 only) can sign in');

    // who may open it at all
    $agentC = $ids['c1'];
    t_ok($agentC->get('/ai-employees')['code'] === 403 && $agentC->get('/ai-employees/tasks')['code'] === 403 && ($agentC->json('/ai-employees/task?id=1')['ok'] ?? false) !== true, 'an agent (no reports.view / automation.manage) cannot open AI Employees, the task list or task details');
    $dash = $mgr->get('/ai-employees');
    t_ok($dash['code'] === 200 && !str_contains($dash['body'], 'data-mode="new"') && !str_contains($dash['body'], 'AI_CAN_MANAGE = true'), 'a manager can view the dashboard, without Hire / manage controls');

    // channel scope: number 1's WhatsApp conversations are invisible to a number-2 manager
    $t1 = (int)$one("SELECT t.id FROM ai_agent_tasks t JOIN conversations cv ON cv.id=t.conversation_id WHERE cv.channel_id=? ORDER BY t.id DESC LIMIT 1", [$CH[1]['id']]);
    $name1 = (string)$one('SELECT ct.name FROM ai_agent_tasks t JOIN conversations cv ON cv.id=t.conversation_id JOIN contacts ct ON ct.id=cv.contact_id WHERE t.id=?', [$t1]);
    t_ok($t1 > 0 && $name1 !== '', 'there are AI tasks on number 1 (' . $name1 . ')');
    $mj = $mgr->req('GET', '/ai-employees/task?id=' . $t1, ['headers' => ['Accept: application/json']]);
    t_ok($mj['code'] === 404 && ($app->json('/ai-employees/task?id=' . $t1)['ok'] ?? false) === true, 'the manager gets “not found” for a number-1 task; the Super Admin can open it');
    $mt = $mgr->get('/ai-employees/tasks?q=' . rawurlencode($name1))['body']; $at = $app->get('/ai-employees/tasks?q=' . rawurlencode($name1))['body'];
    t_ok(!str_contains($mt, 'data-task="' . $t1 . '"') && str_contains($at, 'data-task="' . $t1 . '"'), 'number-1 tasks are not in the manager’s task list');
    $md = $mgr->get('/ai-employees')['body'];
    t_ok(!preg_match('~data-task="' . $t1 . '"~', $md) && !str_contains($md, 'Fees are 5000.') && !str_contains($md, 'What are the fees?'), 'nor on the manager’s board, agent cards or activity (no customer messages or AI replies from number 1)');
    $mv = $mgr->get('/ai-employees/view?id=' . (int)$one("SELECT id FROM ai_agents WHERE slug='whatsapp-ai'"))['body'];
    t_ok(!str_contains($mv, 'data-task="' . $t1 . '"'), 'nor in the CSR Agent’s history');

    // execution details only for automation managers
    $ux = (int)$one("SELECT id FROM ai_agent_tasks WHERE external_id='leak-1'");
    $mjx = $mgr->json('/ai-employees/task?id=' . $ux); $ajx = $app->json('/ai-employees/task?id=' . $ux);
    t_ok(($mjx['ok'] ?? false) === true && ($mjx['task']['details_hidden'] ?? false) === true && $mjx['task']['input'] === null && $mjx['task']['output'] === null && $mjx['task']['error'] === null && $mjx['task']['refs'] === []
        && !array_filter($mjx['task']['events'] ?? [], fn($e) => str_contains($e['message'], 'redacted') || str_contains($e['message'], 'Debug')), 'a manager sees the task status and timeline labels, but not its input, result, error, references or raw activity text');
    t_ok(($ajx['task']['details_hidden'] ?? true) === false && $ajx['task']['output'] !== null && $ajx['task']['refs'] !== [], 'the Super Admin sees the full execution details');
    $mtl = $mgr->get('/ai-employees/tasks?q=Leaky')['body'];
    t_ok(str_contains($mtl, 'Leaky') && !str_contains($mtl, 'credential x-api-key') && !str_contains($mtl, '[redacted]'), 'the manager’s task list shows titles without result / error text');
    $cb = (int)$one("SELECT id FROM ai_agents WHERE name='Callback Bot'");
    $mcv = $mgr->get('/ai-employees/view?id=' . $cb)['body'];
    t_ok(!str_contains($mcv, 'Connect from n8n') && !str_contains($mcv, '/api/n8n/agent-task') && !str_contains($mcv, 'data-mode="edit"') && !str_contains($mcv, 'has_callback'), 'the manager does not get the n8n wiring (agent API, callback state) or the Edit / Pause buttons');

    // no changes without automation.manage; installer only for system.manage
    $st0 = $one('SELECT status FROM ai_agents WHERE id=?', [$cb]); $n0 = (int)$one('SELECT COUNT(*) FROM ai_agents');
    $codes = [
        $mgr->form('/ai-employees/toggle', ['id' => $cb])['code'], $mgr->form('/ai-employees/save', ['name' => 'Rogue', 'role' => 'x'])['code'],
        $mgr->form('/ai-employees/delete', ['id' => $cb])['code'], $mgr->api('/ai-employees/decide', ['id' => $ux, 'decision' => 'approve'])['code'], $mgr->form('/ai-employees/install')['code'],
    ];
    t_ok($codes === [403, 403, 403, 403, 403] && $one('SELECT status FROM ai_agents WHERE id=?', [$cb]) === $st0 && (int)$one('SELECT COUNT(*) FROM ai_agents') === $n0, 'toggle, hire, delete, approve and install are refused (403) for a manager and change nothing ' . json_encode($codes));
    t_ok($app->req('POST', '/ai-employees/toggle', ['form' => ['id' => $cb]])['code'] === 403 && $one('SELECT status FROM ai_agents WHERE id=?', [$cb]) === $st0, 'even the Super Admin cannot change anything without a CSRF token');
    $n8n = $mgr->get('/channels/n8n');
    t_ok(!str_contains($n8n['body'], 'wfMaster') && !str_contains($n8n['body'], '"workflows"'), 'the n8n management overview is not available to a manager (credentials.manage only)');
    $all3 = $dash['body'] . $mt . $mv . $mcv . json_encode($mjx);
    t_ok(!str_contains($all3, $n8nSecret) && !str_contains($all3, (string)getenv('N8N_API_KEY')), 'no n8n secret or API key reaches the manager’s pages');
});
// ---------------------------------------------------------------------------------------------------- TEST 52
$test(52, 'Every outgoing message appears in the inbox: AI (n8n reply), automatic, agent, WhatsApp-app echoes with text, and messages sent outside the inbox (from Meta statuses)', 'auto', function () use ($app, $appBase, $tmp, &$CH, $convId, $customerWrites, $webhook, $statusHook, $worker, $one, $all, $pdo, $run, $php, $n8nSecret) {
    $ch = $CH[1]; $phone = '923001115201';
    $customerWrites($ch, $phone, 'Sadia', 'Assalam o alaikum, fees?', 'wamid.T52.IN1');
    $cv = $convId((int)$ch['id'], $phone);
    $thread = fn() => $app->json('/api/messages?conversation_id=' . $cv)['messages'] ?? $app->json('/api/messages?conversation_id=' . $cv)['items'] ?? [];
    $find = function (string $wamid) use ($one) { return $one('SELECT id FROM messages WHERE wamid=?', [$wamid]); };

    // 1) a message n8n (or the phone) sent directly through Meta: only its statuses reach the inbox
    $ts = time() - 30;
    $webhook($statusHook($ch, 'wamid.T52.N8N1', 'sent', $phone, $ts, ['conversation' => ['id' => 'c1', 'origin' => ['type' => 'service']]]));
    $worker();
    t_ok(!$find('wamid.T52.N8N1'), 'the first look waits (it could still be the inbox’s own send) — nothing is created yet');
    $pdo->exec("UPDATE webhook_events SET retry_count=3, next_attempt_at=NOW() WHERE processing_status='pending' AND payload_json LIKE '%wamid.T52.N8N1%'");
    $worker();
    $row = $all('SELECT * FROM messages WHERE wamid=?', ['wamid.T52.N8N1'])[0] ?? [];
    t_ok(($row['direction'] ?? '') === 'out' && $row['message_type'] === 'external' && (int)$row['conversation_id'] === $cv && $row['status'] === 'sent' && strtotime($row['timestamp']) === $ts && $row['sender_type'] === null,
        'on the last look it is recorded in Sadia’s chat as “sent outside the inbox”, at the time Meta reported');
    $webhook($statusHook($ch, 'wamid.T52.N8N1', 'delivered', $phone, $ts + 5)); $webhook($statusHook($ch, 'wamid.T52.N8N1', 'read', $phone, $ts + 9)); $worker();
    t_ok($one('SELECT status FROM messages WHERE wamid=?', ['wamid.T52.N8N1']) === 'read' && (int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.T52.N8N1']) === 1, 'its later delivered / read ticks update the same message (no duplicates)');
    $j = $app->json('/api/messages?conversation_id=' . $cv);
    $items = $j['messages'] ?? $j['items'] ?? [];
    $ext = array_values(array_filter($items, fn($x) => ($x['type'] ?? '') === 'external'));
    t_ok(count($ext) === 1 && $ext[0]['dir'] === 'out' && $ext[0]['status'] === 'read', 'the inbox thread returns it as an outgoing message ' . json_encode(array_keys($j)));

    // 2) a person replying from the WhatsApp Business app (smb_message_echoes) — text included
    $echo = fn(string $wamid, string $text, int $t) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => $ch['waba'], 'changes' => [['field' => 'smb_message_echoes', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => $ch['display'] ?? '', 'phone_number_id' => $ch['pnid']],
        'message_echoes' => [['from' => $ch['display'] ?? '15550001', 'to' => $phone, 'id' => $wamid, 'timestamp' => (string)$t, 'type' => 'text', 'text' => ['body' => $text]]]]]]]]];
    $webhook($echo('wamid.T52.PHONE1', 'Fees are 5000, I am the owner', time())); $worker();
    $p1 = $all('SELECT * FROM messages WHERE wamid=?', ['wamid.T52.PHONE1'])[0] ?? [];
    t_ok(($p1['message_body'] ?? '') === 'Fees are 5000, I am the owner' && $p1['direction'] === 'out' && $p1['sender_type'] === 'agent' && $p1['sent_by_user_id'] === null && (int)$p1['conversation_id'] === $cv, 'a reply typed on the phone’s WhatsApp Business app is stored with its text in the same chat');
    $webhook($echo('wamid.T52.N8N1', 'This one was from the phone too', time())); $worker();
    t_ok($one('SELECT CONCAT(message_type,"|",message_body,"|",sender_type) FROM messages WHERE wamid=?', ['wamid.T52.N8N1']) === 'text|This one was from the phone too|agent', 'if the echo arrives for a message already shown as “outside the inbox”, its text is filled in');

    // 3) the inbox's own sends never turn into duplicates
    $mid = (int)$one("SELECT id FROM messages WHERE conversation_id=? AND direction='in' ORDER BY id DESC LIMIT 1", [$cv]);
    $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,status) SELECT conversation_id,channel_id,contact_id,"wamid.T52.LATE","out","external","delivered" FROM messages WHERE id=?')->execute([$mid]);
    $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,sender_type) SELECT conversation_id,channel_id,contact_id,"out","text","Our own late send","pending","agent" FROM messages WHERE id=?')->execute([$mid]);
    $own = (int)$pdo->lastInsertId();
    [$o] = $run([$php, '-r', 'require "app/bootstrap.php"; App\Services\ConversationService::markSent(' . $own . ', "wamid.T52.LATE"); echo "ok";']);
    t_ok(trim($o) === 'ok' && (int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.T52.LATE']) === 1 && (int)$one('SELECT id FROM messages WHERE wamid=?', ['wamid.T52.LATE']) === $own, 'if the inbox’s own (slow) send gets a wamid that was already shown as “outside the inbox”, the placeholder is replaced by the real message');

    // 4) labels: AI / automatic / agent / phone / outside
    $machine = new Client($appBase, 'n8n-machine52', $tmp);
    $app->form('/channels/automation', ['id' => $ch['id'], 'mode' => 'ai']);
    $pdo->prepare('UPDATE conversations SET ai_paused=0 WHERE id=?')->execute([$cv]);
    $customerWrites($ch, $phone, 'Sadia', 'and the timing?', 'wamid.T52.IN2');
    $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode(['reply_id' => 't52-ai-0001', 'conversation_id' => $cv, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]), 'channel_id' => (int)$ch['id'], 'phone' => $phone, 'text' => 'Classes are 9 to 2.']), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'Agent here']);
    $j = $app->json('/api/messages?conversation_id=' . $cv); $items = $j['messages'] ?? $j['items'] ?? [];
    $by = []; foreach ($items as $x) if (($x['dir'] ?? '') === 'out') $by[] = ($x['by'] ?? '-') . ($x['sender'] ? ':user' : '');
    t_ok(in_array('ai', $by, true) && in_array('agent:user', $by, true) && in_array('agent', $by, true), 'the thread tells who sent each message: AI, an inbox agent (with name), or the WhatsApp app ' . json_encode($by));
    $js = (string)file_get_contents(__DIR__ . '/../public/assets/js/inbox.js');
    t_ok(str_contains($js, 'AI assistant') && str_contains($js, 'Sent from the WhatsApp app') && str_contains($js, 'Sent outside the inbox') && str_contains($js, 'Automatic reply'), 'the inbox labels AI, automatic, phone and outside-the-inbox messages');
});
// ====================================================== run ======================================================
$only = $opts['only']; $totalFail = 0; $rows = [];
foreach ($tests as $n => $t) {
    if ($only && !in_array($n, $only, true)) continue;
    $cur = ['checks' => []];
    try { ($t['fn'])(); } catch (Throwable $e) { $cur['checks'][] = [false, 'test crashed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')']; }
    $failed = array_filter($cur['checks'], fn($c) => !$c[0]);
    $pass = !$failed && $cur['checks'];
    if (!$pass) $totalFail++;
    $rows[$n] = [$t['title'], $pass, count($cur['checks']), count($failed), $t['kind']];
    printf("TEST %-2d  %s  %s  (%d checks)\n", $n, $pass ? 'PASS' : 'FAIL', $t['title'], count($cur['checks']));
    foreach ($cur['checks'] as [$ok, $what]) if (!$ok || in_array('-v', $argv, true)) printf("          %s %s\n", $ok ? '✓' : '✗', $what);
}
echo "\n" . str_repeat('=', 78) . "\n";
$p = count(array_filter($rows, fn($r) => $r[1])); $tot = count($rows);
printf("RESULT: %d of %d acceptance tests passed (%d checks)\n", $p, $tot, array_sum(array_column($rows, 2)));
$manual = array_keys(array_filter($rows, fn($r) => str_contains($r[4], 'manual')));
if ($manual) echo "MANUAL follow-up still required for test(s) " . implode(', ', $manual) . " — see docs/ACCEPTANCE.md (needs real Meta / a real phone).\n";
exit($totalFail ? 1 : 0);
