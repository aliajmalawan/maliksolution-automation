<?php
namespace App\Services;

use App\Models\{Channel, Setting};

/**
 * Runs after an inbound message is stored. Automation replies are real WhatsApp messages
 * (flagged is_auto) and are only sent while the 24h window is open, which an inbound message guarantees.
 * Automation never triggers on its own output, so loops are impossible.
 */
class AutomationService
{
    /**
     * @param array $before conversation row as it was BEFORE this message: last_inbound_at, agent_id, last_auto_away_at
     */
    public static function onInbound(array $channel, int $convId, string $waId, array $before, string $type, ?string $body): void
    {
        $mode = N8nService::channelMode((int)$channel['id']);
        // 'off' = no automation, 'ai' = n8n answers instead of the rules, 'rules' = legacy rules, 'rules_ai' = rules first, the CSR Agent for what no rule answers
        if (!in_array($mode, ['rules', 'rules_ai'], true)) return;
        $both = $mode === 'rules_ai';
        $master = Setting::get('automation_enabled') === '1';
        if (!$both && !$master) return;
        $routeToCsr = false; $msgId = 0;
        try {
            // Guards (read-only): a human takeover / AI pause keeps BOTH assistants silent; a paused Rules agent sends nothing.
            $msgId = self::lastInboundId($convId);
            $pz = db()->prepare('SELECT ai_paused FROM conversations WHERE id=?'); $pz->execute([$convId]);
            if ((int)$pz->fetchColumn() === 1) { RulesAssistantService::claim($convId, $msgId, (int)$channel['id'], 'guard', null, null, 'skipped_takeover', 'AI paused / human takeover'); return; }
            $rulesOn = $master && RulesAssistantService::agentEnabled();
            if (!$rulesOn) {
                if (!$both) { RulesAssistantService::claim($convId, $msgId, (int)$channel['id'], 'guard', null, null, 'skipped_agent_off', 'Rules Assistant is paused'); return; }
                RulesAssistantService::claim($convId, $msgId, (int)$channel['id'], 'guard', null, null, 'skipped_agent_off', 'Rules Assistant is off: the CSR Agent gets the message');
                $routeToCsr = true;
            } else {
                $routeToCsr = $both;
                $first = empty($before['last_inbound_at']);

                if (Setting::get('auto_assign_enabled') === '1' && empty($before['agent_id'])) {
                    self::autoAssign((int)$channel['id'], $convId);
                }

                $outside = !self::withinBusinessHours();
                $awayDue = $outside && Setting::get('auto_away_enabled') === '1'
                    && (empty($before['last_auto_away_at']) || time() - strtotime($before['last_auto_away_at']) > 12 * 3600);

                // Response owner per message: the claim is written BEFORE anything is sent (rules_log is unique per message and key), so a
                // retry, a duplicate webhook or a crash after the send can never produce a second answer. A claim left 'pending' by a crash
                // means "possibly sent": nothing else answers that message either (see RulesAssistantService::routeToCsr).
                if ($awayDue) {
                    if (self::claimBuiltin($convId, $msgId, (int)$channel['id'], 'away')) {
                        $mid = self::reply($channel, $convId, $waId, Setting::get('auto_away_text'));
                        if ($mid) db()->prepare('UPDATE conversations SET last_auto_away_at=NOW() WHERE id=?')->execute([$convId]);
                        self::finishBuiltin($convId, $msgId, 'away', $mid);
                    }
                } elseif ($first && !$outside && Setting::get('auto_welcome_enabled') === '1') {
                    if (self::claimBuiltin($convId, $msgId, (int)$channel['id'], 'welcome')) {
                        $mid = self::reply($channel, $convId, $waId, Setting::get('auto_welcome_text'));
                        self::finishBuiltin($convId, $msgId, 'welcome', $mid);
                    }
                }

                // Rules Assistant: only a message that matches an enabled rule is answered; anything else is logged as no_match and stays for a human
                // (or, in rules_ai mode, goes to the CSR Agent below).
                if ($type === 'text' && trim((string)$body) !== '') {
                    try {
                        RulesAssistantService::handle($channel, $convId, $msgId, (string)$body, $first, fn(string $t) => self::reply($channel, $convId, $waId, $t));
                    } catch (\PDOException $e) { // migration 031 not applied yet: legacy single-rule matching
                        if ($rule = self::matchRule((int)$channel['id'], (string)$body)) self::reply($channel, $convId, $waId, $rule['reply']);
                    }
                }
            }
        } catch (\Throwable $e) {
            log_error("automation failed (conv $convId): " . $e->getMessage());
        }
        // rules_ai: reached even when the rules engine failed. routeToCsr() itself refuses when a rule or built-in message already answered.
        if ($routeToCsr && $type === 'text' && trim((string)$body) !== '') {
            try { RulesAssistantService::routeToCsr((int)$channel['id'], $convId, $msgId); }
            catch (\Throwable $e) { log_error("rules_ai routing failed (conv $convId): " . $e->getMessage()); }
        }
    }

    /**
     * Time-based automation, run by cron/process_webhooks.php: flags open chats where the customer has been waiting for a human
     * reply longer than "auto_followup_hours". Idempotent (only chats not already flagged) and safe to run every minute.
     * @return int conversations newly flagged
     */
    public static function runScheduled(): int
    {
        $hours = (int)Setting::get('auto_followup_hours');
        if (Setting::get('automation_enabled') !== '1' || $hours < 1) return 0;
        $st = db()->prepare(
            "SELECT cv.id FROM conversations cv
             WHERE cv.status<>'closed' AND cv.follow_up_at IS NULL AND cv.last_inbound_at IS NOT NULL AND cv.last_inbound_at < NOW() - INTERVAL ? HOUR
               AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id=cv.id AND m.direction='out' AND m.is_auto=0 AND m.created_at >= cv.last_inbound_at)
             LIMIT 500");
        $st->execute([$hours]);
        $n = 0;
        $up = db()->prepare('UPDATE conversations SET follow_up_at=NOW(), follow_up_reason=? WHERE id=? AND follow_up_at IS NULL');
        $note = db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)');
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $reason = "Customer waiting over $hours hour(s) without a reply";
            $up->execute([$reason, $id]);
            if ($up->rowCount()) { $note->execute([$id, "Automatically marked for follow-up: $reason"]); $n++; }
        }
        return $n;
    }

    public static function withinBusinessHours(?int $ts = null): bool
    {
        return RulesAssistantService::isOpen($ts ?? time()); // business-hours timezone from Settings, overnight shifts supported
    }

    private static function lastInboundId(int $convId): int
    {
        $st = db()->prepare("SELECT id FROM messages WHERE conversation_id=? AND direction='in' ORDER BY id DESC LIMIT 1");
        $st->execute([$convId]);
        return (int)$st->fetchColumn();
    }

    /** Take ownership of this message for a built-in reply. False = somebody else already owns it (do not send). No log table / no message id: legacy behaviour (send). */
    private static function claimBuiltin(int $convId, int $msgId, int $channelId, string $name): bool
    {
        if ($msgId < 1) return true;
        try { return RulesAssistantService::claim($convId, $msgId, $channelId, 'builtin:' . $name, null, null, 'pending'); }
        catch (\Throwable) { return true; }
    }

    private static function finishBuiltin(int $convId, int $msgId, string $name, ?int $mid): void
    {
        try { if ($msgId) RulesAssistantService::finish($convId, $msgId, 'builtin:' . $name, $mid ? 'replied' : 'failed', $mid); } catch (\Throwable) { /* log table missing: not fatal */ }
    }

    private static function logBuiltin(int $convId, int $msgId, int $channelId, string $name, ?int $mid): void
    {
        try { if ($msgId) RulesAssistantService::logBuiltin($convId, $msgId, $channelId, $name, $mid ? 'replied' : 'failed', $mid); } catch (\Throwable $e) { /* log table missing: not fatal */ }
    }

    private static function matchRule(int $channelId, string $text): ?array
    {
        $st = db()->prepare('SELECT * FROM automation_rules WHERE active=1 AND (channel_id IS NULL OR channel_id=?) ORDER BY channel_id IS NULL, id');
        $st->execute([$channelId]);
        $t = mb_strtolower(trim($text));
        foreach ($st->fetchAll() as $r) {
            $k = mb_strtolower(trim($r['keyword']));
            $hit = match ($r['match_type']) {
                'exact' => $t === $k,
                'starts_with' => str_starts_with($t, $k),
                default => str_contains($t, $k),
            };
            if ($hit) return $r;
        }
        return null;
    }

    /** Give the chat to the online agent (with access to this number) who has the fewest open chats. */
    private static function autoAssign(int $channelId, int $convId): void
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
        if ($uid = $st->fetchColumn()) {
            ConversationService::assign($convId, (int)$uid, null, true); // assigned_by NULL = the system
        }
    }

    private static function reply(array $channel, int $convId, string $waId, string $text): ?int
    {
        $text = trim($text);
        if ($text === '') return null;
        $pdo = db();
        $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,is_auto,sender_type)
                       SELECT id,channel_id,contact_id,"out","text",?,"pending",1,"automation" FROM conversations WHERE id=?')
            ->execute([$text, $convId]);
        $mid = (int)$pdo->lastInsertId();
        try {
            $li = $pdo->prepare('SELECT last_inbound_at FROM conversations WHERE id=?'); $li->execute([$convId]);
            $wamid = Channel::service($channel)->sendTextMessage($waId, $text, $li->fetchColumn() ?: null);
            ConversationService::markSent($mid, $wamid);
            $pdo->prepare('UPDATE conversations SET last_message_at=NOW(), last_message_preview=? WHERE id=?')
                ->execute([ConversationService::preview('text', $text), $convId]);
            AiAgentService::recordFromSource('rules', 'auto:' . $mid, ['title' => 'Automatic reply to +' . $waId, 'kind' => 'auto_reply', 'status' => 'completed', 'conversation_id' => $convId, 'output' => $text, 'duration_ms' => 0, 'refs' => [['inbox_message', $mid], ['whatsapp_message', $wamid]]]);
            return $mid;
        } catch (\Throwable $e) {
            ConversationService::markFailed($mid, $e->getMessage());
            log_error("auto-reply failed (conv $convId): " . $e->getMessage());
            AiAgentService::recordFromSource('rules', 'auto:' . $mid, ['title' => 'Automatic reply to +' . $waId, 'kind' => 'auto_reply', 'status' => 'failed', 'conversation_id' => $convId, 'output' => $text, 'error' => $e->getMessage(), 'refs' => [['inbox_message', $mid]]]);
            return null;
        }
    }
}
