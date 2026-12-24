<?php
/**
 * Worker process for tests/agent_row_lock.php (never run on its own). Runs ONE real service call in its own DB session, so the harness can race
 * it against an exclusive lock on the employee's row, and prints the outcome as one JSON line.
 *
 *   php tests/agent_row_lock_child.php <scenario> <json-args>
 */
if (PHP_SAPI !== 'cli') exit;
if (getenv('APP_ENV') !== 'testing' || !preg_match('/(^|_)test(_|$)/i', (string)getenv('DB_NAME')) || !in_array((string)getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: test database only\n"); exit(3);
}
chdir(realpath(__DIR__ . '/..'));
require_once __DIR__ . '/../app/bootstrap.php';

use App\Services\AgentRowLock;
use App\Services\AiAgentService;
use App\Services\AiTaskCommandService as Cmd;

$scenario = $argv[1] ?? '';
$a = json_decode($argv[2] ?? '{}', true) ?: [];
$iso = getenv('ARL_ISO') ?: 'REPEATABLE READ';
db()->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . ($iso === 'READ COMMITTED' ? 'READ COMMITTED' : 'REPEATABLE READ'));
foreach ([AgentRowLock::class, \App\Services\AgentRowLockBusy::class, \App\Services\AgentPausedException::class, AiAgentService::class, Cmd::class, \App\Services\AuditService::class, \App\Services\AiTaskSignature::class, \App\Services\NoraTaskAuth::class, \App\Services\AiTaskCallbackAuth::class, \App\Services\N8nService::class] as $cls) class_exists($cls);   // load the code first: slow first file reads must not open the race window late
if (($ready = getenv('ARL_READY')) !== false && $ready !== '') file_put_contents($ready, 'ready');   // the harness starts the race only from here
$out = ['scenario' => $scenario, 'iso' => $iso];
try {
    switch ($scenario) {
        case 'submit': $r = Cmd::submit(['instruction' => $a['instruction'], 'agent_id' => $a['agent']], 0); $out['result'] = ['id' => $r['command']['id'] ?? null]; break;
        case 'dispatch': $out['result'] = Cmd::dispatchOne((int)$a['id']); break;
        case 'notify': $out['result'] = Cmd::notifyOne((int)$a['id']); break;
        case 'assign': Cmd::assign((int)$a['id'], (int)$a['agent'], 0); $out['result'] = 'assigned'; break;
        case 'retry': Cmd::retry((int)$a['id'], 0); $out['result'] = 'retried'; break;
        case 'decide': Cmd::decide((int)$a['id'], $a['decision'], $a['note'] ?? 'not needed', 0, 'ARL test'); $out['result'] = 'decided'; break;
        case 'decide_agent': $out['result'] = AiAgentService::decide((int)$a['id'], $a['decision'], $a['note'] ?? null, 0, 'ARL test'); break;   // non-command task (AI Employees page)
        case 'report': $out['result'] = AiAgentService::handleApi($a['body']); break;
        case 'resume': $u = db()->prepare("UPDATE ai_agents SET status='active' WHERE id=?"); $u->execute([(int)$a['agent']]); $out['result'] = $u->rowCount(); break;   // the dashboard toggle (an exclusive lock on the row)
        case 'hold':   // T-C1: a writer that already holds the shared lock while it inserts Nora work
            $out['result'] = AgentRowLock::run((int)$a['agent'], function (?array $locked) use ($a) {
                db()->prepare("INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,agent_id,status,dispatch_status,next_attempt_at,created_at,updated_at)
                               VALUES (?,NULL,?,'text',?,'queued','pending',NOW(),NOW(),NOW())")->execute([$a['uuid'], 'arl hold', (int)$a['agent']]);
                file_put_contents($a['marker'], 'locked');
                usleep((int)$a['sleep_ms'] * 1000);
                if (!empty($a['fail'])) throw new \RuntimeException('forced failure after the insert');
                return $locked['status'] ?? null;
            });
            break;
        case 'deadlock':   // a writer under the agent-row lock that ends up in a deadlock with another session
            $out['result'] = AgentRowLock::run((int)$a['agent'], function () use ($a) {
                db()->prepare('UPDATE ai_task_requests SET routing_reason=? WHERE id=?')->execute(['arl child', (int)$a['first']]);
                file_put_contents($a['marker'], 'first');
                for ($i = 0; $i < 1200 && !is_file($a['go']); $i++) usleep(50000);
                db()->prepare('UPDATE ai_task_requests SET routing_reason=? WHERE id=?')->execute(['arl child', (int)$a['second']]);
                return 'committed';
            });
            break;
        default: throw new \InvalidArgumentException('unknown scenario');
    }
    $out['ok'] = true;
} catch (\Throwable $e) {
    $out['ok'] = false; $out['class'] = get_class($e); $out['error'] = $e->getMessage();
}
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
