<?php
/**
 * CSR Agent (PHP side): approved knowledge, conversation context, classification records, escalation and AI pause.
 * Throw-away DB; no Meta, no n8n and no Claude is contacted (the actions are called the way n8n calls them, with the shared secret).
 *
 *   php tests/csr_agent.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
chdir($root);
require_once __DIR__ . '/n8n_guard.php';
$keep = in_array('--keep', $argv, true);
$PA = 8308; $PM = 8307; $PN = 8309;
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string)(getenv('DB_NAME') ?: 'awan_aiemp')) . '_csr_test';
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
echo "AI Employees · CSR Agent\n  database: $dbName (throw-away) · app :$PA · n8n test double :$PN\n";
$admin->exec("DROP DATABASE IF EXISTS `$dbName`"); $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mig = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, '032_')) exit("Migrations failed:\n$mig\n");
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
$mkConv = function (string $name, string $wa, string $mode = 'ai', string $notes = '', string $email = '') use ($exec, $pdo, $CH): array {
    $ct = $exec('INSERT INTO contacts (wa_id,name,email,notes,created_at) VALUES (?,?,?,?,NOW())', [$wa, $name, $email ?: null, $notes ?: null]);
    $cv = $exec("INSERT INTO conversations (channel_id,contact_id,status,created_at) VALUES (?,?, 'open', NOW())", [$CH['A']['id'], $ct]);
    return ['conv' => $cv, 'contact' => $ct];
};
$seq = 0;
$msg = function (array $c, string $dir, string $sender, string $text, string $type = 'text') use ($exec, $CH, &$seq) {
    $seq++;
    return $exec("INSERT INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,sender_type,timestamp) VALUES (?,?,?,?,?,?,?,'sent',?, NOW() - INTERVAL ? SECOND)",
        [$c['conv'], $CH['A']['id'], $c['contact'], 'wamid.T' . $seq, $dir, $type, $text, $sender, 1000 - $seq]);
};
$kn = fn() => $all('SELECT id,status,version FROM csr_knowledge ORDER BY id');
$save = fn(string $who, array $f) => $web($who, 'POST', '/ai-employees/csr/knowledge', $f);
$ids = fn(array $r) => array_column($r['json']['entries'] ?? [], 'id');

g('Install and access');
t($has = (int)$one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('csr_knowledge','csr_interactions')") === 2, 'migration 030 created the knowledge table and the interaction log');
t($act('csr_knowledge', ['query' => 'hours'], 'wrong-secret')['code'] === 401 && http('POST', "$APP/api/n8n/action", ['json' => ['action' => 'csr_context', 'params' => ['conversation_id' => 1]]])['code'] === 401, 'the CSR actions need the n8n shared secret: a wrong or missing X-Awan-Signature is refused (401)');
$la = $act('list_actions');
t($la['code'] === 200 && isset($la['json']['actions']['csr_knowledge'], $la['json']['actions']['csr_context'], $la['json']['actions']['csr_record'], $la['json']['actions']['escalate']), 'list_actions tells the AI about csr_knowledge, csr_context, csr_record and the existing escalate');
t($web('mgrA', 'GET', '/ai-employees/csr')['code'] === 403 && $web('agA', 'GET', '/ai-employees/csr')['code'] === 403 && $web('adm', 'GET', '/ai-employees/csr')['code'] === 200, 'only administrators can open the CSR knowledge page');
t($save('mgrA', ['title' => 'Sneaky', 'body' => 'A manager must not write company answers.'])['code'] === 403 && !$kn(), 'a manager cannot add knowledge (403, nothing stored)');

g('Approved knowledge only, written by one person and approved by another');
$r = $save('adm', ['title' => 'Office hours', 'category' => 'company', 'lang' => 'any', 'keywords' => 'timing hours open waqt khulta وقت کھلتا', 'body' => 'Our office is open Monday to Saturday, 9 am to 6 pm Pakistan time.', 'source_ref' => 'Company handbook p.2']);
$k1 = (int)($kn()[0]['id'] ?? 0);
t($r['code'] === 302 && count($kn()) === 1 && $kn()[0]['status'] === 'draft' && (int)$kn()[0]['version'] === 1, 'a new entry is saved as a draft (version 1)');
$q = $act('csr_knowledge', ['query' => 'what are your office hours']);
t($q['code'] === 200 && $q['json']['found'] === false && $q['json']['entries'] === [] && str_contains($q['json']['if_not_found'], 'escalate'), 'a draft is never given to the AI: found=false, with the instruction to say so and escalate');
$r = $web('adm', 'POST', '/ai-employees/csr/approve', ['id' => $k1]);
t($r['code'] === 403 && $kn()[0]['status'] === 'draft' && (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='csr.knowledge_self_approval_refused'") === 1, 'the author cannot approve their own text (403, still a draft, attempt audit-logged)');
t($web('mgrA', 'POST', '/ai-employees/csr/approve', ['id' => $k1])['code'] === 403 && $kn()[0]['status'] === 'draft', 'a manager cannot approve either');
$r = $web('root', 'POST', '/ai-employees/csr/approve', ['id' => $k1]);
$row = $all('SELECT * FROM csr_knowledge WHERE id=?', [$k1])[0];
t($r['code'] === 302 && $row['status'] === 'approved' && (int)$row['approved_by'] === $U['root'] && $row['approved_at'] !== null, 'a different administrator approves it: status, approver and time are stored');
t((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action IN ('csr.knowledge_create','csr.knowledge_approve')") === 2, 'create and approve are audit-logged');

g('Matching in English, Roman Urdu and Urdu; nothing is invented');
$en = $act('csr_knowledge', ['query' => 'What are your office hours?']);
t($en['json']['found'] === true && $ids($en) === [$k1] && $en['json']['entries'][0]['answer'] === 'Our office is open Monday to Saturday, 9 am to 6 pm Pakistan time.', 'English question → the approved entry, with exactly its approved wording');
$ro = $act('csr_knowledge', ['query' => 'aap ka office kab khulta hai? waqt batain']);
t($ids($ro) === [$k1], 'Roman Urdu question → the same entry (matched through its Roman Urdu search words)');
$ur = $act('csr_knowledge', ['query' => 'آپ کا دفتر کب کھلتا ہے، وقت بتائیں']);
t($ids($ur) === [$k1], 'Urdu-script question → the same entry');
$no = $act('csr_knowledge', ['query' => 'How much is the premium plan per month?']);
t($no['json']['found'] === false && $no['json']['entries'] === [], 'a question nobody wrote an answer for returns nothing: no price, feature or policy is made up');
t(str_contains($no['json']['rules'], 'ONLY') && str_contains($no['json']['if_not_found'], 'Never guess'), 'every reply carries the rules: answer only from the entries, never guess, escalate when unanswered');
t($act('csr_knowledge', [])['code'] === 422 && $act('csr_knowledge', ['query' => '   '])['code'] === 422, 'an empty question is refused (422)');
$r = $save('adm', ['title' => 'Refund policy', 'category' => 'policy', 'keywords' => 'refund return paisa wapas', 'body' => 'Refunds are possible within 7 days of purchase if the software was not activated.']);
$k2 = (int)($all('SELECT id FROM csr_knowledge WHERE title=?', ['Refund policy'])[0]['id'] ?? 0);
$web('root', 'POST', '/ai-employees/csr/approve', ['id' => $k2]);
$mix = $act('csr_knowledge', ['query' => 'refund policy and office hours', 'limit' => 5]);
t(count($mix['json']['entries'] ?? []) === 2 && $ids($act('csr_knowledge', ['query' => 'refund policy and office hours', 'limit' => 1])) !== [] && count($ids($act('csr_knowledge', ['query' => 'refund policy and office hours', 'limit' => 1]))) === 1, 'several matches are ranked and the limit is honoured');

g('Editing, archiving and secrets');
$web('adm', 'POST', '/ai-employees/csr/knowledge', ['id' => $k1, 'title' => 'Office hours', 'category' => 'company', 'lang' => 'any', 'keywords' => 'timing hours open waqt khulta وقت کھلتا', 'body' => 'Our office is open Monday to Friday, 9 am to 5 pm Pakistan time.', 'source_ref' => 'Company handbook p.2']);
$row = $all('SELECT * FROM csr_knowledge WHERE id=?', [$k1])[0];
t($row['status'] === 'draft' && (int)$row['version'] === 2 && $row['approved_by'] === null && !$ids($act('csr_knowledge', ['query' => 'office hours'])), 'changing an approved entry makes it a draft again (version 2): the old approval no longer covers the new wording and the AI stops using it');
$web('adm', 'POST', '/ai-employees/csr/knowledge', ['id' => $k1, 'title' => 'Office hours', 'category' => 'company', 'lang' => 'any', 'keywords' => 'timing hours open waqt khulta وقت کھلتا', 'body' => 'Our office is open Monday to Friday, 9 am to 5 pm Pakistan time.', 'source_ref' => 'Company handbook p.2']);
t((int)$all('SELECT version FROM csr_knowledge WHERE id=?', [$k1])[0]['version'] === 2, 'saving without a change does not create a new version');
$web('root', 'POST', '/ai-employees/csr/approve', ['id' => $k1]);
t($act('csr_knowledge', ['query' => 'office hours'])['json']['entries'][0]['answer'] === 'Our office is open Monday to Friday, 9 am to 5 pm Pakistan time.', 'after a second person approves it the AI gets the new wording');
$web('adm', 'POST', '/ai-employees/csr/archive', ['id' => $k2]);
t(!$ids($act('csr_knowledge', ['query' => 'refund policy'])) && $all('SELECT status FROM csr_knowledge WHERE id=?', [$k2])[0]['status'] === 'archived', 'an archived entry is no longer used');
$before = count($kn());
$web('adm', 'POST', '/ai-employees/csr/knowledge', ['title' => 'Server login', 'body' => 'Use Authorization: Bearer abcdefghijklmnop1234567890 to log in to the server.', 'category' => 'general']);
t(count($kn()) === $before, 'text that contains a token or credential is refused: nothing is stored');
$web('adm', 'POST', '/ai-employees/csr/knowledge', ['title' => '<script>alert(1)</script> trial', 'body' => 'Plain text answer for the escaping check.', 'category' => 'general']);
$pg = $web('adm', 'GET', '/ai-employees/csr')['body'];
t(!str_contains($pg, '<script>alert(1)') && str_contains($pg, '&lt;script&gt;alert(1)'), 'titles and answers are escaped on the page (no script injection)');
t(str_contains($pg, 'data-self-approval-note') && str_contains($pg, 'another administrator approves it'), 'the page tells the author that somebody else must approve their draft');
t($web('adm', 'POST', '/ai-employees/csr/knowledge', ['title' => 'x', 'body' => 'too short title'])['code'] === 302 && count($kn()) === $before + 1, 'a title that is too short is refused (only the escaping-check entry was added)');

g('Conversation context: privacy, takeover and not repeating');
$A = $mkConv('Sana', '923001110001', 'ai', 'INTERNAL-CONTACT-NOTE staff only', 'sana@example.test');
$B = $mkConv('Other Customer', '923001110002');
$msg($A, 'in', 'customer', 'Salam, mera software start nahi ho raha');
$msg($A, 'out', 'ai', 'Walaikum assalam! Kya aap error ka message bata sakti hain?');
$msg($A, 'in', 'customer', 'Error code 505, my token is Authorization: Bearer abcdefghijklmnop1234567890');
$msg($A, 'out', 'ai', 'Please restart the app and check your internet connection.');
$msg($B, 'in', 'customer', 'OTHER-CUSTOMER-SECRET-MESSAGE');
$exec('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)', [$A['conv'], 'INTERNAL-NOTE-DO-NOT-SHOW']);
$cx = $act('csr_context', ['conversation_id' => $A['conv']]);
$js = $cx['body'];
t($cx['code'] === 200 && count($cx['json']['turns']) === 4 && array_column($cx['json']['turns'], 'from') === ['customer', 'assistant', 'customer', 'assistant'], 'context returns the conversation in order, with who said what (customer / assistant)');
t(!str_contains($js, 'INTERNAL-NOTE-DO-NOT-SHOW') && !str_contains($js, 'INTERNAL-CONTACT-NOTE') && !str_contains($js, 'sana@example.test') && !str_contains($js, '923001110001') && !str_contains($js, 'OTHER-CUSTOMER-SECRET-MESSAGE'), 'no internal note, contact note, e-mail, phone number or other customer\'s message is exposed');
t(!str_contains($js, 'abcdefghijklmnop1234567890'), 'a token typed by the customer is masked before it is handed to the AI');
t($cx['json']['ai_may_reply'] === true && count($cx['json']['recent_ai_replies']) === 2 && str_contains($cx['json']['guidance'], 'Do not repeat'), 'the AI is told what it already said, so it does not repeat itself');
$pdo->exec('UPDATE conversations SET ai_paused=1, ai_paused_reason="agent_takeover" WHERE id=' . (int)$A['conv']);
$cx = $act('csr_context', ['conversation_id' => $A['conv']])['json'];
t($cx['ai_may_reply'] === false && $cx['ai_blocked_reason'] === 'paused' && str_contains($cx['guidance'], 'Do NOT reply'), 'human takeover / AI pause is respected: ai_may_reply=false and the AI is told not to reply');
$pdo->exec('UPDATE conversations SET ai_paused=0, ai_paused_reason=NULL WHERE id=' . (int)$A['conv']);
$pdo->exec('UPDATE whatsapp_channels SET automation_mode="rules" WHERE id=' . (int)$CH['A']['id']);
$cx = $act('csr_context', ['conversation_id' => $A['conv']])['json'];
t($cx['ai_may_reply'] === false && $cx['ai_blocked_reason'] === 'automation_mode_not_ai', 'a number that is not in AI mode never gets an AI answer');
$pdo->exec('UPDATE whatsapp_channels SET automation_mode="ai" WHERE id=' . (int)$CH['A']['id']);
$pdo->exec('UPDATE conversations SET assigned_agent_id=' . (int)$U['agA'] . ' WHERE id=' . (int)$A['conv']);
$cx = $act('csr_context', ['conversation_id' => $A['conv']])['json'];
t($cx['human_involved'] === true && $cx['ai_may_reply'] === true, 'an assigned agent is shown as human_involved, but assignment alone is routing: the existing rule (only an explicit takeover pauses the AI) is unchanged');
$msg($A, 'out', 'agent', 'Hi, this is Ali from support, I am checking.');
$cx = $act('csr_context', ['conversation_id' => $A['conv'], 'limit' => 2])['json'];
t(count($cx['turns']) === 2 && $cx['turns'][1]['from'] === 'human_agent', 'the limit is honoured and a person\'s message is labelled human_agent');
t($act('csr_context', ['conversation_id' => 999999])['code'] === 404 && $act('csr_context', [])['code'] === 422, 'unknown conversation → 404, missing id → 422');

g('Recording how answers were classified');
$base = ['conversation_id' => $A['conv'], 'intent' => 'troubleshooting', 'category' => 'technical', 'language' => 'roman_ur', 'outcome' => 'asked_followup', 'confidence' => 80, 'topic' => 'software does not start'];
$r1 = $act('csr_record', ['reply_id' => 'r-1', 'knowledge_ids' => [$k1, $k1, 0], 'note' => 'asked for the error code'] + $base);
t($r1['code'] === 200 && $r1['json']['recorded'] === true, 'a classification is recorded');
$r2 = $act('csr_record', ['reply_id' => 'r-1'] + $base);
t($r2['code'] === 200 && $r2['json']['duplicate'] === true && (int)$one('SELECT COUNT(*) FROM csr_interactions WHERE conversation_id=?', [$A['conv']]) === 1, 'the same reply_id sent twice is stored once (n8n retries are safe)');
$row = $all('SELECT * FROM csr_interactions WHERE reply_id="r-1"')[0];
t($row['intent'] === 'troubleshooting' && $row['lang'] === 'roman_ur' && $row['knowledge_ids'] === (string)$k1 && !array_key_exists('message_body', $row) && !str_contains(json_encode($row), 'Salam'), 'the record holds the labels and the knowledge ids only: no customer text is copied into it');
t($act('csr_record', ['reply_id' => 'x', 'intent' => 'hack'] + $base)['code'] === 422 && $act('csr_record', ['reply_id' => 'x', 'outcome' => 'maybe'] + $base)['code'] === 422 && $act('csr_record', ['reply_id' => 'x', 'confidence' => 150] + $base)['code'] === 422
   && $act('csr_record', $base)['code'] === 422 && $act('csr_record', ['reply_id' => 'x', 'conversation_id' => 999999] + $base)['code'] === 422, 'invalid intent / outcome / confidence, a missing reply_id or an unknown conversation are refused (422)');
$act('csr_record', ['reply_id' => 'r-2', 'intent' => 'complaint', 'category' => 'complaint', 'outcome' => 'escalated', 'language' => 'en', 'topic' => 'late refund', 'note' => 'token Authorization: Bearer abcdefghijklmnop1234567890'] + $base);
$act('csr_record', ['reply_id' => 'r-3', 'outcome' => 'no_knowledge', 'topic' => 'premium plan price', 'language' => 'ur'] + $base);
$act('csr_record', ['reply_id' => 'r-4', 'outcome' => 'answered', 'intent' => 'company_info', 'category' => 'general'] + $base);
t(!str_contains((string)$one('SELECT note FROM csr_interactions WHERE reply_id="r-2"'), 'abcdefghijklmnop1234567890'), 'a secret placed in a note is masked before it is stored');
$cx = $act('csr_context', ['conversation_id' => $A['conv']])['json'];
t(count($cx['already_handled']) === 4 && $cx['already_handled'][1]['outcome'] === 'escalated', 'the context tells the AI what was already handled in this conversation (intent, outcome, topic)');
$pg = $web('adm', 'GET', '/ai-employees/csr')['body'];
t(str_contains($pg, '<b>4</b> answers recorded') && str_contains($pg, 'escalation rate <b>25%</b>') && str_contains($pg, 'premium plan price') && str_contains($pg, 'roman_ur') && str_contains($pg, 'complaint'), 'the page reports the real numbers: 4 answers, 25% escalated, the unanswered topic and the languages');

g('Escalation and takeover work together with the existing actions');
$mgrNote = (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$B['conv']]);
$e = $act('escalate', ['conversation_id' => $B['conv'], 'reason' => 'Customer is angry about a double charge']);
$cxb = $act('csr_context', ['conversation_id' => $B['conv']])['json'];
t($e['code'] === 200 && $cxb['ai_may_reply'] === false && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$B['conv']]) === 1 && (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$B['conv']]) === $mgrNote + 2, 'escalate hands the chat to a human: the AI is paused, two notes are left for the agent (the escalation and, since Phase 7, the handover summary), and csr_context now says the AI may not reply');
$rb = $act('csr_record', ['conversation_id' => $B['conv'], 'reply_id' => 'esc-1', 'intent' => 'complaint', 'category' => 'complaint', 'outcome' => 'escalated', 'language' => 'en', 'topic' => 'double charge']);
t($rb['json']['recorded'] === true, 'the escalation is recorded for reporting');

g('Knowledge base: subjects, verified starter drafts, approval, no cross-customer data');
$drafts = App\Services\CsrStarterKnowledge::drafts();
$nTopics = count(App\Services\CsrStarterKnowledge::TOPICS);
t((int)$one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='csr_knowledge' AND COLUMN_NAME='topic'") === 1 && $nTopics === 9, 'migration 032 added the subject (topic) column; the nine required subjects exist');
$page = $web('adm', 'GET', '/ai-employees/csr')['body'];
t(str_contains($page, 'What the assistant can answer about') && str_contains($page, 'Add starter drafts') && str_contains($page, 'The owner must provide'), 'the admin page shows subject coverage and what the owner must still supply');
$cov0 = App\Services\CsrAgentService::coverage();
t(count($cov0) === 9 && !array_filter($cov0, fn($c) => $c['needs'] === ''), 'coverage lists all nine subjects');
$before = (int)$one('SELECT COUNT(*) FROM csr_knowledge');
t($web('mgrA', 'POST', '/ai-employees/csr/starter')['code'] === 403 && $web('agA', 'POST', '/ai-employees/csr/starter')['code'] === 403 && (int)$one('SELECT COUNT(*) FROM csr_knowledge') === $before, 'a manager and an agent cannot import starter drafts (403)');
$web('adm', 'POST', '/ai-employees/csr/starter');
$added = (int)$one('SELECT COUNT(*) FROM csr_knowledge') - $before;
t($added === count($drafts) && (int)$one("SELECT COUNT(*) FROM csr_knowledge WHERE source_ref LIKE 'starter:%' AND status='draft'") === count($drafts), 'the starter import adds every verified entry as a DRAFT (nothing is approved automatically)');
$web('adm', 'POST', '/ai-employees/csr/starter');
t((int)$one('SELECT COUNT(*) FROM csr_knowledge') === $before + count($drafts), 'importing again adds nothing (idempotent)');
$q = $act('csr_knowledge', ['query' => 'my window expired and I cannot send a message, template needed'])['json'];
t($q['found'] === false && $q['entries'] === [], 'starter drafts are never given to the AI before they are approved');
$all24 = (int)$one("SELECT id FROM csr_knowledge WHERE title='Why a normal reply is not possible after 24 hours'");
t($web('adm', 'POST', '/ai-employees/csr/approve', ['id' => $all24])['code'] === 403 && $one('SELECT status FROM csr_knowledge WHERE id=?', [$all24]) === 'draft', 'the administrator who imported the drafts cannot approve them (four-eyes)');
$web('root', 'POST', '/ai-employees/csr/approve', ['id' => $all24]);
$q = $act('csr_knowledge', ['query' => 'my window expired and I cannot send a message, template needed'])['json'];
t($q['found'] === true && str_contains($q['entries'][0]['answer'], '24 hours') && $one('SELECT status FROM csr_knowledge WHERE id=?', [$all24]) === 'approved', 'after a different administrator approves it, the assistant can answer from it');
$cov = App\Services\CsrAgentService::coverage();
t($cov['whatsapp']['approved'] === 1 && $cov['whatsapp']['draft'] === 2 && $cov['account_login']['draft'] === 3 && $cov['eduportal']['draft'] === 2, 'coverage counts approved and draft entries per subject');
$gaps = [];
foreach (['billing', 'malik_solution', 'escalation'] as $gap) $gaps[] = $cov[$gap]['approved'] + $cov[$gap]['draft'];
t(array_sum($gaps) === 0, 'billing, company description and human-contact subjects have NO entries: nothing was invented for them');
$bodies = implode("\n", array_map(fn($d) => $d['title'] . ' ' . $d['body'], $drafts));
t(!preg_match('/(\bPKR\b|\bRs\.?\s?\d|\$\s?\d|\bUSD\b|\d{9,}|@[a-z0-9-]+\.[a-z]{2,}|https?:\/\/)/i', $bodies), 'the starter text contains no price, phone number, e-mail address or link');
t(!array_filter($drafts, fn($d) => trim($d['source']) === '' || !str_starts_with($d['source'], 'starter:')), 'every starter entry names the repository document or code it was taken from');
$ed = $save('adm', ['id' => $all24, 'title' => 'Why a normal reply is not possible after 24 hours', 'body' => $one('SELECT body FROM csr_knowledge WHERE id=?', [$all24]), 'keywords' => $one('SELECT keywords FROM csr_knowledge WHERE id=?', [$all24]), 'source_ref' => $one('SELECT source_ref FROM csr_knowledge WHERE id=?', [$all24]), 'category' => 'software', 'lang' => 'en', 'topic' => 'unified_inbox']);
t($one('SELECT topic FROM csr_knowledge WHERE id=?', [$all24]) === 'unified_inbox' && $one('SELECT status FROM csr_knowledge WHERE id=?', [$all24]) === 'approved', 'changing only the subject label keeps an approved entry approved');
$bad = $save('adm', ['title' => 'Bad topic entry', 'body' => 'Some text that is long enough.', 'topic' => 'weather']);
t((int)$one("SELECT COUNT(*) FROM csr_knowledge WHERE title='Bad topic entry'") === 0, 'an unknown subject is refused');
// customer privacy: customer data never becomes knowledge, and one customer's chat is never returned for another
$X = $mkConv('Customer X', '923009990001'); $Y = $mkConv('Customer Y', '923009990002');
$msg($X, 'in', 'customer', 'My secret invoice code is ZEBRA-4471-QX and my email is x.private@example.test');
$msg($Y, 'in', 'customer', 'Hello, what are your timings?');
$sx = json_encode($act('csr_knowledge', ['query' => 'ZEBRA-4471-QX invoice code private'])['json']);
t(!str_contains($sx, 'ZEBRA') && !str_contains($sx, 'x.private'), 'a search can never return a customer\'s message: knowledge is company text only');
$cy = json_encode($act('csr_context', ['conversation_id' => $Y['conv']])['json']);
t(!str_contains($cy, 'ZEBRA') && !str_contains($cy, 'x.private') && !str_contains($cy, '923009990001') && !str_contains($cy, 'Customer X'), 'the context for customer Y contains nothing from customer X');
$cdb = json_encode($all('SELECT * FROM csr_knowledge'));
t(!str_contains($cdb, 'ZEBRA') && !str_contains($cdb, 'x.private') && !str_contains($cdb, '923009990001'), 'no customer data is stored in the knowledge table');

g('Scope of this change');
$git = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- ' . $a));
t(protected_changed($root, 'app/Controllers/N8nController.php app/Services/ConversationService.php app/Services/WebhookService.php app/Controllers/AuthController.php public/webhooks public/index.php') === '' && password_change_is_approved($root) && n8n_change_is_approved($root), 'no protected file changed (N8nService, N8nController, ConversationService, WebhookService, AuthController, AgentController, webhooks, index.php)');
t(!str_contains((string)@file_get_contents("$tmp/app.out") . (string)@file_get_contents("$tmp/app.out.err"), substr($SECRET, 0, 14)), 'the shared secret never appears in the app server output');
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);