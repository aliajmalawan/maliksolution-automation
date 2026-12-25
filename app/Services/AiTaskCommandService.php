<?php
namespace App\Services;

/**
 * AI Task Command Center — the administrator's instruction to the AI team, from submit to a verified result.
 *
 *   Draft → Queued → Running → Completed        (+ Awaiting approval, Failed, Cancelled)
 *
 * Flow: validate → save (unique id) → route to an agent / department → queue → forward to n8n (own webhook, retried) → n8n reports through the
 * EXISTING /api/n8n/agent-task contract using external_id = command_uuid → result stored on that task → UI.
 *
 * Rules that keep the lifecycle honest:
 *  - "Completed" exists only when the task row says completed AND holds a stored result (see AiAgentService::handleApi, which refuses a
 *    command-linked completion without `output` + `execution_id`). Anything else is shown as it really is.
 *  - "Queued" is shown until n8n itself reports "running". Accepting the webhook call is not execution.
 *  - Nothing is invented: a task nobody picked up stays Queued and says why (n8n not configured / retrying / unreachable).
 *  - The task is forwarded to its OWN webhook (N8N_AI_TASKS_WEBHOOK_URL). It is never sent to the Inbox → n8n webhook used by the WhatsApp AI.
 *  - Nora AI is isolated: her tasks and decisions go only to N8N_NORA_TASKS_WEBHOOK_URL (no fallback) and only while she is active; every other
 *    employee keeps using N8N_AI_TASKS_WEBHOOK_URL and can never reach Nora's webhook.
 */
final class AiTaskCommandService
{
    public const LIFECYCLE = ['draft', 'queued', 'running', 'awaiting_approval', 'completed', 'failed', 'cancelled'];
    private const MAX_INSTRUCTION = 3000;
    private const MAX_AUDIO = 10 * 1024 * 1024;
    /** S2 (D-S2-2): the webhook path of the dedicated n8n workflow "Nora AI Workforce Tasks" (docs/n8n/nora_ai_workforce_tasks.json), and the retired one. */
    public const NORA_PATH = 'awan-ai-tasks-nora-master';
    public const NORA_RETIRED_PATH = 'awan-ai-tasks-nora';
    private const MAX_ATTEMPTS = 6;
    private const MAX_RETRIES = 5;
    private const BACKOFF = [60, 120, 300, 900, 1800, 3600];
    private const STALE_LOCK_MINUTES = 5;
    public const AUDIO_URL_TTL = 1800;
    private const STOP = ['the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'our', 'are', 'you', 'please', 'into', 'about', 'have', 'has', 'will', 'can', 'new', 'all', 'any', 'then', 'them', 'make', 'write', 'prepare', 'create', 'plan'];

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === true) return true;
        try { db()->query('SELECT instruction, input_type, audio_path, status, dispatch_status FROM ai_task_requests LIMIT 1'); return $ok = true; }
        catch (\Throwable) { return false; }
    }

    // ------------------------------------------------------------------ configuration
    /**
     * @param bool $nora true = Nora AI's own webhook, false = the webhook of every other employee
     * @return array{0:string,1:string} [state ok|missing|unsafe, message or URL]
     */
    public static function config(bool $nora = false): array
    {
        $name = $nora ? 'N8N_NORA_TASKS_WEBHOOK_URL' : 'N8N_AI_TASKS_WEBHOOK_URL';
        $u = $nora ? self::noraWebhookUrl() : N8nService::aiTasksUrl();
        if ($u === '') return ['missing', $nora ? "$name is not set — Nora AI's tasks stay queued until her own n8n workflow is connected."
            : "$name is not set — tasks stay queued until an n8n AI-task workflow is connected."];
        $p = parse_url($u);
        if (!$p || empty($p['host']) || !in_array($p['scheme'] ?? '', ['https', 'http'], true) || isset($p['user']) || isset($p['pass'])
            || (($p['scheme'] === 'http') && env('APP_ENV') !== 'testing')) return ['unsafe', "$name must be an https URL without credentials."];
        $main = N8nService::url();
        if (($main !== '' && rtrim($main, '/') === rtrim($u, '/')) || basename((string)($p['path'] ?? '')) === N8nService::MASTER_PATH)
            return ['unsafe', "$name must not be the Inbox → n8n (Master) webhook. Use a separate AI-task workflow."];
        $leaf = strtolower(rtrim(rawurldecode((string)($p['path'] ?? '')), '/')); $leaf = substr($leaf, strrpos($leaf, '/') === false ? 0 : strrpos($leaf, '/') + 1);
        if ($leaf === self::NORA_RETIRED_PATH)   // S2 (D-S2-2): the old Nora path lives in the WhatsApp Master workflow (disabled there) and is never used again
            return ['unsafe', "$name must not use the retired path " . self::NORA_RETIRED_PATH . '. Nora AI Master uses the dedicated workflow "Nora AI Workforce Tasks" (' . self::NORA_PATH . ').'];
        if (!$nora && $leaf === self::NORA_PATH) return ['unsafe', "$name must not be Nora AI Master's webhook (" . self::NORA_PATH . '): it belongs to N8N_NORA_TASKS_WEBHOOK_URL only.'];
        if (self::sameEndpoint(N8nService::aiTasksUrl(), self::noraWebhookUrl()))
            return ['unsafe', 'N8N_AI_TASKS_WEBHOOK_URL and N8N_NORA_TASKS_WEBHOOK_URL must be different webhooks: Nora AI does not share hers.'];
        if (strlen(N8nService::secret()) < 16) return ['missing', 'N8N_WEBHOOK_SECRET (16+ characters) is not set.'];
        if ($nora && ($why = NoraTaskAuth::deliveryProblem()) !== '') return [str_contains($why, 'is not set') ? 'missing' : 'unsafe', $why];
        if (($why = AiTaskSignature::keyProblem()) !== '') return [AiTaskSignature::key() === '' ? 'missing' : 'unsafe', $why];   // fail closed: no unsigned task ever leaves the Inbox
        return ['ok', $u];
    }

    /** Nora AI's own webhook (.env only): her tasks go here and nowhere else, and no other employee's task ever does. */
    private static function noraWebhookUrl(): string { return trim((string)env('N8N_NORA_TASKS_WEBHOOK_URL', '')); }

    /** Is $url Nora AI's own task webhook (N8N_NORA_TASKS_WEBHOOK_URL, .env only)? The Settings page must never store it as a shared webhook. */
    public static function isNoraEndpoint(string $url): bool { $n = self::noraWebhookUrl(); return $n !== '' && self::sameEndpoint($url, $n); }

    public static function noraWebhookConfigured(): bool { return self::noraWebhookUrl() !== ''; }

    /** Same host, port and path (scheme, letter case of the host, a trailing slash and the query string do not make it a different webhook). */
    private static function sameEndpoint(string $a, string $b): bool
    {
        $k = function (string $u): ?string {
            $p = parse_url($u);
            return $p && !empty($p['host']) ? strtolower($p['host']) . ':' . ($p['port'] ?? (($p['scheme'] ?? '') === 'http' ? 80 : 443)) . rtrim(rawurldecode($p['path'] ?? ''), '/') : null;
        };
        return $k($a) !== null && $k($a) === $k($b);
    }

    /** Header Auth of the receiving n8n webhook. Nora's gets a token that is worthless against the Inbox; the shared secret is never sent to her webhook. */
    private static function webhookAuth(bool $nora): string { return $nora ? NoraTaskAuth::deliveryHeader() : 'X-Awan-Signature: ' . N8nService::secret(); }

    private static function isNora(?array $agent): bool { return $agent !== null && AiTaskCallbackAuth::isNoraSlug((string)$agent['slug']); }

    /**
     * S1: human employees that have an ai_agents row (Hira, the human CSR agent, whose CSR workflow reports through the AI Employees API). They are never
     * given AI workforce tasks: not by automatic routing, not as an orchestrator candidate, not by explicit choice or manual assignment, and a task
     * that was routed to one before this rule is never sent. Their own reports (handover / conversation work) are unaffected. Code-defined on purpose:
     * no setting can turn a human into an AI task target.
     */
    public const HUMAN_AGENT_SLUGS = ['hira-csr-agent'];   // SENDABLE (SQL) uses [0]: extend it there too when adding a second human employee

    public static function isHumanAgent(?array $agent): bool
    {
        return $agent !== null && in_array(strtolower(trim((string)($agent['slug'] ?? ''))), self::HUMAN_AGENT_SLUGS, true);
    }

    /**
     * SQL condition (r = ai_task_requests, a = its employee) for "may be sent now": the employee exists and is active (agent-row lock contract,
     * spec rev 6 D1-C: no dispatch for a paused, planned or deleted employee); Nora additionally only under her exact slug.
     * A task whose employee was deleted is never sent: nobody can tell any more whether it was Nora's, so it must not fall through to the shared webhook.
     * It is part of the claiming UPDATE itself, and dispatchOne() / notifyOne() re-check it on the agent row held with a shared lock (AgentRowLock).
     */
    private const SENDABLE = "(r.id IS NOT NULL AND (r.agent_id IS NULL OR (a.id IS NOT NULL AND a.status = 'active' AND a.slug <> '" . self::HUMAN_AGENT_SLUGS[0] . "' AND (a.slug NOT IN ('" . AiTaskCallbackAuth::NORA_SLUG . "','" . AiTaskCallbackAuth::NORA_LEGACY_SLUG . "') OR BINARY a.slug IN ('" . AiTaskCallbackAuth::NORA_SLUG . "','" . AiTaskCallbackAuth::NORA_LEGACY_SLUG . "')))))";

    /** Agent-row lock re-check for sending (D1-C): the locked row still exists, is active and is the employee the task was read with. */
    private static function sendableLocked(?array $locked, ?array $agent): bool
    {
        return $locked !== null && $agent !== null && (int)$locked['id'] === (int)$agent['id'] && $locked['status'] === 'active' && (string)$locked['slug'] === (string)$agent['slug'] && !self::isHumanAgent($locked);
    }

    /** Agent-row lock re-check for new work (D1-C): the same rules as routing, applied to the row held with a shared lock. */
    private static function assertLockedCanTakeWork(?array $locked): void
    {
        if (!$locked) throw new \InvalidArgumentException('That AI employee does not exist.');
        self::assertCanTakeWork($locked);
    }

    // ------------------------------------------------------------------ submit
    /**
     * @param array{instruction?:string,agent_id?:int,department?:string,draft?:bool,idempotency_key?:string} $in
     * @return array{command:array,duplicate:bool}
     * @throws \InvalidArgumentException validation / routing problems (shown to the administrator)
     */
    public static function submit(array $in, int $userId, ?array $audioFile = null): array
    {
        $key = self::cleanKey($in['idempotency_key'] ?? null);
        if ($key !== null) {
            $st = db()->prepare('SELECT id FROM ai_task_requests WHERE user_id=? AND idempotency_key=?'); $st->execute([$userId, $key]);
            if ($id = $st->fetchColumn()) return ['command' => self::get((int)$id) ?? [], 'duplicate' => true];
        }
        $instruction = self::cleanInstruction((string)($in['instruction'] ?? ''));
        $hasAudio = $audioFile && ($audioFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($instruction === '' && !$hasAudio) throw new \InvalidArgumentException('Write an instruction or record a voice task.');
        $draft = !empty($in['draft']);
        $route = $draft ? self::draftRoute($in) : self::route($instruction, (int)($in['agent_id'] ?? 0), trim((string)($in['department'] ?? '')));
        $audio = $hasAudio ? self::storeAudio($audioFile) : null;
        $uuid = self::uuid();
        $type = $instruction !== '' && $audio ? 'mixed' : ($audio ? 'voice' : 'text');
        try {
            // ARL: the routed employee's row is share-locked and re-checked before the first write; held until COMMIT.
            $id = (int)AgentRowLock::run(!$draft && $route['agent'] ? (int)$route['agent']['id'] : null, function (?array $locked) use ($userId, $uuid, $instruction, $type, $audio, $route, $key, $draft) {
                if (!$draft && $route['agent']) self::assertLockedCanTakeWork($locked);
                $pdo = db();
                $pdo->prepare('INSERT INTO ai_task_requests (command_uuid,user_id,instruction,input_type,audio_path,audio_mime,audio_size,requested_agent_id,requested_department,agent_id,department,
                                   routing_method,routing_reason,status,dispatch_status,next_attempt_at,idempotency_key,created_at,submitted_at,updated_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?,NOW())')
                    ->execute([$uuid, $userId ?: null, $instruction, $type, $audio['path'] ?? null, $audio['mime'] ?? null, $audio['size'] ?? null, $route['requested_agent'], $route['requested_department'],
                        $route['agent']['id'] ?? null, $route['department'], $route['method'], $route['reason'], $draft ? 'draft' : 'queued', $draft ? 'skipped' : ($route['method'] === 'pending' ? 'unrouted' : 'pending'), $draft ? null : date('Y-m-d H:i:s'),
                        $key, $draft ? null : date('Y-m-d H:i:s')]);
                $id = (int)$pdo->lastInsertId();
                if (!$draft && $route['agent']) self::openTask($route['agent'], $uuid, $instruction, $type);
                return $id;
            });
        } catch (\Throwable $e) {
            if ($audio) self::deleteAudio($audio['path']);
            throw $e;
        }
        AuditService::log($draft ? 'ai.command_draft' : 'ai.command_submit', 'ai_command', $id, ($draft ? 'draft saved' : 'queued') . ' · ' . $type . ($route['agent'] ? ' · ' . $route['agent']['slug'] : ' · unrouted'));
        if (!$draft) self::dispatchSoon($id);   // best effort right away; the cron worker retries what fails
        return ['command' => self::get($id) ?? [], 'duplicate' => false];
    }

    /** Send a saved draft. */
    public static function submitDraft(int $id, int $userId, array $in = []): array
    {
        $row = self::row($id);
        if (!$row || $row['status'] !== 'draft') throw new \InvalidArgumentException('Only a draft can be submitted.');
        $instruction = array_key_exists('instruction', $in) ? self::cleanInstruction((string)$in['instruction']) : (string)$row['instruction'];
        if ($instruction === '' && !$row['audio_path']) throw new \InvalidArgumentException('Write an instruction or record a voice task.');
        $route = self::route($instruction, (int)($in['agent_id'] ?? $row['requested_agent_id'] ?? 0), trim((string)($in['department'] ?? $row['requested_department'] ?? '')));
        AgentRowLock::run($route['agent'] ? (int)$route['agent']['id'] : null, function (?array $locked) use ($id, $row, $instruction, $route) {
            if ($route['agent']) self::assertLockedCanTakeWork($locked);   // ARL re-check on the share-locked row
            db()->prepare("UPDATE ai_task_requests SET instruction=?, requested_agent_id=?, requested_department=?, agent_id=?, department=?, routing_method=?, routing_reason=?,
                                  status='queued', dispatch_status=?, next_attempt_at=NOW(), submitted_at=NOW(), updated_at=NOW() WHERE id=? AND status='draft'")
                ->execute([$instruction, $route['requested_agent'], $route['requested_department'], $route['agent']['id'] ?? null, $route['department'], $route['method'], $route['reason'], $route['method'] === 'pending' ? 'unrouted' : 'pending', $id]);
            if ($route['agent']) self::openTask($route['agent'], (string)$row['command_uuid'], $instruction, (string)$row['input_type']);
        });
        AuditService::log('ai.command_submit', 'ai_command', $id, 'draft submitted');
        self::dispatchSoon($id);
        return self::get($id) ?? [];
    }

    private static function openTask(array $agent, string $uuid, string $instruction, string $type): void
    {
        AiAgentService::upsertTask((int)$agent['id'], [
            'external_id' => $uuid, 'title' => self::title($instruction, $type), 'kind' => 'command', 'status' => 'queued',
            'input' => $instruction !== '' ? $instruction : 'Voice instruction', 'refs' => [['external', $uuid]],
            'note' => 'Task submitted from the Command Center and queued for ' . $agent['name'],
        ]);
    }

    private static function title(string $instruction, string $type): string
    {
        $t = trim(preg_replace('/\s+/', ' ', $instruction));
        return $t !== '' ? mb_strimwidth($t, 0, 120, '…') : 'Voice instruction';
    }

    // ------------------------------------------------------------------ routing
    /**
     * S2 (D-S2-1, Nora-first): once migration 040 has given Nora her canonical identity (exactly one row nora-ai-master), every NEW task goes to
     * Nora AI Master first, whatever was asked for. The direct routing below still runs first and still validates the request exactly as before
     * (an explicit choice of Hira, a paused / planned / built-in employee or a locked department is refused); its result becomes the method and
     * the hint Nora receives (D-S2-3: selected | department | keyword | manual). Nobody bypasses Nora: while she cannot take work (paused, planned,
     * locked department) the task waits in Pending assignment. Before 040 (legacy slug only) nothing changes. Tasks already routed are not touched.
     * @return array{agent:?array,department:?string,method:string,reason:string,requested_agent:?int,requested_department:?string}
     */
    public static function route(string $instruction, int $agentId = 0, string $department = ''): array
    {
        $direct = self::routeDirect($instruction, $agentId, $department);
        $nora = self::noraFirst();
        return $nora === null ? $direct : self::toNora($direct, $nora);
    }

    /** Nora-first is on when 040 has been applied: exactly one row with the canonical slug (the legacy alias alone does not count). */
    public static function noraFirst(): ?array
    {
        $st = db()->prepare('SELECT id FROM ai_agents WHERE slug=?'); $st->execute([AiTaskCallbackAuth::NORA_SLUG]);
        $ids = $st->fetchAll(\PDO::FETCH_COLUMN);
        if (count($ids) !== 1) return null;
        $a = AiAgentService::find((int)$ids[0]);
        return $a !== null && strtolower((string)$a['slug']) === AiTaskCallbackAuth::NORA_SLUG ? $a : null;
    }

    /** Turns a direct route into the Nora-first route: same request, same validation, delivered to Nora with the direct result as a hint. */
    private static function toNora(array $r, array $nora): array
    {
        $method = match ($r['method']) { 'selected' => 'selected', 'manual' => 'manual', 'keyword' => 'keyword', 'orchestrator' => ($r['basis'] ?? '') === 'keyword' ? 'keyword' : 'department', default => 'department' };
        if (!empty($r['agent'])) $hint = self::isNora($r['agent']) ? 'Nora AI Master was chosen directly.' : 'Suggested employee: ' . $r['agent']['name'] . ' (' . $r['agent']['slug'] . ').';
        else $hint = !empty($r['tied']) ? 'Suggested employees: ' . implode(', ', $r['tied']) . '.' : 'No specific employee matched.';
        if (!empty($r['department'])) $hint .= ' Department: ' . $r['department'] . '.';
        $why = 'Nora-first: every new AI Workforce task goes to Nora AI Master, who plans it. ' . $hint . ($r['reason'] !== '' ? ' Direct routing said: ' . $r['reason'] : '');
        try { self::assertCanTakeWork($nora); }
        catch (\InvalidArgumentException $e) {   // no bypass: the task waits for Nora
            return ['agent' => null, 'department' => $r['department'] ?? null, 'method' => 'pending', 'requested_agent' => $r['requested_agent'] ?? null, 'requested_department' => $r['requested_department'] ?? null,
                    'reason' => mb_substr('Nora-first: ' . $e->getMessage() . ' The task waits in Pending assignment until Nora AI Master can take work; no other employee receives it. ' . $hint, 0, 300)];
        }
        return ['agent' => $nora, 'department' => $nora['department'], 'method' => $method, 'reason' => mb_substr($why, 0, 300),
                'requested_agent' => $r['requested_agent'] ?? null, 'requested_department' => $r['requested_department'] ?? null];
    }

    /** Direct routing (before Nora-first; still the whole rule set before migration 040). */
    private static function routeDirect(string $instruction, int $agentId = 0, string $department = ''): array
    {
        $base = ['agent' => null, 'department' => null, 'method' => 'pending', 'reason' => '', 'requested_agent' => $agentId ?: null, 'requested_department' => $department !== '' ? mb_substr($department, 0, 80) : null];
        if ($agentId) {   // an explicit choice must be possible: refuse instead of silently choosing someone else
            $a = AiAgentService::find($agentId);
            if (!$a) throw new \InvalidArgumentException('That AI employee does not exist.');
            self::assertCanTakeWork($a);
            return ['agent' => $a, 'department' => $a['department'], 'method' => 'selected', 'reason' => 'Chosen by the administrator.'] + $base;
        }
        $pool = self::candidates();
        $depts = AiAgentService::departments();
        $dept = null; $how = '';
        if ($department !== '') {
            $dept = array_values(array_filter($depts, fn($x) => strcasecmp($x['name'], $department) === 0))[0] ?? null;
            if (!$dept) throw new \InvalidArgumentException('Unknown department.');
            if (!empty($dept['locked'])) throw new \InvalidArgumentException("The {$dept['name']} department is planned: its AI employees cannot take work yet.");
            $how = 'chosen';
        } else {
            [$dept, $words] = self::inferDepartment($instruction, $depts);
            if ($dept) $how = 'inferred from: ' . implode(', ', array_slice($words, 0, 5));
        }
        if ($dept) $base['department'] = $dept['name'];
        $inDept = $dept ? array_values(array_filter($pool, fn($a) => $a['department'] === $dept['name'])) : $pool;
        $hint = null;   // a department guessed from the words has nobody: look at every employee's capabilities before giving up
        if ($dept && !$inDept && $how !== 'chosen') { $hint = [$dept, $how]; $dept = null; $base['department'] = null; $inDept = $pool; }
        if ($dept && !$inDept) {
            return ['reason' => "No enabled AI employee in {$dept['name']} yet ($how). The task waits in Pending assignment until one is enabled or you assign it."] + $base;
        }
        if ($dept && count($inDept) === 1) return ['agent' => $inDept[0], 'method' => 'department', 'reason' => "The only enabled AI employee in {$dept['name']} ($how)."] + $base;
        $ranked = self::rank($instruction, $inDept);
        $min = $dept ? 1 : 2;   // inside a known department one matching capability is enough; across the whole roster two are required
        $top = $ranked[0] ?? null; $second = $ranked[1] ?? null;
        if ($top && $top[0] >= $min && (!$second || $top[0] > $second[0])) {
            return ['agent' => $top[1], 'department' => $top[1]['department'], 'method' => 'keyword', 'reason' => 'Matched its role and responsibilities: ' . implode(', ', array_slice($top[2], 0, 5)) . ($dept ? " (within {$dept['name']}, $how)." : '.')] + $base;
        }
        $tied = $top && $top[0] >= $min ? array_values(array_filter($ranked, fn($r) => $r[0] === $top[0])) : [];
        if (count($tied) > 1) {   // several employees fit equally well: n8n chooses among exactly these, nobody else
            $depts = array_values(array_unique(array_map(fn($r) => $r[1]['department'], $tied)));
            return ['method' => 'orchestrator', 'basis' => 'keyword', 'department' => count($depts) === 1 ? $depts[0] : $base['department'], 'tied' => array_map(fn($r) => $r[1]['slug'], $tied),
                'reason' => count($tied) . ' employees match equally (' . implode(', ', array_map(fn($r) => $r[1]['name'], $tied)) . '); the orchestrator in n8n chooses between them.'] + $base;
        }
        if ($dept) {   // right department, several employees, none stands out by capability
            return ['method' => 'orchestrator', 'tied' => array_map(fn($a) => $a['slug'], $inDept),
                'reason' => "{$dept['name']} ($how) has " . count($inDept) . ' enabled employees and none stands out; the orchestrator in n8n chooses between them.'] + $base;
        }
        $missing = self::unconfiguredDomain($instruction, $depts);
        if (!$hint && $missing) return ['reason' => "This looks like a {$missing} task, but {$missing} is not a configured department and no other employee's capabilities fit. It waits in Pending assignment; add that department and an employee, or assign it by hand."] + $base;
        if ($hint) return ['department' => $hint[0]['name'], 'reason' => "No enabled AI employee in {$hint[0]['name']} yet ({$hint[1]}), and no other employee's capabilities fit. It waits in Pending assignment until one is enabled or you assign it."] + $base;
        return ['reason' => $pool ? 'No AI employee\'s role, responsibilities or department fits this instruction. It waits in Pending assignment; assign it to an employee or enable a suitable one.'
                                 : 'No AI employee is enabled for manual tasks. It waits in Pending assignment.'] + $base;
    }

    /** Department domains: which words point to which configured department (Customer Support, Sales, Technical Support, Engineering, Marketing, General Administration, Social Media). */
    private const DOMAINS = [
        'customer support' => ['customer', 'refund', 'complaint', 'order', 'delivery', 'shipping', 'return', 'enquiry', 'inquiry', 'ticket', 'feedback', 'escalate', 'escalation', 'whatsapp', 'apologise', 'apologize'],
        'sales' => ['sales', 'lead', 'leads', 'quote', 'quotation', 'pricing', 'price', 'offer', 'deal', 'admission', 'admissions', 'prospect', 'proposal', 'demo', 'follow', 'upsell', 'discount', 'fees'],
        'technical support' => ['troubleshoot', 'troubleshooting', 'error', 'login', 'password', 'install', 'installation', 'crash', 'crashed', 'outage', 'connection', 'wifi', 'printer', 'setup', 'configure', 'configuration', 'broken', 'device', 'working'],
        'engineering' => ['code', 'deploy', 'deployment', 'bug', 'bugs', 'feature', 'api', 'database', 'server', 'pull', 'refactor', 'tests', 'security', 'architecture', 'migration', 'release', 'repository', 'commit'],
        'marketing' => ['marketing', 'campaign', 'campaigns', 'seo', 'newsletter', 'advertising', 'ads', 'brand', 'branding', 'audience', 'blog', 'promotion', 'promote', 'landing'],
        'social media' => ['instagram', 'linkedin', 'tiktok', 'facebook', 'post', 'posts', 'caption', 'captions', 'reel', 'reels', 'hashtag', 'social'],
        'general administration' => ['schedule', 'calendar', 'meeting', 'meetings', 'report', 'reports', 'payroll', 'invoice', 'invoices', 'budget', 'hiring', 'policy', 'office', 'document', 'documents', 'minutes', 'admin', 'administration', 'expense', 'expenses'],
    ];

    /** @return ?string a domain (e.g. Technical Support) the words clearly point to although no such department is configured */
    private static function unconfiguredDomain(string $instruction, array $depts): ?string
    {
        $have = array_map(fn($d) => mb_strtolower($d['name']), $depts); $words = self::words($instruction); $best = null; $n = 0;
        foreach (self::DOMAINS as $name => $kw) { if (in_array($name, $have, true)) continue; $c = count(array_intersect($words, $kw)); if ($c > $n) { $n = $c; $best = $name; } }
        return $best ? ucwords($best) : null;
    }

    /** @return array{0:?array,1:array} the configured, usable department whose domain words match clearly better than any other */
    private static function inferDepartment(string $instruction, array $depts): array
    {
        $words = self::words($instruction);
        $score = [];
        foreach ($depts as $d) {
            if (!empty($d['locked'])) continue;
            $hit = array_values(array_intersect($words, self::DOMAINS[mb_strtolower($d['name'])] ?? []));
            if ($hit) $score[] = [count($hit), $d, $hit];
        }
        usort($score, fn($a, $b) => $b[0] <=> $a[0]);
        if (!$score || (isset($score[1]) && $score[1][0] === $score[0][0])) return [null, []];
        return [$score[0][1], $score[0][2]];
    }
    private static function draftRoute(array $in): array
    {
        $aid = (int)($in['agent_id'] ?? 0); $d = trim((string)($in['department'] ?? ''));
        return ['agent' => null, 'department' => null, 'method' => 'draft', 'reason' => 'Not submitted yet.', 'requested_agent' => $aid ?: null, 'requested_department' => $d !== '' ? mb_substr($d, 0, 80) : null];
    }

    /** Enabled, hand-assignable AI employees: not human employees (S1), not built-in automations, not planned / paused, department not locked. */
    public static function candidates(): array
    {
        return array_values(array_filter(AiAgentService::agents(), function ($a) {
            try { self::assertCanTakeWork($a); return true; } catch (\InvalidArgumentException) { return false; }
        }));
    }

    private static function assertCanTakeWork(array $a): void
    {
        if (self::isHumanAgent($a)) throw new \InvalidArgumentException($a['name'] . ' is a human employee: AI tasks are never assigned to human employees. Customer conversations go through the human CSR handover instead.');
        if (!empty($a['source'])) throw new \InvalidArgumentException($a['name'] . ' is a built-in automation and does not take manual tasks.');
        if ($a['status'] === 'planned') throw new \InvalidArgumentException($a['name'] . ' is still a planned role. Enable it first.');
        if ($a['status'] === 'paused') throw new \InvalidArgumentException($a['name'] . ' is paused.');
        if (AiAgentService::departmentLocked($a['department'] ?? null)) throw new \InvalidArgumentException('The ' . $a['department'] . ' department is planned: its employees cannot take work yet.');
    }

    /** @return string[] meaningful lower-case words of an instruction */
    private static function words(string $text): array
    {
        return array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], fn($w) => mb_strlen($w) >= 3 && !in_array($w, self::STOP, true))));
    }

    /** @return array<int,array{0:int,1:array,2:string[]}> employees by how many instruction words appear in their name / role / department / description / responsibilities (best first, only matches) */
    private static function rank(string $instruction, array $pool): array
    {
        $words = self::words($instruction);
        $out = [];
        foreach ($pool as $a) {
            $hay = mb_strtolower(implode(' ', [$a['name'], $a['role'], $a['department'], $a['description'], $a['responsibilities']]));
            $hit = array_values(array_filter($words, fn($w) => str_contains($hay, $w)));
            if ($hit) $out[] = [count($hit), $a, $hit];
        }
        usort($out, fn($x, $y) => $y[0] <=> $x[0]);
        return $out;
    }

    // ------------------------------------------------------------------ dispatch to n8n
    /** Called by cron/process_webhooks.php every minute. @return int tasks handled */
    public static function dispatchDue(int $max = 20): int
    {
        if (!self::ready()) return 0;
        self::rerouteDue();
        try { self::notifyDue(); } catch (\Throwable $e) { log_error('ai approvals notify: ' . $e->getMessage()); }   // migration 028 may not be applied yet
        // held tasks (Nora paused) are left out here too, so they cannot fill the batch and hold up everybody else's
        $st = db()->prepare("SELECT r.id FROM ai_task_requests r LEFT JOIN ai_agents a ON a.id=r.agent_id WHERE r.status='queued' AND (
                (r.dispatch_status IN ('pending','retry','not_configured') AND r.next_attempt_at <= NOW())
                OR (r.dispatch_status='sending' AND r.dispatch_locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . " MINUTE)) AND " . self::SENDABLE . ' ORDER BY r.id LIMIT ' . max(1, $max));
        $st->execute();
        $n = 0;
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            try { if (self::dispatchOne((int)$id)) $n++; }
            catch (AgentRowLockBusy $e) { log_error("ai task $id not dispatched: " . $e->getMessage()); }   // rolled back; the next run tries again
        }
        return $n;
    }

    /** Inline delivery right after a web action: best effort. A lock conflict only postpones it to the cron worker (the action itself is already committed). */
    private static function dispatchSoon(int $id): void
    {
        try { self::dispatchOne($id); } catch (AgentRowLockBusy $e) { log_error("ai task $id dispatch deferred: " . $e->getMessage()); }
    }

    /** One delivery attempt. @return bool true when n8n accepted the task */
    public static function dispatchOne(int $id): bool
    {
        // Who the task belongs to is read BEFORE the claim and the claim only succeeds while that is still true, so nothing has to be looked up again afterwards.
        $row = self::row($id);
        $agent = $row && $row['agent_id'] ? AiAgentService::find((int)$row['agent_id']) : null;
        if (!$row || ($row['agent_id'] && !$agent)) return false;
        // ARL: the claim is its own transaction holding a shared lock on the employee's row; the HTTP call happens after COMMIT, outside it.
        $claimed = AgentRowLock::run($row['agent_id'] ? (int)$row['agent_id'] : null, function (?array $locked) use ($id, $row, $agent): bool {
            if ($row['agent_id'] && !self::sendableLocked($locked, $agent)) return false;   // paused / deleted / changed: nothing is claimed or sent
            $claim = db()->prepare("UPDATE ai_task_requests r LEFT JOIN ai_agents a ON a.id=r.agent_id
                                    SET r.dispatch_status='sending', r.dispatch_locked_at=NOW(), r.dispatch_attempts=r.dispatch_attempts+1
                                    WHERE r.id=? AND r.status='queued' AND (r.dispatch_status IN ('pending','retry','not_configured') OR (r.dispatch_status='sending' AND r.dispatch_locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . ' MINUTE)) AND r.agent_id <=> ? AND ' . self::SENDABLE);
            $claim->execute([$id, $row['agent_id']]);
            return $claim->rowCount() === 1;
        });
        if (!$claimed) return false;
        $row = self::row($id);
        $nora = self::isNora($agent);
        [$cfg, $url] = self::config($nora);   // the webhook and its credential follow the task's employee
        if ($cfg !== 'ok') {
            db()->prepare("UPDATE ai_task_requests SET dispatch_status='not_configured', dispatch_attempts=GREATEST(dispatch_attempts-1,0), dispatch_error=?, next_attempt_at=NOW() + INTERVAL 5 MINUTE, dispatch_locked_at=NULL, updated_at=NOW() WHERE id=? AND status='queued'")
                ->execute([mb_substr($url, 0, 500), $id]);
            return false;
        }
        $payload = self::payload($row, $agent);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) { self::fail($row, 'The task could not be encoded for n8n.', null); return false; }
        $sig = AiTaskSignature::headers(AiTaskSignature::key(), AiTaskSignature::fieldsFromBody($payload, (string)$payload['event_id'], (string)$payload['report']['url']));   // signs the same values that are in $body
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => env('APP_ENV') === 'testing' ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'X-Awan-Event-Id: ' . $payload['event_id'], 'X-Awan-Event-Type: ai.task.created',
                self::webhookAuth($nora), 'X-Awan-Attempt: ' . (int)$row['dispatch_attempts']], $sig),   // webhookAuth = the n8n webhook's Header Auth; X-Awan-Task-Signature = the HMAC
        ]);
        $resp = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = $resp === false ? curl_error($ch) : null; curl_close($ch);

        if ($http >= 200 && $http < 300) {
            db()->prepare("UPDATE ai_task_requests SET dispatch_status='sent', dispatched_at=NOW(), dispatch_http=?, dispatch_error=NULL, dispatch_locked_at=NULL, updated_at=NOW() WHERE id=?")->execute([$http, $id]);
            if ($row['agent_id']) AiAgentService::event((int)$row['agent_id'], self::taskId($row['command_uuid']), 'n8n accepted the task (HTTP ' . $http . ', attempt ' . (int)$row['dispatch_attempts'] . ') — waiting for it to start', 'received', null, 'queued');
            return true;
        }
        $msg = $err ? 'Connection error: ' . mb_substr(redact_secrets($err), 0, 300) : "n8n answered HTTP $http";
        $permanent = $http >= 400 && $http < 500 && !in_array($http, [408, 425, 429], true);
        if ($permanent || (int)$row['dispatch_attempts'] >= self::MAX_ATTEMPTS) {
            self::fail($row, ($permanent ? 'n8n rejected the task: ' : 'Could not reach n8n after ' . (int)$row['dispatch_attempts'] . ' attempts: ') . $msg, $http ?: null);
            return false;
        }
        $delay = self::BACKOFF[min((int)$row['dispatch_attempts'], count(self::BACKOFF)) - 1];
        db()->prepare("UPDATE ai_task_requests SET dispatch_status='retry', dispatch_http=?, dispatch_error=?, next_attempt_at=NOW() + INTERVAL ? SECOND, dispatch_locked_at=NULL, updated_at=NOW() WHERE id=? AND status='queued'")
            ->execute([$http ?: null, mb_substr($msg, 0, 500), $delay, $id]);
        return false;
    }

    private static function fail(array $row, string $why, ?int $http): void
    {
        $why = mb_substr(redact_secrets($why), 0, 500);
        db_transaction(function () use ($row, $why, $http) {
            // Only a task that is still queued can fail here. If an administrator cancelled it while the delivery was in flight, the cancellation wins:
            // nothing is written and no "failed" event is created (0 rows = somebody else settled the task).
            $u = db()->prepare("UPDATE ai_task_requests SET status='failed', dispatch_status='failed', dispatch_http=?, dispatch_error=?, error=?, dispatch_locked_at=NULL, updated_at=NOW() WHERE id=? AND status='queued'");
            $u->execute([$http, $why, $why, $row['id']]);
            if ($u->rowCount() !== 1) return;
            if ($row['agent_id'] && ($tid = self::taskId($row['command_uuid']))) {
                AiAgentService::upsertTask((int)$row['agent_id'], ['external_id' => $row['command_uuid'], 'status' => 'failed', 'error' => $why, 'note' => 'Could not be delivered to n8n: ' . $why]);
            }
        });
    }

    /**
     * Event ids n8n may legitimately echo back (X-Awan-Event-Id) for the CURRENT run of this task: the run's own ai.task.created event, and the
     * ai.task.decision events of the decisions made in this run. Anything else belongs to an earlier run (or to another task).
     * @return string[]
     */
    public static function currentEventIds(array $cmd): array
    {
        $ids = [self::eventId($cmd)];
        if (self::approvalsReady()) {
            $st = db()->prepare('SELECT id FROM ai_task_approvals WHERE command_id=? AND run=?'); $st->execute([$cmd['id'], (int)$cmd['run']]);
            foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $aid) $ids[] = self::eventIdFor('ai.task.decision:' . $aid);
        }
        return $ids;
    }

    private static function eventId(array $row): string
    {
        $h = md5('ai.task.created:' . $row['command_uuid'] . ':run' . (int)$row['run']);
        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), '4' . substr($h, 13, 3), '8' . substr($h, 17, 3), substr($h, 20, 12));
    }

    /** The versioned body sent to n8n (contract_version 1). */
    public static function payload(array $row, ?array $agent = null): array
    {
        $agent ??= $row['agent_id'] ? AiAgentService::find((int)$row['agent_id']) : null;
        $u = $row['user_id'] ? db()->query('SELECT id,name FROM users WHERE id=' . (int)$row['user_id'])->fetch() : null;
        $audio = $row['audio_path'] ? (self::audioUrl((string)$row['command_uuid'], null, self::isNora($agent)) ?: null) : null;   // '' = no usable signing key: no link rather than a weak one
        $out = [
            'contract_version' => 1, 'event_id' => self::eventId($row), 'event_type' => 'ai.task.created', 'occurred_at' => date('c'),
            'task' => ['id' => $row['command_uuid'], 'external_id' => $row['command_uuid'], 'title' => self::title((string)$row['instruction'], (string)$row['input_type']), 'instruction' => (string)$row['instruction'],
                'input_type' => $row['input_type'], 'run' => (int)$row['run'], 'created_at' => date('c', strtotime((string)$row['created_at'])), 'has_audio' => $audio !== null, 'audio_url' => $audio,
                'audio_mime' => $row['audio_mime']],
            'agent' => $agent ? ['slug' => $agent['slug'], 'name' => $agent['name'], 'department' => $agent['department'], 'role' => $agent['role']] : null,
            'routing' => ['method' => $row['routing_method'], 'reason' => $row['routing_reason'], 'department' => $row['department'] ?: $row['requested_department']],
            'requested_by' => $u ? ['id' => (int)$u['id'], 'name' => $u['name']] : null,
            'report' => ['url' => url('/api/n8n/agent-task'), 'header' => 'X-Awan-Signature',
                'how' => 'POST {agent: <slug>, external_id: <task.external_id>, status: running|needs_approval|completed|failed, output (required with completed), execution_id (required with completed), error (with failed)}'],
        ];
        if (self::isNora($agent)) {   // S2 Nora-first: what the administrator asked for, as a planning hint (not signed; the signed fields are unchanged)
            $req = !empty($row['requested_agent_id']) && (int)$row['requested_agent_id'] !== (int)$agent['id'] ? AiAgentService::find((int)$row['requested_agent_id']) : null;
            $out['routing']['requested_agent'] = $req ? ['slug' => $req['slug'], 'name' => $req['name'], 'department' => $req['department']] : null;
            $out['routing']['requested_department'] = ($row['requested_department'] ?? null) ?: null;
        }
        if (!$agent) {   // orchestrator: only suitable employees, never the whole roster
            $pool = array_filter(self::candidates(), fn($a) => !self::isNora($a));   // this goes to the shared webhook; Nora's work only ever goes to her own
            if ($row['department']) $pool = array_values(array_filter($pool, fn($a) => $a['department'] === $row['department']));
            $out['routing']['candidates'] = array_map(fn($a) => ['slug' => $a['slug'], 'name' => $a['name'], 'department' => $a['department'], 'role' => $a['role'], 'responsibilities' => $a['responsibilities']], array_values($pool));
        }
        return $out;
    }

    // ------------------------------------------------------------------ states and lists
    /** What people see. Task status wins once an AI employee has the task; "completed" additionally needs a stored result. */
    public static function effective(array $r): string
    {
        $ts = $r['t_status'] ?? null;
        if ($r['status'] === 'cancelled') return 'cancelled';
        if ($ts) {
            if ($ts === 'completed') return trim((string)($r['t_output'] ?? '')) !== '' ? 'completed' : 'failed';
            return ['queued' => 'queued', 'running' => 'running', 'needs_approval' => 'awaiting_approval', 'failed' => 'failed', 'cancelled' => 'cancelled'][$ts] ?? 'queued';
        }
        return in_array($r['status'], self::LIFECYCLE, true) ? $r['status'] : 'queued';
    }

    private const FROM_ = "FROM ai_task_requests c
                            LEFT JOIN ai_agent_tasks t ON t.id = (SELECT MAX(x.id) FROM ai_agent_tasks x WHERE x.external_id=c.command_uuid)
                            LEFT JOIN ai_agents a ON a.id = COALESCE(t.agent_id, c.agent_id)
                            LEFT JOIN users u ON u.id = c.user_id";
    private const SELECT = "SELECT c.*, t.id AS task_id, t.status AS t_status, t.output AS t_output, t.error AS t_error, t.progress AS t_progress, t.started_at AS t_started, t.finished_at AS t_finished, t.duration_ms AS t_duration,
                                   a.name AS agent_name, a.slug AS agent_slug, a.status AS agent_status, a.department AS agent_department, u.name AS user_name " . self::FROM_;

    public static function get(int $id): ?array
    {
        $st = db()->prepare(self::SELECT . ' WHERE c.id=?'); $st->execute([$id]);
        $r = $st->fetch();
        return $r ? self::present($r) : null;
    }

    public static function recent(int $userId, int $limit = 10): array
    {
        $st = db()->prepare(self::SELECT . ' WHERE c.user_id=? ORDER BY c.id DESC LIMIT ' . max(1, min(50, $limit))); $st->execute([$userId]);
        return array_map([self::class, 'present'], $st->fetchAll());
    }

    private static function present(array $r): array
    {
        $eff = self::effective($r);
        $err = null;
        if ($eff === 'failed') $err = $r['t_status'] === 'completed' ? 'n8n reported the task finished but sent no result, so it is not shown as completed.' : (($r['t_error'] ?: $r['error']) ?: 'The task failed.');
        $info = null;
        $pending = $eff === 'queued' && $r['dispatch_status'] === 'unrouted';
        if ($eff === 'queued') {
            $info = match ($r['dispatch_status']) {
                'unrouted' => 'Pending assignment — ' . ($r['routing_reason'] ?: 'no suitable AI employee is available.'),
                'not_configured' => 'Waiting for the n8n AI-task connection (not configured on this server).',
                'retry' => 'n8n did not accept it yet — retrying (attempt ' . (int)$r['dispatch_attempts'] . ' of ' . self::MAX_ATTEMPTS . ').',
                'sending' => 'Sending to n8n…',
                'sent' => 'Delivered to n8n — waiting for it to start.',
                default => 'Queued — waiting to be sent to n8n.',
            };
            if (in_array($r['dispatch_status'], ['pending', 'retry', 'not_configured'], true) && $r['agent_slug'] !== null && $r['agent_status'] !== 'active')
                $info = 'On hold — ' . $r['agent_name'] . ' is not active. The task stays queued and is sent once '
                    . (AiTaskCallbackAuth::isNoraSlug((string)$r['agent_slug']) ? 'Nora' : $r['agent_name']) . ' is active again.';
            if ($r['agent_id'] && $r['agent_slug'] === null) $info = 'On hold — the AI employee this task was for no longer exists, so it is not sent to anyone. Cancel it and submit a new task.';
        }
        $me = function_exists('auth_user') ? (auth_user()['id'] ?? null) : null; $own = $me !== null && $r['user_id'] !== null && (int)$me === (int)$r['user_id'];
        // Strict pause: a decision on a paused (not active) employee's task is refused by decide() (409 agent_paused, the authority); the page only mirrors it.
        $decidePaused = $eff === 'awaiting_approval' && $r['agent_slug'] !== null && $r['agent_status'] !== 'active';
        $can = ['decide' => $eff === 'awaiting_approval', 'decide_paused' => $decidePaused, 'approve' => $eff === 'awaiting_approval' && !$own && !$decidePaused, 'own_task' => $own, 'assign' => $pending, 'cancel' => in_array($eff, ['draft', 'queued', 'running', 'awaiting_approval'], true), 'retry' => $eff === 'failed' && (int)$r['retries'] < self::MAX_RETRIES, 'submit' => $eff === 'draft'];
        return [
            'id' => (int)$r['id'], 'uuid' => $r['command_uuid'], 'instruction' => $r['instruction'], 'input_type' => $r['input_type'], 'status' => $eff, 'pending_assignment' => $pending, 'submitted_by' => $r['user_name'] ?? null, 'started_at' => $r['t_started'] ?? null, 'finished_at' => $r['t_finished'] ?? null,
            'duration_ms' => isset($r['t_duration']) ? (int)$r['t_duration'] : null, 'output' => $r['t_output'] ?? null,
            'stored_status' => $r['status'], 'dispatch_status' => $r['dispatch_status'], 'info' => $info, 'error' => $err,
            'result' => $eff === 'completed' ? (string)$r['t_output'] : null, 'progress' => $r['t_progress'] === null ? null : (int)$r['t_progress'],
            'agent' => $r['agent_name'] ? ['name' => $r['agent_name'], 'slug' => $r['agent_slug']] : null, 'department' => $r['agent_department'] ?? ($r['department'] ?: $r['requested_department']),
            'routing' => ['method' => $r['routing_method'], 'reason' => $r['routing_reason']], 'task_id' => $r['task_id'] ? (int)$r['task_id'] : null,
            'run' => (int)$r['run'], 'retries' => (int)$r['retries'], 'created_at' => $r['created_at'], 'submitted_at' => $r['submitted_at'], 'updated_at' => $r['updated_at'], 'can' => $can,
        ];
    }

    public static function row(int $id): ?array
    {
        $st = db()->prepare('SELECT * FROM ai_task_requests WHERE id=?'); $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function byUuid(string $uuid): ?array
    {
        if (!self::ready() || !preg_match('/^[0-9a-f-]{36}$/', $uuid)) return null;
        $st = db()->prepare('SELECT * FROM ai_task_requests WHERE command_uuid=?'); $st->execute([$uuid]);
        return $st->fetch() ?: null;
    }

    private static function taskId(string $uuid): ?int
    {
        $st = db()->prepare('SELECT MAX(id) FROM ai_agent_tasks WHERE external_id=?'); $st->execute([$uuid]);
        return ($v = $st->fetchColumn()) ? (int)$v : null;
    }

    // ------------------------------------------------------------------ task board
    /** Board tabs, in display order: key => label. "all" has no filter. */
    public const TABS = ['all' => 'All tasks', 'draft' => 'Drafts', 'queued' => 'Queued', 'running' => 'Running', 'awaiting_approval' => 'Awaiting approval', 'completed' => 'Completed', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];

    /** The status people see, in SQL (same rules as effective()): a "completed" task without a stored result counts as failed. */
    private const EFF = "CASE WHEN c.status='cancelled' THEN 'cancelled' WHEN t.status IS NOT NULL THEN CASE t.status WHEN 'completed' THEN IF(TRIM(COALESCE(t.output,''))<>'','completed','failed') WHEN 'needs_approval' THEN 'awaiting_approval' ELSE t.status END ELSE c.status END";

    private static function boardWhere(array $f, array &$args): string
    {
        $w = ' WHERE 1=1';
        if (!empty($f['status']) && isset(self::TABS[$f['status']])) { $w .= ' AND (' . self::EFF . ')=?'; $args[] = $f['status']; }
        if (!empty($f['q'])) { $like = '%' . addcslashes((string)$f['q'], '%_\\') . '%'; $w .= ' AND (c.instruction LIKE ? OR c.command_uuid LIKE ? OR u.name LIKE ?)'; array_push($args, $like, $like, $like); }
        if (!empty($f['agent_id'])) { $w .= ' AND COALESCE(t.agent_id, c.agent_id)=?'; $args[] = (int)$f['agent_id']; }
        if (!empty($f['department'])) { $w .= ' AND COALESCE(a.department, c.department, c.requested_department)=?'; $args[] = $f['department']; }
        if (!empty($f['from'])) { $w .= ' AND c.created_at >= ?'; $args[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to'])) { $w .= ' AND c.created_at <= ?'; $args[] = $f['to'] . ' 23:59:59'; }
        return $w;
    }

    /** @return array[] presented commands, newest first */
    public static function board(array $f, int $limit = 30, int $offset = 0): array
    {
        $args = []; $w = self::boardWhere($f, $args);
        $st = db()->prepare(self::SELECT . $w . ' ORDER BY c.id DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset)); $st->execute($args);
        return array_map([self::class, 'present'], $st->fetchAll());
    }

    public static function boardCount(array $f): int
    {
        $args = []; $w = self::boardWhere($f, $args);
        $st = db()->prepare('SELECT COUNT(*) ' . self::FROM_ . $w); $st->execute($args);
        return (int)$st->fetchColumn();
    }

    /** @return array<string,int> tab key => number of tasks (every tab present, zero when empty) */
    public static function boardCounts(): array
    {
        $out = array_fill_keys(array_keys(self::TABS), 0);
        foreach (db()->query('SELECT (' . self::EFF . ') AS s, COUNT(*) AS n ' . self::FROM_ . ' GROUP BY s')->fetchAll() as $r) { if (isset($out[$r['s']])) $out[$r['s']] = (int)$r['n']; $out['all'] += (int)$r['n']; }
        return $out;
    }

    /** One task with everything the detail page shows, plus its execution history. */
    public static function detail(int $id): ?array
    {
        $st = db()->prepare(self::SELECT . ' WHERE c.id=?'); $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) return null;
        $v = self::present($r);
        $by = $r['cancelled_by'] ? db()->query('SELECT name FROM users WHERE id=' . (int)$r['cancelled_by'])->fetchColumn() : null;
        $v['detail'] = [
            'routing_method' => $r['routing_method'], 'routing_reason' => $r['routing_reason'], 'requested_department' => $r['requested_department'],
            'dispatch_status' => $r['dispatch_status'], 'dispatch_attempts' => (int)$r['dispatch_attempts'], 'dispatch_http' => $r['dispatch_http'] !== null ? (int)$r['dispatch_http'] : null,
            'dispatch_error' => $r['dispatch_error'], 'dispatched_at' => $r['dispatched_at'], 'next_attempt_at' => $r['next_attempt_at'],
            'audio' => $r['audio_path'] ? ['mime' => $r['audio_mime'], 'size' => (int)$r['audio_size']] : null,
            'cancelled_by' => $by ?: null, 'task_error' => $r['t_error'], 'task_status' => $r['t_status'],
        ];
        $v['refs'] = [];
        if ($r['task_id']) { $q = db()->prepare("SELECT `system`, ref FROM ai_agent_task_refs WHERE task_id=? AND `system`<>'external' ORDER BY id"); $q->execute([$r['task_id']]); $v['refs'] = $q->fetchAll(); }
        $v['history'] = self::history($r);
        $v['approvals'] = self::approvals((int)$id);
        return $v;
    }

    /** @return array<int,array{at:string,kind:string,text:string}> oldest first: what PHP did and what the AI employee / n8n reported */
    private static function history(array $r): array
    {
        $h = [];
        $who = $r['user_name'] ?: 'an administrator';
        $h[] = ['at' => $r['created_at'], 'kind' => 'submitted', 'text' => $r['status'] === 'draft' && !$r['submitted_at'] ? "Saved as a draft by $who" : "Submitted by $who (" . ['text' => 'text', 'voice' => 'voice recording', 'mixed' => 'text + voice recording'][$r['input_type']] . ')'];
        if ($r['submitted_at'] && $r['routing_method']) $h[] = ['at' => $r['submitted_at'], 'kind' => 'routing', 'text' => 'Routing (' . $r['routing_method'] . '): ' . ($r['routing_reason'] ?: '—')];
        if (!$r['agent_id'] && $r['dispatched_at']) $h[] = ['at' => $r['dispatched_at'], 'kind' => 'delivery', 'text' => 'Delivered to n8n (HTTP ' . (int)$r['dispatch_http'] . ', attempt ' . (int)$r['dispatch_attempts'] . ')'];
        if ($r['dispatch_error'] && $r['dispatch_status'] !== 'sent') $h[] = ['at' => $r['updated_at'], 'kind' => 'delivery', 'text' => 'Delivery problem: ' . $r['dispatch_error'] . ' (attempts: ' . (int)$r['dispatch_attempts'] . ')'];
        if ($r['task_id']) {
            $q = db()->prepare('SELECT created_at, kind, message FROM ai_agent_events WHERE task_id=? ORDER BY id'); $q->execute([$r['task_id']]);
            foreach ($q->fetchAll() as $e) $h[] = ['at' => $e['created_at'], 'kind' => (string)$e['kind'], 'text' => (string)$e['message']];
        }
        if ($r['status'] === 'cancelled') $h[] = ['at' => $r['updated_at'], 'kind' => 'cancelled', 'text' => 'Cancelled' . ($r['cancelled_by'] ? ' by ' . (db()->query('SELECT name FROM users WHERE id=' . (int)$r['cancelled_by'])->fetchColumn() ?: 'an administrator') : '')];
        usort($h, fn($a, $b) => strcmp((string)$a['at'], (string)$b['at']));
        return $h;
    }

    // ------------------------------------------------------------------ approvals
    public const DECISIONS = ['approve' => 'approved', 'reject' => 'rejected', 'changes' => 'changes'];

    public static function approvalsReady(): bool
    {
        static $ok = null;
        if ($ok === true) return true;
        try { db()->query('SELECT id, command_id, decision, decided_by_name, decided_at FROM ai_task_approvals LIMIT 1'); return $ok = true; }
        catch (\Throwable) { return false; }
    }

    /** @return array[] every decision on this task, oldest first (who, when, what, why, and whether n8n was told) */
    public static function approvals(int $cmdId): array
    {
        if (!self::approvalsReady()) return [];
        $st = db()->prepare('SELECT id, run, decision, note, decided_by, decided_by_name, decided_at, notify_status, notify_attempts, notify_error, notified_at FROM ai_task_approvals WHERE command_id=? ORDER BY id'); $st->execute([$cmdId]);
        return $st->fetchAll();
    }

    /**
     * A person decides a task that n8n parked at "needs approval".
     *   approve  → the task goes back to Running so n8n can carry on (it is NOT completed by the click: only n8n's verified result completes it)
     *   changes  → back to Running with the reason; n8n revises and asks again (needs_approval)
     *   reject   → the task is cancelled; n8n can no longer report on it
     * Backend rules: route permission automation.manage (administrators); the task must still be waiting (row-locked, so two people cannot both decide); every decision is recorded and audit-logged.
     * @throws \InvalidArgumentException when the decision is not possible
     */
    public static function decide(int $cmdId, string $decision, ?string $note, int $userId, string $userName): array
    {
        if (!isset(self::DECISIONS[$decision])) throw new \InvalidArgumentException('Choose approve, reject or request changes.');
        if (!self::approvalsReady()) throw new \InvalidArgumentException('Approvals need migration 028_ai_task_approvals. Run the migration first.');
        $row = self::row($cmdId);
        if (!$row) throw new \InvalidArgumentException('Task not found.');
        if ($row['status'] === 'cancelled') throw new \InvalidArgumentException('This task was cancelled.');
        // Strict pause (Option B): a paused employee's task cannot be decided. Checked here first (unlocked) so a refused decision writes nothing at all —
        // not even the four-eyes audit row — and again under the agent-row lock below, which is authoritative.
        if ($row['agent_id']) AgentPausedException::assertActive(AiAgentService::find((int)$row['agent_id']));
        // Four-eyes: whoever submitted a task can never be the one who lets it run. (Rejecting or asking for changes on your own task is harmless and stays possible.)
        if ($decision === 'approve' && $userId > 0 && (int)$row['user_id'] === $userId) {
            AuditService::log('ai.command_self_approval_refused', 'ai_command', $cmdId, 'submitter tried to approve their own task');
            throw new SelfApprovalException('You submitted this task, so you cannot approve it. A different administrator must approve it. You can still reject it or request changes.');
        }
        $note = redact_secrets(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$note) ?? ''));
        if (mb_strlen($note) > 500) throw new \InvalidArgumentException('The note is too long (max 500 characters).');
        if ($decision !== 'approve' && mb_strlen($note) < 3) throw new \InvalidArgumentException($decision === 'reject' ? 'Write a short reason for rejecting this task.' : 'Say what should be changed.');
        $label = self::DECISIONS[$decision];
        $tid = self::taskId((string)$row['command_uuid']);
        if (!$tid) throw new \InvalidArgumentException('This task is not waiting for approval.');
        $owner = db()->prepare('SELECT agent_id FROM ai_agent_tasks WHERE id=?'); $owner->execute([$tid]); $owner = (int)$owner->fetchColumn();
        if (!$owner) throw new \InvalidArgumentException('This task is not waiting for approval.');
        // ARL: the task's employee is share-locked first, then the task row. Strict pause: the locked row must be active — a paused (or planned)
        // employee's task is refused before any write; a deleted employee's task cannot be decided either.
        $approvalId = (int)AgentRowLock::run($owner, function (?array $locked) use ($row, $tid, $owner, $decision, $label, $note, $userId, $userName, $cmdId) {
            if (!$locked) throw new \InvalidArgumentException('This task is not waiting for approval (its AI employee no longer exists).');
            AgentPausedException::assertActive($locked);
            $t = db()->prepare('SELECT * FROM ai_agent_tasks WHERE id=? FOR UPDATE'); $t->execute([$tid]);
            $t = $t->fetch();
            if (!$t || $t['status'] !== 'needs_approval') throw new \InvalidArgumentException('This task is not waiting for approval (any more). Someone may have decided it a moment ago.');
            if ((int)$t['agent_id'] !== $owner) throw new \InvalidArgumentException('This task was changed a moment ago. Reload and try again.');
            $next = $decision === 'reject' ? 'cancelled' : 'running';
            $why = $decision === 'reject' ? 'Rejected by ' . $userName . ': ' . $note : null;
            $u = db()->prepare("UPDATE ai_agent_tasks SET decision=?, decision_note=?, decided_by=?, decided_at=NOW(), status=?, finished_at=IF(?='cancelled',NOW(),NULL), error=IF(?='cancelled',?,error), updated_at=NOW()
                                WHERE id=? AND status='needs_approval'");
            $u->execute([$label, $note !== '' ? $note : null, $userId ?: null, $next, $next, $next, $why, $tid]);
            if ($u->rowCount() !== 1) throw new \InvalidArgumentException('This task was decided a moment ago by someone else.');
            db()->prepare("INSERT INTO ai_task_approvals (command_id,task_id,run,decision,note,decided_by,decided_by_name,decided_at,notify_status,notify_next_at) VALUES (?,?,?,?,?,?,?,NOW(),'pending',NOW())")
                ->execute([$cmdId, $tid, (int)$row['run'], $label, $note !== '' ? $note : null, $userId ?: null, mb_substr($userName, 0, 100)]);
            $aid = (int)db()->lastInsertId();
            if ($decision === 'reject') db()->prepare("UPDATE ai_task_requests SET status='cancelled', cancelled_by=?, dispatch_locked_at=NULL, updated_at=NOW() WHERE id=?")->execute([$userId ?: null, $cmdId]);
            else db()->prepare('UPDATE ai_task_requests SET updated_at=NOW() WHERE id=?')->execute([$cmdId]);
            $text = ['approve' => 'Approved', 'reject' => 'Rejected', 'changes' => 'Changes requested'][$decision] . " by $userName" . ($note !== '' ? " — “" . mb_substr($note, 0, 300) . "”" : '');
            AiAgentService::event((int)$t['agent_id'], $tid, $text, 'approval', null, $next);
            return $aid;
        });
        AuditService::log('ai.command_' . $label, 'ai_command', $cmdId, ($note !== '' ? mb_substr($note, 0, 200) : 'no note'));
        try { self::notifyOne($approvalId); } catch (AgentRowLockBusy $e) { log_error("ai decision notice $approvalId deferred: " . $e->getMessage()); }   // stored; the cron worker sends it
        return self::get($cmdId) ?? [];
    }

    public static function notifyDue(int $max = 20): int
    {
        if (!self::approvalsReady()) return 0;
        $st = db()->query("SELECT p.id FROM ai_task_approvals p LEFT JOIN ai_task_requests r ON r.id=p.command_id LEFT JOIN ai_agents a ON a.id=r.agent_id
                           WHERE ((p.notify_status IN ('pending','retry','not_configured') AND p.notify_next_at <= NOW())
                           OR (p.notify_status='sending' AND p.notify_locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . " MINUTE)) AND " . self::SENDABLE . ' ORDER BY p.id LIMIT ' . max(1, $max));
        $n = 0;
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            try { if (self::notifyOne((int)$id)) $n++; }
            catch (AgentRowLockBusy $e) { log_error("ai decision notice $id not sent: " . $e->getMessage()); }   // rolled back; the next run tries again
        }
        return $n;
    }

    /** Tell n8n about a decision (ai.task.decision, same webhook and authentication as the task itself). Retried like task deliveries; n8n can also read it with action "get". */
    public static function notifyOne(int $id): bool
    {
        $a = db()->prepare('SELECT * FROM ai_task_approvals WHERE id=?'); $a->execute([$id]); $a = $a->fetch();   // owner first, then the claim: see dispatchOne()
        $row = $a ? self::row((int)$a['command_id']) : null;
        $agent = $row && $row['agent_id'] ? AiAgentService::find((int)$row['agent_id']) : null;
        if (!$row || ($row['agent_id'] && !$agent)) return false;
        // ARL: same contract as dispatchOne(): shared lock on the employee's row, re-check, claim, COMMIT; the HTTP call happens afterwards.
        $claimed = AgentRowLock::run($row['agent_id'] ? (int)$row['agent_id'] : null, function (?array $locked) use ($id, $row, $agent): bool {
            if ($row['agent_id'] && !self::sendableLocked($locked, $agent)) return false;
            $claim = db()->prepare("UPDATE ai_task_approvals p LEFT JOIN ai_task_requests r ON r.id=p.command_id LEFT JOIN ai_agents a ON a.id=r.agent_id
                                    SET p.notify_status='sending', p.notify_locked_at=NOW(), p.notify_attempts=p.notify_attempts+1
                                    WHERE p.id=? AND (p.notify_status IN ('pending','retry','not_configured') OR (p.notify_status='sending' AND p.notify_locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . ' MINUTE)) AND r.agent_id <=> ? AND ' . self::SENDABLE);
            $claim->execute([$id, $row['agent_id']]);
            return $claim->rowCount() === 1;
        });
        if (!$claimed) return false;
        $a = db()->prepare('SELECT * FROM ai_task_approvals WHERE id=?'); $a->execute([$id]); $a = $a->fetch();
        $nora = self::isNora($agent);
        [$cfg, $url] = self::config($nora);
        if ($cfg !== 'ok') {
            db()->prepare("UPDATE ai_task_approvals SET notify_status='not_configured', notify_attempts=GREATEST(notify_attempts-1,0), notify_error=?, notify_next_at=NOW() + INTERVAL 5 MINUTE, notify_locked_at=NULL WHERE id=?")->execute([mb_substr($url, 0, 500), $id]);
            return false;
        }
        $eventId = self::eventIdFor('ai.task.decision:' . $id);
        $evt = ['contract_version' => 1, 'event_id' => $eventId, 'event_type' => 'ai.task.decision', 'occurred_at' => date('c'),
            'task' => ['id' => $row['command_uuid'] ?? null, 'external_id' => $row['command_uuid'] ?? null, 'run' => (int)$a['run']],
            'agent' => $agent ? ['slug' => $agent['slug'], 'name' => $agent['name']] : null,
            'decision' => $a['decision'], 'note' => $a['note'], 'decided_by' => ['id' => $a['decided_by'] ? (int)$a['decided_by'] : null, 'name' => $a['decided_by_name']], 'decided_at' => date('c', strtotime((string)$a['decided_at'])),
            'next' => ['approved' => 'continue the work, then report completed with output and execution_id', 'changes' => 'revise as asked, then report needs_approval again', 'rejected' => 'stop: the task is cancelled'][$a['decision']] ?? ''];
        $body = json_encode($evt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            db()->prepare("UPDATE ai_task_approvals SET notify_status='failed', notify_error='The decision could not be encoded for n8n.', notify_locked_at=NULL WHERE id=?")->execute([$id]);
            return false;
        }
        // Decisions carry no report url: the n8n workflow signs its fixed Inbox callback URL, so the same value (this site's /api/n8n/agent-task) is signed here.
        $sig = AiTaskSignature::headers(AiTaskSignature::key(), AiTaskSignature::fieldsFromBody($evt, $eventId, url('/api/n8n/agent-task')));
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => env('APP_ENV') === 'testing' ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'X-Awan-Event-Id: ' . $eventId, 'X-Awan-Event-Type: ai.task.decision',
                self::webhookAuth($nora), 'X-Awan-Attempt: ' . (int)$a['notify_attempts']], $sig)]);
        $resp = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = $resp === false ? curl_error($ch) : null; curl_close($ch);
        if ($http >= 200 && $http < 300) {
            db()->prepare("UPDATE ai_task_approvals SET notify_status='sent', notified_at=NOW(), notify_http=?, notify_error=NULL, notify_locked_at=NULL WHERE id=?")->execute([$http, $id]);
            return true;
        }
        $msg = $err ? 'Connection error: ' . mb_substr(redact_secrets($err), 0, 300) : "n8n answered HTTP $http";
        $permanent = $http >= 400 && $http < 500 && !in_array($http, [408, 425, 429], true);
        if ($permanent || (int)$a['notify_attempts'] >= self::MAX_ATTEMPTS) {
            db()->prepare("UPDATE ai_task_approvals SET notify_status='failed', notify_http=?, notify_error=?, notify_locked_at=NULL WHERE id=?")->execute([$http ?: null, mb_substr($msg, 0, 500), $id]);
            return false;
        }
        $delay = self::BACKOFF[min((int)$a['notify_attempts'], count(self::BACKOFF)) - 1];
        db()->prepare("UPDATE ai_task_approvals SET notify_status='retry', notify_http=?, notify_error=?, notify_next_at=NOW() + INTERVAL ? SECOND, notify_locked_at=NULL WHERE id=?")->execute([$http ?: null, mb_substr($msg, 0, 500), $delay, $id]);
        return false;
    }

    private static function eventIdFor(string $seed): string
    {
        $h = md5($seed);
        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), '4' . substr($h, 13, 3), '8' . substr($h, 17, 3), substr($h, 20, 12));
    }

    // ------------------------------------------------------------------ pending-assignment queue
    /** Every minute: a task that had nobody suitable is routed again (an employee may have been enabled since). Deterministic outcomes only; nothing is guessed. */
    public static function rerouteDue(int $max = 20): int
    {
        $n = 0;
        $st = db()->query("SELECT id FROM ai_task_requests WHERE status='queued' AND dispatch_status='unrouted' ORDER BY id LIMIT " . max(1, $max));
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $row = self::row((int)$id);
            try { $route = self::route((string)$row['instruction'], (int)$row['requested_agent_id'], (string)($row['requested_department'] ?? '')); }
            catch (\InvalidArgumentException) { continue; }   // e.g. the chosen department is locked again: stay pending
            if ($route['method'] === 'pending') { if ($route['reason'] !== $row['routing_reason']) db()->prepare('UPDATE ai_task_requests SET routing_reason=?, department=?, updated_at=NOW() WHERE id=? AND dispatch_status=\'unrouted\'')->execute([$route['reason'], $route['department'], $id]); continue; }
            try { if (self::applyRoute((int)$id, $route)) $n++; }
            catch (\InvalidArgumentException | AgentRowLockBusy $e) { continue; }   // the employee changed under the lock: stay pending, try again next run
        }
        return $n;
    }

    /** An administrator gives a pending task to a specific, eligible AI employee. */
    public static function assign(int $id, int $agentId, int $userId): array
    {
        $row = self::row($id);
        if (!$row || $row['status'] !== 'queued' || $row['dispatch_status'] !== 'unrouted') throw new \InvalidArgumentException('Only a task that is pending assignment can be assigned.');
        $a = AiAgentService::find($agentId);
        if (!$a) throw new \InvalidArgumentException('That AI employee does not exist.');
        self::assertCanTakeWork($a);
        $route = ['agent' => $a, 'department' => $a['department'], 'method' => 'manual', 'reason' => 'Assigned by an administrator.', 'requested_agent' => (int)$a['id']];
        if (($nora = self::noraFirst()) !== null) {   // S2 Nora-first: the chosen employee becomes the hint, Nora AI Master receives the task
            $route = self::toNora($route, $nora);
            if ($route['agent'] === null) throw new \InvalidArgumentException($route['reason']);
            $route['manual_hint'] = (int)$a['id'];   // stored as requested_agent_id: Nora sees whom the administrator meant
        }
        if (!self::applyRoute($id, $route)) throw new \InvalidArgumentException('The task is no longer pending assignment.');
        AuditService::log('ai.command_assign', 'ai_command', $id, 'assigned to ' . $route['agent']['slug'] . ((int)$route['agent']['id'] !== (int)$a['id'] ? ' (Nora-first; requested ' . $a['slug'] . ')' : ''));
        return self::get($id) ?? [];
    }

    /** Move an unrouted task into the normal queue under the given route, then try to deliver it. */
    private static function applyRoute(int $id, array $route): bool
    {
        $ok = (bool)AgentRowLock::run(!empty($route['agent']) ? (int)$route['agent']['id'] : null, function (?array $locked) use ($id, $route) {
            if (!empty($route['agent'])) self::assertLockedCanTakeWork($locked);   // ARL re-check on the share-locked row
            $u = db()->prepare("UPDATE ai_task_requests SET agent_id=?, department=?, routing_method=?, routing_reason=?, requested_agent_id=COALESCE(?, requested_agent_id), dispatch_status='pending', next_attempt_at=NOW(), updated_at=NOW()
                                WHERE id=? AND status='queued' AND dispatch_status='unrouted'");
            $u->execute([$route['agent']['id'] ?? null, $route['department'] ?? null, $route['method'], $route['reason'], $route['manual_hint'] ?? null, $id]);
            if ($u->rowCount() !== 1) return false;
            if (!empty($route['agent'])) { $row = self::row($id); self::openTask($route['agent'], (string)$row['command_uuid'], (string)$row['instruction'], (string)$row['input_type']); }
            return true;
        });
        if ($ok) self::dispatchSoon($id);
        return $ok;
    }

    // ------------------------------------------------------------------ cancel / retry
    public static function cancel(int $id, int $userId): array
    {
        $v = self::get($id);
        if (!$v) throw new \InvalidArgumentException('Task not found.');
        if (!$v['can']['cancel']) throw new \InvalidArgumentException('This task is ' . str_replace('_', ' ', $v['status']) . ' and can no longer be cancelled.');
        $row = self::row($id);
        db_transaction(function () use ($id, $row, $userId) {
            db()->prepare("UPDATE ai_task_requests SET status='cancelled', cancelled_by=?, dispatch_locked_at=NULL, updated_at=NOW() WHERE id=?")->execute([$userId ?: null, $id]);
            $tid = self::taskId((string)$row['command_uuid']);
            if ($tid) { $t = db()->prepare('SELECT agent_id FROM ai_agent_tasks WHERE id=?'); $t->execute([$tid]);
                AiAgentService::upsertTask((int)$t->fetchColumn(), ['external_id' => $row['command_uuid'], 'status' => 'cancelled', 'error' => 'Cancelled by an administrator', 'note' => 'Cancelled from the Command Center'], $blocked);
                if ($blocked !== '') throw new \InvalidArgumentException('This task was completed a moment ago and can no longer be cancelled.'); }
        });
        AuditService::log('ai.command_cancel', 'ai_command', $id, 'cancelled');
        return self::get($id) ?? [];
    }

    public static function retry(int $id, int $userId): array
    {
        $v = self::get($id);
        if (!$v) throw new \InvalidArgumentException('Task not found.');
        if ($v['status'] !== 'failed') throw new \InvalidArgumentException('Only a failed task can be retried.');
        if ($v['retries'] >= self::MAX_RETRIES) throw new \InvalidArgumentException('This task has already been retried ' . self::MAX_RETRIES . ' times. Submit a new task instead.');
        $row = self::row($id);
        // ARL: a retry is new work for the task's employee. Its row is share-locked and re-checked first; a paused, planned or deleted employee
        // gets no retry (nothing is re-queued or sent).
        AgentRowLock::run($row['agent_id'] ? (int)$row['agent_id'] : null, function (?array $locked) use ($id, $row) {
            if ($row['agent_id']) self::assertLockedCanTakeWork($locked);
            // Everything checked above is checked again here under row locks; any refusal rolls the whole Retry back.
            $u = db()->prepare("UPDATE ai_task_requests SET status='queued', dispatch_status='pending', dispatch_attempts=0, dispatch_error=NULL, error=NULL, next_attempt_at=NOW(), dispatch_locked_at=NULL,
                                  run=run+1, retries=retries+1, updated_at=NOW() WHERE id=? AND status<>'cancelled' AND retries<? AND agent_id <=> ?");   // bound to the employee that is locked
            $u->execute([$id, self::MAX_RETRIES, $row['agent_id']]);
            if ($u->rowCount() !== 1) throw new \InvalidArgumentException('This task was changed a moment ago and can no longer be retried.');
            if ($tid = self::taskId((string)$row['command_uuid'])) {
                $t = db()->prepare('SELECT status, output FROM ai_agent_tasks WHERE id=? FOR UPDATE'); $t->execute([$tid]); $t = $t->fetch();   // waits for a callback that is being written right now
                $noResult = $t && $t['status'] === 'completed' && trim((string)$t['output']) === '';   // shown as failed, see effective()
                if ($t && $t['status'] === 'completed' && !$noResult) throw new \InvalidArgumentException('This task was completed a moment ago. Its result was kept.');
                if (!$t || ($t['status'] !== 'failed' && !$noResult)) throw new \InvalidArgumentException('This task is no longer failed, so it was not retried.');
                db()->prepare("UPDATE ai_agent_tasks SET status='queued', error=NULL, output=NULL, progress=0, started_at=NULL, finished_at=NULL, duration_ms=NULL,
                              decision=IF(decision='changes',decision,NULL), decided_at=NULL, decided_by=NULL, updated_at=NOW() WHERE id=?")->execute([$tid]);   // requested changes stay owed: the new result needs approval too
                $a = db()->prepare('SELECT agent_id FROM ai_agent_tasks WHERE id=?'); $a->execute([$tid]);
                AiAgentService::event((int)$a->fetchColumn(), $tid, 'Retry requested from the Command Center (run ' . ((int)$row['run'] + 1) . ')', 'received', null, 'queued');
            }
        });
        AuditService::log('ai.command_retry', 'ai_command', $id, 'retry');
        self::dispatchSoon($id);
        return self::get($id) ?? [];
    }

    // ------------------------------------------------------------------ n8n reports (called by AiAgentService::handleApi)
    /** n8n has demonstrably received the task (it is reporting on it): never leave the delivery state saying otherwise. */
    public static function noteReported(array $cmd): void
    {
        db()->prepare("UPDATE ai_task_requests SET dispatch_status='sent', dispatched_at=COALESCE(dispatched_at, NOW()), dispatch_error=NULL, updated_at=NOW() WHERE id=? AND dispatch_status<>'sent'")->execute([$cmd['id']]);
    }

    /** First report for a command nobody was routed to: the orchestrator picked this employee. */
    public static function adopt(array $cmd, array $agent): void
    {
        db()->prepare("UPDATE ai_task_requests SET agent_id=?, department=?, routing_method='orchestrator', routing_reason=?, updated_at=NOW() WHERE id=? AND agent_id IS NULL")
            ->execute([$agent['id'], $agent['department'], 'Chosen by the orchestrator in n8n.', $cmd['id']]);
    }

    public static function assertAgentAllowed(array $agent): void { self::assertCanTakeWork($agent); }

    // ------------------------------------------------------------------ voice
    /** @return array{path:string,mime:string,size:int} stored privately, outside the web root, under a random name */
    private static function storeAudio(array $f): array
    {
        $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new \InvalidArgumentException('The recording is larger than the server upload limit.');
        if ($err !== UPLOAD_ERR_OK) throw new \InvalidArgumentException('The recording could not be uploaded.');
        $tmp = (string)($f['tmp_name'] ?? '');
        if (!is_uploaded_file($tmp) && !(defined('MEDIA_TEST') && MEDIA_TEST)) throw new \InvalidArgumentException('Invalid upload.');
        $size = (int)filesize($tmp);
        if ($size < 1) throw new \InvalidArgumentException('The recording is empty.');
        if ($size > self::MAX_AUDIO) throw new \InvalidArgumentException('Voice instructions can be at most ' . (self::MAX_AUDIO / 1048576) . ' MB.');
        $head = (string)file_get_contents($tmp, false, null, 0, 16);
        [$mime, $ext] = match (true) {
            str_starts_with($head, 'OggS') => ['audio/ogg', 'ogg'],
            str_starts_with($head, "\x1A\x45\xDF\xA3") => ['audio/webm', 'webm'],
            str_starts_with($head, 'ID3') || (strlen($head) > 1 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) => ['audio/mpeg', 'mp3'],
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => ['audio/wav', 'wav'],
            substr($head, 4, 4) === 'ftyp' => ['audio/mp4', 'm4a'],
            default => [null, null],
        };
        if (!$mime) throw new \InvalidArgumentException('That is not a supported voice recording (webm, ogg, mp3, wav or m4a).');
        $dir = self::audioDir() . '/' . date('Ym');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException('The voice storage folder is not writable.');
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = $dir . '/' . $name;
        if (!@copy($tmp, $dest)) throw new \RuntimeException('The recording could not be stored.');
        @chmod($dest, 0640);
        return ['path' => date('Ym') . '/' . $name, 'mime' => $mime, 'size' => $size];
    }

    private static function audioDir(): string { return rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/') . '/storage/ai-commands'; }
    private static function deleteAudio(string $rel): void { if ($rel !== '' && !str_contains($rel, '..')) @unlink(self::audioDir() . '/' . $rel); }

    /**
     * Key of the signed recording links of Nora AI: derived on the server from APP_KEY, so it is neither the shared n8n secret nor anything n8n holds.
     * '' (no links at all) while APP_KEY is missing or short. Every other employee keeps the shared secret as before.
     */
    private static function noraAudioKey(): string
    {
        $k = (string)env('APP_KEY', '');
        return strlen($k) >= 32 ? hash_hmac('sha256', 'awan-nora-audio-url|v1', $k) : '';
    }

    private static function audioSig(string $uuid, int $exp, string $key): string { return hash_hmac('sha256', $uuid . '|' . $exp, $key); }

    /** A short-lived, signed link n8n uses to download the recording (no session, no secret in the URL). '' when Nora's link cannot be signed safely. */
    public static function audioUrl(string $uuid, ?int $exp = null, bool $nora = false): string
    {
        $exp ??= time() + self::AUDIO_URL_TTL;
        $key = $nora ? self::noraAudioKey() : N8nService::secret();
        if ($key === '') return '';
        return url('/api/n8n/command-audio') . '?id=' . $uuid . '&exp=' . $exp . '&sig=' . self::audioSig($uuid, $exp, $key);
    }

    /**
     * Stream the recording for a valid signed link; ends the request.
     * The key follows the recording's owner: Nora's recordings accept only the Nora-specific signature (the shared secret never opens them),
     * everybody else's keep the shared one. A recording whose employee no longer exists is not served.
     */
    public static function serveAudio(string $uuid, int $exp, string $sig): never
    {
        $row = self::byUuid($uuid);
        $agent = $row && $row['agent_id'] ? AiAgentService::find((int)$row['agent_id']) : null;
        $orphan = $row && $row['agent_id'] && !$agent;
        $key = self::isNora($agent) ? self::noraAudioKey() : (strlen(N8nService::secret()) >= 16 ? N8nService::secret() : '');
        $ok = $row && !$orphan && $key !== '' && $exp >= time() && hash_equals(self::audioSig($uuid, $exp, $key), $sig);
        $file = $ok && $row['audio_path'] && !str_contains($row['audio_path'], '..') ? self::audioDir() . '/' . $row['audio_path'] : null;
        if (!$file || !is_file($file)) { http_response_code(404); header('Content-Type: application/json'); exit('{"ok":false,"error":"Not found or link expired"}'); }
        header('Content-Type: application/octet-stream'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
        header('Content-Disposition: attachment; filename="instruction.' . pathinfo($file, PATHINFO_EXTENSION) . '"'); header('Content-Length: ' . filesize($file));
        readfile($file); exit;
    }

    // ------------------------------------------------------------------ helpers
    private static function cleanInstruction(string $s): string
    {
        $s = redact_secrets(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? ''));
        if (mb_strlen($s) > self::MAX_INSTRUCTION) throw new \InvalidArgumentException('The instruction is too long (max ' . self::MAX_INSTRUCTION . ' characters).');
        return $s;
    }

    private static function cleanKey(mixed $k): ?string
    {
        $k = is_string($k) ? trim($k) : '';
        return $k !== '' && preg_match('/^[A-Za-z0-9._:\-]{8,64}$/', $k) ? $k : null;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
