<?php
namespace App\Controllers;

use App\Services\{AiAgentService, AiTaskCommandService};

/** AI Employees → Command Center: submit an instruction (text or voice), follow it, cancel or retry it. JSON only. */
class AiTaskCommandController
{
    private static function guard(): void
    {
        if (!AiTaskCommandService::ready()) json_out(['ok' => false, 'error' => 'The Command Center needs migration 027_ai_task_commands. Run the migration (system.manage) first.'], 503);
    }

    private static function uid(): int { return (int)($_SESSION['user_id'] ?? 0); }

    /** Run a service call, turning validation problems into a readable 422. */
    private static function run(callable $fn): void
    {
        try { $r = $fn(); }
        catch (\App\Services\AgentPausedException $e) { json_out(['ok' => false, 'error' => $e->getMessage(), 'reason' => \App\Services\AgentPausedException::REASON], 409); }
        catch (\App\Services\SelfApprovalException $e) { json_out(['ok' => false, 'error' => $e->getMessage(), 'reason' => 'self_approval'], 403); }
        catch (\InvalidArgumentException $e) { json_out(['ok' => false, 'error' => $e->getMessage()], 422); }
        catch (\Throwable $e) { log_error('ai command: ' . $e->getMessage()); json_out(['ok' => false, 'error' => 'The task could not be saved. Nothing was sent. Please try again.'], 500); }
        json_out(['ok' => true] + $r);
    }

    public function submit(): void
    {
        self::guard();
        self::run(function () {
            $r = AiTaskCommandService::submit([
                'instruction' => (string)input('instruction', ''), 'agent_id' => (int)input('agent_id', 0), 'department' => (string)input('department', ''),
                'draft' => in_array(strtolower((string)input('draft', '')), ['1', 'true', 'yes', 'on'], true), 'idempotency_key' => input('idempotency_key'),
            ], self::uid(), $_FILES['audio'] ?? null);
            return ['command' => $r['command'], 'duplicate' => $r['duplicate']];
        });
    }

    public function list(): void
    {
        self::guard();
        json_out(['ok' => true, 'commands' => AiTaskCommandService::recent(self::uid(), max(1, min(200, (int)input('limit', 15))))]);
    }

    public function cancel(): void { self::guard(); self::run(fn() => ['command' => AiTaskCommandService::cancel((int)input('id'), self::uid())]); }

    /** Approve / reject / request changes on a task awaiting approval. Backend-enforced: route permission automation.manage, and the task must still be waiting. */
    public function decide(): void
    {
        self::guard();
        if (!can('automation.manage')) json_out(['ok' => false, 'error' => 'You are not allowed to decide approvals.'], 403);
        $u = auth_user();
        self::run(fn() => ['command' => AiTaskCommandService::decide((int)input('id'), (string)input('decision'), input('note') !== null ? (string)input('note') : null, (int)$u['id'], (string)$u['name'])]);
    }

    public function assign(): void { self::guard(); self::run(fn() => ['command' => AiTaskCommandService::assign((int)input('id'), (int)input('agent_id'), self::uid())]); }

    public function retry(): void { self::guard(); self::run(fn() => ['command' => AiTaskCommandService::retry((int)input('id'), self::uid())]); }

    public function sendDraft(): void
    {
        self::guard();
        self::run(fn() => ['command' => AiTaskCommandService::submitDraft((int)input('id'), self::uid(), array_filter(['instruction' => input('instruction')], fn($v) => $v !== null))]);
    }

    /** Task Board for Command Center tasks: tabs by status, search, filters, paging. */
    public function board(): void
    {
        if (!AiTaskCommandService::ready()) { view('ai/setup', ['title' => 'AI Employees', 'active' => 'ai']); return; }
        $date = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';
        $tab = (string)input('status', 'all');
        $f = array_filter([
            'status' => isset(AiTaskCommandService::TABS[$tab]) && $tab !== 'all' ? $tab : '', 'q' => mb_substr(trim((string)input('q')), 0, 100),
            'agent_id' => (int)input('agent') ?: null, 'department' => mb_substr(trim((string)input('department')), 0, 80), 'from' => $date(input('from')), 'to' => $date(input('to')),
        ], fn($v) => $v !== '' && $v !== null);
        $page = max(1, (int)input('page', 1)); $per = 25;
        view('ai/command_board', [
            'title' => 'Task Board · AI Employees', 'active' => 'ai', 'f' => $f, 'tab' => isset(AiTaskCommandService::TABS[$tab]) ? $tab : 'all', 'counts' => AiTaskCommandService::boardCounts(),
            'total' => $total = AiTaskCommandService::boardCount($f), 'page' => $page, 'per' => $per, 'tasks' => AiTaskCommandService::board($f, $per, ($page - 1) * $per),
            'agents' => AiAgentService::agents(), 'departments' => AiAgentService::departments(), 'pool' => AiTaskCommandService::candidates(),
        ]);
    }

    /** One task: everything it knows, the result, the error and the execution history. */
    public function show(): void
    {
        if (!AiTaskCommandService::ready()) { view('ai/setup', ['title' => 'AI Employees', 'active' => 'ai']); return; }
        $t = AiTaskCommandService::detail((int)input('id'));
        if (!$t) abort(404);
        view('ai/command_task', ['title' => 'Task · AI Employees', 'active' => 'ai', 't' => $t, 'pool' => AiTaskCommandService::candidates()]);
    }

    /** Machine endpoint: n8n downloads the recording through a short-lived signed link. */
    public function audio(): void
    {
        AiTaskCommandService::serveAudio((string)($_GET['id'] ?? ''), (int)($_GET['exp'] ?? 0), (string)($_GET['sig'] ?? ''));
    }
}
