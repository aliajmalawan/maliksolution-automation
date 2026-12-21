<?php
namespace App\Services;

use App\Models\Setting;

/**
 * Human handover: the record around an AI-to-human escalation.
 *
 * It ADDS to the existing mechanisms and changes none of them:
 *   pause      N8nService::pauseAi()      (called by the escalate action; this class only records what happened)
 *   resume     N8nService::resumeAi()     (called here only after a permission check, exactly as the Inbox "Resume AI" button does)
 *   assign     ConversationService::assign()  (only-if-unassigned, never over another agent)
 * Staff are told through what the inbox already has: the internal note, the follow-up flag, the unread chat in the assigned agent's bell
 * and, from phase 1 (migration 037), the Inbox notification records and the handover badge / bell indicators (HandoverNotifyService). Those are shown by
 * polling while the Inbox is open; RealtimePublisher has no driver. No e-mail / WhatsApp notifier exists in this system, and none is invented here.
 */
final class HandoverService
{
    public const REASONS = [
        'no_answer'       => 'The AI had no approved answer',
        'customer_asked'  => 'The customer asked for a person',
        'complaint'       => 'Complaint',
        'technical'       => 'Technical problem the AI could not solve',
        'billing'         => 'Billing or payment',
        'sensitive'       => 'Sensitive or urgent',
        'low_confidence'  => 'The AI was not sure',
        'other'           => 'Other',
    ];
    /** Resuming the AI on these needs an explicit confirmation: the customer wanted a person, or the matter is delicate. */
    private const CONFIRM_RESUME = ['customer_asked', 'complaint', 'sensitive', 'billing'];

    public static function ready(): bool
    {
        static $r = null;
        if ($r !== null) return $r;
        try { db()->query('SELECT 1 FROM handover_events LIMIT 1'); return $r = true; } catch (\Throwable) { return $r = false; }
    }

    // ------------------------------------------------------------------ create
    /** Phase 1 columns (037) present? Without them handovers work exactly as before. */
    public static function phase1(): bool
    {
        static $r = null;
        if ($r !== null) return $r;
        try { db()->query('SELECT priority, sla_due_at, acknowledged_at FROM handover_events LIMIT 1'); return $r = true; } catch (\Throwable) { return $r = false; }
    }

    /** The agent chosen on the Handover screen (0 = none chosen). Never guessed: it is whatever an authorised person selected. */
    public static function preferredUserId(): int { return max(0, (int)Setting::get('handover_preferred_user_id', '')); }

    /** Minutes within which a person must pick the handover up (settings, 1–1440). */
    public static function slaMinutes(string $priority): int
    {
        $v = (int)Setting::get($priority === 'urgent' ? 'handover_sla_urgent_minutes' : 'handover_sla_normal_minutes', $priority === 'urgent' ? '5' : '30');
        return max(1, min(1440, $v > 0 ? $v : ($priority === 'urgent' ? 5 : 30)));
    }

    /**
     * Can the preferred agent take a chat on this number right now?
     * @return array{ok:bool,why:string,name:string}
     */
    private static function preferredAvailability(int $userId, int $channelId): array
    {
        $n = db()->prepare('SELECT name, status FROM users WHERE id=?'); $n->execute([$userId]);
        $u = $n->fetch();
        if (!$u || $u['status'] !== 'active') return ['ok' => false, 'why' => 'the chosen user is missing or disabled', 'name' => (string)($u['name'] ?? '')];
        foreach (SupportAssignmentService::eligibleAgents($channelId) as $a) {
            if ($a['id'] !== $userId) continue;
            return $a['available'] ? ['ok' => true, 'why' => '', 'name' => $u['name']] : ['ok' => false, 'why' => 'is offline', 'name' => $u['name']];
        }
        return ['ok' => false, 'why' => 'is not allowed to take chats on this number', 'name' => $u['name']];
    }

    /**
     * An urgent request for a conversation that already has an open handover raises it to urgent (never lowers it, never makes a second record).
     * @return bool true when the priority was raised now
     */
    public static function raisePriority(int $convId, string $priority): bool
    {
        if ($priority !== 'urgent' || !self::phase1()) return false;
        $st = db()->prepare("UPDATE handover_events SET priority='urgent', sla_due_at=LEAST(COALESCE(sla_due_at, NOW() + INTERVAL ? MINUTE), NOW() + INTERVAL ? MINUTE)
                             WHERE open_key=? AND status='open' AND priority<>'urgent'");
        $m = self::slaMinutes('urgent');
        $st->execute([$m, $m, $convId]);
        if ($st->rowCount() !== 1) return false;
        db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)')->execute([$convId, "Handover priority raised to urgent (answer due within $m min)."]);
        return true;
    }

    /**
     * Record a handover once per open case. Idempotent: if one is already open for the conversation, that one is returned.
     *
     * Assignment (never over another agent's chat):
     *  - the chat already has an agent → kept;
     *  - a preferred agent is chosen (Handover settings) → that agent if active, allowed on this number AND online; otherwise the chat WAITS
     *    in the queue and no other agent is assigned automatically;
     *  - no preferred agent chosen → the previous rule (handover_auto_assign: the online agent with the fewest open chats, otherwise the queue).
     * An Inbox notification record is written (agent or queue). Nothing is sent outside the Inbox.
     * @return array{event_id:int,created:bool,assignment:string,agent_id:?int,priority:string,sla_due_at:?string}
     */
    public static function record(int $convId, string $reasonCode, ?string $detail, ?string $aiSummary, string $source = 'ai', string $priority = 'normal'): array
    {
        $pdo = db();
        $code = array_key_exists($reasonCode, self::REASONS) ? $reasonCode : 'other';
        $priority = $priority === 'urgent' ? 'urgent' : 'normal';
        $p1 = self::phase1();
        $st = $pdo->prepare('SELECT id, channel_id, assigned_agent_id FROM conversations WHERE id=?'); $st->execute([$convId]);
        $cv = $st->fetch();
        if (!$cv) throw new \InvalidArgumentException('Conversation not found');
        $existing = function () use ($pdo, $convId, $p1, $priority): ?array {
            $open = $pdo->prepare('SELECT id, assignment, responsible_agent_id' . ($p1 ? ', priority, sla_due_at' : '') . ' FROM handover_events WHERE open_key=?'); $open->execute([$convId]);
            $o = $open->fetch();
            if (!$o) return null;
            $raised = false;
            if ($p1 && $priority === 'urgent' && $o['priority'] !== 'urgent' && self::raisePriority($convId, 'urgent')) { $raised = true; $open->execute([$convId]); $o = $open->fetch(); }
            return ['event_id' => (int)$o['id'], 'created' => false, 'raised' => $raised, 'assignment' => (string)$o['assignment'], 'agent_id' => $o['responsible_agent_id'] ? (int)$o['responsible_agent_id'] : null,
                'priority' => (string)($o['priority'] ?? 'normal'), 'sla_due_at' => $o['sla_due_at'] ?? null];
        };
        if ($o = $existing()) return $o;

        $summary = self::summary($convId, $aiSummary);
        $detail = $detail !== null ? trim(mb_substr(redact_secrets(preg_replace('/\s+/', ' ', $detail) ?? ''), 0, 200)) : null;
        try {
            $cols = 'conversation_id,channel_id,source,reason_code,reason_detail,summary,status,assignment,open_key,handover_at';
            $vals = "?,?,?,?,?,?, 'open','queued',?,NOW()";
            $args = [$convId, $cv['channel_id'], in_array($source, ['ai', 'rules', 'agent', 'system'], true) ? $source : 'ai', $code, $detail ?: null, $summary, $convId];
            if ($p1) { $cols .= ',priority,sla_due_at'; $vals .= ',?,NOW() + INTERVAL ? MINUTE'; $args[] = $priority; $args[] = self::slaMinutes($priority); }
            $pdo->prepare("INSERT INTO handover_events ($cols) VALUES ($vals)")->execute($args);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;            // a concurrent escalation won the race: use its record
            return $existing() ?? ['event_id' => 0, 'created' => false, 'assignment' => 'queued', 'agent_id' => null, 'priority' => $priority, 'sla_due_at' => null];
        }
        $id = (int)$pdo->lastInsertId();

        // assign or queue
        $agent = null; $mode = 'queued'; $waitWhy = '';
        if ($cv['assigned_agent_id'] !== null) { $agent = (int)$cv['assigned_agent_id']; $mode = 'kept'; }
        elseif (($pref = self::preferredUserId()) > 0) {
            $a = self::preferredAvailability($pref, (int)$cv['channel_id']);
            if ($a['ok']) {
                ConversationService::assign($convId, $pref, null, true);
                $chk = $pdo->prepare('SELECT assigned_agent_id FROM conversations WHERE id=?'); $chk->execute([$convId]);
                if ((int)$chk->fetchColumn() === $pref) { $agent = $pref; $mode = 'assigned'; }   // confirmed by reading it back
            } else $waitWhy = 'The preferred agent' . ($a['name'] !== '' ? ' (' . $a['name'] . ')' : '') . ' ' . $a['why'] . '; no other agent was assigned.';
        }
        elseif (Setting::get('handover_auto_assign', '1') === '1' && ($pick = self::pickAgent((int)$cv['channel_id']))) {
            ConversationService::assign($convId, $pick, null, true);
            $chk = $pdo->prepare('SELECT assigned_agent_id FROM conversations WHERE id=?'); $chk->execute([$convId]);
            if ((int)$chk->fetchColumn() === $pick) { $agent = $pick; $mode = 'assigned'; }   // confirmed by reading it back
        }
        $pdo->prepare('UPDATE handover_events SET assignment=?, responsible_agent_id=? WHERE id=?')->execute([$mode, $agent, $id]);

        // the staff-facing trail (existing mechanisms)
        $label = self::REASONS[$code];
        $who = $agent ? (string)($pdo->query('SELECT name FROM users WHERE id=' . (int)$agent)->fetchColumn() ?: 'an agent') : null;
        $due = $p1 ? " Priority: $priority (answer due within " . self::slaMinutes($priority) . ' min).' : '';
        $note = "Handover to the support team — reason: $label" . ($detail ? " ($detail)" : '') . '.' . $due . ' ' . ($who ? ($mode === 'kept' ? "The chat stays with $who." : "Assigned to $who.") : ($waitWhy !== '' ? "$waitWhy The chat is waiting in the handover queue." : 'No agent was available: the chat is waiting in the handover queue.')) . "\nSummary: " . $summary;
        $pdo->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)')->execute([$convId, mb_substr($note, 0, 2000)]);
        $pdo->prepare('UPDATE conversations SET follow_up_at=COALESCE(follow_up_at, NOW()), follow_up_reason=IF(follow_up_reason IS NULL OR follow_up_reason LIKE "AI escalated%", ?, follow_up_reason) WHERE id=?')->execute([mb_substr('Handover: ' . $label, 0, 160), $convId]);
        try { HandoverNotifyService::recordForHandover($id, $mode, $agent); } catch (\Throwable $e) { log_error('handover notification record failed: ' . $e->getMessage()); }   // never undoes the pause or the handover
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'event' => 'conversation.handover', 'channel_id' => (int)$cv['channel_id']]);
        AuditService::log('handover.create', 'conversation', $convId, "$code → $mode" . ($p1 ? " ($priority)" : ''));
        $due = $p1 ? $pdo->query('SELECT sla_due_at FROM handover_events WHERE id=' . $id)->fetchColumn() : null;
        return ['event_id' => $id, 'created' => true, 'assignment' => $mode, 'agent_id' => $agent, 'priority' => $priority, 'sla_due_at' => $due ?: null];
    }

    /** Online agent with access to the number and the fewest open chats (same rule as the Automation auto-assign). */
    private static function pickAgent(int $channelId): ?int
    {
        $st = db()->prepare(
            'SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
             LEFT JOIN agent_channels ac ON ac.user_id=u.id AND ac.channel_id=?
             LEFT JOIN conversations c ON c.assigned_agent_id=u.id AND c.status<>"closed"
             WHERE u.status="active" AND u.presence="online" AND u.last_seen_at > NOW() - INTERVAL 90 SECOND
               AND r.name IN (' . \App\Models\Permissions::sqlRoles('conversations.reply') . ')
               AND (r.name IN ("super_admin","admin") OR ac.channel_id IS NOT NULL)
             GROUP BY u.id ORDER BY COUNT(c.id), u.id LIMIT 1');
        $st->execute([$channelId]);
        $v = $st->fetchColumn();
        return $v ? (int)$v : null;
    }

    /** The AI's own summary when it sent one, otherwise a plain one built from the chat. Secrets are masked, length is capped. */
    public static function summary(int $convId, ?string $ai): string
    {
        $ai = trim((string)$ai);
        if ($ai !== '') return mb_substr(redact_secrets(preg_replace('/\s+/', ' ', $ai) ?? ''), 0, 700);
        $st = db()->prepare("SELECT direction, sender_type, message_body FROM messages WHERE conversation_id=? AND message_type='text' ORDER BY id DESC LIMIT 12");
        $st->execute([$convId]);
        $rows = array_reverse($st->fetchAll());
        $in = array_values(array_filter($rows, fn($r) => $r['direction'] === 'in'));
        $ai = count(array_filter($rows, fn($r) => $r['direction'] === 'out' && in_array($r['sender_type'], ['ai', 'automation'], true)));
        if (!$in) return 'No customer message to summarise.';
        $last = mb_strimwidth(redact_secrets(preg_replace('/\s+/', ' ', (string)end($in)['message_body']) ?? ''), 0, 220, '…');
        return 'Recent messages: ' . count($in) . ' from the customer, ' . $ai . ' automatic repl' . ($ai === 1 ? 'y' : 'ies') . '. Last customer message: “' . $last . '”';
    }

    // ------------------------------------------------------------------ read
    /** Handover cases the signed-in user may see (channel access and chat visibility), newest first. */
    public static function listFor(string $tab, int $me): array
    {
        if (!self::ready()) return [];
        self::closeResumed();
        $sql = "SELECT h.*, cv.ai_paused, cv.assigned_agent_id, cv.status AS conv_status, ct.name AS contact_name, ct.wa_id, ch.channel_name,
                       ru.name AS responsible_name, cu.name AS claimed_name, xu.name AS closed_name" . (self::phase1() ? ",
                       (SELECT n.status FROM handover_notifications n WHERE n.handover_id=h.id ORDER BY n.id DESC LIMIT 1) AS notify_status,
                       (h.claimed_at IS NOT NULL OR h.acknowledged_at IS NOT NULL OR EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id=h.conversation_id AND m.direction='out' AND m.sender_type='agent' AND m.timestamp >= h.handover_at)) AS acknowledged" : '') . "
                FROM handover_events h JOIN conversations cv ON cv.id=h.conversation_id JOIN contacts ct ON ct.id=cv.contact_id
                LEFT JOIN whatsapp_channels ch ON ch.id=h.channel_id LEFT JOIN users ru ON ru.id=h.responsible_agent_id
                LEFT JOIN users cu ON cu.id=h.claimed_by LEFT JOIN users xu ON xu.id=h.closed_by
                WHERE 1=1" . conv_scope('cv');
        $sql .= match ($tab) {
            'queued' => " AND h.status='open' AND cv.assigned_agent_id IS NULL",
            'mine'   => " AND h.status='open' AND cv.assigned_agent_id=" . (int)$me,
            'closed' => " AND h.status='closed'",
            default  => " AND h.status='open'",
        };
        return db()->query($sql . (self::phase1() ? " ORDER BY (h.status='open' AND h.priority='urgent') DESC, h.handover_at DESC LIMIT 100" : ' ORDER BY h.handover_at DESC LIMIT 100'))->fetchAll();
    }

    public static function counts(int $me): array
    {
        $o = ['open' => 0, 'queued' => 0, 'mine' => 0];
        if (!self::ready()) return $o;
        foreach (['open', 'queued', 'mine'] as $t) $o[$t] = count(self::listFor($t, $me));
        return $o;
    }

    // ------------------------------------------------------------------ act
    /** Take a queued / open handover as your own: assigns the chat to you (never over another agent). The AI stays paused. */
    public static function claim(int $eventId, int $userId): array
    {
        $h = self::event($eventId);
        if (!$h || $h['status'] !== 'open') return [409, ['ok' => false, 'error' => 'This handover is already closed.']];
        $cv = db()->prepare('SELECT assigned_agent_id FROM conversations WHERE id=?'); $cv->execute([$h['conversation_id']]);
        $cur = $cv->fetchColumn();
        if ($cur !== null && $cur !== false && (int)$cur !== $userId) return [409, ['ok' => false, 'error' => 'Another agent already has this chat. Ask a supervisor to reassign it.']];
        if ($cur === null) {
            ConversationService::assign((int)$h['conversation_id'], $userId, $userId, true);
            $cv->execute([$h['conversation_id']]);
            if ((int)$cv->fetchColumn() !== $userId) return [409, ['ok' => false, 'error' => 'Someone else took this chat a moment ago.']];
        }
        $u = db()->prepare("UPDATE handover_events SET claimed_by=?, claimed_at=COALESCE(claimed_at, NOW()), responsible_agent_id=? WHERE id=? AND status='open'");
        $u->execute([$userId, $userId, $eventId]);
        db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,?,?)')->execute([$h['conversation_id'], $userId, (string)(auth_user()['name'] ?? 'An agent') . ' took this handover']);
        if (self::phase1()) db()->prepare('UPDATE handover_events SET acknowledged_at=COALESCE(acknowledged_at, NOW()) WHERE id=?')->execute([$eventId]);
        HandoverNotifyService::resolveFor($eventId);
        AuditService::log('handover.claim', 'conversation', (int)$h['conversation_id'], 'event ' . $eventId);
        return [200, ['ok' => true, 'event_id' => $eventId]];
    }

    /**
     * Give the conversation back to the AI. Allowed for the agent who has the chat, or for staff who monitor agents / manage automation.
     * Uses the existing N8nService::resumeAi(); then closes the handover record.
     */
    public static function resume(int $eventId, int $userId, bool $confirm, ?string $note): array
    {
        $h = self::event($eventId);
        if (!$h) return [404, ['ok' => false, 'error' => 'Handover not found.']];
        if ($h['status'] !== 'open') return [409, ['ok' => false, 'error' => 'This handover is already closed.']];
        $cv = db()->prepare('SELECT assigned_agent_id, ai_paused FROM conversations WHERE id=?'); $cv->execute([$h['conversation_id']]);
        $c = $cv->fetch();
        if (!self::mayResume($c && $c['assigned_agent_id'] !== null ? (int)$c['assigned_agent_id'] : null, $userId)) return [403, ['ok' => false, 'error' => 'Only the agent who has this chat, or a supervisor, can give it back to the AI.']];
        if (in_array($h['reason_code'], self::CONFIRM_RESUME, true) && !$confirm) {
            return [422, ['ok' => false, 'needs_confirmation' => true, 'error' => 'This was handed over because: ' . self::REASONS[$h['reason_code']] . '. Confirm that it is resolved before the AI answers again.']];
        }
        if ((int)($c['ai_paused'] ?? 0) === 1) N8nService::resumeAi((int)$h['conversation_id']);       // the existing mechanism, unchanged
        $chk = db()->prepare('SELECT ai_paused FROM conversations WHERE id=?'); $chk->execute([$h['conversation_id']]);
        if ((int)$chk->fetchColumn() !== 0) return [409, ['ok' => false, 'error' => 'The AI pause could not be lifted. Nothing was changed.']];
        $note = $note !== null ? trim(mb_substr(redact_secrets($note), 0, 200)) : null;
        db()->prepare("UPDATE handover_events SET status='closed', open_key=NULL, closed_by=?, closed_at=NOW(), close_note=? WHERE id=? AND status='open'")->execute([$userId, $note ?: null, $eventId]);
        db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,?,?)')->execute([$h['conversation_id'], $userId, (string)(auth_user()['name'] ?? 'An agent') . ' resumed the AI assistant (handover closed)' . ($note ? ': ' . $note : '')]);
        db()->prepare('UPDATE conversations SET follow_up_at=NULL, follow_up_reason=NULL WHERE id=? AND follow_up_reason LIKE "Handover:%"')->execute([$h['conversation_id']]);
        HandoverNotifyService::resolveFor($eventId);
        AuditService::log('handover.resume', 'conversation', (int)$h['conversation_id'], 'event ' . $eventId);
        return [200, ['ok' => true, 'event_id' => $eventId, 'ai_paused' => false]];
    }

    /** Only the agent who holds the chat, or a supervisor (monitor/automation), may give a chat back to the AI. */
    public static function mayResume(?int $assignedAgentId, int $userId): bool
    {
        return ($assignedAgentId !== null && $assignedAgentId === $userId) || can('agents.monitor') || can('automation.manage');
    }

    /** Guard for the Inbox "Resume AI" button (/api/ai/resume). Returns null when allowed, else [httpStatus, body]. Only applies once migration 037 is live. */
    public static function resumeDenied(array $conv, int $userId, bool $confirmed): ?array
    {
        if (!self::phase1()) return null;
        $holder = isset($conv['agent_id']) && $conv['agent_id'] !== null ? (int)$conv['agent_id'] : null;
        if (!self::mayResume($holder, $userId)) {
            AuditService::log('conversation.ai_resume_denied', 'conversation', (int)$conv['id'], 'not the holder or a supervisor');
            return [403, ['ok' => false, 'error' => 'Only the agent who has this chat, or a supervisor, can give it back to the AI.']];
        }
        $st = db()->prepare("SELECT reason_code FROM handover_events WHERE conversation_id=? AND status='open'"); $st->execute([(int)$conv['id']]);
        $code = $st->fetchColumn();
        if ($code !== false && in_array($code, self::CONFIRM_RESUME, true) && !$confirmed) {
            return [422, ['ok' => false, 'needs_confirmation' => true, 'error' => 'This was handed over because: ' . self::REASONS[$code] . '. Confirm that it is resolved before the AI answers again.']];
        }
        return null;
    }

    /** Housekeeping: an open case whose AI pause was lifted through the normal Resume AI button is closed here (that button is not changed). */
    public static function closeResumed(): void
    {
        if (!self::ready()) return;
        db()->exec("UPDATE handover_events h JOIN conversations cv ON cv.id=h.conversation_id SET h.status='closed', h.open_key=NULL, h.closed_at=NOW(), h.close_note='AI resumed from the inbox'
                    WHERE h.status='open' AND cv.ai_paused=0");
        HandoverNotifyService::resolveClosed();
    }

    public static function event(int $id): ?array
    {
        $st = db()->prepare('SELECT h.* FROM handover_events h JOIN conversations cv ON cv.id=h.conversation_id WHERE h.id=?' . conv_scope('cv'));
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }
}
