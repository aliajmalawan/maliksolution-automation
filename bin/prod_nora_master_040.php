<?php
/**
 * Runner for migration 040 (Nora AI Master identity) and its rollback R040 — spec rev 6, D1-A / D1-C / D1-R / D1-P.
 * CLI only. Run from the application root, never from a web request or cron. It never reads or writes .env, n8n, the HMAC mode or credentials,
 * never changes any agent's status and never writes Hira's row. No setting value, secret or customer data is printed.
 *
 *   php bin/prod_nora_master_040.php                                         DRY-RUN (read-only): Phase 0 checks, state, plan token
 *   php bin/prod_nora_master_040.php --apply --plan=<token> --manifest=<file>  APPLY
 *   php bin/prod_nora_master_040.php --rollback                              R040 DRY-RUN (read-only): detected state R-1…R-4, plan token
 *   php bin/prod_nora_master_040.php --rollback --plan=<token>               R040
 *   Quiesced mode (only if the owner explicitly decides 040 must run without the verified ARL deployment; not recommended):
 *   php bin/prod_nora_master_040.php --apply --plan=<token> --quiesced --confirm-maintenance
 *
 * --manifest: a deployment manifest OUTSIDE the application folder, one line per file: "<hash>  <path>" (sha256sum style; <hash> = 64 hex SHA-256
 * or 40 hex Git blob of the deployed bytes). It must list every file of the agent-row lock contract (AgentRowLockContract::FILES) and of the Nora
 * identity transition (IDENTITY_FILES); every listed file is verified, before the locks and again right before Phase 1. A missing, modified or
 * unlisted file → refused ("agent-row lock contract not deployed"). Generate it from the commit that was deployed, e.g.
 *     git ls-tree -r <deployed-commit> -- <the paths>   (Git blob IDs)      or      sha256sum <the paths>   on the deployed copy
 *
 * Locks: L-A GET_LOCK('awan_mig_040', 0) (one run at a time; also taken by migrate.php's 040); L-B flock on storage/logs/process_webhooks.lock (the cron
 * worker's lock), at most 90 s; L-C InnoDB row locks of Phase 1. Exit: 0 done / no-op / ready, 1 refused or blocked, 2 post-check FAIL.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

use App\Services\AgentRowLockContract;
use App\Services\NoraMasterMigration as M;
use App\Services\NoraMasterRefused;

const IDENTITY_FILES = ['app/Services/AiTaskCallbackAuth.php', 'app/Services/NoraMasterMigration.php', 'app/Services/NoraMasterRefused.php', 'bin/prod_nora_master_040.php'];

$args = array_slice($argv, 1);
$opt = function (string $n) use ($args): ?string { foreach ($args as $a) if (str_starts_with($a, "--$n=")) return substr($a, strlen($n) + 3); return null; };
$flag = fn(string $n): bool => in_array("--$n", $args, true);
$apply = $flag('apply'); $rollback = $flag('rollback'); $quiesced = $flag('quiesced');
$plan = $opt('plan'); $manifestFile = $opt('manifest');
$root = realpath(__DIR__ . '/..');
$out = fn(string $s = '') => fwrite(STDOUT, $s . "\n");
$stop = function (string $s, int $code = 1): never { fwrite(STDERR, "STOP: $s\n"); exit($code); };

foreach ($args as $a) if (!preg_match('/^--(apply|rollback|quiesced|confirm-maintenance|plan=[0-9a-f]{64}|manifest=.+)$/', $a)) $stop("unknown or malformed option: $a");
if ($apply && $rollback) $stop('use --apply or --rollback, not both.');
if ($apply && $plan === null) $stop('--apply needs --plan=<token> from a dry-run.');
if ($quiesced && ($rollback || !$flag('confirm-maintenance'))) $stop('--quiesced is for 040 only and needs --confirm-maintenance (the owner has put the web application in maintenance).');

$cfg = require __DIR__ . '/../config/database.php';
try { $pdo = db(); } catch (\Throwable $e) { $stop('cannot connect to the database: ' . redact_secrets($e->getMessage())); }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$configured = (string)$cfg['name'];
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $configured) $stop('P1: the connected database is not the configured database.');
$iso = (string)$pdo->query('SELECT @@SESSION.tx_isolation')->fetchColumn();
$mode = $rollback ? 'R040' : '040';
$out("Nora AI Master $mode · database $configured · server " . $pdo->query('SELECT VERSION()')->fetchColumn() . " · isolation $iso · "
    . (($apply || $rollback) && $plan ? 'EXECUTE' : 'DRY-RUN (read-only)'));

// ---- deployment manifest (040 only): the agent-row lock contract and the identity transition must be deployed byte-identically
$manifestSha = null;
$checkManifest = function () use ($manifestFile, $root, &$manifestSha): array {
    if ($manifestFile === null) return ['no --manifest given'];
    $real = realpath($manifestFile);
    if ($real === false || !is_file($real)) return ['manifest file not found'];
    if (str_starts_with(str_replace('\\', '/', $real) . '/', str_replace('\\', '/', $root) . '/')) return ['the manifest must be stored outside the application folder'];
    $raw = (string)file_get_contents($real); $manifestSha = hash('sha256', $raw);
    $want = [];
    foreach (preg_split('/\R/', trim($raw)) as $line) {
        if (trim($line) === '') continue;
        if (!preg_match('/^([0-9a-f]{40}|[0-9a-f]{64}) [ *](\S+)$/', trim($line), $m)) return ['malformed manifest line'];
        if (isset($want[$m[2]])) return ["duplicate manifest entry: {$m[2]}"];
        $want[$m[2]] = $m[1];
    }
    $p = [];
    foreach (array_merge(AgentRowLockContract::FILES, IDENTITY_FILES) as $f) if (!isset($want[$f])) $p[] = "not in the manifest: $f";
    foreach ($want as $f => $h) {
        if (str_contains($f, '..')) { $p[] = "unsafe path: $f"; continue; }
        $path = $root . '/' . $f;
        if (!is_file($path)) { $p[] = "missing: $f"; continue; }
        $have = strlen($h) === 40 ? AgentRowLockContract::blob($path) : hash_file('sha256', $path);
        if (!hash_equals($h, (string)$have)) $p[] = "modified: $f";
    }
    return $p;
};

// ---- Phase 0 (read-only)
$st = M::observe($pdo);
$cls = $rollback ? M::classifyRollback($st, $configured) : M::classify($st, $configured);
$common = [];
if ($st['routing'] !== null && $st['routing'] !== 'direct') $common[] = 'ai_command_routing is not direct';
$nora = $st['nora'];
$out('Nora rows: ' . ($nora ? implode(', ', array_map(fn($r) => "#{$r['id']} {$r['slug']} ({$r['status']}, {$r['department']})", $nora)) : 'none'));
$out('AI Operations department: ' . (count($st['dept']) ? json_encode(array_map(fn($d) => [$d['slug'], $d['name'], $d['requires']], $st['dept'])) : 'absent'));
$out('040 recorded: ' . ($st['rec040'] ? 'yes' : 'no') . ' · 036 recorded: ' . ($st['rec036'] ? 'yes' : 'no') . ' · backup row: ' . ($st['backup'] === null ? 'absent' : 'present'));
$out('engines: ' . implode(', ', array_map(fn($t, $e) => "$t=" . ($e ?? 'missing'), array_keys($st['engines']), $st['engines'])));
$out('Nora in-flight (P8): ' . ($st['p8'] === null ? 'n/a' : json_encode($st['p8'])) . ' · Hira checksum (P9): ' . substr($st['hira'], 0, 16) . '…');
$manifestProblems = [];
if (!$rollback && !$quiesced) { $manifestProblems = $checkManifest(); $out('deployment manifest: ' . ($manifestProblems ? 'NOT OK — ' . implode('; ', $manifestProblems) : 'OK (sha256 ' . substr((string)$manifestSha, 0, 16) . '…)')); }
if ($quiesced) $out('deployment manifest: NOT CHECKED — quiesced mode chosen by the owner');
$problems = array_merge($cls['problems'], $common, $manifestProblems);
$extra = $rollback ? '' : ($quiesced ? 'quiesced' : (string)$manifestSha);   // the token also binds the manifest (or the quiesced choice)
$token = M::planToken($st, $mode, $extra);
$out("state: {$cls['state']}");
foreach ($problems as $p) $out("  - $p");

if (!$rollback && $cls['state'] === 'applied') { $out('040 is already applied: nothing to do.'); exit(0); }
if ($rollback && $cls['state'] === 'R-3') { $out('R040: already rolled back: nothing to do.'); exit(0); }
if (!(($apply || $rollback) && $plan !== null)) {
    if ($problems || $cls['state'] === 'blocked' || $cls['state'] === 'R-4') { $out('BLOCKED: nothing would be written.'); exit(1); }
    $out("plan token: $token");
    $out($rollback ? "next: php bin/prod_nora_master_040.php --rollback --plan=$token" : ($quiesced ? "next: php bin/prod_nora_master_040.php --apply --plan=$token --quiesced --confirm-maintenance" : "next: php bin/prod_nora_master_040.php --apply --plan=$token --manifest=" . $manifestFile));
    exit(0);
}

// ---- execute: L-A, L-B, Phase 0 again, plan token, Phase 1 under lock, post-check
if (!M::lockRun($pdo)) $stop('L-A: another 040 run is active.');
$lockDir = $root . '/storage/logs'; if (!is_dir($lockDir)) @mkdir($lockDir, 0775, true);
$lb = @fopen($lockDir . '/process_webhooks.lock', 'c');
$got = false; for ($i = 0; $lb && $i < 90 && !($got = flock($lb, LOCK_EX | LOCK_NB)); $i++) sleep(1);
if (!$got) { M::unlockRun($pdo); $stop('L-B: the cron worker lock was not obtained within 90 s.'); }
$release = function () use ($pdo, $lb) { flock($lb, LOCK_UN); fclose($lb); M::unlockRun($pdo); };
$fail = function (string $s, int $code = 1) use ($release, $stop): never { $release(); $stop($s, $code); };

$st0 = M::observe($pdo);
if (!hash_equals(M::planToken($st0, $mode, $extra), $plan)) $fail('the plan token differs: the state changed since the dry-run. Run the dry-run again.');
$cls0 = $rollback ? M::classifyRollback($st0, $configured) : M::classify($st0, $configured);
if ($cls0['problems'] || $common || in_array($cls0['state'], ['blocked', 'R-4'], true)) $fail('a precondition failed: ' . implode('; ', array_merge($cls0['problems'], $common)));

try {
    if ($rollback) {
        $stored = $st0['backup']['hira_checksum'] ?? null;
        $r = M::rollback($pdo, $st0['hira'], $configured);
        $post = $r === 'R-3' ? [] : M::rollbackPostCheck($pdo, $st0['hira'], $r === 'R-1' ? $stored : null);
        $release();
        $out("R040 result: $r");
        if ($post) { foreach ($post as $p) $out("  FAIL $p"); $stop('post-check FAILED. Investigate; nothing was changed automatically.', 2); }
        $out('post-check: PASS (Nora has the old identity and is still paused; Hira unchanged; no backup row; 040 not recorded)');
        exit(0);
    }
    if ($quiesced) {
        $fp = function () use ($pdo): array {
            $s = M::observe($pdo); $c = M::classify($s); $id = count($s['nora']) === 1 ? (int)$s['nora'][0]['id'] : 0;
            $t = $pdo->prepare('SELECT (SELECT MAX(updated_at) FROM ai_task_requests WHERE agent_id=?), (SELECT MAX(updated_at) FROM ai_agent_tasks WHERE agent_id=?)'); $t->execute([$id, $id]);
            return [$c['state'], $s['nora'], $s['p8'], $t->fetch(PDO::FETCH_NUM)];
        };
        $wait = (env('APP_ENV') === 'testing' && ctype_digit((string)getenv('NORA040_QUIESCE_SECONDS'))) ? (int)getenv('NORA040_QUIESCE_SECONDS') : 60;
        $a = $fp(); sleep($wait); $b = $fp();
        if ($a !== $b || $a[0] !== 'ready') $fail("quiesced mode: Nora was not paused and idle with no change across $wait s.");
    } else {
        $again = $checkManifest();
        if ($again) $fail('agent-row lock contract not deployed: ' . implode('; ', $again));
    }
    $r = M::apply($pdo, true, $st0['hira'], $configured);
    $post = $r === 'applied' ? [] : M::postCheck($pdo, $st0['hira']);
    $release();
    $out("040 result: $r");
    if ($post) { foreach ($post as $p) $out("  FAIL $p"); $stop('post-check FAILED. Nothing was changed automatically. To undo: php bin/prod_nora_master_040.php --rollback', 2); }
    $out('post-check: PASS (Nora renamed and still paused; Hira unchanged; department present; backup row present; 040 recorded)');
    exit(0);
} catch (NoraMasterRefused $e) {
    $fail('refused under lock, rolled back, nothing written: ' . implode('; ', $e->problems));
} catch (\Throwable $e) {
    $fail('error, rolled back, nothing written: ' . get_class($e) . ' ' . redact_secrets($e->getMessage()));
}
