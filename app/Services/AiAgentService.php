<?php
namespace App\Services;

/**
 * AI Employees: the AI team, its tasks and its activity (migration 017).
 *
 *  - The inbox's own automations record their work automatically through the hooks below (record* methods):
 *      n8n_reply     a customer message queued for the n8n AI → task queued → running (delivered to n8n) → completed (reply sent) / failed
 *      rules         every built-in automatic reply → completed / failed task
 *      lead_followup every EduPortal lead template → completed / failed task
 *  - Any other agent (content planner, researcher …) reports through POST /api/n8n/agent-task (handleApi), authenticated like /api/n8n/reply.
 *  - Every hook is best-effort: it never throws and is a no-op until migration 017 is applied.
 */
final class AiAgentService
{
    public const STATUSES = ['queued', 'running', 'needs_approval', 'completed', 'failed', 'cancelled'];
    public const OPEN = ['queued', 'running', 'needs_approval'];
    /** active = at work; paused = stopped by the owner; planned = a role on the roadmap, never active or connected until activated */
    public const AGENT_STATUSES = ['active' => 'Active', 'paused' => 'Paused', 'planned' => 'Planned'];
    /** activity event kinds => [label, tone, icon] (tone: run|ok|warn|bad|off|info) */
    public const EVENT_KINDS = [
        'received' => ['Received a task', 'info', 'fa-inbox'], 'started' => ['Started processing', 'run', 'fa-play'],
        'response' => ['Generated a response', 'info', 'fa-message'], 'approval_requested' => ['Asked for approval', 'warn', 'fa-user-check'],
        'completed' => ['Completed', 'ok', 'fa-circle-check'], 'escalated' => ['Escalated to a human', 'warn', 'fa-person-circle-exclamation'],
        'error' => ['Error', 'bad', 'fa-triangle-exclamation'], 'cancelled' => ['Cancelled', 'off', 'fa-ban'],
        'handoff' => ['Handed over work', 'info', 'fa-share'], 'approval' => ['Approval decision', 'ok', 'fa-gavel'],
        'log' => ['Update', 'off', 'fa-circle-info'], 'status' => ['Status change', 'off', 'fa-toggle-on'],
    ];
    public const MIGRATIONS = ['017_ai_agents.php', '018_ai_agent_roster.php', '019_social_media_department.php', '020_ai_agent_refs_and_secrets.php', '027_ai_task_commands.php', '028_ai_task_approvals.php', '029_ai_departments_support_admin.php', '030_csr_agent.php', '031_rules_assistant.php', '032_csr_knowledge_topics.php', '033_handover_events.php', '034_agent_health_reports.php', '035_rules_ai_mode.php'];
    /** execution reference systems => label (ai_agent_task_refs.system) */
    public const REF_SYSTEMS = ['n8n_execution' => 'n8n execution', 'n8n_workflow' => 'n8n workflow', 'n8n_event' => 'n8n event id', 'n8n_reply' => 'n8n reply id',
        'inbox_message' => 'Inbox message', 'whatsapp_message' => 'WhatsApp message id', 'lead_followup' => 'Lead follow-up', 'external' => 'Your id (external_id)'];
    public const PLATFORMS = ['n8n' => 'n8n', 'builtin' => 'Built-in', 'make' => 'Make.com', 'zapier' => 'Zapier', 'custom' => 'Custom API'];
    /** an n8n_reply task still waiting after this long is closed as "no reply" (the AI may legitimately stay silent) */
    private const STALE_MINUTES = 30;

    private static ?bool $ready = null;
    private static array $bySource = [];

    // ------------------------------------------------------------------ setup
    public static function ready(): bool
    {
        if (self::$ready !== null) return self::$ready;
        try { db()->query('SELECT department FROM ai_agents LIMIT 1'); db()->query('SELECT status FROM ai_agent_events LIMIT 1'); db()->query('SELECT requires FROM ai_departments LIMIT 1'); db()->query('SELECT callback_enc FROM ai_agents LIMIT 1'); db()->query('SELECT 1 FROM ai_agent_task_refs LIMIT 1'); db()->query('SELECT 1 FROM ai_agent_tasks LIMIT 1'); db()->query('SELECT 1 FROM ai_agent_events LIMIT 1'); return self::$ready = true; }
        catch (\Throwable) { return self::$ready = false; }
    }

    /** Apply migrations 017 + 018 from the browser (cPanel without a terminal). Idempotent; records them in `migrations` like database/migrate.php. */
    public static function install(): void
    {
        $pdo = db();
        $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(150) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
        foreach (self::MIGRATIONS as $m) {
            (require __DIR__ . '/../../database/migrations/' . $m)($pdo);
            $pdo->prepare('INSERT IGNORE INTO migrations (name) VALUES (?)')->execute([$m]);
        }
        self::$ready = null;
    }

    // ------------------------------------------------------------------ agents
    public static function agents(): array
    {
        return db()->query('SELECT * FROM ai_agents ORDER BY sort, name')->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $st = db()->prepare('SELECT * FROM ai_agents WHERE id=?'); $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** The agent's approval callback (decrypted). Never rendered or returned by any endpoint — only used server-side to notify n8n. */
    public static function callbackUrl(array $row): ?string
    {
        if (empty($row['callback_enc'])) return null;
        try { return EncryptionService::decrypt((string)$row['callback_enc']) ?: null; }
        catch (\Throwable $e) { log_error('ai agent callback decrypt failed: ' . $e->getMessage()); return null; }
    }

    /** Encrypt a callback URL for storage (null clears it). */
    public static function encryptCallback(?string $url): ?string
    {
        return $url === null || $url === '' ? null : EncryptionService::encrypt($url);
    }

    // ------------------------------------------------------------------ execution references
    public static function addRefs(int $taskId, array $refs): void
    {
        $st = db()->prepare('INSERT IGNORE INTO ai_agent_task_refs (task_id,system,ref,created_at) VALUES (?,?,?,NOW())');
        foreach ($refs as [$sys, $ref]) {
            $ref = trim((string)$ref);
            if ($ref === '' || !isset(self::REF_SYSTEMS[$sys])) continue;
            $st->execute([$taskId, $sys, mb_substr(redact_secrets($ref), 0, 150)]);
        }
    }

    /** @return array<int,array{system:string,label:string,ref:string}> */
    public static function refs(int $taskId): array
    {
        $st = db()->prepare('SELECT system, ref FROM ai_agent_task_refs WHERE task_id=? ORDER BY id'); $st->execute([$taskId]);
        return array_map(fn($r) => ['system' => $r['system'], 'label' => self::REF_SYSTEMS[$r['system']] ?? $r['system'], 'ref' => $r['ref']], $st->fetchAll());
    }

    // ------------------------------------------------------------------ departments
    /** Departments with their agent counts and state: active | planned | locked (needs an integration that is not built). */
    public static function departments(): array
    {
        $rows = db()->query("SELECT d.*, COUNT(a.id) AS agents, COALESCE(SUM(a.status='active'),0) AS active, COALESCE(SUM(a.status='planned'),0) AS planned
                             FROM ai_departments d LEFT JOIN ai_agents a ON a.department=d.name GROUP BY d.id ORDER BY d.sort, d.name")->fetchAll();
        foreach ($rows as &$d) {
            $d['locked'] = self::requirementMissing($d['requires']);
            $d['state'] = $d['locked'] ? 'locked' : ((int)$d['active'] > 0 ? 'active' : 'planned');
        }
        return $rows;
    }

    public static function department(string $slug): ?array
    {
        foreach (self::departments() as $d) if ($d['slug'] === $slug) return $d;
        return null;
    }

    /** true when the department needs an integration that does not exist yet (its agents must stay planned). */
    public static function departmentLocked(?string $name): bool
    {
        if (!$name) return false;
        $st = db()->prepare('SELECT requires FROM ai_departments WHERE name=?'); $st->execute([$name]);
        return self::requirementMissing($st->fetchColumn() ?: null);
    }

    private static function requirementMissing(?string $req): bool
    {
        return match ($req) { null, '' => false, 'social_media' => !SocialMediaService::enabled(), default => true };
    }

    public static function findBySlug(string $slug): ?array
    {
        $st = db()->prepare('SELECT * FROM ai_agents WHERE slug=?'); $st->execute([$slug]);
        $row = $st->fetch() ?: null;
        // Nora's legacy alias (spec rev 6, C1): after migration 040 renamed her row to nora-ai-master, the old slug nora-ai-csr still resolves to that
        // same row (Nora only, one direction). Exactly one canonical row must exist; anything else resolves to nothing.
        if ($row === null && strtolower(trim($slug)) === AiTaskCallbackAuth::NORA_LEGACY_SLUG) {
            $st = db()->prepare('SELECT * FROM ai_agents WHERE slug=?'); $st->execute([AiTaskCallbackAuth::NORA_SLUG]);
            $all = $st->fetchAll();
            $row = count($all) === 1 ? $all[0] : null;
        }
        return $row;
    }

    private static function reselect(string $source): ?int
    {
        $st = db()->prepare("SELECT id FROM ai_agents WHERE source=? AND status='active'"); $st->execute([$source]);
        $id = $st->fetchColumn();
        return self::$bySource[$source] = $id ? (int)$id : null;
    }

    /** Validated agent fields from a form or API. @throws \InvalidArgumentException */
    public static function cleanAgent(array $in, ?array $existing = null): array
    {
        $s = fn(string $k, int $max) => mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
        $d = [
            'name' => $s('name', 100), 'role' => $s('role', 120), 'department' => $s('department', 80) ?: null, 'description' => $s('description', 500) ?: null,
            'responsibilities' => mb_substr(trim(preg_replace("/\r\n?/", "\n", (string)($in['responsibilities'] ?? ''))), 0, 3000) ?: null,
            'icon' => preg_match('/^fa-[a-z0-9-]{2,36}$/', (string)($in['icon'] ?? '')) ? $in['icon'] : 'fa-robot',
            'color' => preg_match('/^#[0-9a-f]{6}$/i', (string)($in['color'] ?? '')) ? strtoupper($in['color']) : '#2563EB',
            'model' => $s('model', 80) ?: null,
            'platform' => array_key_exists((string)($in['platform'] ?? ''), self::PLATFORMS) ? $in['platform'] : 'n8n',
            'workflow_url' => $s('workflow_url', 300) ?: null, 'callback_url' => $s('callback_url', 300) ?: null,
            'status' => array_key_exists((string)($in['status'] ?? ''), self::AGENT_STATUSES) ? (string)$in['status'] : 'active',
        ];
        if ($d['name'] === '') throw new \InvalidArgumentException('Give the AI employee a name.');
        if ($d['role'] === '') throw new \InvalidArgumentException('Describe the role, e.g. "Social media content planner".');
        foreach (['workflow_url' => 'Workflow link', 'callback_url' => 'Approval callback URL'] as $k => $label) {
            if ($d[$k] !== null && !preg_match('#^https?://[^\s"<>]+$#i', $d[$k])) throw new \InvalidArgumentException("$label must be a full http(s) URL.");
        }
        if ($d['callback_url'] !== null) self::assertCallbackHost($d['callback_url']);
        if ($d['status'] !== 'planned' && self::departmentLocked($d['department']))
            throw new \InvalidArgumentException("The {$d['department']} department is planned: its AI employees stay “Planned” until its integrations are built. Save it as Planned.");
        if ($existing && $existing['source']) {
            $d['platform'] = $existing['platform']; // built-in agents keep their wiring
            if ($d['status'] === 'planned') throw new \InvalidArgumentException('A built-in agent is already working; pause it instead of marking it planned.');
        }
        return $d;
    }

    /** Callbacks may only go to the same host as the configured n8n webhook (no arbitrary outbound requests from the server). */
    private static function assertCallbackHost(string $url): void
    {
        $n8nHost = strtolower((string)parse_url(N8nService::url(), PHP_URL_HOST));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($n8nHost === '' || $host !== $n8nHost) throw new \InvalidArgumentException('The approval callback must be on your n8n server' . ($n8nHost ? " ($n8nHost)" : ' (set N8N_WEBHOOK_URL first)') . '.');
        if (env('APP_ENV') !== 'testing' && !str_starts_with(strtolower($url), 'https://')) throw new \InvalidArgumentException('The approval callback must use https://');
        // never the inbox's own Inbox → n8n webhook: that is the existing message contract of the live Master workflow
        $main = rtrim(strtolower((string)parse_url(N8nService::url(), PHP_URL_PATH)), '/');
        if ($main !== '' && rtrim(strtolower((string)parse_url($url, PHP_URL_PATH)), '/') === $main)
            throw new \InvalidArgumentException('That is the inbox’s main n8n webhook (Inbox → n8n messages). Use a separate webhook in a separate workflow for approvals.');
    }

    /** Approval callbacks call an n8n webhook = they run a workflow. OFF unless the server's .env says AI_N8N_CALLBACKS=true. */
    public static function callbacksEnabled(): bool
    {
        return filter_var((string)env('AI_N8N_CALLBACKS', 'false'), FILTER_VALIDATE_BOOLEAN);
    }

    public static function slugFor(string $name): string
    {
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'agent';
        $base = mb_substr($base, 0, 50); $slug = $base; $i = 2;
        while (self::findBySlug($slug) || AiTaskCallbackAuth::isNoraSlug($slug)) $slug = $base . '-' . $i++;   // Nora's slugs are reserved (C1)
        return $slug;
    }

    // ------------------------------------------------------------------ tasks
    /**
     * Create or update a task, keyed by (agent, external_id). Status only moves forward from a finished state when explicitly re-opened.
     * A completed task is terminal and an approval request can only be settled by a person (see refusal()): an update that would break either rule changes nothing
     * and sets $blocked to the reason ('' = done). $t['retry_only'] = a failed approval request may only continue through the administrator's Retry.
     * @return int task id
     */
    public static function upsertTask(int $agentId, array $t, ?string &$blocked = null): int
    {
        $blocked = '';
        $pdo = db();
        $ext = isset($t['external_id']) && $t['external_id'] !== '' ? mb_substr((string)$t['external_id'], 0, 100) : null;
        $status = in_array($t['status'] ?? '', self::STATUSES, true) ? $t['status'] : 'queued';
        $cur = null;
        if ($ext !== null) { $st = $pdo->prepare('SELECT * FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$agentId, $ext]); $cur = $st->fetch() ?: null; }
        $progress = isset($t['progress']) ? max(0, min(100, (int)$t['progress'])) : null; // null = the source did not report a percentage
        $finished = in_array($status, ['completed', 'failed', 'cancelled'], true);

        if (!$cur) {
            $pdo->prepare('INSERT INTO ai_agent_tasks (agent_id,external_id,parent_task_id,title,kind,status,progress,conversation_id,input_summary,output,error,created_at,started_at,finished_at,duration_ms,updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?,?,NOW())')
                ->execute([$agentId, $ext, $t['parent_task_id'] ?? null, mb_substr(redact_secrets(trim((string)($t['title'] ?? 'Task'))), 0, 200) ?: 'Task', $t['kind'] ?? null, $status, $progress,
                    $t['conversation_id'] ?? null, isset($t['input']) ? mb_substr(redact_secrets((string)$t['input']), 0, 1000) : null, isset($t['output']) ? mb_substr(redact_secrets((string)$t['output']), 0, 20000) : null,
                    isset($t['error']) ? mb_substr(redact_secrets((string)$t['error']), 0, 500) : null,
                    $status === 'queued' ? null : date('Y-m-d H:i:s'), $finished ? date('Y-m-d H:i:s') : null, $finished ? (int)($t['duration_ms'] ?? 0) ?: null : null]);
            $id = (int)$pdo->lastInsertId();
            if (!empty($t['refs'])) self::addRefs($id, $t['refs']);
            [$k, $m] = self::eventFor($status, (string)($t['title'] ?? 'Task'), true, $t['error'] ?? null);
            self::event($agentId, $id, $t['note'] ?? $m, $k, null, $status);
            self::touch($agentId);
            return $id;
        }

        $sets = ['updated_at=NOW()']; $args = []; $events = [];   // references and events are written only after the update went through
        // Leaving "needs approval" without a decision keeps the approval owed. Uses the status in the database, so it must stand before status=? (MySQL assigns left to right).
        if (isset($t['status']) && $status !== 'needs_approval') $sets[] = "decision=IF(status='needs_approval','" . self::APPROVAL_OWED . "',decision)";
        foreach (['title' => 200, 'kind' => 40] as $k => $max) if (isset($t[$k]) && trim((string)$t[$k]) !== '') { $sets[] = "$k=?"; $args[] = mb_substr(redact_secrets(trim((string)$t[$k])), 0, $max); }
        if (isset($t['input'])) { $sets[] = 'input_summary=?'; $args[] = mb_substr(redact_secrets((string)$t['input']), 0, 1000); }
        if (isset($t['output'])) {
            $t['output'] = redact_secrets((string)$t['output']);
            $sets[] = 'output=?'; $args[] = mb_substr((string)$t['output'], 0, 20000);
            if ((string)$t['output'] !== (string)$cur['output'] && empty($t['no_response_event'])) // a new result from the agent
                $events[] = ['Generated a response for “' . mb_substr((string)$cur['title'], 0, 120) . '”: ' . mb_strimwidth(preg_replace('/\s+/', ' ', (string)$t['output']), 0, 160, '…'), 'response', $cur['status']];
        }
        if (isset($t['error'])) { $sets[] = 'error=?'; $args[] = mb_substr(redact_secrets((string)$t['error']), 0, 500); }
        if (isset($t['conversation_id'])) { $sets[] = 'conversation_id=?'; $args[] = (int)$t['conversation_id'] ?: null; }
        if ($progress !== null) { $sets[] = 'progress=?'; $args[] = $progress; }
        if (isset($t['status']) && $status !== $cur['status']) {
            $sets[] = 'status=?'; $args[] = $status;
            if ($cur['started_at'] === null && $status !== 'queued') $sets[] = 'started_at=NOW()';
            if ($finished) { $sets[] = 'finished_at=NOW()'; $sets[] = 'duration_ms=?'; $args[] = isset($t['duration_ms']) ? (int)$t['duration_ms'] : max(0, (int)((time() - strtotime((string)($cur['started_at'] ?? $cur['created_at']))) * 1000)); }
            else { $sets[] = 'finished_at=NULL'; }
            if ($status === 'needs_approval') { $sets[] = 'decision=NULL'; $sets[] = 'decided_at=NULL'; $sets[] = 'decided_by=NULL'; }
            [$k, $m] = self::eventFor($status, (string)($t['title'] ?? $cur['title']), false, $t['error'] ?? null);
            $events[] = [$t['note'] ?? $m, $k, $status];
        }
        $args[] = $cur['id'];
        $retryOnly = !empty($t['retry_only']);
        $guard = isset($t['status']) ? self::refusalSql($status, $retryOnly) : '';   // decided by the database at write time, so whatever lands after the SELECT above still counts
        $u = $pdo->prepare('UPDATE ai_agent_tasks SET ' . implode(',', $sets) . ' WHERE id=?' . $guard);
        $u->execute($args);
        if ($guard !== '' && $u->rowCount() === 0) {   // 0 rows: refused by the guard, or nothing differed within the same second
            $st = $pdo->prepare('SELECT status, decision FROM ai_agent_tasks WHERE id=? FOR UPDATE'); $st->execute([$cur['id']]);
            $now = $st->fetch();
            if ($now && ($blocked = self::refusal($status, $now, $retryOnly)) !== '') return (int)$cur['id'];
        }
        if (!empty($t['refs'])) self::addRefs((int)$cur['id'], $t['refs']);
        foreach ($events as [$msg, $kind, $st]) self::event($agentId, (int)$cur['id'], $msg, $kind, null, $st);
        self::touch($agentId);
        return (int)$cur['id'];
    }

    /** ai_agent_tasks.decision while an approval request ended without a person deciding it. Internal: shown to people and n8n as "no decision". */
    private const APPROVAL_OWED = 'pending';

    public static function shownDecision(?string $decision): ?string { return $decision === self::APPROVAL_OWED ? null : $decision; }

    /**
     * May a task in state $row (status, decision) be given $status by anything other than an administrator? '' = yes, otherwise why not:
     *   already_completed  a completed task keeps its status
     *   waiting            it waits for a person: only a new request, a failure or a cancellation may be reported
     *   retry_required     it failed while waiting for a person: only the administrator's Retry continues it (Command Center tasks)
     *   approval_required  completing it needs an approval that was not given: never decided, changes requested, or rejected. Unknown values count as not given.
     * refusalSql() is the same rule for the WHERE of the UPDATE; keep the two together.
     */
    private static function refusal(string $status, array $row, bool $retryOnly): string
    {
        $was = (string)$row['status']; $decision = (string)($row['decision'] ?? '');
        if ($was === 'completed') return $status === 'completed' ? '' : 'already_completed';
        if ($was === 'needs_approval' && in_array($status, ['queued', 'running', 'completed'], true)) return 'waiting';
        if ($retryOnly && $was === 'failed' && $decision === self::APPROVAL_OWED && $status !== 'failed') return 'retry_required';
        return $status === 'completed' && !in_array($decision, ['', 'approved'], true) ? 'approval_required' : '';
    }

    private static function refusalSql(string $status, bool $retryOnly): string
    {
        $sql = $status === 'completed' ? " AND (status='completed' OR (status<>'needs_approval' AND COALESCE(decision,'') IN ('','approved')))" : " AND status<>'completed'";
        if (in_array($status, ['queued', 'running'], true)) $sql .= " AND status<>'needs_approval'";
        if ($retryOnly && $status !== 'failed') $sql .= " AND NOT (status='failed' AND COALESCE(decision,'')='" . self::APPROVAL_OWED . "')";
        return $sql;
    }

    /** @return array{0:int,1:array} The answer to a callback that refusal() turned down. n8n's workflows already know the reasons already_completed / approval_pending. */
    private static function refusalAnswer(string $why): array
    {
        $text = ['already_completed' => 'Task already completed.',
            'waiting' => 'This task is waiting for a human decision. n8n cannot continue it until an administrator approves it.',
            'retry_required' => 'This task failed while it was waiting for approval. An administrator must press Retry before it can continue.',
            'approval_required' => 'This result has not been approved. Report needs_approval and wait for an administrator to approve it.'][$why];
        return [409, ['ok' => false, 'error' => $text, 'reason' => $why === 'already_completed' ? $why : 'approval_pending']];
    }

    /**
     * What to show for an open task's progress. A percentage only when the agent itself reported one (n8n "progress");
     * otherwise the real execution state — never an invented number. @return array{pct:?int,text:string}
     */
    public static function progressInfo(string $status, $progress, ?string $source): array
    {
        $pct = $progress === null || $progress === '' ? null : max(0, min(100, (int)$progress));
        $text = match ($status) {
            'queued' => $source === 'n8n_reply' ? 'Queued — waiting to be sent to n8n' : 'Queued — not started yet',
            'running' => $source === 'n8n_reply' ? 'Running — n8n has the message, waiting for the AI reply' : ($pct === null ? 'Running — no progress percentage reported' : "Running — $pct% reported"),
            'needs_approval' => 'Waiting for your approval',
            default => self::EVENT_KINDS[['completed' => 'completed', 'failed' => 'error'][$status] ?? 'cancelled'][0],
        };
        return ['pct' => in_array($status, ['queued', 'running'], true) ? $pct : null, 'text' => $text];
    }

    /** The activity event for a task entering $status. @return array{0:string,1:string} [kind, message] */
    private static function eventFor(string $status, string $title, bool $new, ?string $error): array
    {
        $title = '“' . mb_substr($title, 0, 160) . '”';
        $err = $error ? ' — ' . mb_strimwidth(redact_secrets($error), 0, 200, '…') : '';
        return match ($status) {
            'queued' => ['received', ($new ? 'Received a task: ' : 'Re-queued: ') . $title],
            'running' => ['started', ($new ? 'Received and started: ' : 'Started processing ') . $title],
            'needs_approval' => ['approval_requested', "Sent $title for approval"],
            'completed' => ['completed', "Completed $title"],
            'failed' => ['error', "Error on $title$err"],
            default => ['cancelled', "Cancelled $title$err"],
        };
    }

    public static function event(int $agentId, ?int $taskId, string $message, string $kind = 'log', ?int $toAgentId = null, ?string $status = null): void
    {
        db()->prepare('INSERT INTO ai_agent_events (agent_id,task_id,to_agent_id,kind,status,message,created_at) VALUES (?,?,?,?,?,?,NOW())')
            ->execute([$agentId, $taskId, $toAgentId, mb_substr($kind, 0, 20), $status, mb_substr(redact_secrets($message), 0, 500)]);
    }

    private static function touch(int $agentId): void
    {
        if (AgentRowLock::deferTouch($agentId)) return;   // inside an agent-row-locked transaction: written right after COMMIT (never upgrades the shared lock)
        db()->prepare('UPDATE ai_agents SET last_seen_at=NOW() WHERE id=?')->execute([$agentId]);
    }

    /** Approve / reject a task waiting for approval. Tells the agent's n8n callback (if any) and records who decided. */
    public static function decide(int $taskId, string $decision, ?string $note, int $userId, string $userName): array
    {
        $orig = $decision;
        $decision = $decision === 'approve' ? 'approved' : 'rejected';
        $st = db()->prepare('SELECT t.*, a.callback_enc, a.name AS agent_name, a.slug FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE t.id=?');
        $st->execute([$taskId]);
        $t = $st->fetch();
        if (!$t) throw new \RuntimeException('Task not found.');
        if ($t['status'] !== 'needs_approval') throw new \RuntimeException('This task is not waiting for approval any more.');
        $cmd = null; try { $cmd = $t['external_id'] !== null ? AiTaskCommandService::byUuid((string)$t['external_id']) : null; } catch (\Throwable) { }
        if ($cmd) {   // Command Center task: one decision path (history, n8n notice, never completed by the click itself)
            try { $r = AiTaskCommandService::decide((int)$cmd['id'], $orig, $note, $userId, $userName); } catch (\InvalidArgumentException $e) { throw new \RuntimeException($e->getMessage()); }
            return ['decision' => $orig === 'approve' ? 'approved' : ($orig === 'reject' ? 'rejected' : 'changes'), 'status' => $r['status'] === 'awaiting_approval' ? 'needs_approval' : $r['status'], 'callback' => null];
        }
        if ($orig === 'changes') throw new \RuntimeException('Request changes is available for Command Center tasks only.');
        AgentPausedException::assertActive(self::find((int)$t['agent_id']));   // strict pause, early (unlocked) check; re-checked under the lock below
        $note = $note !== null ? mb_substr(trim($note), 0, 500) : null;
        $u = db()->prepare("UPDATE ai_agent_tasks SET decision=?, decision_note=?, decided_by=?, decided_at=NOW(), status=?, progress=IF(?='completed',100,progress),
                                   finished_at=IF(?='running',NULL,NOW()), updated_at=NOW() WHERE id=? AND status='needs_approval' AND agent_id=?");
        $t['callback_was_set'] = !empty($t['callback_enc']);
        $t['callback_url'] = self::callbacksEnabled() ? self::callbackUrl($t) : null; unset($t['callback_enc']); // decrypted only for this request; read-only mode = never called
        $next = $decision === 'approved' ? ($t['callback_url'] ? 'running' : 'completed') : 'cancelled'; // with a callback the workflow continues (e.g. publishes)
        // ARL (spec rev 6 D1-C): the employee's row is share-locked before the write; the decision is bound to that employee. Strict pause (Option B):
        // a paused (or planned) employee's task is refused on the locked row before any write, and no callback is sent; a deleted employee's cannot be decided.
        AgentRowLock::run((int)$t['agent_id'], function (?array $locked) use ($u, $t, $decision, $note, $userId, $userName, $next, $taskId) {
            if (!$locked) throw new \RuntimeException('Task not found.');
            AgentPausedException::assertActive($locked);
            $u->execute([$decision, $note ?: null, $userId, $next, $next, $next, $taskId, (int)$t['agent_id']]);
            if ($u->rowCount() !== 1) throw new \RuntimeException('This task was decided a moment ago by someone else.');
            self::event((int)$t['agent_id'], $taskId, ucfirst($decision) . " by $userName: " . mb_substr($t['title'], 0, 150) . ($note ? " — “{$note}”" : ''), 'approval', null, $next);
        });
        $sent = null;
        if ($t['callback_url']) $sent = self::callback($t, $decision, $note, $userName);
        return ['decision' => $decision, 'status' => $next, 'callback' => $sent ?? (!empty($t['callback_was_set']) ? 'off (read-only mode: n8n reads the decision with action "get")' : null)];
    }

    /** POST the decision to the agent's n8n webhook. Best effort; the decision is stored either way and n8n can also poll it. */
    private static function callback(array $t, string $decision, ?string $note, string $by): string
    {
        if (AiTaskCallbackAuth::isNora(['agent' => $t['slug']])) return 'not sent: this webhook would receive the shared secret, which Nora AI must not see (n8n reads the decision with action "get")';
        try { self::assertCallbackHost((string)$t['callback_url']); } catch (\InvalidArgumentException $e) { return 'not sent: ' . $e->getMessage(); }
        $body = json_encode(['event_type' => 'ai_task.decision', 'agent' => $t['slug'], 'task_id' => (int)$t['id'], 'external_id' => $t['external_id'],
            'title' => $t['title'], 'decision' => $decision, 'note' => $note, 'decided_by' => $by, 'output' => $t['output'], 'occurred_at' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ch = curl_init((string)$t['callback_url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => env('APP_ENV') === 'testing' ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Awan-Event-Type: ai_task.decision', 'X-Awan-Signature: ' . N8nService::secret()]]);
        $resp = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = $resp === false ? curl_error($ch) : null; curl_close($ch);
        $ok = $http >= 200 && $http < 300;
        ApiLogService::record('out', 'POST', 'n8n/ai-task-decision', $http ?: 0, null, $ok ? null : ($err ? mb_substr($err, 0, 200) : "HTTP $http"));
        if (!$ok) self::event((int)$t['agent_id'], (int)$t['id'], 'Could not notify n8n of the decision (' . ($err ? 'connection error' : "HTTP $http") . '). n8n can still read it with action "get".', 'log');
        return $ok ? 'sent' : 'failed';
    }

    // ------------------------------------------------------------------ hooks used by the inbox's own automations (never throw)
    /** @param bool $updateOnly only move an existing task forward (never create one from a later stage) */
    public static function recordFromSource(string $source, string $externalId, array $task, bool $updateOnly = false): void
    {
        try {
            if (!self::ready()) return;
            $agentId = self::reselect($source);
            if (!$agentId) return; // agent paused or deleted: nothing is recorded
            if ($updateOnly) {
                $st = db()->prepare("SELECT status FROM ai_agent_tasks WHERE agent_id=? AND external_id=?"); $st->execute([$agentId, $externalId]);
                $cur = $st->fetchColumn();
                if ($cur === false || in_array($cur, ['completed', 'failed', 'cancelled'], true)) return; // e.g. the reply already arrived before delivery bookkeeping
            }
            self::upsertTask($agentId, ['external_id' => $externalId] + $task);
        } catch (\Throwable $e) { log_error("ai agent record ($source) failed: " . $e->getMessage()); }
    }

    /** n8n reply sent (or failed): close the conversation's open WhatsApp-AI task, or record a finished one when n8n replied on its own. */
    public static function finishConversationTask(int $convId, string $status, string $replyId, ?string $output, ?string $error, ?string $title = null, ?string $note = null, array $refs = []): void
    {
        try {
            if (!self::ready() || !($agentId = self::reselect('n8n_reply'))) return;
            $st = db()->prepare("SELECT external_id FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $st->execute([$agentId, $convId]);
            $ext = $st->fetchColumn() ?: 'reply:' . $replyId;
            self::upsertTask($agentId, ['external_id' => $ext, 'title' => $title ?? 'AI reply', 'kind' => 'reply', 'status' => $status, 'conversation_id' => $convId,
                'output' => $output, 'error' => $error, 'note' => $note, 'refs' => array_merge([['n8n_reply', $replyId]], $refs)]);
        } catch (\Throwable $e) { log_error('ai agent finish task failed: ' . $e->getMessage()); }
    }

    /** Tasks n8n never answered are closed so "working" stays truthful. */
    public static function closeStale(): void
    {
        try {
            $agentId = self::reselect('n8n_reply');
            if (!$agentId) return;
            $st = db()->prepare("SELECT id, title FROM ai_agent_tasks WHERE agent_id=? AND status IN ('queued','running') AND COALESCE(updated_at,created_at) < NOW() - INTERVAL " . self::STALE_MINUTES . ' MINUTE LIMIT 50');
            $st->execute([$agentId]);
            foreach ($st->fetchAll() as $r) {
                $u = db()->prepare("UPDATE ai_agent_tasks SET status='cancelled', error=?, finished_at=NOW(), updated_at=NOW() WHERE id=? AND status IN ('queued','running')");
                $u->execute([$why = 'No reply from the AI within ' . self::STALE_MINUTES . ' minutes (it may have decided not to answer, or a human took over).', $r['id']]);
                if ($u->rowCount()) self::event($agentId, (int)$r['id'], 'Closed “' . mb_substr($r['title'], 0, 120) . '” — ' . $why, 'cancelled', null, 'cancelled');
            }
        } catch (\Throwable $e) { log_error('ai agent stale close failed: ' . $e->getMessage()); }
    }

    /**
     * A WhatsApp conversation the AI was handling went to a human (AI escalation, customer asked for a person, agent took over / replied).
     * Recorded on the CSR (n8n_reply) agent: its open task for the conversation is closed and an "escalated" event is logged.
     */
    public static function escalated(int $convId, string $reason, ?string $detail = null): void
    {
        try {
            if (!self::ready() || !($agentId = self::reselect('n8n_reply'))) return;
            $any = db()->prepare('SELECT 1 FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? LIMIT 1'); $any->execute([$agentId, $convId]);
            if ($reason !== 'ai_escalated' && !$any->fetchColumn()) return; // the AI never handled this chat: a human replying is not an escalation
            $who = db()->prepare('SELECT ct.name, ct.wa_id FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.id=?'); $who->execute([$convId]);
            $c = $who->fetch() ?: ['name' => null, 'wa_id' => '?'];
            $label = [
                'ai_escalated' => 'The AI escalated the conversation with %s to a human',
                'human_requested' => '%s asked for a person — conversation escalated to a human',
                'agent_takeover' => 'A human agent took over the conversation with %s',
                'agent_reply' => 'A human agent replied to %s — the AI stepped back',
                'handover' => 'Lead %s was handed over to a human agent',
            ][$reason] ?? 'Conversation with %s escalated to a human';
            $msg = sprintf($label, $c['name'] ?: '+' . $c['wa_id']) . ($detail ? ' — “' . mb_strimwidth(trim($detail), 0, 200, '…') . '”' : '');
            $st = db()->prepare("SELECT id FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $st->execute([$agentId, $convId]);
            $taskId = ($v = $st->fetchColumn()) ? (int)$v : null;
            if ($taskId) db()->prepare("UPDATE ai_agent_tasks SET status='cancelled', error=?, finished_at=NOW(), updated_at=NOW(),
                                          duration_ms=TIMESTAMPDIFF(SECOND, COALESCE(started_at, created_at), NOW())*1000 WHERE id=?")->execute(['Escalated to a human', $taskId]);
            else { // no open task: attach to the conversation's latest one, if any
                $st = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND conversation_id=? ORDER BY id DESC LIMIT 1'); $st->execute([$agentId, $convId]);
                $taskId = ($v = $st->fetchColumn()) ? (int)$v : null;
            }
            // without a task the event is not tied to a conversation, so it cannot be channel-scoped: keep the customer out of it
            if (!$taskId) $msg = "The AI escalated conversation #$convId to a human" . ($detail ? ' — “' . mb_strimwidth(trim($detail), 0, 200, '…') . '”' : '');
            self::event($agentId, $taskId, $msg, 'escalated', null, 'escalated');
            self::touch($agentId);
        } catch (\Throwable $e) { log_error('ai agent escalation record failed: ' . $e->getMessage()); }
    }

    // ------------------------------------------------------------------ machine API: POST /api/n8n/agent-task
    /** @return array{0:int,1:array} */
    public static function handleApi(array $in): array
    {
        if (!self::ready()) return [503, ['ok' => false, 'error' => 'AI Employees is not set up on this server yet (Dashboard → AI Employees → Set up).']];
        $slug = is_string($in['agent'] ?? null) ? trim($in['agent']) : '';
        $agent = $slug !== '' ? self::findBySlug($slug) : null;
        if (!$agent) return [404, ['ok' => false, 'error' => 'Unknown agent. Use the agent ID shown on its AI Employees page.', 'agents' => array_column(self::agents(), 'slug')]];
        $action = is_string($in['action'] ?? null) ? $in['action'] : 'task';
        $aid = (int)$agent['id'];
        $isNora = AiTaskCallbackAuth::isNoraSlug((string)$agent['slug']);   // Nora AI acts on her own tasks only: no hand-offs, no foreign parents, no chats, no unrouted commands
        $crossAgent = [403, ['ok' => false, 'error' => 'This AI employee can only act on its own tasks and feed.', 'reason' => 'cross_agent']];
        if ($agent['status'] === 'planned') return [409, ['ok' => false, 'error' => 'This AI employee is still a planned role. Activate it on the AI Employees dashboard first.', 'reason' => 'planned']];

        if ($action === 'heartbeat') { self::touch($aid); return [200, ['ok' => true, 'agent' => $agent['slug'], 'status' => $agent['status']]]; }   // the row's (canonical) slug, also when called with an alias
        if ($action === 'health') return self::recordHealth($agent, $in);

        $ext = is_scalar($in['external_id'] ?? null) ? trim((string)$in['external_id']) : '';
        if ($ext !== '' && !preg_match('/^[A-Za-z0-9._:\-]{1,100}$/', $ext)) return [422, ['ok' => false, 'error' => 'external_id: 1–100 letters, digits, . _ : -']];

        if ($action === 'get') {
            if ($ext === '') return [422, ['ok' => false, 'error' => 'external_id is required for action "get"']];
            $st = db()->prepare('SELECT id,status,progress,decision,decision_note,decided_at FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$aid, $ext]);
            $t = $st->fetch();
            return $t ? [200, ['ok' => true, 'task' => ['id' => (int)$t['id'], 'status' => $t['status'], 'progress' => $t['progress'] === null ? null : (int)$t['progress'], 'decision' => self::shownDecision($t['decision']), 'decision_note' => $t['decision_note'], 'decided_at' => $t['decided_at']]]]
                      : [404, ['ok' => false, 'error' => 'Task not found']];
        }

        if ($action === 'log') {
            $msg = trim((string)($in['message'] ?? ''));
            if ($msg === '') return [422, ['ok' => false, 'error' => 'message is required']];
            $taskId = null;
            if ($ext !== '') { $st = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$aid, $ext]); $taskId = ($v = $st->fetchColumn()) ? (int)$v : null; }
            $to = !empty($in['to_agent']) && is_string($in['to_agent']) ? self::findBySlug($in['to_agent']) : null;
            if ($isNora && !empty($in['to_agent']) && (!$to || (int)$to['id'] !== $aid)) return $crossAgent;   // no hand-off line in anybody else's feed
            $kind = $to ? 'handoff' : (in_array($in['event'] ?? null, ['response', 'escalated', 'error', 'log'], true) ? $in['event'] : 'log');
            $tStatus = null;
            if ($taskId) { $s3 = db()->prepare('SELECT status FROM ai_agent_tasks WHERE id=?'); $s3->execute([$taskId]); $tStatus = $s3->fetchColumn() ?: null; }
            self::event($aid, $taskId, $msg, $kind, $to ? (int)$to['id'] : null, $kind === 'escalated' ? 'escalated' : $tStatus);
            self::touch($aid);
            return [200, ['ok' => true]];
        }

        if ($action !== 'task') return [422, ['ok' => false, 'error' => 'Unknown action. Use task, log, get, heartbeat or health.']];
        if ($agent['status'] === 'paused') return [409, ['ok' => false, 'error' => 'This AI employee is paused on the dashboard.', 'reason' => 'paused']];
        if ($ext === '') return [422, ['ok' => false, 'error' => 'external_id is required (your own id for this task, e.g. the n8n execution id)']];
        $status = (string)($in['status'] ?? 'running');
        if (!in_array($status, self::STATUSES, true)) return [422, ['ok' => false, 'error' => 'status must be one of: ' . implode(', ', self::STATUSES)]];
        $title = trim((string)($in['title'] ?? ''));
        if ($isNora && !empty($in['parent'])) {   // a parent task must be Nora's own: nothing is ever written against another employee's task or feed
            $pa0 = is_array($in['parent']) ? self::findBySlug((string)($in['parent']['agent'] ?? '')) : null;
            if (!$pa0 || (int)$pa0['id'] !== $aid) return $crossAgent;
        }
        if ($isNora && isset($in['conversation_id']) && $in['conversation_id'] !== null && $in['conversation_id'] !== '') // her tasks come from the Command Center and belong to no chat
            return [422, ['ok' => false, 'error' => 'conversation_id is not allowed for this AI employee.', 'reason' => 'conversation_not_allowed']];
        $st = db()->prepare('SELECT id,output,status,decision FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $st->execute([$aid, $ext]);
        $prior = $st->fetch();
        $exists = (bool)$prior;
        if ($prior && $prior['status'] === 'completed' && $status !== 'completed') return self::refusalAnswer('already_completed');
        $cmd = $ext !== '' ? AiTaskCommandService::byUuid($ext) : null; // a task submitted from the Command Center: stricter rules, see below
        // Approval rules for every agent, Command Center task or not. (A cancelled / rejected Command Center task keeps its own answer below.)
        if ($prior && ($cmd['status'] ?? '') !== 'cancelled' && ($why = self::refusal($status, $prior, $cmd !== null)) !== '') return self::refusalAnswer($why);
        if ($cmd) {
            if ($cmd['status'] === 'cancelled') return [409, ['ok' => false, 'error' => 'This task was cancelled by an administrator. Stop the run.', 'reason' => 'cancelled']];
            if ($cmd['status'] === 'draft') return [409, ['ok' => false, 'error' => 'This task has not been submitted yet.', 'reason' => 'draft']];
            if ($cmd['dispatch_status'] === 'unrouted') return [409, ['ok' => false, 'error' => 'This task is still pending assignment and has not been sent to n8n.', 'reason' => 'pending_assignment']];
            if ($isNora && !$cmd['agent_id']) return [403, ['ok' => false, 'error' => 'This task was not assigned to this AI employee.', 'reason' => 'not_assigned_to_agent']];   // Nora never adopts a shared, unrouted command
            if ($cmd['agent_id'] && (int)$cmd['agent_id'] !== $aid) return [409, ['ok' => false, 'error' => 'This task was routed to a different AI employee.', 'reason' => 'wrong_agent']];
            if (!$cmd['agent_id']) { try { AiTaskCommandService::assertAgentAllowed($agent); } catch (\InvalidArgumentException $e) { return [409, ['ok' => false, 'error' => $e->getMessage(), 'reason' => 'agent_not_allowed']]; }
                if ($cmd['department'] && (string)$agent['department'] !== (string)$cmd['department']) return [409, ['ok' => false, 'error' => 'This task was routed to the ' . $cmd['department'] . ' department; choose an employee from it.', 'reason' => 'wrong_department']]; }
            if ($prior && $prior['status'] === 'needs_approval' && !in_array($status, ['needs_approval', 'failed'], true)) // only a person moves it on (Approve / Reject / Request changes)
                return [409, ['ok' => false, 'error' => 'This task is waiting for a human decision. n8n cannot continue it until an administrator approves it.', 'reason' => 'approval_pending']];
            if ($status === 'completed') { // a verified result: the answer itself and the n8n execution that produced it
                $outNow = $in['output'] ?? null; if (is_array($outNow)) $outNow = json_encode($outNow);
                $hasOut = (is_scalar($outNow) && trim(redact_secrets((string)$outNow)) !== '') || ($prior && trim((string)$prior['output']) !== '');
                $hasExec = (!empty($in['execution_id']) && is_scalar($in['execution_id'])) || ($prior && (bool)db()->query('SELECT 1 FROM ai_agent_task_refs WHERE task_id=' . (int)$prior['id'] . " AND system='n8n_execution' LIMIT 1")->fetchColumn());
                if (!$hasOut || !$hasExec) return [422, ['ok' => false, 'error' => 'A task from the Command Center can only be completed with its result: send "output" and "execution_id" together with status completed.', 'reason' => 'result_required']];
            }
            if (!$exists && $title === '') $title = mb_strimwidth(trim(preg_replace('/\s+/', ' ', (string)$cmd['instruction'])) ?: 'Voice instruction', 0, 120, '…');
        }
        if (!$exists && $title === '') return [422, ['ok' => false, 'error' => 'title is required for a new task']];
        $parent = null;
        if (!empty($in['parent']) && is_array($in['parent'])) { // delegation: {agent, external_id} of the task that handed this work over
            $pa = self::findBySlug((string)($in['parent']['agent'] ?? ''));
            if ($pa) { $s2 = db()->prepare('SELECT id FROM ai_agent_tasks WHERE agent_id=? AND external_id=?'); $s2->execute([(int)$pa['id'], (string)($in['parent']['external_id'] ?? '')]); $parent = ($v = $s2->fetchColumn()) ? ['id' => (int)$v, 'agent' => $pa] : null; }
        }
        $conv = isset($in['conversation_id']) ? (int)$in['conversation_id'] : null;
        if ($conv) { $c = db()->prepare('SELECT id FROM conversations WHERE id=?'); $c->execute([$conv]); if (!$c->fetchColumn()) $conv = null; }
        $out = $in['output'] ?? null;
        if (is_array($out)) $out = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $refs = [['external', $ext]];
        foreach (['execution_id' => 'n8n_execution', 'workflow_id' => 'n8n_workflow'] as $k => $sys) {
            if (!isset($in[$k]) || !is_scalar($in[$k]) || (string)$in[$k] === '') continue;
            if (!preg_match('/^[A-Za-z0-9._:\-]{1,150}$/', (string)$in[$k])) return [422, ['ok' => false, 'error' => "$k: 1–150 letters, digits, . _ : -"]];
            $refs[] = [$sys, (string)$in[$k]];
        }
        // ARL (spec rev 6 D1-C): the reporting employee's row is share-locked and re-checked before the first write; the task, its delivery state
        // and an adoption are written in that one transaction. A pause / rename that is in progress waits for it, or it waits and then refuses.
        try { $res = AgentRowLock::run($aid, function (?array $locked) use ($aid, $agent, $cmd, $ext, $refs, $title, $in, $status, $conv, $out, $parent) {
            if (!$locked) return [404, ['ok' => false, 'error' => 'Unknown agent. Use the agent ID shown on its AI Employees page.']];
            if ($locked['status'] === 'planned') return [409, ['ok' => false, 'error' => 'This AI employee is still a planned role. Activate it on the AI Employees dashboard first.', 'reason' => 'planned']];
            if ($locked['status'] === 'paused') return [409, ['ok' => false, 'error' => 'This AI employee is paused on the dashboard.', 'reason' => 'paused']];
            if ((string)$locked['slug'] !== (string)$agent['slug']) return [409, ['ok' => false, 'error' => 'This AI employee was changed a moment ago. Send the report again.', 'reason' => 'agent_changed']];
            if ($cmd && !$cmd['agent_id']) { try { AiTaskCommandService::assertAgentAllowed($locked); } catch (\InvalidArgumentException $e) { return [409, ['ok' => false, 'error' => $e->getMessage(), 'reason' => 'agent_not_allowed']]; } }
            $id = self::upsertTask($aid, array_filter([
                'retry_only' => $cmd !== null ? true : null, 'external_id' => $ext, 'refs' => $refs, 'title' => $title !== '' ? $title : null, 'kind' => is_string($in['kind'] ?? null) ? preg_replace('/[^a-z0-9_ -]/i', '', $in['kind']) : null,
                'status' => $status, 'progress' => isset($in['progress']) ? (int)$in['progress'] : null, 'conversation_id' => $conv,
                'input' => is_scalar($in['input'] ?? null) ? (string)$in['input'] : null, 'output' => is_scalar($out) ? (string)$out : null,
                'error' => is_scalar($in['error'] ?? null) ? (string)$in['error'] : null, 'parent_task_id' => $parent['id'] ?? null,
                'duration_ms' => isset($in['duration_ms']) ? (int)$in['duration_ms'] : null,
            ], fn($v) => $v !== null), $blocked);
            if ($blocked !== '') return self::refusalAnswer($blocked);   // completed, or sent for approval, by a concurrent callback after the check above
            if ($cmd) { AiTaskCommandService::noteReported($cmd); if (!$cmd['agent_id']) AiTaskCommandService::adopt($cmd, $agent); }
            return $id;
        }); } catch (AgentRowLockBusy $e) { return [503, ['ok' => false, 'error' => $e->getMessage(), 'reason' => 'busy']]; }   // rolled back: nothing written, n8n may send it again
        if (is_array($res)) return $res;   // refused under the lock: nothing was written
        $id = (int)$res;
        if ($parent && !$exists) self::event((int)$parent['agent']['id'], $parent['id'], $parent['agent']['name'] . ' handed “' . mb_substr($title, 0, 120) . '” to ' . $agent['name'], 'handoff', $aid);
        return [200, ['ok' => true, 'task_id' => $id, 'created' => !$exists]];
    }

    // ------------------------------------------------------------------ dashboard data
    /** Per agent: current task, counts, success rate, average duration, last execution, connection. */
    public static function overview(): array
    {
        self::closeStale();
        $agents = self::agents();
        $stats = [];
        foreach (db()->query("SELECT agent_id,
                    SUM(created_at >= CURDATE()) AS today,
                    SUM(status='completed' AND finished_at >= NOW() - INTERVAL 7 DAY) AS ok7,
                    SUM(status='failed' AND finished_at >= NOW() - INTERVAL 7 DAY) AS fail7,
                    SUM(status='completed' AND finished_at >= CURDATE()) AS ok_today,
                    SUM(status='failed' AND finished_at >= CURDATE()) AS fail_today,
                    SUM(status='completed') AS ok_total, SUM(status='failed') AS fail_total,
                    SUM(status IN ('queued')) AS queued, SUM(status='running') AS running, SUM(status='needs_approval') AS approval,
                    AVG(CASE WHEN status='completed' AND finished_at >= NOW() - INTERVAL 7 DAY THEN duration_ms END) AS avg_ms,
                    MAX(COALESCE(finished_at, started_at, created_at)) AS last_run,
                    MAX(CASE WHEN status='failed' THEN finished_at END) AS last_fail_at, MAX(CASE WHEN status='completed' THEN finished_at END) AS last_ok_at
                  FROM (SELECT t.* FROM ai_agent_tasks t LEFT JOIN conversations c0 ON c0.id=t.conversation_id WHERE 1=1" . self::scopeSql('t', 'c0') . ") ai_agent_tasks GROUP BY agent_id") as $r) $stats[(int)$r['agent_id']] = $r;
        $cur = [];
        foreach (db()->query("SELECT t.* FROM ai_agent_tasks t JOIN (SELECT t0.agent_id, MAX(t0.id) id FROM ai_agent_tasks t0 LEFT JOIN conversations c0 ON c0.id=t0.conversation_id WHERE t0.status IN ('running','queued')" . self::scopeSql('t0', 'c0') . " GROUP BY t0.agent_id) x ON x.id=t.id") as $r) $cur[(int)$r['agent_id']] = $r;
        $wait = [];
        foreach (db()->query("SELECT t.* FROM ai_agent_tasks t JOIN (SELECT t0.agent_id, MAX(t0.id) id FROM ai_agent_tasks t0 LEFT JOIN conversations c0 ON c0.id=t0.conversation_id WHERE t0.status='needs_approval'" . self::scopeSql('t0', 'c0') . " GROUP BY t0.agent_id) x ON x.id=t.id") as $r) $wait[(int)$r['agent_id']] = $r;
        $last = [];
        foreach (db()->query("SELECT t.agent_id, t.status, t.title FROM ai_agent_tasks t JOIN (SELECT t0.agent_id, MAX(t0.id) id FROM ai_agent_tasks t0 LEFT JOIN conversations c0 ON c0.id=t0.conversation_id WHERE t0.status IN ('completed','failed','cancelled')" . self::scopeSql('t0', 'c0') . " GROUP BY t0.agent_id) x ON x.id=t.id") as $r) $last[(int)$r['agent_id']] = $r;

        $n8n = N8nService::configured();
        $lockedDepts = array_column(array_filter(self::departments(), fn($d) => $d['locked']), 'name');
        foreach ($agents as &$a) {
            $a['dept_locked'] = in_array($a['department'], $lockedDepts, true);
            $s = $stats[(int)$a['id']] ?? [];
            $ok = (int)($s['ok7'] ?? 0); $fail = (int)($s['fail7'] ?? 0);
            $a['stats'] = ['today' => (int)($s['today'] ?? 0), 'ok_today' => (int)($s['ok_today'] ?? 0), 'fail_today' => (int)($s['fail_today'] ?? 0), 'ok7' => $ok, 'fail7' => $fail,
                'ok_total' => (int)($s['ok_total'] ?? 0), 'fail_total' => (int)($s['fail_total'] ?? 0),
                'rate' => $ok + $fail ? (int)round($ok * 100 / ($ok + $fail)) : null, 'avg_ms' => isset($s['avg_ms']) ? (int)$s['avg_ms'] : null,
                'queued' => (int)($s['queued'] ?? 0), 'running' => (int)($s['running'] ?? 0), 'approval' => (int)($s['approval'] ?? 0)];
            $a['last_run'] = $s['last_run'] ?? null;
            $a['last_active'] = max((string)($s['last_run'] ?? ''), (string)($a['last_seen_at'] ?? '')) ?: null; // last task activity or last heartbeat
            $a['current'] = $cur[(int)$a['id']] ?? null;
            $a['last'] = $last[(int)$a['id']] ?? null;
            $a['waiting'] = $wait[(int)$a['id']] ?? null;
            $a['state'] = $a['status'] === 'planned' ? 'planned' : ($a['status'] === 'paused' ? 'paused' : ($a['current'] && $a['current']['status'] === 'running' ? 'working'
                : ($a['waiting'] ? 'approval' : ($a['current'] ? 'queued' : ($a['last'] && $a['last']['status'] === 'failed' ? 'error' : 'idle')))));
            $a['connection'] = self::connection($a, $n8n);
            $a['ops'] = self::ops($a, $s);
        }
        return $agents;
    }

    /** An agent counts as Connected while it has reported (heartbeat or task) within this many seconds — the same window connection() uses. */
    public const REPORT_FRESH = 86400;
    /** A failed task is the agent's current Error for this long, unless a later task succeeded. */
    public const ERROR_WINDOW = 86400;
    /** Built-in agents have no heartbeat: their connection is read from configuration, which is not a live ping. */
    private const CONFIG_BASED = ['n8n_reply', 'rules', 'lead_followup'];

    /**
     * Operational status, derived only from evidence in the database — never from the enabled flag alone.
     *
     *   Enabled    the record is switched on (status 'active'). Planned and paused roles are not enabled.
     *   Connected  enabled AND there is evidence of a working link: it reported (heartbeat / task) within REPORT_FRESH, or — for the
     *              built-in agents — its integration is configured (basis 'configuration': not a live ping).
     *   Available  connected, nothing running and nothing waiting for approval.
     *   Busy       connected and a task is running or waiting for approval (queued-only work does not make an agent Busy).
     *   Offline    enabled but no evidence of a link: never reported, quiet for over REPORT_FRESH, or its integration is switched off.
     *   Error      enabled and its integration is misconfigured, or its most recent finished task failed within ERROR_WINDOW.
     *   Disabled   planned or paused: none of the above applies.
     *
     * assigned = tasks queued + running + waiting for approval; completed / failed = all-time, within the viewer's number scope.
     *
     * @param array $s the agent's row from the stats query in overview() (may be empty)
     * @return array{enabled:bool,connected:bool,state:string,label:string,tone:string,reason:string,basis:?string,evidence_at:?string,assigned:int,completed:int,failed:int}
     */
    public static function ops(array $a, array $s): array
    {
        $running = (int)($s['running'] ?? 0); $approval = (int)($s['approval'] ?? 0); $queued = (int)($s['queued'] ?? 0);
        $out = ['enabled' => false, 'connected' => false, 'state' => 'disabled', 'label' => 'Disabled', 'tone' => 'off', 'reason' => '', 'basis' => null, 'evidence_at' => null,
                'assigned' => $queued + $running + $approval, 'completed' => (int)($s['ok_total'] ?? 0), 'failed' => (int)($s['fail_total'] ?? 0)];
        if ($a['status'] === 'planned') return ['label' => 'Planned', 'reason' => 'Planned role — not enabled, not connected.'] + $out;
        if ($a['status'] === 'paused') return ['label' => 'Paused', 'reason' => 'Paused on the dashboard — it receives no work.'] + $out;
        $out['enabled'] = true;
        $builtIn = in_array((string)($a['source'] ?? ''), self::CONFIG_BASED, true);
        $out['basis'] = $builtIn ? 'configuration' : 'report';
        $out['evidence_at'] = $builtIn ? null : ($a['last_seen_at'] ?: null);
        [$ct, $cl] = $a['connection'] ?? self::connection($a);
        $failAt = !empty($s['last_fail_at']) ? strtotime((string)$s['last_fail_at']) : 0;
        $okAt = !empty($s['last_ok_at']) ? strtotime((string)$s['last_ok_at']) : 0;
        $recentFail = $failAt > 0 && $failAt > time() - self::ERROR_WINDOW && $failAt >= $okAt;
        if ($ct === 'bad') return ['state' => 'error', 'label' => 'Error', 'tone' => 'bad', 'reason' => $cl] + $out;
        if ($ct !== 'ok') return ['state' => 'offline', 'label' => 'Offline', 'tone' => 'off', 'reason' => $cl] + $out;
        $out['connected'] = true;
        if ($recentFail) return ['state' => 'error', 'label' => 'Error', 'tone' => 'bad', 'reason' => 'Its latest task failed ' . self::ago((string)$s['last_fail_at']) . '.'] + $out;
        if ($running > 0) return ['state' => 'busy', 'label' => 'Busy', 'tone' => 'run', 'reason' => $running . ' task' . ($running === 1 ? '' : 's') . ' running.'] + $out;
        if ($approval > 0) return ['state' => 'busy', 'label' => 'Busy', 'tone' => 'run', 'reason' => 'Waiting for ' . $approval . ' approval' . ($approval === 1 ? '' : 's') . '.'] + $out;
        return ['state' => 'available', 'label' => 'Available', 'tone' => 'ok', 'reason' => $queued ? $queued . ' queued, none running.' : 'Connected, no work in progress.'] + $out;
    }

    private static function ago(string $ts): string
    {
        $d = max(0, time() - strtotime($ts));
        return $d < 3600 ? max(1, (int)floor($d / 60)) . ' min ago' : (int)floor($d / 3600) . ' h ago';
    }

    /** Counts of agents per operational state, from the same ops() results the cards show. */
    public static function opsSummary(array $agents): array
    {
        $o = ['total' => count($agents), 'enabled' => 0, 'connected' => 0, 'available' => 0, 'busy' => 0, 'offline' => 0, 'error' => 0, 'disabled' => 0];
        foreach ($agents as $a) {
            $p = $a['ops'] ?? null; if (!$p) continue;
            $o['enabled'] += $p['enabled'] ? 1 : 0; $o['connected'] += $p['connected'] ? 1 : 0; $o[$p['state']]++;
        }
        return $o;
    }

    /** [state ok|warn|bad|off, label] */
    public static function connection(array $a, ?bool $n8n = null): array
    {
        if ($a['status'] === 'planned') return ['off', 'Not connected'];
        if ($a['status'] === 'paused') return ['off', 'Paused'];
        $n8n ??= N8nService::configured();
        return match ($a['source']) {
            'n8n_reply' => !$n8n ? ['bad', 'n8n not configured'] : (array_filter(N8nService::channelModes(), fn($m) => in_array($m, ['ai', 'rules_ai'], true)) ? ['ok', 'Connected to n8n'] : ['warn', 'No number set to AI']),
            'rules' => RulesAssistantService::connectionPair(),
            'lead_followup' => \App\Models\Setting::get('lead_ai_enabled', '0') === '1' ? ['ok', 'Built in · active'] : ['warn', 'Switched off in EduPortal'],
            default => self::healthRequired($a) ? self::healthConnection($a) : ($a['last_seen_at'] && strtotime((string)$a['last_seen_at']) > time() - 86400 ? ['ok', 'Reporting'] : ($a['last_seen_at'] ? ['warn', 'Quiet for over a day'] : ['off', 'Waiting for first report'])),
        };
    }

    // ------------------------------------------------------------------ verified health reports (n8n agents such as Hira)
    /** Checks the n8n workflow must report about itself (booleans). callback_ok is also required when the agent has a callback URL. */
    public const HEALTH_CHECKS = [
        'workflow_active'    => 'The workflow is active in n8n',
        'whatsapp_mapped'    => 'The WhatsApp number mapping works',
        'takeover_respected' => 'It stops when the AI is paused or a human took over',
        'duplicate_guard'    => 'It does not answer the same message twice',
        'callback_ok'        => 'Its callback answers',
    ];
    /** Checks the SERVER verifies itself. */
    public const HEALTH_SERVER_CHECKS = ['agent_id_match' => 'The reported agent id is this agent', 'agent_active' => 'The agent is switched on', 'ai_number_ready' => 'A WhatsApp number is set to AI mode'];
    public const HEALTH_FRESH = 21600; // a passing report counts for 6 hours

    public static function healthReady(): bool
    {
        static $r = null;
        if ($r !== null) return $r;
        try { db()->query('SELECT 1 FROM ai_agent_health LIMIT 1'); return $r = true; } catch (\Throwable) { return $r = false; }
    }

    /** Agents that must prove themselves with a health report before they can show as Connected: the ones listed in the setting (default Hira) and any that ever sent one. */
    public static function healthRequired(array $a): bool
    {
        if (!empty($a['source']) || ($a['platform'] ?? '') === 'builtin') return false;
        $slugs = array_filter(array_map('trim', explode(',', (string)\App\Models\Setting::get('health_required_slugs', 'hira-csr-agent'))));
        if (in_array((string)$a['slug'], $slugs, true)) return true;
        return self::healthReady() && (bool)self::latestHealth((int)$a['id']);
    }

    public static function latestHealth(int $agentId): ?array
    {
        if (!self::healthReady()) return null;
        $st = db()->prepare('SELECT * FROM ai_agent_health WHERE agent_id=? ORDER BY id DESC LIMIT 1'); $st->execute([$agentId]);
        return $st->fetch() ?: null;
    }

    public static function healthHistory(int $agentId, int $n = 10): array
    {
        if (!self::healthReady()) return [];
        $st = db()->prepare('SELECT * FROM ai_agent_health WHERE agent_id=? ORDER BY id DESC LIMIT ' . max(1, min(50, $n))); $st->execute([$agentId]);
        return $st->fetchAll();
    }

    /** [state, label] for an agent that must send health reports. */
    public static function healthConnection(array $a): array
    {
        if (!self::healthReady()) return ['off', 'Needs migration 034 (health reports)'];
        $h = self::latestHealth((int)$a['id']);
        if (!$h) return ['off', 'Waiting for first health report'];
        if (!(int)$h['ok']) return ['bad', 'Health check failing: ' . mb_strimwidth((string)$h['failed'], 0, 70, '…')];
        if (strtotime((string)$h['reported_at']) < time() - self::HEALTH_FRESH) return ['warn', 'Health report is stale (last ' . date('d M H:i', strtotime((string)$h['reported_at'])) . ')'];
        return ['ok', 'Connected · health verified'];
    }

    /** POST /api/n8n/agent-task  action=health. The server, not the sender, decides whether the agent is healthy. */
    private static function recordHealth(array $agent, array $in): array
    {
        if (!self::healthReady()) return [503, ['ok' => false, 'error' => 'Health reports need migration 034_agent_health_reports. Run the migration first.']];
        $aid = (int)$agent['id'];
        $exec = is_scalar($in['execution_id'] ?? null) ? trim((string)$in['execution_id']) : '';
        if ($exec !== redact_secrets($exec)) $exec = '';   // it held a credential: drop it (a common "[redacted]" would make every later report look like a duplicate)
        if ($exec !== '' && !preg_match('/^[A-Za-z0-9._:\-]{1,100}$/', $exec)) return [422, ['ok' => false, 'error' => 'execution_id: 1–100 letters, digits, . _ : -']];
        $sent = is_array($in['checks'] ?? null) ? $in['checks'] : [];
        $required = ['workflow_active', 'whatsapp_mapped', 'takeover_respected', 'duplicate_guard'];
        if (!empty($agent['callback_url']) || !empty($agent['callback_enc'])) $required[] = 'callback_ok';
        $checks = []; $failed = [];
        foreach ($required as $k) {                       // only an explicit JSON true counts; a missing or any other value is a failure
            $checks[$k] = ($sent[$k] ?? null) === true;
            if (!$checks[$k]) $failed[] = $k . (($sent[$k] ?? null) === null ? ' (not reported)' : '');
        }
        $checks['agent_id_match'] = isset($in['agent_id']) && is_scalar($in['agent_id']) && (string)(int)$in['agent_id'] === (string)$in['agent_id'] && (int)$in['agent_id'] === $aid;
        if (!$checks['agent_id_match']) $failed[] = 'agent_id_match';
        $checks['agent_active'] = $agent['status'] === 'active';
        if (!$checks['agent_active']) $failed[] = 'agent_active';
        $checks['ai_number_ready'] = (int)db()->query("SELECT COUNT(*) FROM whatsapp_channels WHERE is_active=1 AND automation_mode IN ('ai','rules_ai')")->fetchColumn() > 0;
        if (!$checks['ai_number_ready']) $failed[] = 'ai_number_ready';
        $ok = !$failed;
        $prev = self::latestHealth($aid);
        $version = isset($in['version']) && is_scalar($in['version']) ? mb_substr(preg_replace('/[^\w.\- +:]/u', '', redact_secrets((string)$in['version'])) ?? '', 0, 40) : null;
        $detail = isset($in['detail']) && is_scalar($in['detail']) ? mb_substr(redact_secrets(trim(preg_replace('/\s+/', ' ', (string)$in['detail']) ?? '')), 0, 200) : null;
        $ins = db()->prepare('INSERT IGNORE INTO ai_agent_health (agent_id,ok,checks,failed,version,execution_id,detail,reported_at) VALUES (?,?,?,?,?,?,?,NOW())');
        $ins->execute([$aid, $ok ? 1 : 0, json_encode($checks), mb_substr(implode(', ', $failed), 0, 255), $version ?: null, $exec !== '' ? $exec : null, $detail ?: null]);
        $dup = $ins->rowCount() === 0;
        if (!$dup) {
            self::touch($aid);
            db()->prepare('DELETE FROM ai_agent_health WHERE agent_id=? AND id <= (SELECT m FROM (SELECT id AS m FROM ai_agent_health WHERE agent_id=? ORDER BY id DESC LIMIT 1 OFFSET 100) x)')->execute([$aid, $aid]);
            if (!$prev || (bool)(int)$prev['ok'] !== $ok) self::event($aid, null, $ok ? 'Health report passed: connected and verified' : 'Health report failed: ' . implode(', ', $failed), $ok ? 'log' : 'error', null, null);
        }
        return [200, ['ok' => true, 'agent' => $agent['slug'], 'healthy' => $ok, 'failed' => $failed, 'duplicate' => $dup, 'valid_for_seconds' => self::HEALTH_FRESH]];
    }

    /** Tasks for the board / history. */
    /**
     * Channel scope for the signed-in user, the same rule as the inbox (allowed_channel_ids): a task linked to a WhatsApp conversation
     * on a number the user may not access is invisible to them — list, count, detail, activity and agent cards alike.
     * Tasks without a conversation (n8n content work etc.) are not channel-bound. No signed-in user (CLI / machine API) = no scope.
     * @param string $t task alias  @param string $cv conversations alias (must be LEFT JOINed on t.conversation_id)
     */
    public static function scopeSql(string $t = 't', string $cv = 'cv'): string
    {
        if (!function_exists('auth_user') || !auth_user()) return '';
        $allowed = allowed_channel_ids();
        if ($allowed === null) return '';
        return $allowed ? " AND ($t.conversation_id IS NULL OR $cv.channel_id IN (" . implode(',', array_map('intval', $allowed)) . '))' : " AND $t.conversation_id IS NULL";
    }

    /** Is this task visible to the signed-in user (channel scope)? */
    public static function taskVisible(int $taskId): bool
    {
        $st = db()->prepare('SELECT 1 FROM ai_agent_tasks t LEFT JOIN conversations cv ON cv.id=t.conversation_id WHERE t.id=?' . self::scopeSql()); $st->execute([$taskId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Task filters shared by the board, the Tasks page and the agent history:
     *   agent_id, status (list), q (title / input / result / error / customer), department, from / to (Y-m-d, by created date).
     * @return array{0:string,1:array} WHERE clause + params (aliases: t = task, a = agent, ct = contact)
     */
    private static function taskWhere(array $f): array
    {
        $w = ['1=1']; $a = [];
        if (!empty($f['agent_id'])) { $w[] = 't.agent_id=?'; $a[] = (int)$f['agent_id']; }
        if (!empty($f['status'])) { $list = array_values(array_intersect((array)$f['status'], self::STATUSES)); if ($list) { $w[] = 't.status IN (' . implode(',', array_fill(0, count($list), '?')) . ')'; array_push($a, ...$list); } }
        if (!empty($f['department'])) { $w[] = 'a.department=?'; $a[] = (string)$f['department']; }
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            if (!empty($f[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f[$k])) { $w[] = "t.created_at $op ?"; $a[] = $k === 'to' ? date('Y-m-d', strtotime($f[$k] . ' +1 day')) : $f[$k]; }
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%'; // LIKE wildcards in the search are literal
            $w[] = '(t.title LIKE ? OR t.input_summary LIKE ? OR t.output LIKE ? OR t.error LIKE ? OR ct.name LIKE ? OR ct.wa_id LIKE ? OR t.external_id LIKE ?)';
            array_push($a, $like, $like, $like, $like, $like, $like, $like);
        }
        return [implode(' AND ', $w) . self::scopeSql(), $a];
    }

    private const TASK_FROM = 'FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id LEFT JOIN conversations cv ON cv.id=t.conversation_id LEFT JOIN contacts ct ON ct.id=cv.contact_id';

    public static function tasks(array $f = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $args] = self::taskWhere($f);
        $st = db()->prepare("SELECT t.*, a.name AS agent_name, a.icon, a.color, a.slug, a.department, a.source AS agent_source, ct.name AS contact_name, ct.wa_id, p.title AS parent_title, pa.name AS parent_agent
                             " . self::TASK_FROM . "
                             LEFT JOIN ai_agent_tasks p ON p.id=t.parent_task_id LEFT JOIN ai_agents pa ON pa.id=p.agent_id
                             WHERE $where ORDER BY COALESCE(t.updated_at, t.created_at) DESC, t.id DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset));
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function countTasks(array $f = []): int
    {
        [$where, $args] = self::taskWhere($f);
        $st = db()->prepare('SELECT COUNT(*) ' . self::TASK_FROM . " WHERE $where"); $st->execute($args);
        return (int)$st->fetchColumn();
    }

    /** Dashboard headline numbers, straight from the agents and tasks tables (n8n reports + built-in automations). */
    public static function summary(): array
    {
        $a = db()->query("SELECT COUNT(*) total, COALESCE(SUM(status='active'),0) active, COALESCE(SUM(status='paused'),0) paused, COALESCE(SUM(status='planned'),0) planned FROM ai_agents")->fetch();
        $t = db()->query("SELECT COALESCE(SUM(status='running'),0) running, COALESCE(SUM(status='completed'),0) completed,
                                 COALESCE(SUM(status IN ('queued','needs_approval')),0) pending, COALESCE(SUM(status='queued'),0) queued,
                                 COALESCE(SUM(status='needs_approval'),0) approval, COALESCE(SUM(status='failed'),0) failed,
                                 COALESCE(SUM(status='completed' AND finished_at >= CURDATE()),0) completed_today,
                                 COALESCE(SUM(status='failed' AND finished_at >= CURDATE()),0) failed_today,
                                 COALESCE(SUM(status='completed' AND finished_at >= NOW() - INTERVAL 7 DAY),0) ok7,
                                 COALESCE(SUM(status='failed' AND finished_at >= NOW() - INTERVAL 7 DAY),0) fail7
                          FROM (SELECT t.* FROM ai_agent_tasks t LEFT JOIN conversations c0 ON c0.id=t.conversation_id WHERE 1=1" . self::scopeSql('t', 'c0') . ") ai_agent_tasks")->fetch();
        $out = array_map('intval', ['agents' => $a['total'], 'active' => $a['active'], 'paused' => $a['paused'], 'planned' => $a['planned']] + $t);
        $out['rate7'] = $out['ok7'] + $out['fail7'] ? (int)round($out['ok7'] * 100 / ($out['ok7'] + $out['fail7'])) : null;
        $w = db()->query("SELECT COUNT(DISTINCT agent_id) FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id WHERE t.status='running' AND a.status='active'");
        $out['working_agents'] = (int)$w->fetchColumn();
        // Command Center tasks that have no AI employee task row yet: waiting for an owner, or failed before anyone had them (delivery failed)
        $out['pending_assignment'] = 0; $out['cmd_failed'] = 0;
        if (AiTaskCommandService::ready()) {
            $c = db()->query("SELECT COALESCE(SUM(c.status='queued' AND c.dispatch_status='unrouted'),0) unrouted,
                                     COALESCE(SUM(c.status='failed'),0) failed, COALESCE(SUM(c.status='failed' AND c.updated_at >= CURDATE()),0) failed_today
                              FROM ai_task_requests c WHERE NOT EXISTS (SELECT 1 FROM ai_agent_tasks x WHERE x.external_id=c.command_uuid)")->fetch();
            $out['pending_assignment'] = (int)$c['unrouted']; $out['cmd_failed'] = (int)$c['failed'];
            $out['failed'] += (int)$c['failed']; $out['failed_today'] += (int)$c['failed_today'];
        }
        return $out;
    }

    /** Every number the dashboard cards show, straight from the database, as JSON-ready data (also what the live refresh polls). */
    public static function stats(): array
    {
        $S = self::summary(); $O = self::opsSummary(self::overview());
        return [
            'server_time' => time(),
            'agents' => ['total' => $S['agents'], 'active' => $S['active'], 'enabled' => $O['enabled'], 'connected' => $O['connected'], 'available' => $O['available'], 'busy' => $O['busy'],
                         'offline' => $O['offline'], 'error' => $O['error'], 'disabled' => $O['disabled']],
            'tasks' => ['running' => $S['running'], 'completed' => $S['completed'], 'failed' => $S['failed'], 'pending_approvals' => $S['approval'], 'queued' => $S['queued'], 'pending' => $S['pending'],
                        'pending_assignment' => $S['pending_assignment'], 'completed_today' => $S['completed_today'], 'failed_today' => $S['failed_today']],
        ];
    }


    public static function events(int $limit = 25, ?int $agentId = null): array
    {
        $st = db()->prepare('SELECT e.*, a.name AS agent_name, a.icon, a.color, a.source, ta.name AS to_name, ta.color AS to_color, t.title AS task_title, t.status AS task_status, t.conversation_id
                             FROM ai_agent_events e JOIN ai_agents a ON a.id=e.agent_id
                             LEFT JOIN ai_agents ta ON ta.id=e.to_agent_id LEFT JOIN ai_agent_tasks t ON t.id=e.task_id LEFT JOIN conversations cv ON cv.id=t.conversation_id
                             WHERE 1=1' . ($agentId ? ' AND (e.agent_id=? OR e.to_agent_id=?)' : '') . self::scopeSql() . ' ORDER BY e.id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute($agentId ? [$agentId, $agentId] : []);
        return $st->fetchAll();
    }

    /** Last 7 days: completed / failed per day (optionally one agent). */
    public static function daily(?int $agentId = null): array
    {
        $out = [];
        for ($i = 6; $i >= 0; $i--) $out[date('Y-m-d', strtotime("-$i day"))] = ['ok' => 0, 'fail' => 0];
        $st = db()->prepare("SELECT DATE(finished_at) d, SUM(status='completed') ok, SUM(status='failed') fail FROM ai_agent_tasks
                             WHERE finished_at >= CURDATE() - INTERVAL 6 DAY" . ($agentId ? ' AND agent_id=?' : '') . ' GROUP BY DATE(finished_at)');
        $st->execute($agentId ? [$agentId] : []);
        foreach ($st->fetchAll() as $r) if (isset($out[$r['d']])) $out[$r['d']] = ['ok' => (int)$r['ok'], 'fail' => (int)$r['fail']];
        return $out;
    }
}
