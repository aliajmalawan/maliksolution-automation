<?php
namespace App\Controllers;

use App\Models\{Channel, Setting};
use App\Services\{AuditService, AutomationService, N8nService, RulesAssistantService as R};

/** Admin-only (automation.manage): manage, test and audit the Rules Assistant. */
class RulesAssistantController
{
    public function index(): void
    {
        $cfg = R::config();
        view('automation/rules', [
            'title' => 'Rules Assistant', 'active' => 'automation',
            'all' => $this->allRules(), 'channels' => Channel::all(), 'modes' => N8nService::channelModes(),
            'cfg' => $cfg, 'open' => R::isOpen(time(), $cfg), 'log' => R::recentLog(60), 'stats' => $this->safeStats(),
            'master' => Setting::get('automation_enabled') === '1', 'welcomeOn' => Setting::get('auto_welcome_enabled') === '1', 'awayOn' => Setting::get('auto_away_enabled') === '1',
            'ready' => R::readiness(), 'agent' => R::agent(), 'chList' => R::channels(),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    private function allRules(): array
    {
        return db()->query('SELECT r.*, c.channel_name FROM automation_rules r LEFT JOIN whatsapp_channels c ON c.id=r.channel_id ORDER BY r.priority, r.channel_id IS NULL, r.id')->fetchAll();
    }

    private function safeStats(): array { try { return R::stats(); } catch (\Throwable) { return []; } }

    public function save(): void
    {
        $res = R::save($_POST, auth_user()['id'] ?? null);
        if (!$res['ok']) { flash('danger', $res['error']); redirect('/automation/rules'); }
        AuditService::log(!empty($_POST['id']) ? 'automation.rule.update' : 'automation.rule.create', 'rule', $res['id'], (string)input('rule_type') . ': ' . mb_substr((string)input('name') ?: (string)input('phrases'), 0, 80));
        flash('success', !empty($_POST['id']) ? 'Rule updated.' : 'Rule added.');
        redirect('/automation/rules');
    }

    public function channels(): void
    {
        if (!can('channels.manage')) { flash('danger', 'You are not allowed to change WhatsApp numbers.'); redirect('/automation/rules'); }
        $ids = array_map('intval', (array)($_POST['channels'] ?? []));
        $res = R::assignChannels($ids, input('confirm_move') === '1', allowed_channel_ids(), input('csr_fallback') === '1');
        if (!$res['ok']) { flash('danger', $res['error']); redirect('/automation/rules'); }
        foreach ($res['assigned'] as $i) AuditService::log('rules.channel.assign', 'channel', $i, 'Rules Assistant assigned');
        foreach ($res['removed'] as $i) AuditService::log('rules.channel.remove', 'channel', $i, 'Rules Assistant removed');
        flash('success', $res['assigned'] || $res['removed'] ? 'Saved. Assigned: ' . count($res['assigned']) . ', removed: ' . count($res['removed']) . '.' : 'No change.');
        redirect('/automation/rules');
    }

    public function toggle(): void
    {
        $id = (int)input('id');
        db()->prepare('UPDATE automation_rules SET active = 1 - active, updated_by=?, updated_at=NOW() WHERE id=?')->execute([auth_user()['id'] ?? null, $id]);
        AuditService::log('automation.rule.toggle', 'rule', $id);
        redirect('/automation/rules');
    }

    public function delete(): void
    {
        $id = (int)input('id');
        db()->prepare('DELETE FROM automation_rules WHERE id=?')->execute([$id]);
        AuditService::log('automation.rule.delete', 'rule', $id);
        flash('success', 'Rule deleted. Its past log entries are kept.');
        redirect('/automation/rules');
    }

    public function hours(): void
    {
        $err = R::saveHours($_POST);
        if ($err) flash('danger', $err);
        else { AuditService::log('automation.hours', 'settings', null, 'tz=' . input('timezone') . ' ' . input('hours_start') . '-' . input('hours_end')); flash('success', 'Business hours and timezone saved.'); }
        redirect('/automation/rules');
    }

    /** Simulation: never sends a message and never writes to the log. */
    public function test(): void
    {
        $tz = new \DateTimeZone(R::config()['timezone']);
        $ts = time();
        if (trim((string)input('at')) !== '') {
            $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', (string)input('at'), $tz);
            if (!$d) json_out(['ok' => false, 'error' => 'Invalid date/time.'], 422);
            $ts = $d->getTimestamp();
        }
        if (trim((string)input('text')) === '') json_out(['ok' => false, 'error' => 'Type a customer message to test.'], 422);
        json_out(['ok' => true] + R::simulate(['text' => (string)input('text'), 'channel_id' => (int)input('channel_id'), 'first_contact' => input('first_contact') === '1', 'ts' => $ts, 'conversation_id' => (int)input('conversation_id')]));
    }
}
