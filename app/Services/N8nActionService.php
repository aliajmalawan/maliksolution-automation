<?php
namespace App\Services;

use App\Models\Channel;
use App\Models\Template;

/**
 * Owner/admin actions that n8n may run on the inbox:  POST /api/n8n/action  {"action": "...", "params": {...}}
 * Called by the n8n Owner Assistant (the owner asks on WhatsApp, the AI turns it into an action).
 * Every action returns [httpCode, jsonBody]. Add new actions to ACTIONS and to run(); "list_actions" tells the AI what exists.
 */
class N8nActionService
{
    public const ACTIONS = [
        'list_actions'    => 'List the actions this endpoint supports and their parameters.',
        'list_channels'   => 'List the WhatsApp numbers (channels) in the inbox: id, name, phone, WABA, default.',
        'create_template' => 'Submit a new message template to Meta for review and add it to the inbox Templates page. '
            . 'params: name (lowercase_with_underscores), language (en_US|en_GB|en|ur|ar|hi), category (MARKETING|UTILITY), body (max 1024 chars, '
            . 'variables {{1}},{{2}}… in order, not at the start/end, not next to each other), examples (array: one sample value per variable), '
            . 'header (optional text, max 60, no variables), footer (optional, max 60), buttons (optional array of {type: QUICK_REPLY|URL|PHONE_NUMBER, '
            . 'text (max 25), value (https URL or phone with country code; empty for QUICK_REPLY)}), channel_id (optional; default number when omitted).',
        'template_status' => 'Fetch templates from Meta (sync) and return their approval status. params: name (optional filter), channel_id (optional).',
        'escalate'        => 'Hand a WhatsApp conversation to a human agent: the AI stops replying in it, the chat is flagged for follow-up in the inbox and the escalation '
            . 'appears on the AI Employees dashboard. params: conversation_id (required), reason (optional, max 200 chars, shown to the agent), '
            . 'reason_code (optional: no_answer|customer_asked|complaint|technical|billing|sensitive|low_confidence|other), summary (optional, max 700 chars: what the customer needs and what was already tried). '
            . 'priority (optional: urgent|normal, default normal; urgent_flag true also means urgent). The handover is recorded, the chat is assigned to the preferred agent (if one is chosen and online) or queued, and the response says which (handover.assignment). '
            . 'The response says human_notified:false: only an Inbox notification is recorded, nobody is told outside the Inbox; never tell the customer that a person has been informed.',
        'csr_knowledge'   => 'CSR Agent: search the APPROVED company knowledge. params: query (required: the customer\'s question, any language, max 300 chars), limit (optional 1-5). '
            . 'Returns found true/false and the entries. Answer only from the entries; when found is false say you do not have the information and escalate.',
        'csr_context'     => 'CSR Agent: the recent turns of one conversation, whether the AI may reply right now (pause / human takeover), the last AI replies (do not repeat them) '
            . 'and what was already handled. params: conversation_id (required), limit (optional 1-30, default 12).',
        'csr_record'      => 'CSR Agent: record how an answer was classified. params: conversation_id, reply_id (required, same id twice = stored once), intent, category '
            . '(general|complaint|technical|billing|other), language (en|ur|roman_ur|mixed|unknown), outcome (answered|asked_followup|escalated|no_knowledge), confidence (0-100), '
            . 'knowledge_ids (array), topic (short label, no personal data), note (optional).',
    ];

    /** @return array{0:int,1:array} */
    public static function run(string $action, array $params): array
    {
        try {
            return match ($action) {
                'list_actions'    => [200, ['ok' => true, 'actions' => self::ACTIONS]],
                'list_channels'   => [200, ['ok' => true, 'channels' => self::channels()]],
                'create_template' => self::createTemplate($params),
                'template_status' => self::templateStatus($params),
                'escalate'        => self::escalate($params),
                'csr_knowledge'   => self::csrKnowledge($params),
                'csr_context'     => self::csrContext($params),
                'csr_record'      => self::csrRecord($params),
                default           => [422, ['ok' => false, 'error' => "Unknown action: $action", 'actions' => array_keys(self::ACTIONS)]],
            };
        } catch (\InvalidArgumentException $e) {
            return [422, ['ok' => false, 'error' => $e->getMessage()]];
        } catch (\Throwable $e) {
            log_error('n8n action ' . $action . ' failed: ' . $e->getMessage());
            return [502, ['ok' => false, 'error' => $e->getMessage()]];
        }
    }

    private static function csrKnowledge(array $p): array
    {
        $q = trim((string)($p['query'] ?? ''));
        if ($q === '') throw new \InvalidArgumentException('query is required');
        if (!CsrAgentService::ready()) return [503, ['ok' => false, 'error' => 'The CSR knowledge base is not installed (migration 030). Do not guess: tell the customer you will pass it to a colleague and call escalate.']];
        return [200, ['ok' => true] + CsrAgentService::search($q, (int)($p['limit'] ?? 3))];
    }

    private static function csrContext(array $p): array
    {
        $conv = (int)($p['conversation_id'] ?? 0);
        if ($conv < 1) throw new \InvalidArgumentException('conversation_id is required');
        $c = CsrAgentService::context($conv, (int)($p['limit'] ?? 12));
        return $c === null ? [404, ['ok' => false, 'error' => 'Conversation not found']] : [200, ['ok' => true] + $c];
    }

    private static function csrRecord(array $p): array
    {
        return [200, ['ok' => true] + CsrAgentService::record($p)];
    }

    /** The AI hands a conversation to a human (also recorded as an "escalated" event on the CSR agent by N8nService::pauseAi). */
    private static function escalate(array $p): array
    {
        $conv = (int)($p['conversation_id'] ?? 0);
        $reason = trim(mb_substr(preg_replace('/\s+/', ' ', (string)($p['reason'] ?? '')), 0, 200));
        if ($conv < 1) throw new \InvalidArgumentException('conversation_id is required');
        $st = db()->prepare('SELECT id FROM conversations WHERE id=?'); $st->execute([$conv]);
        if (!$st->fetchColumn()) return [404, ['ok' => false, 'error' => 'Conversation not found']];
        $priority = (($p['priority'] ?? '') === 'urgent' || !empty($p['urgent_flag'])) ? 'urgent' : 'normal';
        $paused = N8nService::pauseAi($conv, 'ai_escalated', $reason ?: null);   // atomic: UPDATE ... WHERE ai_paused=0, only one caller wins
        if ($paused) {
            db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)')->execute([$conv, 'AI assistant escalated this conversation to a human' . ($reason ? ': ' . $reason : '.')]);
            db()->prepare("UPDATE conversations SET follow_up_at=COALESCE(follow_up_at, NOW()), follow_up_reason=COALESCE(follow_up_reason, ?) WHERE id=?")->execute([mb_substr('AI escalated' . ($reason ? ': ' . $reason : ''), 0, 160), $conv]);
            RealtimePublisher::publish('inbox', ['conversation_id' => $conv, 'event' => 'conversation.escalated']);
        }
        $handover = null; $raised = false;
        // A concurrent escalation may have won the pause but not yet written the handover record: record() is idempotent (one open record per
        // conversation, priority only ever raised), so whichever path runs it, the final priority is the highest requested.
        $byEscalation = $paused;
        if (!$paused) { $r = db()->prepare('SELECT ai_paused, ai_paused_reason FROM conversations WHERE id=?'); $r->execute([$conv]); $r = $r->fetch(); $byEscalation = $r && (int)$r['ai_paused'] === 1 && $r['ai_paused_reason'] === 'ai_escalated'; }
        if ($byEscalation && HandoverService::ready()) {   // the record of who/why/when and the assignment or queue; the pause above already happened and is not affected by a failure here
            try {
                $h = HandoverService::record($conv, (string)($p['reason_code'] ?? 'other'), $reason ?: null, isset($p['summary']) ? (string)$p['summary'] : null, 'ai', $priority);
                $raised = !empty($h['raised']);
                if ($paused || $h['created']) $handover = ['id' => $h['event_id'], 'assignment' => $h['assignment'], 'agent_assigned' => $h['agent_id'] !== null, 'priority' => $h['priority'], 'sla_due_at' => $h['sla_due_at']];
            } catch (\Throwable $e) { log_error('handover record failed (conv ' . $conv . '): ' . $e->getMessage()); }
        }
        if (!$paused && !$byEscalation && $priority === 'urgent' && HandoverService::ready()) { try { $raised = HandoverService::raisePriority($conv, 'urgent'); } catch (\Throwable $e) { log_error('handover priority raise failed: ' . $e->getMessage()); } }
        // human_notified is always false: phase 1 records an Inbox notification only. Callers must not claim a person was told.
        return [200, ['ok' => true, 'conversation_id' => $conv, 'escalated' => $paused, 'already_with_human' => !$paused, 'handover' => $handover, 'priority_raised' => $raised,
            'inbox_notification' => $handover ? 'recorded' : 'none', 'human_notified' => false]];
    }

    private static function channels(): array
    {
        return array_map(fn($c) => [
            'id' => (int)$c['id'], 'name' => $c['name'], 'phone' => $c['display_phone'], 'waba_id' => $c['waba_id'],
            'active' => $c['status'] === 'active', 'default' => (bool)$c['is_default'],
        ], Channel::all());
    }

    /** The channel named in params (channel_id or phone_number_id), else the default active channel, else the first active one. */
    private static function channel(array $p): array
    {
        $ch = null;
        if (!empty($p['channel_id'])) $ch = Channel::find((int)$p['channel_id']);
        elseif (!empty($p['phone_number_id'])) $ch = Channel::findByPhoneNumberId((string)$p['phone_number_id']);
        else {
            $active = array_values(array_filter(Channel::all(), fn($c) => $c['status'] === 'active'));
            usort($active, fn($a, $b) => (int)$b['is_default'] <=> (int)$a['is_default']);
            if ($active) $ch = Channel::find((int)$active[0]['id']);
        }
        if (!$ch) throw new \InvalidArgumentException('WhatsApp number not found. Use list_channels to see the available numbers.');
        if (($ch['status'] ?? '') !== 'active') throw new \InvalidArgumentException('The WhatsApp number “' . $ch['name'] . '” is not active.');
        if (empty($ch['waba_id'])) throw new \InvalidArgumentException('The number “' . $ch['name'] . '” has no WhatsApp Business Account ID. Add it on the Channels page first.');
        return $ch;
    }

    private static function createTemplate(array $p): array
    {
        $ch = self::channel($p);
        $wait = 0;
        if (!rate_limit('tpl-create:n8n', 10, 3600, $wait)) return [429, ['ok' => false, 'error' => "Too many template submissions. Try again in $wait seconds."]];

        // map the JSON shape onto the same input the Templates page form uses, so the exact same validation applies
        $form = [
            'name' => strtolower(trim((string)($p['name'] ?? ''))), 'language' => (string)($p['language'] ?? ''), 'category' => (string)($p['category'] ?? ''),
            'header' => (string)($p['header'] ?? ''), 'body' => (string)($p['body'] ?? ''), 'footer' => (string)($p['footer'] ?? ''),
            'examples' => array_values(array_map('strval', (array)($p['examples'] ?? []))),
            'btn_type' => [], 'btn_text' => [], 'btn_value' => [],
        ];
        foreach (array_values((array)($p['buttons'] ?? [])) as $b) {
            if (!is_array($b)) continue;
            $form['btn_type'][] = strtoupper((string)($b['type'] ?? 'QUICK_REPLY'));
            $form['btn_text'][] = (string)($b['text'] ?? '');
            $form['btn_value'][] = (string)($b['value'] ?? $b['url'] ?? $b['phone_number'] ?? '');
        }
        $built = Template::buildCreatePayload($form); // throws InvalidArgumentException with a readable message

        $exists = db()->prepare("SELECT status FROM message_templates WHERE channel_id=? AND template_name=? AND language=? AND status NOT IN ('DELETED','REJECTED')");
        $exists->execute([(int)$ch['id'], $built['payload']['name'], $built['payload']['language']]);
        if ($st = $exists->fetchColumn()) {
            return [409, ['ok' => false, 'error' => 'A template with this name and language already exists for this number (status: ' . $st . '). Choose another name.']];
        }
        try {
            $res = Channel::service($ch)->createMessageTemplate($built['payload']);
        } catch (\Throwable $e) {
            ApiLogService::record('in', 'POST', 'api/n8n/action create_template', 502, null, $e->getMessage());
            return [502, ['ok' => false, 'error' => 'WhatsApp did not accept the template: ' . $e->getMessage()]];
        }
        Template::saveSubmitted((int)$ch['id'], $built, $res['status'], $res['category']);
        AuditService::log('template.create', 'channel', (int)$ch['id'], $built['payload']['name'] . ' (' . $built['payload']['language'] . ') → ' . $res['status'] . ' [via n8n]');
        return [200, ['ok' => true, 'template' => [
            'name' => $built['payload']['name'], 'language' => $built['payload']['language'], 'category' => $res['category'] ?: $built['payload']['category'],
            'status' => $res['status'], 'meta_id' => $res['id'], 'channel' => $ch['name'], 'body' => $built['body'], 'variables' => $built['param_count'],
        ], 'note' => 'Submitted to Meta for review. Approval usually takes minutes to a day; ask for template_status later.']];
    }

    private static function templateStatus(array $p): array
    {
        $ch = self::channel($p);
        Template::sync((int)$ch['id']);
        $name = strtolower(trim((string)($p['name'] ?? '')));
        $sql = "SELECT template_name AS name, language, category, status, updated_at FROM message_templates WHERE channel_id=? AND is_hidden=0 AND status<>'DELETED'";
        $args = [(int)$ch['id']];
        if ($name !== '') { $sql .= ' AND template_name LIKE ?'; $args[] = '%' . addcslashes($name, '%_\\') . '%'; }
        $st = db()->prepare($sql . ' ORDER BY updated_at DESC LIMIT 30');
        $st->execute($args);
        return [200, ['ok' => true, 'channel' => $ch['name'], 'templates' => $st->fetchAll()]];
    }
}
