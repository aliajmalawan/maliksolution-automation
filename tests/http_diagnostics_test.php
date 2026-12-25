<?php
/**
 * Regression test for the test-only HTTP diagnostics (tests/http_diagnostics.php). Pure CLI: no database, no server, no network.
 *
 *   php tests/http_diagnostics_test.php
 */
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/http_diagnostics.php';

$pass = 0; $fail = 0;
function t(bool $c, string $what): void { global $pass, $fail; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what\n"; } }
$obs = function (int $status, string $body, bool $expectJson, int $errno = 0, string $err = '', string $ctype = 'application/json') {
    $mem = fopen('php://memory', 'w+');
    $line = HttpDiag::observe('group @ x.php:7', $status, $ctype, $errno, $err, 0.1234, $body, $expectJson, $mem);
    rewind($mem); $written = stream_get_contents($mem); fclose($mem);
    return [$line, $written, $line === null ? null : json_decode(substr($line, 7), true)];
};
putenv('TEST_HTTP_DIAG_FILE');   // this test never writes a file

echo "When a line is written\n";
t($obs(200, '{"ok":true}', true)[0] === null, 'a normal JSON 200 writes nothing');
t($obs(422, '{"ok":false,"error":"Unknown department."}', true)[0] === null, 'an expected negative answer (4xx with JSON) writes nothing');
t($obs(403, '{"ok":false,"error":"Access denied"}', true)[0] === null, '403 with JSON writes nothing');
t($obs(200, '<html>page</html>', false, 0, '', 'text/html')[0] === null, 'an HTML page requested as HTML writes nothing');
t($obs(302, '', false, 0, '', 'text/html')[0] === null, 'a redirect after a form login (HTML request) writes nothing');
t($obs(204, '', true)[0] === null, '204 No Content writes nothing');
t(($obs(0, '', true, 28, 'Operation timed out after 60000 milliseconds')[2]['reason'] ?? '') === 'curl_error', 'curl timeout → curl_error');
t(($obs(0, '', true)[2]['reason'] ?? '') === 'no_response', 'status 0 without curl error → no_response');
t(($obs(500, '<b>Fatal</b>', true, 0, '', 'text/html')[2]['reason'] ?? '') === 'server_error', '5xx → server_error');
t(($obs(503, '{"ok":false}', false)[2]['reason'] ?? '') === 'server_error', '5xx with JSON is still logged');
t(($obs(200, '', true)[2]['reason'] ?? '') === 'empty_body', 'empty 200 → empty_body');
t(($obs(200, '   ', false, 0, '', 'text/html')[2]['reason'] ?? '') === 'empty_body', 'blank HTML 200 → empty_body');
t(($obs(302, '', true, 0, '', '')[2]['reason'] ?? '') === 'redirect', 'a JSON call answered by a redirect → redirect');
t(($obs(200, '<html>login</html>', true, 0, '', 'text/html')[2]['reason'] ?? '') === 'non_json', 'a JSON call answered with HTML → non_json');
t(($obs(200, 'null', true)[2]['reason'] ?? '') === 'non_json', 'a JSON call answered with a bare null → non_json');

echo "\nWhat a line contains\n";
[$line, $written, $rec] = $obs(500, '<p>boom</p>', true, 0, '', 'text/html; charset=UTF-8');
t(str_starts_with($line, '  DIAG {') && $written === $line . "\n", 'one "  DIAG {json}" line, written to the given stream');
t(array_keys($rec) === ['case', 'reason', 'status', 'content_type', 'curl_errno', 'curl_error', 'duration_ms', 'json_ok', 'body_bytes', 'body'], 'fields: case, reason, status, content type, curl errno/error, duration, json_ok, body size, body');
t($rec['case'] === 'group @ x.php:7' && $rec['status'] === 500 && $rec['content_type'] === 'text/html; charset=UTF-8' && $rec['duration_ms'] === 123 && $rec['json_ok'] === false && $rec['body_bytes'] === 11 && $rec['body'] === '<p>boom</p>', 'values are recorded as given (duration in ms)');
t($obs(500, '{"ok":false}', true)[2]['json_ok'] === true, 'json_ok is true when the body decodes');
t(!str_contains($line, 'Cookie') && !str_contains($line, 'X-Awan') && !str_contains($line, 'Authorization'), 'no request header appears in a line');

echo "\nRedaction and size\n";
HttpDiag::resetSecrets();
$secret = 'test-nora-secret-' . bin2hex(random_bytes(20)); $pw = 'Lifecycle-Pass-ab12!Aa1';
HttpDiag::addSecrets([$secret, $pw, '', 'abc']);
$r = $obs(500, "error near $secret and $pw", true, 0, '', 'text/plain')[2];
t(!str_contains($r['body'], $secret) && !str_contains($r['body'], $pw) && substr_count($r['body'], HttpDiag::MARK) === 2, 'registered secret values are replaced');
$r = $obs(500, json_encode(['ok' => false, 'token' => 'abcdef1234', 'nested' => ['password' => 'p@ss-word-1', 'api_key' => 'k-123456', 'X-Awan-Signature' => 'v1=zz', 'csrf' => 'c1'], 'error' => 'ok to show']), true)[2];
$b = json_decode($r['body'], true);
t($b['token'] === HttpDiag::MARK && $b['nested']['password'] === HttpDiag::MARK && $b['nested']['api_key'] === HttpDiag::MARK && $b['nested']['X-Awan-Signature'] === HttpDiag::MARK && $b['nested']['csrf'] === HttpDiag::MARK, 'JSON fields with sensitive names are redacted at any depth');
t($b['error'] === 'ok to show' && $b['ok'] === false, 'ordinary JSON fields are kept');
$html = '<meta name="csrf-token" content="d41d8cd98f00b204"><input type="hidden" name="_csrf" value="9e107d9d372bb682"> Set-Cookie: PHPSESSID=abc123; secret=hunter2xyz';
$r = $obs(200, $html, true, 0, '', 'text/html')[2];
t(!str_contains($r['body'], 'd41d8cd98f00b204') && !str_contains($r['body'], '9e107d9d372bb682') && !str_contains($r['body'], 'hunter2xyz'), 'CSRF tokens and secret=… in HTML/text are redacted');
$hex = hash('sha256', 'x'); $b64 = rtrim(base64_encode(random_bytes(45)), '=');
$r = $obs(500, "sig $hex key $b64 uuid 78866bea-35be-40d0-a8d2-bc5cb2bfb171", false, 0, '', 'text/plain')[2];
t(!str_contains($r['body'], $hex) && !str_contains($r['body'], $b64), 'long hex / base64 strings (signatures, keys) are masked');
t(str_contains($r['body'], '78866bea-35be-40d0-a8d2-bc5cb2bfb171'), 'task UUIDs stay readable');
$r = $obs(0, '', true, 7, "Failed to connect: $secret", '')[2];
t(!str_contains($r['curl_error'], $secret), 'secrets are also removed from the curl error text');
$big = str_repeat('é', 3000);   // 6000 bytes, 2-byte characters
$r = $obs(500, $big, false, 0, '', 'text/plain')[2];
t(strlen($r['body']) <= HttpDiag::MAX_BODY && strlen($r['body']) >= HttpDiag::MAX_BODY - 1 && mb_check_encoding($r['body'], 'UTF-8') && $r['body_bytes'] === 6000, 'the body is cut to at most 2048 bytes on a UTF-8 boundary; the real size is kept');
$r = $obs(500, str_repeat('a ', 1500) . $secret, false, 0, '', 'text/plain')[2];
t(!str_contains($r['body'], substr($secret, 0, 12)), 'redaction happens before the cut (no partial secret at the edge)');
t(HttpDiag::cut('abc', 2048) === 'abc' && HttpDiag::cut('abcdef', 3) === 'abc', 'cut() leaves short text alone');

echo "\nCase id\n";
$id = (function () { return HttpDiag::caseId('My group', __FILE__); })();
t(preg_match('/^My group @ http_diagnostics_test\.php:\d+$/', $id) === 1, 'case id = group @ test file:line (' . $id . ')');
t(str_starts_with(HttpDiag::caseId('', __FILE__), '(setup) @ '), 'no group yet → (setup)');

echo "\n" . ($fail ? "FAIL: $pass checks passed, $fail failed\n" : "PASS: $pass checks passed, 0 failed\n");
exit($fail ? 1 : 0);
