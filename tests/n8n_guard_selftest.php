<?php
/**
 * Proves that the N8nController guard (tests/n8n_guard.php → n8n_controller_diff_is_approved) accepts exactly the approved changes (callback-HMAC hook, Nora credential) and refuses
 * everything else. Pure file comparison: no database, no network, nothing is modified.
 *
 *   php tests/n8n_guard_selftest.php
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
require_once __DIR__ . '/n8n_guard.php';
$pass = 0; $fail = 0;
function t(bool $c, string $what): void { global $pass, $fail; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what\n"; } }

$file = 'app/Controllers/N8nController.php';
$base = (string)shell_exec('git -C ' . escapeshellarg($root) . ' show ' . release_base($root) . ':' . $file . ' 2>NUL');
$cur = (string)file_get_contents("$root/$file");
echo "N8nController guard\n";
t($base !== '' && $cur !== '' && $base !== $cur, 'setup: the release base and the current file are both available and differ');
$ok = fn(string $c) => n8n_controller_diff_is_approved($base, $c);
t($ok($cur), 'the approved hook (exactly as implemented) is accepted');
t($ok($base), 'no change at all is accepted');
t($ok(str_replace("\r\n", "\n", $cur)) && $ok(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $cur))), 'line-ending differences (LF / CRLF) are ignored');
t($ok(preg_replace('/^[ \t]+/m', '        ', $cur)), 'indentation / leading-trailing whitespace is ignored');
t(n8n_controller_change_is_approved($root), 'the guard accepts the real working tree against the real release base');

$lines = preg_split('/\r?\n/', $cur);
$idx = fn(string $needle) => (function () use ($lines, $needle) { foreach ($lines as $i => $l) if (str_contains($l, $needle)) return $i; return -1; })();
$join = fn(array $l) => implode("\n", $l);
$hookStart = $idx('AiTaskCallbackAuth::gate('); $hookEnd = $idx('AiTaskCallbackAuth::finish($cb[\'claim\'], $code);');
t($hookStart > 0 && $hookEnd === $hookStart + 8, 'setup: the hook is nine consecutive lines');

echo "\nUnrelated or altered changes are refused\n";
$m = $lines; array_splice($m, 3, 0, ['// harmless looking comment']);
t(!$ok($join($m)), 'one extra added line somewhere else (a comment) → refused');
$m = $lines; array_splice($m, 3, 0, ['\App\Services\AiTaskCallbackAuth::release(\'x\');']);
t(!$ok($join($m)), 'an extra line that merely mentions AiTaskCallbackAuth, placed elsewhere → refused (the old guard accepted any such line)');
$m = $lines; array_splice($m, $hookEnd + 1, 0, ['\App\Services\AiTaskCallbackAuth::finish($cb[\'claim\'], 200);']);
t(!$ok($join($m)), 'an extra tenth line inside the hook region → refused');
$m = $lines; unset($m[$hookStart + 4]); $m = array_values($m);
t(!$ok($join($m)), 'one approved line missing → refused');
$m = $lines; $m[$hookStart + 7] = str_replace('500', '200', $m[$hookStart + 7]);
t(!$ok($join($m)), 'one approved line altered (finish(…, 500) → 200) → refused');
$m = $lines; $m[$hookStart] = str_replace('::gate($in, $_SERVER)', '::gate($in, [])', $m[$hookStart]);
t(!$ok($join($m)), 'the gate call altered (empty server array) → refused');
$m = $lines; [$m[$hookStart + 1], $m[$hookStart + 2]] = [$m[$hookStart + 2], $m[$hookStart + 1]];
t(!$ok($join($m)), 'two approved lines swapped → refused');
$m = $lines; $blk = array_splice($m, $hookStart, 9); $r = $idx('authenticatedJson(\'api/n8n/reply\')'); $m2 = $lines; array_splice($m2, $hookStart, 9); $r2 = -1; foreach ($m2 as $i => $l) if (str_contains($l, 'authenticatedJson(\'api/n8n/reply\')')) $r2 = $i;
array_splice($m2, $r2 + 1, 0, $blk); array_splice($m2, $hookStart + 9, 0, ['[$code, $body] = AiAgentService::handleApi($in);']);
t(!$ok($join($m2)), 'the hook moved into reply() while the original line stays in agentTask() → refused');
$m = $lines; $blk = array_splice($m, $hookStart, 9); array_splice($m, $hookStart - 1, 0, $blk);   // the nine lines above the authentication line
t(!$ok($join($m)), 'the hook one line too early (before the authentication line) → refused');
$m = $lines; $m[$idx('authenticatedJson(\'api/n8n/agent-task\', true)')] = '        $in = $this->authenticatedJson(\'api/n8n/reply\');';
t(!$ok($join($m)), 'the agent-task authentication line altered → refused');
$m = $lines; $m[$idx('Invalid signature')] = str_replace('Invalid signature', 'Invalid signature!', $m[$idx('Invalid signature')]);
t(!$ok($join($m)), 'hook intact but an unrelated line changed (error text) → refused');
$m = $lines; $i = $idx('too_many_requests'); unset($m[$i]); $m = array_values($m);
t(!$ok($join($m)), 'hook intact but an unrelated line removed (rate limit) → refused');
$m = $lines; $i = $idx('if (!is_array($in))'); $m[$i] = '        if (false) json_out([\'ok\' => false], 400);';
t(!$ok($join($m)), 'hook intact but the body validation weakened → refused');
t(!$ok($base . "\n// trailing line"), 'the base plus an unrelated trailing line (no hook) → refused');
t(!$ok(str_replace('[$code, $body] = AiAgentService::handleApi($in);', '[$code, $body] = [200, []];', $base)), 'the original handleApi call replaced by something else (no hook) → refused');
t(!$ok($join(array_merge($lines, ['// second change']))), 'hook plus a second hunk at the end → refused');
t(!$ok(''), 'an empty file → refused');
t(!$ok(str_replace("authenticatedJson('api/n8n/reply')", "authenticatedJson('api/n8n/reply', true)", $cur)), "Nora's credential opened for /api/n8n/reply → refused");
t(!$ok(str_replace("authenticatedJson('api/n8n/action')", "authenticatedJson('api/n8n/action', true)", $cur)), "Nora's credential opened for /api/n8n/action → refused");
t(!$ok(str_replace('bool $allowNora = false', 'bool $allowNora = true', $cur)), "Nora's credential accepted by default → refused");
t(!$ok(preg_replace('/^.*NoraTaskAuth::refusal.*$/m', '        $deny = null;', $cur)), 'the credential-to-agent check removed → refused');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
