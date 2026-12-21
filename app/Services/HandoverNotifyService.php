<?php
namespace App\Services;

/**
 * Human handover — Inbox notifications (phase 1).
 *
 * What exists: a record per handover of who it is for (the agent who holds the chat, or the waiting queue), and the numbers behind the
 * badge on "Human handover" and the bell. They are shown by the browser's polling, which only runs while the Inbox is open in a visible tab:
 * an agent whose Inbox is closed is NOT reached. Nothing is sent by e-mail or WhatsApp in this phase and no message text is used.
 *
 * "Not acknowledged" = nobody claimed the handover and no agent has written in the chat since the handover.
 */
final class HandoverNotifyService
{
    /** SQL: the handover has not been picked up by a person. */
    private const UNACKED = "h.status='open' AND cv.ai_paused=1 AND h.claimed_at IS NULL AND h.acknowledged_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id=h.conversation_id AND m.direction='out' AND m.sender_type='agent' AND m.timestamp >= h.handover_at)";

    public static function ready(): bool
    {
        static $r = null;
        if ($r !== null) return $r;
        try { db()->query('SELECT 1 FROM handover_notifications LIMIT 1'); db()->query('SELECT priority, sla_due_at, acknowledged_at FROM handover_events LIMIT 1'); return $r = true; }
        catch (\Throwable) { return $r = false; }
    }

    /** One Inbox notification per handover: for the agent who holds the chat, or for the queue. INSERT IGNORE + unique key = never twice. */
    public static function recordForHandover(int $handoverId, string $assignment, ?int $agentId): void
    {
        if (!self::ready()) return;
        $kind = $agentId ? 'assigned' : 'queued';
        db()->prepare("INSERT IGNORE INTO handover_notifications (handover_id,kind,channel,recipient_user_id,status,created_at) VALUES (?,?,'inbox',?,'recorded',NOW())")
            ->execute([$handoverId, $kind, $agentId ?: 0]);
    }

    /** The handover was picked up, resumed or closed: its notifications are no longer needed. */
    public static function resolveFor(int $handoverId): void
    {
        if (!self::ready()) return;
        db()->prepare("UPDATE handover_notifications SET status='resolved', resolved_at=NOW() WHERE handover_id=? AND status<>'resolved'")->execute([$handoverId]);
    }

    /** Housekeeping for handovers closed through the normal Resume AI button. */
    public static function resolveClosed(): void
    {
        if (!self::ready()) return;
        db()->exec("UPDATE handover_notifications n JOIN handover_events h ON h.id=n.handover_id SET n.status='resolved', n.resolved_at=NOW() WHERE h.status='closed' AND n.status<>'resolved'");
    }

    /** The signed-in agent opened the handover screen: their own notifications count as seen. */
    public static function markSeen(int $userId): int
    {
        if (!self::ready()) return 0;
        $st = db()->prepare("UPDATE handover_notifications SET status='seen', seen_at=NOW() WHERE recipient_user_id=? AND status='recorded'");
        $st->execute([$userId]);
        return $st->rowCount();
    }

    /** May this user be shown handover indicators at all? */
    public static function allowed(): bool { return can_any('conversations.reply|conversations.assign|agents.monitor'); }

    /**
     * What the signed-in user should see: handovers waiting for a person that are theirs (they hold the chat) or in the queue they may take;
     * supervisors (agents.monitor / automation.manage) additionally see handovers of other agents that are past their SLA.
     * Visibility follows the inbox rules (conv_scope: permitted numbers, assigned / unassigned chats).
     * @return array{count:int,urgent:int,overdue:int,items:list<array>}
     */
    public static function forUser(int $userId): array
    {
        $none = ['count' => 0, 'urgent' => 0, 'overdue' => 0, 'items' => []];
        if (!self::ready() || !self::allowed()) return $none;
        $sup = can('agents.monitor') || can('automation.manage');
        $where = ' WHERE ' . self::UNACKED . ' AND (cv.assigned_agent_id = ? OR cv.assigned_agent_id IS NULL' . ($sup ? ' OR h.sla_due_at < NOW()' : '') . ')' . conv_scope('cv');
        $from = ' FROM handover_events h JOIN conversations cv ON cv.id=h.conversation_id JOIN contacts ct ON ct.id=cv.contact_id';
        try {
            $st = db()->prepare("SELECT COUNT(*) AS n, SUM(h.priority='urgent') AS u, SUM(h.sla_due_at IS NOT NULL AND h.sla_due_at < NOW()) AS o" . $from . $where);
            $st->execute([$userId]);
            $c = $st->fetch();
            $st = db()->prepare("SELECT h.id, h.reason_code, h.priority, h.sla_due_at, cv.assigned_agent_id, ct.name, ct.wa_id, (h.sla_due_at IS NOT NULL AND h.sla_due_at < NOW()) AS overdue" . $from . $where
                . ' ORDER BY h.priority=\'urgent\' DESC, h.handover_at LIMIT 8');
            $st->execute([$userId]);
            $rows = $st->fetchAll();
        } catch (\Throwable $e) { log_error('handover indicators failed: ' . $e->getMessage()); return $none; }
        $items = array_map(fn($r) => [
            'id' => (int)$r['id'],
            'title' => ($r['priority'] === 'urgent' ? 'Urgent handover — ' : 'Handover — ') . ($r['name'] ?: '+' . $r['wa_id']),
            'body' => (HandoverService::REASONS[$r['reason_code']] ?? $r['reason_code']) . ((int)$r['overdue'] ? ' · answer overdue' : ''),
            'urgent' => $r['priority'] === 'urgent', 'overdue' => (bool)(int)$r['overdue'], 'mine' => (int)$r['assigned_agent_id'] === $userId,
            'due_at' => $r['sla_due_at'] ? date('c', strtotime((string)$r['sla_due_at'])) : null,
            'url' => url('/handover?tab=' . ((int)$r['assigned_agent_id'] === $userId ? 'mine' : 'queued')),
        ], $rows);
        return ['count' => (int)$c['n'], 'urgent' => (int)$c['u'], 'overdue' => (int)$c['o'], 'items' => $items];
    }
}
