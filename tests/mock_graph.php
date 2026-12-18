<?php
/**
 * TEST DOUBLE of Meta's WhatsApp Cloud API (Graph API) — used ONLY by tests/acceptance.php, bound to 127.0.0.1.
 *
 * It is not a fake "success" machine: it enforces the rules Meta enforces, so a mix-up in the application fails here too:
 *   - every call needs "Authorization: Bearer <token>" and the token must belong to the phone number / WABA addressed (else 401, code 190)
 *   - media uploaded for one phone number cannot be sent from another
 *   - free-form messages are refused (131047) when the customer last wrote more than 24 h ago; templates must exist and be APPROVED
 *   - every request is recorded (phone number, token hint, recipient, type, body) so tests can assert exactly what was sent from where
 *
 * Run:  php -S 127.0.0.1:8097 tests/mock_graph.php        State directory: env MOCK_STATE
 */
$stateDir = getenv('MOCK_STATE') ?: sys_get_temp_dir() . '/awan_mock_graph';
@mkdir($stateDir . '/media', 0775, true);
$method = $_SERVER['REQUEST_METHOD'];
$path = preg_replace('#^/v\d+(\.\d+)?#', '', (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$seg = array_values(array_filter(explode('/', $path), 'strlen'));
$bodyRaw = (string)file_get_contents('php://input');
$json = json_decode($bodyRaw, true);

// ---- state (registry.json) with a lock so parallel requests cannot corrupt it -------------------------------------------
function state_update(string $dir, callable $fn) {
    $fh = fopen($dir . '/registry.json', 'c+'); flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $s = $raw ? json_decode($raw, true) : ['numbers' => [], 'templates' => [], 'media' => [], 'inbound' => [], 'subscribed' => [], 'counter' => 0];
    $res = $fn($s);
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($s)); fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    return $res;
}
function reply($code, $data) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($data); exit; }
function meta_error(int $http, int $code, string $msg, array $extra = []) { reply($http, ['error' => ['message' => $msg, 'type' => 'OAuthException', 'code' => $code, 'fbtrace_id' => 'MOCK'] + $extra]); }
function logline(string $dir, array $e) { file_put_contents($dir . '/log.jsonl', json_encode($e + ['t' => microtime(true)]) . "\n", FILE_APPEND | LOCK_EX); }

// ---- control channel for the test runner -------------------------------------------------------------------------------
if (($seg[0] ?? '') === '__control') {
    $act = $seg[1] ?? '';
    if ($act === 'reset') { foreach (glob($stateDir . '/media/*') as $f) @unlink($f); @unlink($stateDir . '/registry.json'); @unlink($stateDir . '/log.jsonl'); reply(200, ['ok' => true]); }
    if ($act === 'log') { $l = is_file($stateDir . '/log.jsonl') ? array_map(fn($x) => json_decode($x, true), array_filter(explode("\n", file_get_contents($stateDir . '/log.jsonl')))) : []; reply(200, $l); }
    if ($act === 'register') { state_update($stateDir, function (&$s) use ($json) { $s['numbers'][$json['pnid']] = ['token' => $json['token'], 'waba' => $json['waba'], 'display' => $json['display'], 'name' => $json['name']]; }); reply(200, ['ok' => true]); }
    if ($act === 'inbound') { state_update($stateDir, function (&$s) use ($json) { $s['inbound'][$json['pnid'] . '|' . $json['to']] = $json['ts'] ?? time(); }); reply(200, ['ok' => true]); }
    if ($act === 'templates') { state_update($stateDir, function (&$s) use ($json) { $s['templates'][$json['waba']] = $json['list']; }); reply(200, ['ok' => true]); }
    if ($act === 'media') { // an inbound media file that a customer "sent": registered so the app can download it with the right token
        file_put_contents($stateDir . '/media/' . $json['id'], base64_decode($json['b64']));
        state_update($stateDir, function (&$s) use ($json) { $s['media'][$json['id']] = ['pnid' => $json['pnid'], 'mime' => $json['mime'], 'size' => strlen(base64_decode($json['b64'])), 'sha256' => hash('sha256', base64_decode($json['b64']))]; });
        reply(200, ['ok' => true]);
    }
    if ($act === 'edu_leads') { file_put_contents($stateDir . '/edu_leads.json', json_encode($json)); @unlink($stateDir . '/edu_log.jsonl'); @unlink($stateDir . '/edu_idem.json'); @unlink($stateDir . '/edu_mode.json'); reply(200, ['ok' => true]); }
    if ($act === 'edu_mode') { file_put_contents($stateDir . '/edu_mode.json', json_encode($json)); reply(200, ['ok' => true]); }
    if ($act === 'edu_log') { reply(200, is_file($stateDir . '/edu_log.jsonl') ? array_map('json_decode', array_filter(explode("\n", file_get_contents($stateDir . '/edu_log.jsonl')))) : []); }
    reply(404, ['error' => 'unknown control action']);
}

// ---- EduPortal REST API double (the real API's envelope, headers and error codes: /health /me /leads …) --------------------------------------
if (($seg[0] ?? '') === 'eduportal') {
    $mf = $stateDir . '/edu_mode.json';
    $takeMode = function (string $k) use ($mf) {      // consume one "fail the next N requests" token, atomically
        if (!is_file($mf)) return false;
        $fh = fopen($mf, 'c+'); flock($fh, LOCK_EX);
        $m = json_decode(stream_get_contents($fh) ?: '{}', true) ?: []; $hit = ($m[$k] ?? 0) > 0;
        if ($hit) { $m[$k]--; ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($m)); }
        flock($fh, LOCK_UN); fclose($fh); return $hit;
    };
    $mode = is_file($mf) ? (json_decode(file_get_contents($mf), true) ?: []) : [];
    header('X-RateLimit-Limit: 120'); header('X-RateLimit-Remaining: ' . (int)($mode['remaining'] ?? 100)); header('X-RateLimit-Reset: ' . (time() + (int)($mode['reset_in'] ?? 30)));
    $rid = 'req_' . bin2hex(random_bytes(6));
    $ok = fn($code, $data, $meta = []) => reply($code, ['success' => true, 'message' => 'Data retrieved successfully', 'data' => $data, 'meta' => $meta + ['request_id' => $rid, 'api_version' => 'v1']]);
    $err = fn($code, $ec, $msg, $extra = []) => reply($code, ['success' => false, 'message' => $msg, 'error_code' => $ec, 'request_id' => $rid] + $extra);
    $goodKey = 'ep_live_abcd1234_' . str_repeat('a', 64);
    $given = preg_match('/^Bearer (.+)$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $mm) ? $mm[1] : '';
    $ep = $seg[3] ?? '';
    file_put_contents($stateDir . '/edu_log.jsonl', json_encode(['method' => $method, 'path' => $path, 'query' => $_SERVER['QUERY_STRING'] ?? '', 'auth_ok' => hash_equals($goodKey, $given), 'has_key_in_url' => str_contains($_SERVER['REQUEST_URI'], 'ep_live'),
        'idem' => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null, 'ct' => $_SERVER['CONTENT_TYPE'] ?? null, 'ua' => $_SERVER['HTTP_USER_AGENT'] ?? null]) . "\n", FILE_APPEND | LOCK_EX);
    if ($ep === 'health') $ok(200, ['status' => 'ok']);
    if ($takeMode('slow')) { sleep(2); }
    if ($takeMode('fail503')) $err(503, 'INTERNAL_ERROR', 'Service unavailable.');
    if ($takeMode('rate429')) { header('Retry-After: ' . (int)($mode['retry_after'] ?? 1)); $err(429, 'RATE_LIMIT_EXCEEDED', 'Rate limit of 120 requests per minute exceeded.'); }
    if (!hash_equals($goodKey, $given)) $err(401, 'INVALID_CREDENTIALS', 'The API key is invalid.');
    $leadsFile = $stateDir . '/edu_leads.json';
    $all = is_file($leadsFile) ? json_decode(file_get_contents($leadsFile), true) : [];
    if ($ep === 'me') $ok(200, ['key_id' => '1', 'key_prefix' => 'ep_live_abcd1234', 'name' => 'Awan Inbox key', 'application' => 'Malik Solution Unified Inbox', 'status' => 'active', 'expires_at' => '2027-12-01T00:00:00+05:00',
        'rate_limit_per_minute' => 120, 'permissions' => ['leads' => ($mode['leads_perm'] ?? ['read' => true, 'create' => true, 'update' => true, 'delete' => false])]]);
    if ($ep === 'leads' && ($seg[4] ?? '') === '' && $method === 'GET') {
        if (isset($_GET['sort']) && !in_array($_GET['sort'], ['created_at', 'updated_at', 'institute_name', 'status'], true)) $err(422, 'INVALID_PARAMETER', 'Invalid sort field.', ['errors' => ['sort' => 'Not allowed.']]);
        if (isset($mode['fail_page']) && (int)($_GET['page'] ?? 1) === (int)$mode['fail_page'] && $takeMode('fail_page_times')) $err(503, 'INTERNAL_ERROR', 'Service unavailable.');
        $sk = $_GET['sort'] ?? 'updated_at'; $dir = ($_GET['order'] ?? 'desc') === 'asc' ? 1 : -1;
        usort($all, fn($a, $b) => $dir * strcmp((string)($a[$sk] ?? $a['updated_at']), (string)($b[$sk] ?? $b['updated_at'])) ?: $dir * ((int)$a['id'] <=> (int)$b['id']));
        $per = max(1, min(100, (int)($_GET['per_page'] ?? 25))); $page = max(1, (int)($_GET['page'] ?? 1));
        $all = array_values(array_filter($all, fn($l) => empty($l['archived'])));
        $ok(200, array_slice($all, ($page - 1) * $per, $per), ['page' => $page, 'per_page' => $per, 'total' => count($all), 'total_pages' => (int)ceil(count($all) / $per)]);
    }
    if ($ep === 'leads' && ($seg[4] ?? '') !== '' && $method === 'GET') {
        foreach ($all as $l) if ((string)$l['id'] === $seg[4]) $ok(200, $l);
        $err(404, 'LEAD_NOT_FOUND', 'Lead not found.');
    }
    if ($ep === 'leads' && ($seg[4] ?? '') === '' && $method === 'POST') {
        if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) $err(415, 'UNSUPPORTED_MEDIA_TYPE', 'Send the body as JSON with Content-Type: application/json.');
        $idem = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null; $idf = $stateDir . '/edu_idem.json';
        $store = is_file($idf) ? json_decode(file_get_contents($idf), true) : [];
        if ($idem && isset($store[$idem])) { header('Idempotency-Replayed: true'); $ok(201, $store[$idem]); }
        $miss = array_values(array_filter(['institute_name', 'contact_name', 'whatsapp_full'], fn($f) => empty($json[$f])));
        if ($miss) $err(422, 'VALIDATION_FAILED', 'One or more fields are invalid.', ['errors' => array_fill_keys($miss, 'This field is required.')]);
        $lead = ['id' => 1000 + count($all), 'status' => 'new', 'archived' => false, 'created_at' => date('c'), 'updated_at' => date('c')] + $json;
        $all[] = $lead; file_put_contents($leadsFile, json_encode($all));
        if ($idem) { $store[$idem] = $lead; file_put_contents($idf, json_encode($store)); }
        file_put_contents($stateDir . '/edu_log.jsonl', json_encode(['created' => $lead['id']]) . "\n", FILE_APPEND | LOCK_EX);
        $ok(201, $lead);
    }
    $err(404, 'NOT_FOUND', 'Not found.');
}

// ---- authentication -----------------------------------------------------------------------------------------------------
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = preg_match('/^Bearer (.+)$/', $auth, $m) ? $m[1] : '';
$S = state_update($stateDir, fn(&$s) => $s);
$tokenMatches = fn(string $pnid) => isset($S['numbers'][$pnid]) && $token !== '' && hash_equals($S['numbers'][$pnid]['token'], $token);
$entry = ['method' => $method, 'path' => $path, 'token_hint' => $token !== '' ? substr($token, -4) : null, 'http' => 200];
$deny = function (string $why = 'Invalid OAuth access token - Cannot parse access token') use ($stateDir, $entry) { logline($stateDir, $entry + ['denied' => $why, 'http' => 401]); meta_error(401, 190, $why); };

// ---- media download (the CDN URL handed out by GET /{media-id}) --------------------------------------------------------
if (($seg[0] ?? '') === '__dl' && isset($seg[1])) {
    $mid = $seg[1]; $md = $S['media'][$mid] ?? null;
    if (!$md) { logline($stateDir, $entry + ['http' => 404]); reply(404, ['error' => 'gone']); }
    if (!$tokenMatches($md['pnid'])) $deny();
    logline($stateDir, $entry + ['kind' => 'media_download', 'pnid' => $md['pnid'], 'media' => $mid]);
    header('Content-Type: ' . $md['mime']); readfile($stateDir . '/media/' . $mid); exit;
}

$first = $seg[0] ?? '';
$second = $seg[1] ?? '';

// ---- POST /{phone_number_id}/messages ----------------------------------------------------------------------------------
if ($method === 'POST' && $second === 'messages' && isset($S['numbers'][$first])) {
    $pnid = $first;
    if (!$tokenMatches($pnid)) $deny();
    $to = preg_replace('/\D/', '', (string)($json['to'] ?? ''));
    $type = (string)($json['type'] ?? '');
    $e = $entry + ['kind' => 'message', 'pnid' => $pnid, 'to' => $to, 'type' => $type, 'payload' => $json];
    if (($json['messaging_product'] ?? '') === 'whatsapp' && ($json['status'] ?? '') === 'read') { logline($stateDir, $e + ['kind' => 'mark_read']); reply(200, ['success' => true]); }
    if (($json['messaging_product'] ?? '') !== 'whatsapp' || strlen($to) < 8) { logline($stateDir, $e + ['http' => 400]); meta_error(400, 100, 'Invalid parameter'); }

    if ($type === 'template') {
        $waba = $S['numbers'][$pnid]['waba']; $found = null;
        foreach ($S['templates'][$waba] ?? [] as $t) if ($t['name'] === ($json['template']['name'] ?? '') && $t['language'] === ($json['template']['language']['code'] ?? '')) $found = $t;
        if (!$found || strtoupper($found['status']) !== 'APPROVED') { logline($stateDir, $e + ['http' => 400]); meta_error(400, 132001, 'Template name does not exist in the translation', ['error_data' => ['details' => 'template not found or not approved']]); }
    } else {
        if (!in_array($type, ['text', 'image', 'document', 'audio', 'video'], true)) { logline($stateDir, $e + ['http' => 400]); meta_error(400, 100, 'Unsupported message type'); }
        if ($type === 'text' && trim((string)($json['text']['body'] ?? '')) === '') { logline($stateDir, $e + ['http' => 400]); meta_error(400, 100, 'Text body is required'); }
        if ($type !== 'text') { // media must have been uploaded for THIS phone number
            $mid = (string)($json[$type]['id'] ?? '');
            if (!isset($S['media'][$mid]) || $S['media'][$mid]['pnid'] !== $pnid) { logline($stateDir, $e + ['http' => 400]); meta_error(400, 131053, 'Media upload error: media id not found for this phone number'); }
        }
        $last = $S['inbound'][$pnid . '|' . $to] ?? 0; // 24-hour customer service window
        if (time() - (int)$last > 86400) {
            logline($stateDir, $e + ['http' => 400, 'denied' => '131047']);
            meta_error(400, 131047, 'Re-engagement message', ['error_data' => ['messaging_product' => 'whatsapp', 'details' => 'Message failed to send because more than 24 hours have passed since the customer last replied to this number.']]);
        }
    }
    $n = state_update($stateDir, function (&$s) { return ++$s['counter']; });
    $wamid = 'wamid.MOCK' . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
    logline($stateDir, $e + ['wamid' => $wamid]);
    reply(200, ['messaging_product' => 'whatsapp', 'contacts' => [['input' => $to, 'wa_id' => $to]], 'messages' => [['id' => $wamid]]]);
}

// ---- POST /{phone_number_id}/media (multipart upload) ------------------------------------------------------------------
if ($method === 'POST' && $second === 'media' && isset($S['numbers'][$first])) {
    if (!$tokenMatches($first)) $deny();
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) { logline($stateDir, $entry + ['kind' => 'upload', 'pnid' => $first, 'http' => 400]); meta_error(400, 100, 'No file uploaded'); }
    $n = state_update($stateDir, function (&$s) { return ++$s['counter']; });
    $id = 'MOCKMEDIA' . $n;
    move_uploaded_file($f['tmp_name'], $stateDir . '/media/' . $id);
    $mime = (string)($_POST['type'] ?? '');
    state_update($stateDir, function (&$s) use ($id, $first, $mime, $f) { $s['media'][$id] = ['pnid' => $first, 'mime' => $mime, 'size' => $f['size'], 'sha256' => hash_file('sha256', $GLOBALS['stateDir'] . '/media/' . $id)]; });
    logline($stateDir, $entry + ['kind' => 'upload', 'pnid' => $first, 'mime' => $mime, 'size' => (int)$f['size'], 'file_name' => $f['name'], 'media' => $id]);
    reply(200, ['id' => $id]);
}

// ---- GET /{phone_number_id}  (fields=...) ------------------------------------------------------------------------------
if ($method === 'GET' && $second === '' && isset($S['numbers'][$first])) {
    if (!$tokenMatches($first)) $deny();
    $n = $S['numbers'][$first]; logline($stateDir, $entry + ['kind' => 'phone_info', 'pnid' => $first]);
    reply(200, ['id' => $first, 'display_phone_number' => $n['display'], 'verified_name' => $n['name'], 'quality_rating' => 'GREEN', 'code_verification_status' => 'VERIFIED']);
}

// ---- WABA-level calls --------------------------------------------------------------------------------------------------
$wabaNumbers = fn(string $waba) => array_filter($S['numbers'], fn($n) => $n['waba'] === $waba);
$wabaAuth = function (string $waba) use ($wabaNumbers, $token) { foreach ($wabaNumbers($waba) as $n) if ($token !== '' && hash_equals($n['token'], $token)) return true; return false; };
$knownWabas = array_unique(array_column($S['numbers'], 'waba'));
if (in_array($first, $knownWabas, true)) {
    $waba = $first;
    if (!$wabaAuth($waba)) $deny();
    if ($method === 'GET' && $second === '') { logline($stateDir, $entry + ['kind' => 'waba_info', 'waba' => $waba]); reply(200, ['id' => $waba, 'name' => 'WABA ' . $waba]); }
    if ($method === 'GET' && $second === 'phone_numbers') {
        logline($stateDir, $entry + ['kind' => 'phone_numbers', 'waba' => $waba]);
        reply(200, ['data' => array_values(array_map(fn($id, $n) => ['id' => (string)$id, 'display_phone_number' => $n['display'], 'verified_name' => $n['name'], 'quality_rating' => 'GREEN'], array_keys($wabaNumbers($waba)), $wabaNumbers($waba)))]);
    }
    if ($second === 'subscribed_apps') {
        if ($method === 'POST') { state_update($stateDir, function (&$s) use ($waba) { $s['subscribed'][$waba] = true; }); logline($stateDir, $entry + ['kind' => 'subscribe', 'waba' => $waba]); reply(200, ['success' => true]); }
        logline($stateDir, $entry + ['kind' => 'subscribed_apps', 'waba' => $waba]);
        reply(200, ['data' => !empty($S['subscribed'][$waba]) ? [['whatsapp_business_api_data' => ['id' => 'APP1', 'name' => 'Acceptance app']]] : []]);
    }
    if ($method === 'POST' && $second === 'message_templates') {
        logline($stateDir, $entry + ['kind' => 'template_create', 'waba' => $waba, 'payload' => $json]);
        foreach ($S['templates'][$waba] ?? [] as $t) if ($t['name'] === ($json['name'] ?? '') && $t['language'] === ($json['language'] ?? '')) meta_error(400, 100, 'Invalid parameter', ['error_subcode' => 2388024, 'error_user_msg' => 'Content in this language already exists', 'error_data' => ['details' => 'Content in this language already exists']]);
        if (($json['name'] ?? '') === 'meta_rejects_this') meta_error(400, 100, 'Invalid parameter', ['error_subcode' => 2388043, 'error_user_title' => 'Bad', 'error_data' => ['details' => 'Mock: Meta refused this template']]);
        state_update($stateDir, function (&$s) use ($waba, $json) { $s['templates'][$waba][] = ['name' => $json['name'], 'language' => $json['language'], 'status' => 'PENDING', 'category' => $json['category'], 'components' => $json['components']]; });
        reply(200, ['id' => 'TPL' . mt_rand(100000, 999999), 'status' => 'PENDING', 'category' => $json['category']]);
    }
    if ($method === 'GET' && $second === 'message_templates') { logline($stateDir, $entry + ['kind' => 'templates', 'waba' => $waba]); reply(200, ['data' => $S['templates'][$waba] ?? []]); }
}

// ---- GET /{media-id} -> metadata with a short-lived download URL -------------------------------------------------------
if ($method === 'GET' && $second === '' && isset($S['media'][$first])) {
    $md = $S['media'][$first];
    if (!$tokenMatches($md['pnid'])) $deny();
    logline($stateDir, $entry + ['kind' => 'media_info', 'pnid' => $md['pnid'], 'media' => $first]);
    $scheme = (!empty($_SERVER['HTTPS']) ? 'https' : 'http');
    reply(200, ['id' => $first, 'url' => "$scheme://{$_SERVER['HTTP_HOST']}/__dl/$first", 'mime_type' => $md['mime'], 'sha256' => $md['sha256'], 'file_size' => $md['size'], 'messaging_product' => 'whatsapp']);
}

logline($stateDir, $entry + ['http' => 400, 'unhandled' => true]);
meta_error(400, 100, 'Unsupported request: ' . $method . ' ' . $path);
