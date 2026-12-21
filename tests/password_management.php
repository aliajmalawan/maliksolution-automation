<?php
/**
 * Secure agent password management (Agents & Teams → Passwords) — migration 038, admin reset, one-time temporary password, status table,
 * session invalidation, Edit-modal change. Throw-away DB only (APP_ENV=testing, name with a _test segment); nothing real is contacted.
 *
 *   php tests/password_management.php          (DB_PORT may point at a temporary local MariaDB)
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
$keep = in_array('--keep', $argv, true);
$PA = 8386;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_pwmgmt')) . '_pwmgmt_test';
$dbUser = (string)(getenv('DB_USER') ?: 'root'); $dbPass = (string)(getenv('DB_PASS') ?: '');
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', $dbName) || !in_array((string)(getenv('DB_HOST') ?: '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: this runner only works against an isolated test environment (APP_ENV=testing, local DB server, database name with a _test segment).\n"); exit(3);
}
$rand = fn(int $n = 16) => bin2hex(random_bytes($n));
$tmp = sys_get_temp_dir() . '/pwm_' . $rand(4); mkdir($tmp, 0775, true);
$PW = 'Start-Pass-' . $rand(4) . '!Aa1';
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => "http://127.0.0.1:$PA", 'APP_KEY' => $rand(24), 'APP_DEBUG' => 'false', 'FORCE_HTTPS' => 'false', 'TRUSTED_PROXIES' => '',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => getenv('DB_PORT') ?: '3306', 'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
    'META_APP_SECRET' => $rand(16), 'WEBHOOK_VERIFY_TOKEN' => $rand(12), 'N8N_WEBHOOK_URL' => '', 'N8N_AI_TASKS_WEBHOOK_URL' => '', 'N8N_WEBHOOK_SECRET' => '',
]);
foreach ($env as $k => $v) putenv("$k=$v");
$php = PHP_BINARY; $procs = [];
$admin = new PDO('mysql:host=127.0.0.1;port=' . (int)$env['DB_PORT'] . ';charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
echo "Password management\n  database: $dbName (throw-away) · app :$PA\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '038_')) exit("Migrations failed:\n$mig\n");
$pdo = new PDO("mysql:host=127.0.0.1;port={$env['DB_PORT']};dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
$exec = function (string $sql, array $a = []) use ($pdo) { $pdo->prepare($sql)->execute($a); return (int)$pdo->lastInsertId(); };

$procs[] = proc_open([$php, '-S', "127.0.0.1:$PA", $root . '/tests/router.php'], [0 => ['file', 'NUL', 'r'], 1 => ['file', "$tmp/app.out", 'w'], 2 => ['file', "$tmp/app.err", 'w']], $pp, $root, $env);
for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init("http://127.0.0.1:$PA/login"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); }
if (!$up) exit("app server did not start\n");

function http(string $method, string $url, array $o = []): array
{
    $ch = curl_init($url); $h = $o['headers'] ?? [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method]);
    if (isset($o['jar'])) curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $o['jar'], CURLOPT_COOKIEFILE => $o['jar']]);
    if (isset($o['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['form']));
    if ($h) curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $head = substr((string)$r, 0, $size); $body = substr((string)$r, $size);
    return ['code' => $code, 'body' => $body, 'head' => $head, 'json' => json_decode($body, true), 'loc' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : ''];
}
function strong_enough(string $p): bool { return (bool)preg_match('/[A-Za-z]/', $p) && (bool)preg_match('/\d/', $p) && !preg_match('/[0O1lI|]/', $p); }
$APP = "http://127.0.0.1:$PA";
$pass = 0; $fail = 0; $group = '';
function g(string $n): void { global $group; $group = $n; echo "\n$n\n"; }
function t(bool $c, string $what): void { global $pass, $fail, $group; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what   [$group]\n"; } }

// ---- fixtures -------------------------------------------------------------------------------------------------------------------
$mkUser = function (string $key, string $role, bool $mustChange = false, ?string $email = null) use ($exec, $PW): int {
    return $exec("INSERT INTO users (name,email,password,role_id,status,must_change_password,presence,last_seen_at,created_at,password_changed_at) VALUES (?,?,?,(SELECT id FROM roles WHERE name=?),'active',?,'online',NOW(),NOW(),?)",
        ["U $key", $email ?? "$key@example.test", password_hash($PW, PASSWORD_DEFAULT), $role, $mustChange ? 1 : 0, $mustChange ? null : date('Y-m-d H:i:s')]);
};
$U = ['root' => $mkUser('root', 'super_admin'), 'adm' => $mkUser('adm', 'admin'), 'mgr' => $mkUser('mgr', 'manager'), 'ag1' => $mkUser('ag1', 'agent'), 'ag2' => $mkUser('ag2', 'agent'),
      'newag' => $mkUser('newag', 'agent', true), 'adm2' => $mkUser('adm2', 'admin')];
$U['prot'] = (int)$one("SELECT id FROM users WHERE email='admin@maliksolution.com'") ?: $mkUser('prot', 'super_admin', false, 'admin@maliksolution.com');
$S = [];
$login = function (string $key, ?string $password = null) use (&$S, $APP, $PW, $tmp): void {
    $jar = "$tmp/jar_$key.txt"; @unlink($jar);
    $r = http('GET', "$APP/login", ['jar' => $jar]); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    http('POST', "$APP/login", ['jar' => $jar, 'form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => "$key@example.test", 'password' => $password ?? $PW]]);
    $page = http('GET', "$APP/settings", ['jar' => $jar]); preg_match('/name="csrf-token" content="([^"]+)"/', $page['body'], $m2);
    $S[$key] = ['jar' => $jar, 'csrf' => html_entity_decode($m2[1] ?? '')];
};
foreach (['root', 'adm', 'adm2', 'mgr', 'ag1', 'ag2'] as $k) $login($k);
$get = fn(string $who, string $path) => http('GET', "$APP$path", ['jar' => $S[$who]['jar']]);
$post = fn(string $who, string $path, array $f, bool $csrf = true) => http('POST', "$APP$path", ['jar' => $S[$who]['jar'], 'form' => ($csrf ? ['_csrf' => $S[$who]['csrf']] : []) + $f]);
$status = fn(string $who) => http('GET', "$APP/agents/password-status", ['jar' => $S[$who]['jar'], 'headers' => ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']]);
$row = fn(int $id) => $all('SELECT * FROM users WHERE id=?', [$id])[0];
$tempOf = fn(array $r): ?string => preg_match('/id="tempPw" value="([^"]+)"/', $r['body'], $m) ? html_entity_decode($m[1]) : null;
$byId = fn(array $items, int $id) => array_values(array_filter($items, fn($i) => $i['id'] === $id))[0] ?? null;
$h0 = array_column($all('SELECT id,password FROM users'), 'password', 'id');

// ---- 1. migration ---------------------------------------------------------------------------------------------------------------
g('Migration 038');
$cols = array_column($all('SHOW COLUMNS FROM users'), 'Field');
t(in_array('password_reset_at', $cols, true) && in_array('password_reset_by', $cols, true), 'users.password_reset_at and users.password_reset_by exist');
t(!array_filter($cols, fn($c) => preg_match('/plain|temp|clear|secret/i', $c)), 'no plaintext / temporary-password column exists on users');
t($one("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='users' AND CONSTRAINT_NAME='fk_users_pwreset_by'") == 1, 'reset-by is a foreign key to users');
t($one('SELECT COUNT(*) FROM users WHERE password_reset_at IS NOT NULL OR password_reset_by IS NOT NULL') == 0, 'existing accounts keep NULL reset columns (the migration resets nothing)');
$again = $run([$php, 'database/migrate.php']);
t(!preg_match('/error|exception/i', $again) && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='038_password_reset_tracking.php'") === 1, 'running the migrator again is a no-op (idempotent)');
$mf = file_get_contents($root . '/database/migrations/038_password_reset_tracking.php');
$mf = preg_replace('~/\*.*?\*/~s', '', $mf);
t(!preg_match('/UPDATE\s+`?users|DELETE\s+FROM|DROP\s|TRUNCATE/i', $mf), 'the migration only adds columns and a key (no UPDATE, DELETE or DROP)');

// ---- 2. authorization -----------------------------------------------------------------------------------------------------------
g('Authorization');
foreach (['ag1', 'mgr'] as $who) {
    t($get($who, '/agents?tab=passwords')['code'] === 403, "$who cannot open the Passwords tab");
    t($status($who)['code'] === 403, "$who cannot read the status feed");
    $r = $post($who, '/agents/reset-password', ['id' => $U['ag2']]);
    t($r['code'] === 403 && $row($U['ag2'])['password'] === $h0[$U['ag2']], "$who cannot reset a password (403, hash unchanged)");
}
$page = $get('adm', '/agents?tab=passwords');
t($page['code'] === 200 && str_contains($page['body'], 'id="pwTable"'), 'admin opens the Passwords tab');
$items = $status('adm')['json']['items'] ?? [];
t($items && !array_filter($items, fn($i) => $i['role'] !== 'agent' && $i['id'] !== $U['adm']), 'admin sees agent accounts (plus their own row), no other account');
t(!array_filter($items, fn($i) => in_array($i['role'], ['super_admin', 'manager'], true) || ($i['role'] === 'admin' && $i['id'] !== $U['adm'])), 'admin does not see managers, other admins or super admins');
$itemsRoot = $status('root')['json']['items'] ?? [];
t(count(array_unique(array_column($itemsRoot, 'role'))) === 4, 'super admin sees all four roles');
t(($byId($itemsRoot, $U['root'])['can_reset'] ?? true) === false, 'no reset action for your own account');
t(($byId($itemsRoot, $U['prot'])['can_reset'] ?? true) === false, 'no reset action for the protected primary Super Admin');
t(($byId($itemsRoot, $U['adm'])['can_reset'] ?? false) === true, 'super admin may reset an admin');
t(($byId($items, $U['ag1'])['can_reset'] ?? false) === true, 'admin may reset an agent');
foreach (['mgr', 'adm2'] as $v) {
    $r = $post('adm', '/agents/reset-password', ['id' => $U[$v]]);
    t($r['code'] === 403 && $row($U[$v])['password'] === $h0[$U[$v]], "admin cannot reset a $v account (403, hash unchanged)");
}
$r = $post('root', '/agents/reset-password', ['id' => $U['root']]);
t($r['code'] === 302 && $row($U['root'])['password'] === $h0[$U['root']] && $tempOf($r) === null, 'resetting yourself is refused (use Settings → Change password)');
$r = $post('root', '/agents/reset-password', ['id' => $U['prot']]);
t($r['code'] === 302 && $row($U['prot'])['password_reset_at'] === null && $tempOf($r) === null, 'the protected Super Admin cannot be reset');
$r = $post('root', '/agents/reset-password', ['id' => 999999]);
t($r['code'] === 302 && $tempOf($r) === null, 'an unknown user id is refused');

// ---- 3. CSRF / method -----------------------------------------------------------------------------------------------------------
g('CSRF and method');
$r = $post('adm', '/agents/reset-password', ['id' => $U['ag2']], false);
t($r['code'] === 403 && $row($U['ag2'])['password'] === $h0[$U['ag2']] && $tempOf($r) === null, 'POST without a CSRF token is rejected and changes nothing');
$r = http('POST', "$APP/agents/reset-password", ['jar' => $S['adm']['jar'], 'form' => ['_csrf' => 'forged', 'id' => $U['ag2']]]);
t($r['code'] === 403 && $row($U['ag2'])['password'] === $h0[$U['ag2']], 'a forged CSRF token is rejected');
$r = $get('adm', '/agents/reset-password?id=' . $U['ag2']);
t($r['code'] >= 400 && $row($U['ag2'])['password'] === $h0[$U['ag2']] && $tempOf($r) === null, 'a GET never resets a password');
$r = http('POST', "$APP/agents/reset-password", ['form' => ['_csrf' => 'x', 'id' => $U['ag2']]]);
t($r['code'] !== 200 && $row($U['ag2'])['password'] === $h0[$U['ag2']], 'an unauthenticated POST does nothing');

// ---- 4. the reset ---------------------------------------------------------------------------------------------------------------
g('Reset: one-time temporary password');
$oldSession = $S['ag1'];
t($get('ag1', '/settings')['code'] === 200, 'the target is signed in before the reset');
$before = $row($U['ag1']);
$r = $post('adm', '/agents/reset-password', ['id' => $U['ag1']]);
$temp = $tempOf($r);
t($r['code'] === 200 && $temp !== null, 'admin gets the one-time page with a temporary password');
t($temp !== null && strlen($temp) >= 16 && strong_enough($temp), 'the temporary password is 16+ characters with letters and digits (unambiguous alphabet)');
t(preg_match('/Cache-Control:[^\r\n]*no-store/i', $r['head']) === 1 && preg_match('/Pragma:\s*no-cache/i', $r['head']) === 1, 'response carries Cache-Control: no-store and Pragma: no-cache');
t(preg_match('/Referrer-Policy:\s*no-referrer/i', $r['head']) === 1, 'response sends Referrer-Policy: no-referrer');
t($temp !== null && !str_contains($r['head'], $temp), 'the password is not in any response header or cookie');
t($r['loc'] === '', 'no redirect: the password is not carried through a URL or flash message');
$after = $row($U['ag1']);
t($after['password'] !== $before['password'] && str_starts_with($after['password'], '$') && $after['password'] !== $temp, 'only a hash is stored (different from the old hash and from the plaintext)');
t($temp !== null && password_verify($temp, $after['password']) && !password_verify($PW, $after['password']), 'the temporary password verifies against the hash; the old password no longer does');
t((int)$after['must_change_password'] === 1 && $after['presence'] === 'offline', 'must_change_password=1 and presence offline');
$resetDelta = $after['password_reset_at'] ? strtotime($after['password_reset_at'] . ' UTC') - time() : null;   // the app writes its own configured timezone: compare modulo whole hours
$resetRes = $resetDelta === null ? null : (($resetDelta % 3600) + 3600) % 3600;
t((int)$after['password_reset_by'] === $U['adm'] && $resetRes !== null && ($resetRes < 30 || $resetRes > 3570) && abs($resetDelta) < 14 * 3600 + 60, 'who and when are recorded (reset_by = the admin, reset_at = now)');
t($after['password_changed_at'] === $before['password_changed_at'], 'password_changed_at is not touched by an admin reset (only the user choosing a password sets it)');
$leaks = [];
foreach (array_column($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM), 0) as $tbl) {
    foreach ($pdo->query("SELECT * FROM `$tbl`")->fetchAll() as $rw) if ($temp !== null && str_contains(json_encode($rw), $temp)) { $leaks[] = $tbl; break; }
}
t($leaks === [], 'the plaintext appears in no database table' . ($leaks ? ' (' . implode(',', $leaks) . ')' : ''));
$files = array_merge(glob(sys_get_temp_dir() . '/sess_*') ?: [], glob($root . '/storage/logs/*') ?: [], glob("$tmp/*") ?: []);
$hit = array_filter($files, fn($f) => is_file($f) && $temp !== null && str_contains((string)@file_get_contents($f), $temp));
t(!$hit, 'the plaintext appears in no session file, application log or server output');
$st = $status('adm'); $sj = json_encode($st['json']);
t($temp !== null && !str_contains($st['body'], $temp) && !str_contains($sj, '$2y$') && !preg_match('/"(password|password_hash|hash|temp|temp_password|plaintext)"/i', $sj), 'the status feed contains no password, hash or temporary value');
$pg = $get('adm', '/agents?tab=passwords');
t($temp !== null && !str_contains($pg['body'], $temp) && !str_contains($pg['body'], '$2y$'), 'the Passwords tab never shows the password or a hash');
$gone = $post('adm', '/agents/reset-password', ['id' => 0]);
t($tempOf($gone) === null, 'asking again does not reveal the earlier password');
$r = http('GET', "$APP/settings", ['jar' => $oldSession['jar']]);
t($r['code'] === 302 && str_contains($r['loc'], '/login'), "the target's existing session is ended after the reset");
$r = http('GET', "$APP/api/unread", ['jar' => $oldSession['jar'], 'headers' => ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']]);
t(in_array($r['code'], [401, 302], true), 'the old session also fails API calls');
$exec("INSERT INTO login_attempts (ip,email,success) VALUES ('127.0.0.1','ag2@example.test',0),('127.0.0.1','ag2@example.test',0),('127.0.0.1','ag2@example.test',0)");
$post('adm', '/agents/reset-password', ['id' => $U['ag2']]);
t((int)$one("SELECT COUNT(*) FROM login_attempts WHERE email='ag2@example.test'") === 0, 'the failed-login lockout of the account is cleared by a reset');
sleep(2);
$login('ag1', $PW);
t($get('ag1', '/settings')['code'] === 302, 'login with the OLD password fails');
$login('ag1', $temp);
t($get('ag1', '/settings')['code'] === 200, 'login with the temporary password works (the new session is not ended by the reset it came from)');
$r = $get('ag1', '/inbox');
t($r['code'] === 302 && str_contains($r['loc'], '/settings'), 'the temporary password only reaches Settings: everything else redirects to the forced password change');
$page = $get('ag1', '/settings'); preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
http('POST', "$APP/settings/password", ['jar' => $S['ag1']['jar'], 'form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'current_password' => $temp, 'new_password' => 'short', 'new_password2' => 'short']]);
t((int)$row($U['ag1'])['must_change_password'] === 1, 'a weak new password is refused and the flag stays');
$NEW = 'Chosen-Pass-' . $rand(4) . 'Zz9';
http('POST', "$APP/settings/password", ['jar' => $S['ag1']['jar'], 'form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'current_password' => $temp, 'new_password' => $NEW, 'new_password2' => $NEW]]);
$final = $row($U['ag1']);
t((int)$final['must_change_password'] === 0 && $final['password_changed_at'] !== null && password_verify($NEW, $final['password']), 'after the user chooses a password: flag cleared, password_changed_at set');
t($get('ag1', '/inbox')['code'] === 200, "the user's session survives their own password change");
$it = $byId($status('adm')['json']['items'] ?? [], $U['ag1']);
t(($it['first_login'] ?? '') === 'completed' && ($it['reset_required'] ?? true) === false, 'status: first-login completed, reset no longer required');

// ---- 5. status table ------------------------------------------------------------------------------------------------------------
g('Status table');
$its = $status('adm')['json']['items'] ?? [];
$n = $byId($its, $U['newag']); $a2 = $byId($its, $U['ag2']); $a1 = $byId($its, $U['ag1']);
t(($n['first_login'] ?? '') === 'pending' && ($n['reset_required'] ?? true) === false, 'a new account that never chose a password: first-login Pending, no reset required');
t(($a2['reset_required'] ?? false) === true && ($a2['reset_by'] ?? '') === 'U adm', 'a reset account: Reset required = yes, shows who reset it');
t(($a1['changed_fmt'] ?? null) !== null && ($a1['login_fmt'] ?? null) !== null, 'password last changed and last sign-in are shown');
t($a1 !== null && !array_intersect(array_keys($a1), ['password', 'hash']), 'feed rows have no password / hash field');
$pg = $get('adm', '/agents?tab=passwords')['body'];
t(str_contains($pg, 'Pending') && preg_match('~<form method="post" action="[^"\']*/agents/reset-password"[^>]*data-confirm=~', $pg) === 1, 'the table renders status badges and a confirmed Reset button');
t(str_contains($pg, "App.realtime.watch('password-status'") && str_contains($pg, '/agents/password-status'), 'the tab refreshes through the existing App.realtime polling');
t(str_contains($pg, 'name="_csrf"'), 'each reset form carries a CSRF token');
t(str_contains($pg, '>Passwords</a>') || str_contains($pg, 'Passwords</a>'), 'Passwords is a tab inside Agents & Teams');
t(!str_contains($get('adm', '/agents')['body'], 'id="pwTable"'), 'the status table is only on the Passwords tab');

// ---- 6. Edit User modal ---------------------------------------------------------------------------------------------------------
g('Edit User no longer takes Agent passwords');
$view = file_get_contents($root . '/resources/views/agents/index.php');
t(str_contains($view, "JSON.parse(b.dataset.agent).role === 'agent'") && str_contains($view, 'f.password.disabled = self || agentEdit'), 'the modal hides and disables the password field for Agent accounts');
$hAg = $row($U['ag2'])['password'];
$post('adm', '/agents/update', ['id' => $U['ag2'], 'name' => 'U ag2', 'email' => 'ag2@example.test', 'role' => 'agent', 'status' => 'active', 'password' => 'Typed-Pass-9912xx']);
t($row($U['ag2'])['password'] === $hAg, 'a hand-typed password for an Agent is rejected server-side even with a forged form');
$post('adm', '/agents/update', ['id' => $U['ag2'], 'name' => 'U ag2 renamed', 'email' => 'ag2@example.test', 'role' => 'agent', 'status' => 'active']);
t($row($U['ag2'])['name'] === 'U ag2 renamed' && $row($U['ag2'])['password'] === $hAg, 'editing an agent without a password still works and leaves the password alone');
$hm = $row($U['mgr'])['password'];
$post('root', '/agents/update', ['id' => $U['mgr'], 'name' => 'U mgr', 'email' => 'mgr@example.test', 'role' => 'manager', 'status' => 'active', 'password' => 'Typed-Pass-4471yy']);
$m = $row($U['mgr']);
t($m['password'] !== $hm && (int)$m['must_change_password'] === 1 && (int)$m['password_reset_by'] === $U['root'], 'non-agent roles keep the existing behaviour and the reset is recorded');
$post('adm', '/agents', ['name' => 'Brand New', 'email' => 'brandnew@example.test', 'role' => 'agent', 'status' => 'active', 'password' => 'Initial-Temp-77aa']);
t((int)$one("SELECT must_change_password FROM users WHERE email='brandnew@example.test'") === 1, 'Add User still creates an agent with an initial temporary password that must be changed');

// ---- 7. dashboard card ----------------------------------------------------------------------------------------------------------
g('Dashboard');
$d = $get('adm', '/');
t($d['code'] === 200 && str_contains($d['body'], 'Must change password') && str_contains($d['body'], '/agents?tab=passwords'), 'the admin dashboard shows the "Must change password" card');
$ag = $get('ag2', '/');
t(!str_contains($ag['body'], 'Must change password'), 'agents do not see the card');

// ---- 8. migration not applied (current state of the local database) ---------------------------------------------------------------
g('Graceful without migration 038');
$rb = file_get_contents($root . '/database/rollback/038_password_reset_tracking_down.sql');
foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $rb)))) as $sql) $pdo->exec($sql);
$cols = array_column($all('SHOW COLUMNS FROM users'), 'Field');
t(!in_array('password_reset_at', $cols, true) && !in_array('password_reset_by', $cols, true) && (int)$one("SELECT COUNT(*) FROM migrations WHERE name='038_password_reset_tracking.php'") === 0, 'the rollback removes both columns and the migration record');
t($get('adm', '/agents')['code'] === 200 && $get('adm', '/')['code'] === 200 && $get('adm2', '/inbox')['code'] === 200, 'sessions, the Users tab and the dashboard keep working');
$pg = $get('adm', '/agents?tab=passwords');
t($pg['code'] === 200 && str_contains($pg['body'], 'migration <b>038</b>') && !preg_match('~<form method="post" action="[^"\']*/agents/reset-password"~', $pg['body']), 'the Passwords tab shows the status table, a "migration 038 not applied" notice and no Reset button');
$j = $status('adm')['json'];
t(($j['ready'] ?? true) === false && count($j['items'] ?? []) > 0 && !array_filter($j['items'], fn($i) => $i['can_reset']), 'the status feed still works and reset is disabled');
$hx = $row($U['newag'])['password'];
$r = $post('adm', '/agents/reset-password', ['id' => $U['newag']]);
t($r['code'] === 302 && $tempOf($r) === null && $row($U['newag'])['password'] === $hx, 'a reset request is refused and changes nothing');
$post('root', '/agents/update', ['id' => $U['mgr'], 'name' => 'U mgr', 'email' => 'mgr@example.test', 'role' => 'manager', 'status' => 'active', 'password' => 'Typed-Pass-5582zz']);
t(!password_verify('Typed-Pass-4471yy', $row($U['mgr'])['password']) && password_verify('Typed-Pass-5582zz', $row($U['mgr'])['password']), 'Edit User for non-agent roles still works without the columns');
$run([$php, 'database/migrate.php']);
t((int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by')") === 2, 'applying 038 again restores the feature');

// ---- 9. rate limit (last: it uses up the administrator's allowance) -----------------------------------------------------------------
g('Rate limit');
$codes = [];
for ($i = 0; $i < 13; $i++) $codes[] = $post('root', '/agents/reset-password', ['id' => $U['ag2']])['code'];
t($codes[0] === 200 && in_array(429, $codes, true), 'resets are rate limited per administrator (429 after the allowance)');
$limited = $post('root', '/agents/reset-password', ['id' => $U['ag2']]);
t($limited['code'] === 429 && $tempOf($limited) === null, 'a throttled request shows no password');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
