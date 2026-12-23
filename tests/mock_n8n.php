<?php
/**
 * Test double of the n8n webhook (php -S 127.0.0.1:8099 tests/mock_n8n.php). Used only by tests/acceptance.php.
 * Records every delivery (with signature validity) and can be told to fail: /__control/fail?n=2&code=500 makes the next 2 deliveries answer 500.
 *   POST /hook             the endpoint the inbox posts events to
 *   GET  /__control/log    all deliveries received      GET /__control/reset      forget everything
 *   GET  /__control/fail?n=N&code=C
 */
$dir = getenv('MOCK_STATE') ?: sys_get_temp_dir();
$logF = "$dir/n8n_log.jsonl"; $failF = "$dir/n8n_fail.json";
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$secret = (string)getenv('N8N_WEBHOOK_SECRET');
header('Content-Type: application/json');
if ($path === '/__control/log') { echo json_encode(array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents($logF))))); exit; }
if ($path === '/__control/reset') { @unlink($logF); @unlink($failF); echo '{"ok":true}'; exit; }
if ($path === '/__control/fail') { file_put_contents($failF, json_encode(['n' => (int)($_GET['n'] ?? 1), 'code' => (int)($_GET['code'] ?? 500)])); echo '{"ok":true}'; exit; }
// ---- n8n Public API double (GET/PUT /api/v1/workflows, PATCH /api/v1/credentials/{id}); state in n8n_api.json
if (str_starts_with($path, '/api/v1/') || $path === '/__control/api') {
    $apiF = "$dir/n8n_api.json";
    $st = is_file($apiF) ? json_decode((string)file_get_contents($apiF), true) : null;
    if (!$st) {
        $wa = fn($name, $pn) => ['id' => 'n' . md5($name), 'name' => $name, 'type' => 'n8n-nodes-base.whatsApp', 'typeVersion' => 1.1, 'position' => [0, 0], 'parameters' => ['phoneNumberId' => $pn, 'operation' => 'send'], 'credentials' => ['whatsAppApi' => ['id' => 'CRED1', 'name' => 'WhatsApp account']]];
        $mk = fn($id, $name, $active, $trigDisabled) => ['id' => $id, 'name' => $name, 'active' => $active, 'connections' => new stdClass, 'settings' => ['executionOrder' => 'v1'],
            'nodes' => [['id' => 't', 'name' => 'WhatsApp Trigger', 'type' => 'n8n-nodes-base.whatsAppTrigger', 'typeVersion' => 1, 'position' => [0, 0], 'parameters' => [], 'disabled' => $trigDisabled, 'credentials' => ['whatsAppTriggerApi' => ['id' => 'OA1', 'name' => 'oauth']]],
                $wa('Send A', '999000000000001'), $wa('Send B', '999000000000001'), $wa('Alert owner', '999000000000009')]];
        $st = ['workflows' => ['wfMaster' => $mk('wfMaster', 'Master draft', false, true), 'wfLive' => $mk('wfLive', 'Live automation', true, false)], 'log' => []];
    }
    $save = function () use (&$st, $apiF) { file_put_contents($apiF, json_encode($st)); };
    if ($path === '/__control/api') { echo json_encode($st['log']); exit; }
    if ($path === '/__control/api-reset') { @unlink($apiF); echo '{"ok":true}'; exit; }
    if (!hash_equals((string)getenv('N8N_API_KEY'), (string)($_SERVER['HTTP_X_N8N_API_KEY'] ?? ''))) { http_response_code(401); echo '{"message":"unauthorized"}'; exit; }
    $m = $_SERVER['REQUEST_METHOD']; $body = json_decode((string)file_get_contents('php://input'), true);
    if ($m === 'GET' && $path === '/api/v1/workflows') { echo json_encode(['data' => array_values($st['workflows']), 'nextCursor' => null]); exit; }
    if (preg_match('#^/api/v1/workflows/(\w+)$#', $path, $mm) && isset($st['workflows'][$mm[1]])) {
        if ($m === 'GET') { echo json_encode($st['workflows'][$mm[1]]); exit; }
        if ($m === 'PUT') {
            $st['workflows'][$mm[1]] = array_merge($st['workflows'][$mm[1]], array_intersect_key($body, array_flip(['name', 'nodes', 'connections', 'settings'])));
            $st['log'][] = ['op' => 'PUT', 'id' => $mm[1], 'keys' => array_keys($body)]; $save(); echo json_encode($st['workflows'][$mm[1]]); exit;
        }
    }
    if ($m === 'PATCH' && preg_match('#^/api/v1/credentials/(\w+)$#', $path, $mm)) {
        $st['log'][] = ['op' => 'PATCH', 'id' => $mm[1], 'token_sha' => hash('sha256', (string)($body['data']['accessToken'] ?? '')), 'partial' => $body['isPartialData'] ?? null]; $save(); echo '{"id":"' . $mm[1] . '"}'; exit;
    }
    http_response_code(404); echo '{"message":"not found"}'; exit;
}
if (!in_array($path, ['/hook', '/ai-callback', '/ai-tasks', '/nora-tasks'], true)) { http_response_code(404); exit; } // /ai-callback: approval webhook, /ai-tasks: Command Center task webhook (AI Employees), /nora-tasks: Nora AI's own
$raw = file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_AWAN_TIMESTAMP'] ?? ''; $sig = $_SERVER['HTTP_X_AWAN_SIGNATURE'] ?? '';
$valid = $secret !== '' && hash_equals($secret, $sig);
if ($path === '/nora-tasks') { $tok = (string)getenv('N8N_NORA_DELIVERY_TOKEN'); $valid = $tok !== '' && hash_equals($tok, $_SERVER['HTTP_X_AWAN_DELIVERY_TOKEN'] ?? ''); }   // her webhook has its own Header Auth
// AI-task webhook: the HMAC the n8n "Verify HMAC" node enforces (same fields, same order), checked here with the dedicated key. Never logs the key.
$hmacOk = null; $hmacWhy = null; $hsig = $_SERVER['HTTP_X_AWAN_TASK_SIGNATURE'] ?? '';
if ($path === '/ai-tasks' || $path === '/nora-tasks') {
    require_once __DIR__ . '/../app/Services/AiTaskSignature.php';
    $b = json_decode($raw, true) ?: [];
    $f = \App\Services\AiTaskSignature::fieldsFromBody($b, (string)($_SERVER['HTTP_X_AWAN_EVENT_ID'] ?? ''), ($b['event_type'] ?? '') === 'ai.task.created' ? (string)($b['report']['url'] ?? '') : rtrim((string)getenv('APP_URL'), '/') . '/api/n8n/agent-task');
    $hmacWhy = \App\Services\AiTaskSignature::verify((string)getenv('N8N_AI_TASKS_HMAC_KEY'), $ts, $hsig, $f);
    $hmacOk = $hmacWhy === '';
    if (getenv('MOCK_ENFORCE_HMAC') === '1' && !$hmacOk) { http_response_code(401); echo '{"message":"invalid signature"}'; file_put_contents($logF, json_encode(['valid' => $valid, 'hmac_ok' => false, 'hmac_why' => $hmacWhy, 'code' => 401, 'event_id' => $_SERVER['HTTP_X_AWAN_EVENT_ID'] ?? null, 'type' => $_SERVER['HTTP_X_AWAN_EVENT_TYPE'] ?? null, 'attempt' => (int)($_SERVER['HTTP_X_AWAN_ATTEMPT'] ?? 0), 'body' => $b]) . "\n", FILE_APPEND | LOCK_EX); exit; }
}
$code = 200;
$fp = fopen($failF, 'c+'); flock($fp, LOCK_EX);
$f = json_decode((string)stream_get_contents($fp), true);
if ($f && $f['n'] > 0) { $code = $f['code']; $f['n']--; ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($f)); }
flock($fp, LOCK_UN); fclose($fp);
file_put_contents($logF, json_encode(['path' => $path, 'headers' => $path === '/nora-tasks' ? getallheaders() : null, 'raw' => $path === '/nora-tasks' ? $raw : null, 'valid' => $valid, 'hmac_ok' => $hmacOk, 'hmac_why' => $hmacWhy, 'ts' => $ts, 'task_sig' => $hsig, 'code' => $code, 'event_id' => $_SERVER['HTTP_X_AWAN_EVENT_ID'] ?? null, 'type' => $_SERVER['HTTP_X_AWAN_EVENT_TYPE'] ?? null,
    'attempt' => (int)($_SERVER['HTTP_X_AWAN_ATTEMPT'] ?? 0), 'body' => json_decode($raw, true)]) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($code); echo json_encode(['received' => true]);
