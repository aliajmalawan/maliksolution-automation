<?php
/**
 * n8n connection saved from Integrations → n8n (each setting saved on its own). Throw-away DB; nothing real is contacted.
 *
 *   php tests/n8n_settings.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8355; $PM = 8354; $PN = 8356;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_n8nset_test';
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
echo "AI Employees · agent status\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '027_')) exit("Migrations failed:\n$mig\n");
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

// ---- n8n connection saved from the web page -------------------------------------------------------------------------------------
use App\Models\Setting;
use App\Services\N8nService;
$fresh = fn() => Setting::set([]);   // drop this process's settings cache after the app server changed something
$envSecret = (string)$env['N8N_WEBHOOK_SECRET']; $envUrl = (string)$env['N8N_WEBHOOK_URL'];
$val = fn(string $k) => (string)$one('SELECT svalue FROM settings WHERE skey=?', [$k]);
$save = function (string $who, array $f, ?string $csrf = null) use ($APP, &$S, $fresh) {
    $r = http('POST', "$APP/integrations/n8n/connection", ['jar' => $S[$who]['jar'], 'form' => ['_csrf' => $csrf ?? $S[$who]['csrf']] + $f]); $fresh(); return $r;
};
$page = fn(string $who) => http('GET', "$APP/integrations/n8n", ['jar' => $S[$who]['jar']]);
$in = fn(string $secret) => http('POST', "$APP/api/n8n/action", ['json' => ['action' => 'list_actions'], 'headers' => ['X-Awan-Signature: ' . $secret]])['code'];

$set = fn(string $who, string $field, string $value = '', array $more = []) => $save($who, ['field' => $field, 'value' => $value] + $more);
$snap = fn() => $all("SELECT skey, svalue FROM settings WHERE skey LIKE 'n8n\\_%' AND svalue<>'' ORDER BY skey");
$envAi = (string)$env['N8N_AI_TASKS_WEBHOOK_URL'];

g('Nothing saved: .env is used');
t(N8nService::url() === $envUrl && N8nService::secret() === $envSecret && N8nService::sources() === ['url' => 'env', 'secret' => 'env'], 'URL and secret come from the environment');
t(N8nService::aiTasksUrl() === $envAi && N8nService::apiUrl() === '' && N8nService::apiKey() === '', 'AI-task and API settings come from the environment');
t($in($envSecret) === 200, 'n8n can call the Inbox with the .env secret');
$html = $page('root')['body'];
t(str_contains($html, 'id="n8nSettingsModal"') && str_contains($html, 'Edit settings') && !str_contains($html, $envSecret), 'a Super Admin sees the editor, without the secret in it');
foreach (['N8N_WEBHOOK_URL', 'N8N_WEBHOOK_SECRET', 'N8N_AI_TASKS_WEBHOOK_URL', 'N8N_API_URL', 'N8N_API_KEY'] as $name) t(str_contains($html, ">$name</code>"), "there is a row for $name");
t(!str_contains($page('adm')['body'], 'id="n8nSettingsModal"'), 'an Admin does not see it');

g('Who may save');
$set('adm', 'webhook_url', 'https://other.example/webhook/x');
$set('adm', 'secret', str_repeat('a', 32));
$set('agA', 'api_url', 'https://other.example');
$save('root', ['field' => 'webhook_url', 'value' => 'https://other.example/webhook/x'], 'wrong-token');
t($snap() === [], 'Admin, agent and a bad CSRF token store nothing');

g('Each setting is saved on its own');
$r = $set('root', 'webhook_url', 'https://computech.example.test/webhook/awan-inbox-csr-events/');
t($r['code'] === 302 && N8nService::url() === 'https://computech.example.test/webhook/awan-inbox-csr-events' && N8nService::secret() === $envSecret, 'webhook URL saved, secret untouched');
$new = 'Saved-Secret_' . bin2hex(random_bytes(12));
$set('root', 'secret', $new);
t(N8nService::secret() === $new && N8nService::sources() === ['url' => 'saved', 'secret' => 'saved'] && str_contains(N8nService::url(), 'computech'), 'secret saved, URL untouched');
t($val('n8n_secret_enc') !== '' && !str_contains($val('n8n_secret_enc'), $new), 'the secret is stored encrypted');
t($in($new) === 200 && $in($envSecret) === 401, 'incoming n8n calls must now use the saved secret');
$set('root', 'ai_tasks_url', 'https://computech.example.test/webhook/nora-ai-tasks');
t(N8nService::aiTasksUrl() === 'https://computech.example.test/webhook/nora-ai-tasks', 'AI-task webhook saved');
t(App\Services\AiTaskCommandService::config()[0] === 'ok', 'the Command Center uses the saved AI-task webhook');
$key = 'n8n_api_' . bin2hex(random_bytes(20));
$set('root', 'api_url', 'https://computech.example.test/');
$set('root', 'api_key', $key);
t(N8nService::apiUrl() === 'https://computech.example.test' && N8nService::apiKey() === $key && !str_contains($val('n8n_api_key_enc'), $key), 'API URL saved; API key saved encrypted');
t(App\Services\N8nApiService::problem() === null, 'the management API accepts the saved values');
$html = $page('root')['body'];
t(!str_contains($html, $new) && !str_contains($html, $key) && str_contains($html, 'nora-ai-tasks'), 'the page shows URLs but never the secret or API key');
t((int)$one('SELECT COUNT(*) FROM audit_logs WHERE action=?', ['n8n.connection']) === 5 && (int)$one('SELECT COUNT(*) FROM audit_logs WHERE details LIKE ? OR details LIKE ?', ["%$new%", "%$key%"]) === 0, 'every change is audit-logged without secrets');
t(!str_contains(redact_secrets("boom $new $key"), $new) && !str_contains(redact_secrets("boom $key"), $key), 'saved secret and API key are redacted from logs');
$reveal = http('POST', "$APP/dashboard/n8n-secret", ['jar' => $S['root']['jar'], 'headers' => ['X-CSRF-Token: ' . $S['root']['csrf'], 'Accept: application/json']]);
t(($reveal['json']['secret'] ?? '') === $new, 'Show / Copy gives the Super Admin the saved secret for n8n');

g('Refused input changes nothing');
$before = $snap();
foreach ([['nope', 'x', 'unknown setting'], ['webhook_url', 'computech', 'not a URL'], ['webhook_url', 'ftp://x.example/webhook/a', 'other scheme'], ['webhook_url', 'https://u:p@x.example/webhook/a', 'credentials in URL'],
          ['webhook_url', 'https://x.example/webhook-test/a', 'test URL'], ['webhook_url', 'https://x.example/webhook/a?b=1', 'query string'], ['webhook_url', 'https://x.example', 'no /webhook/ path'],
          ['webhook_url', 'https://computech.example.test/webhook/nora-ai-tasks', 'the AI-task webhook'], ['ai_tasks_url', 'https://computech.example.test/webhook/awan-inbox-csr-events', 'the Master webhook'],
          ['ai_tasks_url', 'https://other.example/webhook/awan-inbox-csr-events', 'the Master path elsewhere'], ['secret', 'short', 'short secret'], ['secret', 'aaaaaaaaaaaaaaaa bbbb', 'secret with a space'],
          ['api_url', 'computech', 'bad API URL'], ['api_key', 'short', 'short API key'], ['api_key', '', 'empty value']] as [$field, $value, $why]) {
    $set('root', $field, $value);
    t($snap() === $before, "refused: $why");
}

g('Waiting AI tasks need a confirmation');
$set('root', 'ai_tasks_url', '', ['reset' => '1']);
t(N8nService::aiTasksUrl() === $envAi, 'removing the saved value falls back to .env');
$agent = (int)$one('SELECT id FROM ai_agents ORDER BY id LIMIT 1');
$cols = $all('SHOW COLUMNS FROM ai_task_requests'); $row = ['status' => 'queued', 'dispatch_status' => 'not_configured', 'agent_id' => $agent];
foreach ($cols as $c) if (!isset($row[$c['Field']]) && $c['Null'] === 'NO' && $c['Default'] === null && !str_contains($c['Extra'], 'auto_increment'))
    $row[$c['Field']] = preg_match('/int|decimal/', $c['Type']) ? $U['root'] : (preg_match('/date|time/', $c['Type']) ? date('Y-m-d H:i:s') : substr(bin2hex(random_bytes(16)), 0, 32));
$exec('INSERT INTO ai_task_requests (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
t(str_contains($page('root')['body'], 'name="confirm_queue"'), 'the page warns that tasks are waiting');
$set('root', 'ai_tasks_url', 'https://computech.example.test/webhook/nora-ai-tasks');
t($val('n8n_ai_tasks_url') === '', 'refused without the confirmation');
$set('root', 'ai_tasks_url', 'https://computech.example.test/webhook/nora-ai-tasks', ['confirm_queue' => '1']);
t($val('n8n_ai_tasks_url') !== '', 'saved after confirming');

g('Generate, unreadable secret, reset');
$set('root', 'secret', '', ['generate' => '1']);
$gen = N8nService::secret();
t(preg_match('/^[0-9a-f]{64}$/', $gen) === 1 && $gen !== $new && $in($gen) === 200, 'a generated secret is saved and works');
$enc = $val('n8n_secret_enc');
Setting::set(['n8n_secret_enc' => base64_encode(random_bytes(60))]);
t(N8nService::secret() === '' && !N8nService::configured() && $in($envSecret) === 503, 'a secret that cannot be decrypted fails closed (no silent fallback to .env)');
Setting::set(['n8n_secret_enc' => $enc]);
foreach (['secret', 'webhook_url', 'api_url', 'api_key'] as $field) $set('root', $field, '', ['reset' => '1']);
t(N8nService::url() === $envUrl && N8nService::secret() === $envSecret && N8nService::apiKey() === '' && $in($envSecret) === 200, 'removing the saved values returns to .env');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
