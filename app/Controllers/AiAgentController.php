<?php
namespace App\Controllers;

use App\Services\{AiAgentService, AuditService, N8nService, RulesAssistantService};

/** Dashboard → AI Employees: the AI team, live task board, approvals, history and performance. */
class AiAgentController
{
    private const BACK = '/ai-employees';

    public function index(): void
    {
        if (!AiAgentService::ready()) { view('ai/setup', ['title' => 'AI Employees', 'active' => 'ai']); return; }
        $agents = AiAgentService::overview();
        $board = [
            'running' => AiAgentService::tasks(['status' => ['running']], 30),
            'needs_approval' => AiAgentService::tasks(['status' => ['needs_approval']], 30),
            'queued' => AiAgentService::tasks(['status' => ['queued']], 30),
            'completed' => AiAgentService::tasks(['status' => ['completed']], 12),
            'failed' => AiAgentService::tasks(['status' => ['failed', 'cancelled']], 12),
        ];
        $data = [
            'title' => 'AI Employees', 'active' => 'ai', 'agents' => $agents, 'board' => $board,
            'events' => AiAgentService::events(60), 'daily' => AiAgentService::daily(),
            'summary' => $sum = AiAgentService::summary(), 'departments' => AiAgentService::departments(),
            'counts' => ['running' => $sum['running'], 'queued' => $sum['queued'], 'approval' => $sum['approval']],
            'manage' => can('automation.manage'), 'n8nOk' => N8nService::configured(),
        ];
        if (($_SERVER['HTTP_X_PARTIAL'] ?? '') === 'ai-live') { view('ai/_live', $data); return; } // auto-refresh swaps only the live part
        view('ai/index', $data);
    }

    /** The dashboard numbers as JSON: polled by the live refresh. Same permission as the page; read-only. */
    public function stats(): void
    {
        if (!AiAgentService::ready()) json_out(['ok' => false, 'error' => 'Not set up'], 409);
        header('Cache-Control: no-store');
        json_out(['ok' => true, 'stats' => AiAgentService::stats()]);
    }

    /** All tasks with search + filters (status, agent, department, dates). Read-only. */
    public function tasks(): void
    {
        if (!AiAgentService::ready()) redirect(self::BACK);
        $f = self::taskFilters();
        $page = max(1, (int)input('page', 1)); $per = 30;
        $total = AiAgentService::countTasks($f);
        view('ai/tasks', [
            'title' => 'Tasks · AI Employees', 'active' => 'ai', 'f' => $f, 'page' => $page, 'per' => $per, 'total' => $total,
            'tasks' => AiAgentService::tasks($f, $per, ($page - 1) * $per), 'agents' => AiAgentService::agents(),
            'departments' => AiAgentService::departments(), 'manage' => can('automation.manage'), 'any' => AiAgentService::countTasks() > 0,
        ]);
    }

    /** Validated task filters from the query string. */
    private static function taskFilters(): array
    {
        $date = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';
        $status = (string)input('status');
        return array_filter([
            'q' => mb_substr(trim((string)input('q')), 0, 100),
            'status' => $status === 'open' ? AiAgentService::OPEN : (in_array($status, AiAgentService::STATUSES, true) ? [$status] : []),
            'status_key' => $status === 'open' || in_array($status, AiAgentService::STATUSES, true) ? $status : '',
            'agent_id' => (int)input('agent') ?: null,
            'department' => mb_substr(trim((string)input('department')), 0, 80),
            'from' => $date(input('from')), 'to' => $date(input('to')),
        ], fn($v) => $v !== '' && $v !== null && $v !== []);
    }

    /** One department: its AI employees and, for Social Media, the planned architecture (platforms, capabilities, workflow, calendar). */
    public function department(): void
    {
        if (!AiAgentService::ready()) redirect(self::BACK);
        $d = AiAgentService::department((string)input('slug'));
        if (!$d) abort(404, 'Department not found.');
        $agents = array_values(array_filter(AiAgentService::overview(), fn($a) => $a['department'] === $d['name']));
        $month = preg_match('/^\d{4}-\d{2}$/', (string)input('month')) ? (string)input('month') : date('Y-m');
        view('ai/department', [
            'title' => $d['name'] . ' · AI Employees', 'active' => 'ai', 'd' => $d, 'agents' => $agents, 'manage' => can('automation.manage'),
            'social' => $d['requires'] === 'social_media', 'month' => $month,
            'calendar' => $d['requires'] === 'social_media' ? \App\Services\SocialMediaService::calendar($month) : [],
            'socialCounts' => \App\Services\SocialMediaService::counts(),
            'bySlug' => array_column(AiAgentService::agents(), null, 'slug'),
        ]);
    }

    public function show(): void
    {
        if (!AiAgentService::ready()) redirect(self::BACK);
        $id = (int)input('id');
        $agent = null;
        foreach (AiAgentService::overview() as $a) if ((int)$a['id'] === $id) $agent = $a;
        if (!$agent) abort(404, 'AI employee not found.');
        $status = in_array(input('status'), AiAgentService::STATUSES, true) ? (string)input('status') : '';
        $page = max(1, (int)input('page', 1)); $per = 25;
        $q = mb_substr(trim((string)input('q')), 0, 100);
        $f = ['agent_id' => $id] + ($status ? ['status' => [$status]] : []) + ($q !== '' ? ['q' => $q] : []);
        view('ai/show', [
            'title' => $agent['name'] . ' · AI Employees', 'active' => 'ai', 'a' => $agent, 'status' => $status, 'q' => $q, 'page' => $page, 'per' => $per,
            'tasks' => AiAgentService::tasks($f, $per, ($page - 1) * $per), 'total' => AiAgentService::countTasks($f),
            'events' => AiAgentService::events(20, $id), 'daily' => AiAgentService::daily($id), 'manage' => can('automation.manage'),
            'apiUrl' => public_url('/api/n8n/agent-task'),
        ]);
    }

    private function backTo(array $a): string
    {
        $b = (string)input('back');
        return $b === 'view' ? '/ai-employees/view?id=' . $a['id'] : ($b === 'rules' ? '/automation/rules' : self::BACK);
    }

    public function install(): void
    {
        if (!can('system.manage')) abort(403); // changes the database schema: Super Admin only
        try {
            AiAgentService::install();
            AuditService::log('ai.install', 'settings', null, 'Applied the AI Employees migrations (017–020)');
            flash('success', 'AI Employees is ready. Your three existing automations are already on the team.');
        } catch (\Throwable $e) {
            log_error('ai install failed: ' . $e->getMessage());
            flash('danger', 'Could not create the tables: ' . mb_substr(redact_secrets($e->getMessage()), 0, 200) . '. Run php database/migrate.php on the server instead.');
        }
        redirect(self::BACK);
    }

    public function save(): void
    {
        if (!AiAgentService::ready()) redirect(self::BACK);
        $id = (int)input('id');
        $existing = $id ? AiAgentService::find($id) : null;
        if ($id && !$existing) abort(404);
        try { $d = AiAgentService::cleanAgent($_POST, $existing); }
        catch (\InvalidArgumentException $e) { flash('danger', $e->getMessage()); redirect($id ? '/ai-employees/view?id=' . $id : self::BACK); }
        $pdo = db();
        $rcRes = null;
        if ($existing && ($existing['source'] ?? '') === 'rules' && input('rules_channels_present') === '1' && can('channels.manage')) {
            // locked (disabled) boxes are not submitted: keep numbers this user cannot touch as they are
            $rcRes = RulesAssistantService::assignChannels(array_map('intval', (array)($_POST['rules_channels'] ?? [])), input('confirm_move') === '1', allowed_channel_ids(), input('csr_fallback') === '1');
            if (!$rcRes['ok']) { flash('danger', $rcRes['error']); redirect('/ai-employees/view?id=' . $id); }
            foreach ($rcRes['assigned'] as $ci) AuditService::log('rules.channel.assign', 'channel', $ci, 'Rules Assistant assigned');
            foreach ($rcRes['removed'] as $ci) AuditService::log('rules.channel.remove', 'channel', $ci, 'Rules Assistant removed');
        }
        // approval callback = an n8n webhook URL (a secret): stored encrypted, never sent back to the browser.
        // A new value replaces it, "remove" clears it, an empty field keeps the saved one.
        try {
            $cb = $d['callback_url'] !== null ? AiAgentService::encryptCallback($d['callback_url'])
                : (input('callback_clear') ? null : ($existing['callback_enc'] ?? null));
        } catch (\RuntimeException $e) { flash('danger', 'The approval callback could not be stored securely: ' . $e->getMessage()); redirect($id ? '/ai-employees/view?id=' . $id : self::BACK); }
        if ($existing) {
            $pdo->prepare('UPDATE ai_agents SET name=?,role=?,department=?,description=?,responsibilities=?,icon=?,color=?,model=?,platform=?,workflow_url=?,callback_url=NULL,callback_enc=?,status=?,updated_at=NOW() WHERE id=?')
                ->execute([$d['name'], $d['role'], $d['department'], $d['description'], $d['responsibilities'], $d['icon'], $d['color'], $d['model'], $d['platform'], $d['workflow_url'], $cb, $d['status'], $id]);
            if ($existing['status'] !== $d['status']) AiAgentService::event($id, null, $d['name'] . ' is now ' . strtolower(AiAgentService::AGENT_STATUSES[$d['status']]), 'status');
            AuditService::log('ai.agent_update', 'ai_agent', $id, $d['name']);
            flash('success', "“{$d['name']}” updated.");
            redirect('/ai-employees/view?id=' . $id);
        }
        $slug = AiAgentService::slugFor($d['name']);
        $pdo->prepare('INSERT INTO ai_agents (slug,name,role,department,description,responsibilities,icon,color,model,platform,workflow_url,callback_enc,status,sort,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,100,NOW())')
            ->execute([$slug, $d['name'], $d['role'], $d['department'], $d['description'], $d['responsibilities'], $d['icon'], $d['color'], $d['model'], $d['platform'], $d['workflow_url'], $cb, $d['status']]);
        $newId = (int)$pdo->lastInsertId();
        AiAgentService::event($newId, null, "{$d['name']} joined the team as {$d['role']}", 'status');
        AuditService::log('ai.agent_create', 'ai_agent', $newId, "{$d['name']} ($slug)");
        flash('success', "“{$d['name']}” added. Use the agent ID “{$slug}” in n8n to report its tasks.");
        redirect('/ai-employees/view?id=' . $newId);
    }

    public function toggle(): void
    {
        $a = AiAgentService::ready() ? AiAgentService::find((int)input('id')) : null;
        if (!$a) abort(404);
        $new = $a['status'] === 'active' ? 'paused' : 'active'; // paused → active, planned → active (activate), active → paused
        if ($new === 'active' && AiAgentService::departmentLocked($a['department'])) {
            flash('danger', "“{$a['name']}” belongs to the {$a['department']} department, which is planned: it cannot be activated until its integrations are built.");
            redirect($this->backTo($a));
        }
        db()->prepare('UPDATE ai_agents SET status=?, updated_at=NOW() WHERE id=?')->execute([$new, $a['id']]);
        AiAgentService::event((int)$a['id'], null, $a['name'] . ($new === 'paused' ? ' was paused' : ($a['status'] === 'planned' ? ' was activated' : ' is back at work')), 'status');
        AuditService::log('ai.agent_' . ($new === 'paused' ? 'pause' : ($a['status'] === 'planned' ? 'activate' : 'resume')), 'ai_agent', (int)$a['id'], $a['name']);
        flash('success', $new === 'paused'
            ? "“{$a['name']}” is paused." . ($a['source'] ? ' Its work is no longer recorded here; the automation itself keeps running under its own settings.' : ' n8n reports for it are refused until you resume it.')
            : ($a['status'] === 'planned' ? "“{$a['name']}” is now active. Send its tasks from n8n with the agent ID “{$a['slug']}”." : "“{$a['name']}” is active again."));
        redirect($this->backTo($a));
    }

    public function delete(): void
    {
        $a = AiAgentService::ready() ? AiAgentService::find((int)input('id')) : null;
        if (!$a) abort(404);
        if ($a['source']) { flash('warning', 'Built-in AI employees cannot be removed. Pause it instead.'); redirect('/ai-employees/view?id=' . $a['id']); }
        db()->prepare('DELETE FROM ai_agents WHERE id=?')->execute([$a['id']]);
        AuditService::log('ai.agent_delete', 'ai_agent', (int)$a['id'], $a['name'] . ' (' . $a['slug'] . ') and its task history');
        flash('success', "“{$a['name']}” removed with its task history.");
        redirect(self::BACK);
    }

    /** JSON: approve / reject a task that waits for approval. */
    public function decide(): void
    {
        if (!AiAgentService::ready()) json_out(['ok' => false, 'error' => 'Not set up'], 409);
        if (!AiAgentService::taskVisible((int)input('id'))) json_out(['ok' => false, 'error' => 'Task not found'], 404);
        $d = (string)input('decision');
        if (!in_array($d, ['approve', 'reject', 'changes'], true)) json_out(['ok' => false, 'error' => 'Choose approve, reject or changes'], 422);
        $u = auth_user();
        try {
            $r = AiAgentService::decide((int)input('id'), $d, input('note') !== null ? (string)input('note') : null, (int)$u['id'], (string)$u['name']);
        } catch (\App\Services\AgentPausedException $e) { json_out(['ok' => false, 'error' => $e->getMessage(), 'reason' => \App\Services\AgentPausedException::REASON], 409); }
        catch (\RuntimeException $e) { json_out(['ok' => false, 'error' => $e->getMessage()], 409); }
        AuditService::log('ai.task_' . $r['decision'], 'ai_task', (int)input('id'), (string)input('note'));
        json_out(['ok' => true] + $r);
    }

    /** References for the drawer; an n8n execution gets an "open" link when the agent's workflow link tells us the n8n editor address. */
    private static function refLinks(array $refs, string $workflowUrl): array
    {
        $wf = null; foreach ($refs as $r) if ($r['system'] === 'n8n_workflow') $wf = $r['ref'];
        $origin = preg_match('~^(https?://[^/\s?#]+)~i', $workflowUrl, $m) ? $m[1] : null;
        if (!$wf && preg_match('#/workflow/([A-Za-z0-9_-]+)#', $workflowUrl, $m2)) $wf = $m2[1];
        foreach ($refs as &$r) {
            $r['url'] = null;
            if ($r['system'] === 'n8n_execution' && $origin && $wf) $r['url'] = $origin . '/workflow/' . rawurlencode($wf) . '/executions/' . rawurlencode($r['ref']);
        }
        return $refs;
    }

    /** JSON: one task's full detail for the drawer. */
    public function task(): void
    {
        if (!AiAgentService::ready()) json_out(['ok' => false], 404);
        $st = db()->prepare('SELECT t.*, a.name AS agent_name, a.icon, a.color, a.source AS agent_source, a.workflow_url, ct.name AS contact_name, ct.wa_id, u.name AS decided_by_name, p.title AS parent_title, pa.name AS parent_agent
                             FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id LEFT JOIN conversations cv ON cv.id=t.conversation_id LEFT JOIN contacts ct ON ct.id=cv.contact_id
                             LEFT JOIN users u ON u.id=t.decided_by LEFT JOIN ai_agent_tasks p ON p.id=t.parent_task_id LEFT JOIN ai_agents pa ON pa.id=p.agent_id WHERE t.id=?' . AiAgentService::scopeSql());
        $st->execute([(int)input('id')]);
        $t = $st->fetch();
        if (!$t) json_out(['ok' => false, 'error' => 'Task not found'], 404); // also when it belongs to a WhatsApp number the user may not access
        $detail = can('automation.manage'); // input / result / error / references / notes are execution details: managers of automation only
        $ev = db()->prepare('SELECT kind, status, message, created_at FROM ai_agent_events WHERE task_id=? ORDER BY id'); $ev->execute([$t['id']]);
        $pi = AiAgentService::progressInfo($t['status'], $t['progress'], $t['agent_source']);
        $sub = db()->prepare('SELECT t.id, t.title, t.status, a.name AS agent_name FROM ai_agent_tasks t JOIN ai_agents a ON a.id=t.agent_id LEFT JOIN conversations cv ON cv.id=t.conversation_id WHERE t.parent_task_id=?' . AiAgentService::scopeSql() . ' ORDER BY t.id'); $sub->execute([$t['id']]);
        json_out(['ok' => true, 'task' => [
            'id' => (int)$t['id'], 'title' => $t['title'], 'status' => $t['status'], 'progress' => $pi['pct'], 'state_text' => $pi['text'], 'kind' => $t['kind'],
            'agent' => ['name' => $t['agent_name'], 'icon' => $t['icon'], 'color' => $t['color']],
            'contact' => $t['conversation_id'] ? ['name' => $t['contact_name'] ?: '+' . $t['wa_id'], 'url' => url('/inbox?c=' . (int)$t['conversation_id'])] : null,
            'details_hidden' => !$detail,
            'input' => $detail ? $t['input_summary'] : null, 'output' => $detail ? $t['output'] : null, 'error' => $detail ? $t['error'] : null,
            'decision' => AiAgentService::shownDecision($t['decision']), 'decision_note' => $detail ? $t['decision_note'] : null, 'decided_by' => $t['decided_by_name'], 'decided_at' => $t['decided_at'] ? fmt_datetime($t['decided_at']) : null,
            'created' => fmt_datetime($t['created_at']), 'started' => $t['started_at'] ? fmt_datetime($t['started_at']) : null, 'finished' => $t['finished_at'] ? fmt_datetime($t['finished_at']) : null,
            'duration_ms' => $t['duration_ms'] !== null ? (int)$t['duration_ms'] : null,
            'parent' => $t['parent_title'] ? ['title' => $t['parent_title'], 'agent' => $t['parent_agent']] : null,
            'children' => $sub->fetchAll(),
            'refs' => $detail ? self::refLinks(AiAgentService::refs((int)$t['id']), (string)($t['workflow_url'] ?? '')) : [],
            'events' => array_map(fn($e) => ['kind' => $e['kind'], 'label' => (AiAgentService::EVENT_KINDS[$e['kind']] ?? ['Update'])[0], 'tone' => (AiAgentService::EVENT_KINDS[$e['kind']] ?? [1 => 'off'])[1],
                'icon' => (AiAgentService::EVENT_KINDS[$e['kind']] ?? [2 => 'fa-circle-info'])[2], 'status' => $e['status'], 'message' => $detail ? $e['message'] : (AiAgentService::EVENT_KINDS[$e['kind']] ?? ['Update'])[0], 'at' => fmt_datetime($e['created_at']), 'iso' => date('c', strtotime($e['created_at']))], $ev->fetchAll()),
        ]]);
    }
}
