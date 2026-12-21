<?php
namespace App\Controllers;

use App\Models\{Permissions, Setting};
use App\Services\{AuditService, HandoverNotifyService, HandoverService as H};

/** The handover queue: conversations the AI passed to the support team. Visibility follows the inbox rules (number access, assigned chats). */
class HandoverController
{
    public function index(): void
    {
        $me = (int)auth_user()['id'];
        $tab = in_array(input('tab'), ['open', 'queued', 'mine', 'closed'], true) ? (string)input('tab') : 'open';
        HandoverNotifyService::markSeen($me);      // opening the screen = the agent's own Inbox notification has been seen
        $configure = can('automation.manage');
        view('handover/index', [
            'title' => 'Human handover', 'active' => 'handover', 'tab' => $tab, 'ready' => H::ready(), 'rows' => H::listFor($tab, $me),
            'counts' => H::counts($me), 'reasons' => H::REASONS, 'me' => $me,
            'canResumeAny' => can('agents.monitor') || can('automation.manage'),
            'phase1' => H::phase1(), 'canConfigure' => $configure, 'status' => $this->status(),
            'candidates' => $configure ? $this->candidates() : [],
        ]);
    }

    /** Preferred agent (an authorised person picks them from the list; nothing is assumed) and the two SLA times. */
    public function settings(): void
    {
        if (!can('automation.manage')) json_out(['ok' => false, 'error' => 'Not allowed.'], 403);
        $raw = trim((string)input('preferred_user_id'));
        // a missing field keeps the saved value; anything that is not a whole number is an error (never silently replaced)
        $minutes = function (string $k, string $setting) { $v = input($k); if ($v === null || $v === '') return (int)Setting::get($setting); $v = trim((string)$v); return ctype_digit($v) ? (int)$v : -1; };
        $urgent = $minutes('sla_urgent', 'handover_sla_urgent_minutes'); $normal = $minutes('sla_normal', 'handover_sla_normal_minutes');
        $err = null; $uid = 0;
        if ($raw !== '' && $raw !== '0') {
            $uid = ctype_digit($raw) ? (int)$raw : -1;
            if (!in_array($uid, array_column($this->candidates(), 'id'), true)) $err = 'Choose an active user who is allowed to reply to customers.';
        }
        if ($urgent < 1 || $urgent > 1440 || $normal < 1 || $normal > 1440) $err = $err ?? 'The answer times must be between 1 and 1440 minutes.';
        elseif ($urgent > $normal) $err = $err ?? 'The urgent time cannot be longer than the normal time.';
        if ($err) {
            if (is_ajax()) json_out(['ok' => false, 'error' => $err], 422);
            flash('danger', $err); redirect('/handover');
        }
        Setting::set(['handover_preferred_user_id' => $uid > 0 ? (string)$uid : '', 'handover_sla_urgent_minutes' => (string)$urgent, 'handover_sla_normal_minutes' => (string)$normal]);
        AuditService::log('handover.settings', 'settings', null, 'preferred_user=' . ($uid > 0 ? $uid : 'none') . " urgent={$urgent}min normal={$normal}min");
        if (is_ajax()) json_out(['ok' => true]);
        flash('success', 'Handover settings saved.');
        redirect('/handover');
    }

    public function claim(): void
    {
        [$code, $body] = H::claim((int)input('id'), (int)auth_user()['id']);
        $this->answer($code, $body, 'You now have this chat. The AI stays paused.');
    }

    public function resume(): void
    {
        [$code, $body] = H::resume((int)input('id'), (int)auth_user()['id'], input('confirm') === '1', input('note') !== null ? (string)input('note') : null);
        $this->answer($code, $body, 'The AI assistant answers this chat again. The handover is closed.');
    }

    /** Active users whose role may reply to customers: the people who can be chosen as the preferred agent (names only). */
    private function candidates(): array
    {
        return array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'], 'presence' => $u['presence']], db()->query(
            "SELECT u.id, u.name, r.name AS role, IF(u.last_seen_at > NOW() - INTERVAL " . \App\Services\SupportAssignmentService::ONLINE_SECONDS . " SECOND, u.presence, 'offline') AS presence
               FROM users u JOIN roles r ON r.id=u.role_id WHERE u.status='active' AND r.name IN (" . Permissions::sqlRoles('conversations.reply') . ') ORDER BY u.name')->fetchAll());
    }

    /** What every viewer of the screen is told: who is preferred, the SLA times, how many are urgent / overdue. */
    private function status(): array
    {
        $pref = H::preferredUserId(); $who = null;
        if ($pref > 0) {
            $st = db()->prepare("SELECT name, status, IF(last_seen_at > NOW() - INTERVAL " . \App\Services\SupportAssignmentService::ONLINE_SECONDS . " SECOND, presence, 'offline') AS presence FROM users WHERE id=?");
            $st->execute([$pref]); $u = $st->fetch();
            $who = $u ? ['id' => $pref, 'name' => $u['name'], 'presence' => $u['status'] === 'active' ? $u['presence'] : 'disabled'] : ['id' => $pref, 'name' => null, 'presence' => 'missing'];
        }
        return ['preferred' => $who, 'sla_urgent' => H::slaMinutes('urgent'), 'sla_normal' => H::slaMinutes('normal'),
            'mine' => HandoverNotifyService::forUser((int)auth_user()['id'])];
    }

    private function answer(int $code, array $body, string $okMsg): void
    {
        if (is_ajax()) json_out($body, $code);
        flash($code === 200 ? 'success' : 'danger', $code === 200 ? $okMsg : (string)($body['error'] ?? 'Not possible.'));
        redirect('/handover');
    }
}
