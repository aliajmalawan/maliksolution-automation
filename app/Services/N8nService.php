<?php
namespace App\Services;

use App\Models\Channel;

/**
 * PHP Inbox <-> n8n integration.
 *
 *   OUT  eligible customer messages (and agent messages) -> signed event -> n8n, through a database outbox with retries
 *   IN   POST /api/n8n/reply (see processReply) -> sends the AI answer through the normal WhatsApp sender
 *
 * Everything here is inert until BOTH N8N_WEBHOOK_URL and N8N_WEBHOOK_SECRET are set in the server environment and a
 * channel's automation_mode is 'ai'. With neither, the inbox behaves exactly as before the integration.
 *
 * Event contract (version 1) lives in envelope() / messageBody() below; it is the only place to change if the agreed
 * field names differ. X-Awan-Signature carries the shared Header Auth credential in both directions.
 */
class N8nService
{
    public const CONTRACT_VERSION = 1;
    public const MODES = ['off', 'ai', 'rules', 'rules_ai'];
    /** Modes in which the AI (n8n) may answer. rules_ai = the Rules Assistant first; only a message that matches no rule is queued for the AI, see enqueueAfterNoMatch(). */
    public const AI_MODES = ['ai', 'rules_ai'];
    public const MAX_ATTEMPTS = 8;
    private const BACKOFF = [30, 120, 600, 1800, 7200, 14400, 28800]; // seconds before attempt 2..8
    private const STALE_LOCK_MINUTES = 5;

    // ------------------------------------------------------------------ configuration
    /** Path of the Master workflow's production webhook (https://<n8n>/webhook/awan-inbox-csr-events). */
    public const MASTER_PATH = 'awan-inbox-csr-events';

    /** A value saved from Integrations → n8n ('' when none, or when the database is not reachable). */
    private static function stored(string $key): string
    {
        try { return trim(\App\Models\Setting::get($key)); } catch (\Throwable) { return ''; }
    }

    /** Saved secret first, else .env. A saved secret that cannot be decrypted (APP_KEY changed) gives '' — never a silent fallback. */
    public static function secret(): string
    {
        $enc = self::stored('n8n_secret_enc');
        if ($enc === '') return (string)env('N8N_WEBHOOK_SECRET', '');
        try { return (string)EncryptionService::decrypt($enc); } catch (\Throwable) { return ''; }
    }

    /** Command Center webhook: saved value first, else .env. */
    public static function aiTasksUrl(): string { return self::stored('n8n_ai_tasks_url') ?: trim((string)env('N8N_AI_TASKS_WEBHOOK_URL', '')); }

    /** n8n management API (optional): saved values first, else .env. An unreadable saved key gives ''. */
    public static function apiUrl(): string { return self::stored('n8n_api_url') ?: trim((string)env('N8N_API_URL', '')); }

    public static function apiKey(): string
    {
        $enc = self::stored('n8n_api_key_enc');
        if ($enc === '') return trim((string)env('N8N_API_KEY', ''));
        try { return (string)EncryptionService::decrypt($enc); } catch (\Throwable) { return ''; }
    }

    /** One row per n8n setting for the settings card. Secret values are never included. */
    public static function settingRows(): array
    {
        $row = fn(string $env, string $saved, string $current, bool $secret, string $help) => ['env' => $env, 'secret' => $secret, 'help' => $help,
            'set' => $current !== '', 'value' => $secret ? '' : $current, 'source' => self::stored($saved) !== '' ? 'saved' : ($current !== '' ? 'env' : 'none')];
        return [
            'webhook_url' => $row('N8N_WEBHOOK_URL', 'n8n_base_url', self::rawUrl(), false, 'Customer messages are sent here (Production URL of the Master workflow webhook).'),
            'secret'      => $row('N8N_WEBHOOK_SECRET', 'n8n_secret_enc', self::secret(), true, 'Header Auth value (header X-Awan-Signature). n8n must have exactly the same value.'),
            'ai_tasks_url'=> $row('N8N_AI_TASKS_WEBHOOK_URL', 'n8n_ai_tasks_url', self::aiTasksUrl(), false, 'Command Center tasks are sent here. Must be a different workflow from the message webhook.'),
            'api_url'     => $row('N8N_API_URL', 'n8n_api_url', self::apiUrl(), false, 'Optional. Your n8n base address for the management API.'),
            'api_key'     => $row('N8N_API_KEY', 'n8n_api_key_enc', self::apiKey(), true, 'Optional. n8n → Settings → n8n API.'),
        ];
    }

    /** Where the values in use come from: 'saved' (web page) or 'env'. */
    public static function sources(): array
    {
        return ['url' => self::stored('n8n_base_url') !== '' ? 'saved' : 'env', 'secret' => self::stored('n8n_secret_enc') !== '' ? 'saved' : 'env'];
    }

    /** The configured webhook URL before validation: saved n8n URL + /webhook/ + saved path, else .env. */
    private static function rawUrl(): string
    {
        $base = self::stored('n8n_base_url');
        if ($base === '') return trim((string)env('N8N_WEBHOOK_URL', ''));
        return rtrim($base, '/') . '/webhook/' . (self::stored('n8n_webhook_path') ?: self::MASTER_PATH);
    }

    /** Validated target URL, or '' when not configured / not acceptable (https only; http is allowed solely when APP_ENV=testing). */
    public static function url(): string
    {
        $u = self::rawUrl();
        if ($u === '') return '';
        $p = parse_url($u);
        if (!$p || empty($p['host']) || !in_array($p['scheme'] ?? '', ['https', 'http'], true)) return '';
        if (($p['scheme'] === 'http') && env('APP_ENV') !== 'testing') return '';
        if (isset($p['user']) || isset($p['pass'])) return '';
        return $u;
    }

    /** Secret-free summary of the inbox → n8n WEBHOOK configuration (a config check only: nothing is sent, so no n8n execution is used). */
    public static function webhookSummary(): array
    {
        $url = self::url();
        $p = $url !== '' ? (parse_url($url) ?: []) : [];
        $path = (string)($p['path'] ?? '');
        $secret = self::secret();
        return [
            'url_ok' => $url !== '',
            'host' => (string)($p['host'] ?? ''),
            'path' => basename($path),                                   // only the last segment, e.g. awan-inbox-csr-events
            'production' => $url !== '' && str_contains($path, '/webhook/') && !str_contains($path, '/webhook-test/'),
            'path_ok' => $url !== '' && $path === '/webhook/' . self::MASTER_PATH,
            'secret_ok' => strlen($secret) >= 16 && !str_contains($secret, "\r") && !str_contains($secret, "\n"),
            'expected_path' => self::MASTER_PATH,
        ];
    }

    public static function configured(): bool
    {
        $secret = self::secret();
        return self::url() !== '' && strlen($secret) >= 16 && !str_contains($secret, "\r") && !str_contains($secret, "\n");
    }

    // ------------------------------------------------------------------ identity helpers
    /** WhatsApp ids are digits only (E.164 without "+"). One function, used for the memory key and for matching. */
    public static function normalizePhone(string $phone): string { return preg_replace('/\D+/', '', $phone) ?? ''; }

    /** Shared customer memory key, exactly cust-v2-<phone>. */
    public static function memoryKey(string $phone): string { return 'cust-v2-' . self::normalizePhone($phone); }

    private static function uuidFrom(string $seed): string
    {
        $h = substr(hash('sha256', $seed), 0, 32);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    // ------------------------------------------------------------------ Header Auth (both directions)
    public static function verify(?string $signature): bool
    {
        $secret = self::secret();
        return strlen($secret) >= 16 && !str_contains($secret, "\r") && !str_contains($secret, "\n")
            && is_string($signature) && hash_equals($secret, $signature);
    }

    // ------------------------------------------------------------------ channel mode
    public static function channelMode(int $channelId): string
    {
        try {
            $st = db()->prepare('SELECT automation_mode FROM whatsapp_channels WHERE id=?');
            $st->execute([$channelId]);
            $m = (string)$st->fetchColumn();
            return in_array($m, self::MODES, true) ? $m : 'rules';
        } catch (\Throwable) {
            return 'rules'; // migration 012 not applied yet: legacy behaviour
        }
    }

    /** @return array<int,string> channel id => mode (empty before migration 012) */
    public static function channelModes(): array
    {
        try { return db()->query('SELECT id, automation_mode FROM whatsapp_channels')->fetchAll(\PDO::FETCH_KEY_PAIR); }
        catch (\Throwable) { return []; }
    }

    public static function setChannelMode(int $channelId, string $mode): bool
    {
        if (!in_array($mode, self::MODES, true)) return false;
        $st = db()->prepare('UPDATE whatsapp_channels SET automation_mode=? WHERE id=?');
        $st->execute([$mode, $channelId]);
        return $st->rowCount() >= 0;
    }

    // ------------------------------------------------------------------ AI pause / resume (human takeover)
    /** @return bool true when this call paused it (false: already paused, or failed) */
    public static function pauseAi(int $convId, string $reason, ?string $detail = null): bool
    {
        try {
            $u = db()->prepare('UPDATE conversations SET ai_paused=1, ai_paused_reason=?, ai_paused_at=NOW() WHERE id=? AND ai_paused=0');
            $u->execute([mb_substr($reason, 0, 40), $convId]);
            if ($u->rowCount() !== 1) return false;
            if ($reason !== 'opted_out') AiAgentService::escalated($convId, $reason, $detail); // the AI's conversation went to a human (an opt-out is not an escalation)
            return true;
        } catch (\Throwable $e) { log_error('ai pause failed: ' . $e->getMessage()); return false; }
    }

    public static function resumeAi(int $convId): void
    {
        db()->prepare('UPDATE conversations SET ai_paused=0, ai_paused_reason=NULL, ai_paused_at=NULL WHERE id=?')->execute([$convId]);
    }

    // ------------------------------------------------------------------ OUT: events
    /** Event envelope (contract v1). */
    private static function envelope(string $eventId, string $type, string $occurredAt, array $body): array
    {
        return ['contract_version' => self::CONTRACT_VERSION, 'event_id' => $eventId, 'event_type' => $type, 'occurred_at' => $occurredAt] + $body;
    }

    /** Fields shared by every message event. */
    private static function messageBody(array $r): array
    {
        $body = [
            'conversation_id' => (int)$r['conversation_id'],
            'contact_id' => (int)$r['contact_id'],
            'channel_id' => (int)$r['channel_id'],
            'phone' => self::normalizePhone((string)$r['wa_id']),
            'memory_key' => self::memoryKey((string)$r['wa_id']),
            'contact_name' => $r['contact_name'] ?? null,
            'message' => [
                'id' => (int)$r['id'],
                'wamid' => $r['wamid'],
                'type' => $r['message_type'],
                'text' => (string)$r['message_body'],
                'timestamp' => date('c', strtotime((string)$r['timestamp'])),
            ],
        ];
        // imported lead? tell the AI which agent profile / product knowledge / language applies (additive field; absent for ordinary contacts)
        try { if ($lead = LeadAutomationService::contextFor((int)$r['contact_id'])) $body['lead'] = $lead; } catch (\Throwable $e) { log_error('lead context failed: ' . $e->getMessage()); }
        return $body;
    }

    private const MSG_SQL = 'SELECT m.id, m.conversation_id, m.contact_id, m.channel_id, m.wamid, m.direction, m.message_type, m.message_body, m.timestamp, m.sender_type, m.sent_by_user_id,
                                   cv.ai_paused, cv.assigned_agent_id, ch.automation_mode, ch.is_active, ct.wa_id, ct.name AS contact_name
                            FROM messages m JOIN conversations cv ON cv.id=m.conversation_id JOIN whatsapp_channels ch ON ch.id=m.channel_id JOIN contacts ct ON ct.id=m.contact_id WHERE m.id=?';

    /**
     * Is this conversation allowed to receive an AI answer right now? (single definition, used when queuing, delivering and replying)
     * Being ASSIGNED to an agent is routing, not takeover: it never blocks the AI. The AI stays out only while the channel is not in AI
     * mode, the channel is inactive, or the conversation is explicitly paused (agent took over / replied by hand, see pauseAi()).
     */
    public static function aiAllowed(array $row): ?string
    {
        if (!in_array($row['automation_mode'] ?? 'rules', self::AI_MODES, true)) return 'automation_mode_not_ai';
        if (!self::aiSwitchOn()) return 'ai_switched_off';            // Automation Settings → AI auto-reply master switch
        if ((int)($row['is_active'] ?? 1) !== 1) return 'channel_inactive';
        if ((int)($row['ai_paused'] ?? 0) === 1) return 'paused';
        return null;
    }

    /** The global AI auto-reply switch (Automation Settings). Anything other than an explicit '0' counts as on. */
    public static function aiSwitchOn(): bool { return \App\Models\Setting::get('ai_auto_reply_enabled', '1') !== '0'; }

    /** AI state of one conversation for the inbox header (null unless the channel runs in AI mode and n8n is configured). */
    public static function aiState(int $convId): ?array
    {
        if (!self::configured()) return null;
        try {
            $st = db()->prepare('SELECT cv.ai_paused, cv.ai_paused_reason, ch.automation_mode FROM conversations cv JOIN whatsapp_channels ch ON ch.id=cv.channel_id WHERE cv.id=?');
            $st->execute([$convId]);
            $r = $st->fetch();
        } catch (\Throwable $e) { return null; } // migration 012 not applied yet
        if (!$r || !in_array($r['automation_mode'], self::AI_MODES, true)) return null;
        return ['paused' => (int)$r['ai_paused'] === 1, 'reason' => $r['ai_paused_reason'], 'disabled' => !self::aiSwitchOn()];
    }

    /** Called inside the inbound-message transaction: queue message.received for an eligible customer text message. */
    public static function enqueueInbound(int $messageId): void
    {
        if (!self::configured()) return;
        $st = db()->prepare(self::MSG_SQL); $st->execute([$messageId]);
        $r = $st->fetch();
        if (!$r || $r['direction'] !== 'in' || $r['message_type'] !== 'text' || trim((string)$r['message_body']) === '' || empty($r['wamid'])) return;
        if (($r['automation_mode'] ?? '') === 'rules_ai') return; // rules first: AutomationService forwards the message through enqueueAfterNoMatch() only when no rule answered
        if (self::aiAllowed($r) !== null) return;
        self::queueInbound($r, $messageId);
    }

    /**
     * rules_ai mode only: the Rules Assistant found no rule for this message, so queue it for the CSR Agent.
     * Same event id as enqueueInbound() (derived from the WhatsApp message id): a re-processed webhook can never queue a second event.
     * @return ?string null = queued; otherwise the reason it was NOT queued (never throws)
     */
    public static function enqueueAfterNoMatch(int $messageId): ?string
    {
        try {
            if (!self::configured()) return 'n8n_not_configured';
            $st = db()->prepare(self::MSG_SQL); $st->execute([$messageId]);
            $r = $st->fetch();
            if (!$r || $r['direction'] !== 'in' || $r['message_type'] !== 'text' || trim((string)$r['message_body']) === '' || empty($r['wamid'])) return 'not_an_eligible_message';
            if (($r['automation_mode'] ?? '') !== 'rules_ai') return 'automation_mode_not_rules_ai';
            if (($why = self::aiAllowed($r)) !== null) return $why;
            self::queueInbound($r, $messageId);
            return null;
        } catch (\Throwable $e) {
            log_error('n8n enqueue (after no rule match) failed: ' . $e->getMessage());
            return 'enqueue_failed';
        }
    }

    private static function queueInbound(array $r, int $messageId): void
    {
        $eventId = self::uuidFrom('message.received|' . $r['wamid']); // deterministic: a re-processed webhook can never queue a second event
        self::enqueue($eventId, 'message.received', (int)$r['conversation_id'], $messageId, self::envelope($eventId, 'message.received', date('c', strtotime((string)$r['timestamp'])), self::messageBody($r)));
        $who = $r['contact_name'] ?: '+' . $r['wa_id'];
        AiAgentService::recordFromSource('n8n_reply', 'in:' . $messageId, ['title' => 'Answer ' . $who, 'kind' => 'reply', 'status' => 'queued',
            'conversation_id' => (int)$r['conversation_id'], 'input' => (string)$r['message_body'],
            'refs' => [['n8n_event', $eventId], ['inbox_message', $messageId], ['whatsapp_message', $r['wamid']]],
            'note' => "Received a WhatsApp message from $who: “" . mb_strimwidth(preg_replace('/\s+/', ' ', (string)$r['message_body']), 0, 120, '…') . '” — queued for n8n']);
    }

    /**
     * Queue lead.created for a genuinely NEW external lead, at the moment its first (template) message has opened the conversation.
     * Additive to contract v1 and OFF unless an admin enabled "forward new leads to n8n" — the n8n workflow must know the event first.
     * Deterministic event id: a lead can never be forwarded twice.
     */
    public static function enqueueLead(int $conversationId, int $contactId, ?int $messageId, string $source, string $externalId): void
    {
        try {
            if (!self::configured() || \App\Models\Setting::get('lead_ai_forward_n8n', '0') !== '1') return;
            if (!$messageId) return;
            $st = db()->prepare(self::MSG_SQL); $st->execute([$messageId]);
            $r = $st->fetch();
            if (!$r || !in_array($r['automation_mode'] ?? 'rules', self::AI_MODES, true)) return;   // only channels wired to the AI agent
            $lead = LeadAutomationService::contextFor($contactId);
            if (!$lead) return;
            $eventId = self::uuidFrom('lead.created|' . $source . '|' . $externalId);
            self::enqueue($eventId, 'lead.created', $conversationId, $messageId, self::envelope($eventId, 'lead.created', date('c'), [
                'conversation_id' => $conversationId, 'contact_id' => $contactId, 'channel_id' => (int)$r['channel_id'],
                'phone' => self::normalizePhone((string)$r['wa_id']), 'memory_key' => self::memoryKey((string)$r['wa_id']), 'contact_name' => $r['contact_name'] ?? null, 'lead' => $lead,
            ]));
        } catch (\Throwable $e) {
            log_error('n8n enqueue (lead) failed: ' . $e->getMessage());
        }
    }

    /** Queue message.sent_by_agent. ONLY for messages written by a human agent: the AI reply path never calls this and it refuses anything else. */
    public static function enqueueAgentMessage(int $messageId): void
    {
        if (!self::configured()) return;
        try {
            $st = db()->prepare(self::MSG_SQL); $st->execute([$messageId]);
            $r = $st->fetch();
            if (!$r || $r['direction'] !== 'out' || $r['sender_type'] !== 'agent' || empty($r['sent_by_user_id'])) return;
            if (!in_array($r['automation_mode'] ?? 'rules', self::AI_MODES, true)) return; // only channels wired to n8n
            $u = db()->prepare('SELECT id, name FROM users WHERE id=?'); $u->execute([$r['sent_by_user_id']]);
            $agent = $u->fetch() ?: ['id' => (int)$r['sent_by_user_id'], 'name' => null];
            $eventId = self::uuidFrom('message.sent_by_agent|' . $messageId);
            $body = self::messageBody($r) + ['agent' => ['id' => (int)$agent['id'], 'name' => $agent['name']]];
            self::enqueue($eventId, 'message.sent_by_agent', (int)$r['conversation_id'], $messageId, self::envelope($eventId, 'message.sent_by_agent', date('c', strtotime((string)$r['timestamp'])), $body));
        } catch (\Throwable $e) {
            log_error('n8n enqueue (agent) failed: ' . $e->getMessage());
        }
    }

    private static function enqueue(string $eventId, string $type, int $convId, ?int $messageId, array $payload): void
    {
        db()->prepare('INSERT IGNORE INTO n8n_outbox (event_id,event_type,conversation_id,message_id,payload_json) VALUES (?,?,?,?,?)')
            ->execute([$eventId, $type, $convId, $messageId, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    // ------------------------------------------------------------------ OUT: delivery with retries (same event_id and same body every attempt)
    /** Deliver everything that is due. Safe to call from several processes at once (atomic claim). @return int events delivered */
    public static function dispatchDue(int $max = 20): int
    {
        if (!self::configured()) return 0;
        try {
            $ids = db()->query("SELECT id FROM n8n_outbox
                                WHERE (status='pending' AND next_attempt_at<=NOW()) OR (status='sending' AND locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . " MINUTE)
                                ORDER BY id LIMIT " . (int)$max)->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            log_error('n8n outbox unavailable: ' . $e->getMessage());
            return 0; // migration 012 not applied yet
        }
        $n = 0;
        foreach ($ids as $id) if (self::deliver((int)$id)) $n++;
        return $n;
    }

    private static function deliver(int $id): bool
    {
        $claim = db()->prepare("UPDATE n8n_outbox SET status='sending', locked_at=NOW(), attempts=attempts+1
                                WHERE id=? AND ((status='pending' AND next_attempt_at<=NOW()) OR (status='sending' AND locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . ' MINUTE))');
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) return false;

        $st = db()->prepare('SELECT * FROM n8n_outbox WHERE id=?'); $st->execute([$id]);
        $row = $st->fetch();

        // A customer message that waited in the queue is dropped when a human has taken over (or AI was switched off) in the meantime.
        if ($row['event_type'] === 'message.received' && $row['message_id']) {
            $m = db()->prepare(self::MSG_SQL); $m->execute([$row['message_id']]);
            $r = $m->fetch();
            if (!$r || ($why = self::aiAllowed($r)) !== null) {
                self::finish($id, 'skipped', null, 'Not delivered: ' . ($why ?? 'message no longer exists'));
                AiAgentService::recordFromSource('n8n_reply', 'in:' . $row['message_id'], ['status' => 'cancelled', 'error' => $e2 = 'Not sent to the AI: ' . str_replace('_', ' ', $why ?? 'message no longer exists'),
                    'note' => 'Cancelled before n8n received it — ' . $e2], true);
                return false;
            }
        }

        $ts = (string)time();
        $ch = curl_init(self::url());
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $row['payload_json'], CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => env('APP_ENV') === 'testing' ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Awan-Event-Id: ' . $row['event_id'],
                'X-Awan-Event-Type: ' . $row['event_type'],
                'X-Awan-Timestamp: ' . $ts,
                'X-Awan-Signature: ' . self::secret(),
                'X-Awan-Attempt: ' . (int)$row['attempts'],
            ],
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : null;
        curl_close($ch);

        $isMsg = $row['event_type'] === 'message.received' && $row['message_id'];
        if ($http >= 200 && $http < 300) {
            self::finish($id, 'sent', $http, null);
            if ($isMsg) AiAgentService::recordFromSource('n8n_reply', 'in:' . $row['message_id'], ['status' => 'running',
                'note' => "Started processing: n8n accepted the message (HTTP $http, attempt " . (int)$row['attempts'] . ') — waiting for the AI reply'], true);
            return true;
        }

        $permanent = $http >= 400 && $http < 500 && !in_array($http, [408, 425, 429], true); // n8n rejected it: retrying the same body cannot help
        $msg = $err ? 'Connection error: ' . mb_substr(redact_secrets($err), 0, 300) : "n8n answered HTTP $http";
        if ($permanent || (int)$row['attempts'] >= self::MAX_ATTEMPTS) {
            self::finish($id, 'failed', $http ?: null, $msg);
            if ($isMsg) AiAgentService::recordFromSource('n8n_reply', 'in:' . $row['message_id'], ['status' => 'failed', 'error' => 'Could not reach n8n: ' . $msg,
                'note' => 'Error: could not deliver the message to n8n after ' . (int)$row['attempts'] . ' attempt(s) — ' . $msg], true);
            return false;
        }
        $delay = self::BACKOFF[min((int)$row['attempts'], count(self::BACKOFF)) - 1];
        db()->prepare("UPDATE n8n_outbox SET status='pending', locked_at=NULL, last_http_status=?, last_error=?, next_attempt_at=NOW() + INTERVAL ? SECOND WHERE id=?")
            ->execute([$http ?: null, $msg, $delay, $id]);
        return false;
    }

    private static function finish(int $id, string $status, ?int $http, ?string $error): void
    {
        db()->prepare("UPDATE n8n_outbox SET status=?, locked_at=NULL, last_http_status=?, last_error=?, sent_at=IF(?='sent', NOW(), sent_at) WHERE id=?")
            ->execute([$status, $http, $error, $status, $id]);
    }

    /** @return array{pending:int,failed:int} */
    public static function counts(): array
    {
        try {
            $r = db()->query("SELECT SUM(status IN ('pending','sending')) p, SUM(status='failed') f FROM n8n_outbox")->fetch();
            return ['pending' => (int)$r['p'], 'failed' => (int)$r['f']];
        } catch (\Throwable) { return ['pending' => 0, 'failed' => 0]; }
    }

    // ------------------------------------------------------------------ status for the dashboard / System Settings
    /**
     * Plain-language state of the integration, derived from configuration, channel modes and what really happened
     * (outbox deliveries to n8n, replies received from n8n). It never contacts n8n and never reveals a secret.
     * @return array{verdict:string,state:string,headline:string,issues:string[],rows:array<int,array{0:string,1:string,2:string}>}
     */
    public static function status(): array
    {
        $rows = []; $issues = [];
        $row = function (string $label, string $state, string $detail) use (&$rows) { $rows[] = [$label, $state, $detail]; };
        $inUse = self::rawUrl() !== '' || self::secret() !== '';
        $done = function (string $verdict, string $state, string $headline) use (&$issues, &$rows, &$inUse) {
            return ['verdict' => $verdict, 'state' => $state, 'headline' => $headline, 'issues' => $issues, 'rows' => $rows, 'in_use' => $inUse];
        };

        // 1) database migration
        try {
            $migrated = (bool)db()->query("SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode'")->fetch() && (bool)db()->query("SHOW TABLES LIKE 'n8n_outbox'")->fetch();
        } catch (\Throwable) { $migrated = false; }
        if (!$migrated) {
            $row('Database', 'bad', 'Migration 012_n8n_integration has not been applied');
            $issues[] = 'Run “php database/migrate.php” on the server (take a database backup first).';
            return $done('needs_migration', 'bad', 'Not connected — database migration 012 is missing');
        }
        $row('Database', 'ok', 'Migration 012 applied');

        // 2) configuration (names only, never values)
        $rawUrl = self::rawUrl();
        $secret = self::secret();
        if ($rawUrl === '') { $row('N8N_WEBHOOK_URL', 'bad', 'Not set'); $issues[] = 'Set N8N_WEBHOOK_URL to the https “Production URL” of the n8n webhook node.'; }
        elseif (self::url() === '') { $row('N8N_WEBHOOK_URL', 'bad', 'Set, but not accepted (must be https://, without a username/password)'); $issues[] = 'Fix N8N_WEBHOOK_URL: it must start with https:// and contain no credentials.'; }
        else { $row('N8N_WEBHOOK_URL', 'ok', 'Set (' . (parse_url(self::url(), PHP_URL_HOST) ?: 'host') . ')'); }
        if ($secret === '') { $row('N8N_WEBHOOK_SECRET', 'bad', 'Not set'); $issues[] = 'Set N8N_WEBHOOK_SECRET to the same value as the Header Auth credential in n8n.'; }
        elseif (strlen($secret) < 16 || str_contains($secret, "\r") || str_contains($secret, "\n")) { $row('N8N_WEBHOOK_SECRET', 'bad', 'Set, but too short (<16 characters) or contains a line break'); $issues[] = 'Use a secret of 16+ characters on a single line, identical in n8n.'; }
        else { $row('N8N_WEBHOOK_SECRET', 'ok', 'Set'); }
        $configured = self::configured();
        $inUse = $rawUrl !== '' || $secret !== '';

        // 3) which channels hand their chats to the AI
        $modes = self::channelModes();
        $aiNames = db()->query("SELECT channel_name FROM whatsapp_channels WHERE automation_mode IN ('ai','rules_ai') AND is_active=1 ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        if ($aiNames) $inUse = true;
        if ($aiNames) $row('Channels in AI mode', 'ok', implode(', ', array_map(fn($n) => (string)$n, $aiNames)));
        else { $row('Channels in AI mode', 'warn', 'None — every channel is on “Rules” or “Off”'); $issues[] = 'Open WhatsApp Channels and set the number that n8n should answer to “AI (n8n)”.'; }

        // 4) what happened when this inbox called n8n
        $q = db()->query("SELECT status, attempts, last_http_status, last_error, created_at, sent_at FROM n8n_outbox WHERE attempts>0 ORDER BY id DESC LIMIT 1")->fetch();
        $counts = db()->query("SELECT SUM(status='sent' AND sent_at >= NOW() - INTERVAL 24 HOUR) s24, SUM(status IN ('pending','sending')) p, SUM(status='failed') f FROM n8n_outbox")->fetch();
        $lastOk = db()->query("SELECT MAX(sent_at) FROM n8n_outbox WHERE status='sent'")->fetchColumn();
        $delivered = false; $deliveryKnown = false;
        if ($q) {
            $deliveryKnown = true;
            if ($q['status'] === 'sent') { $delivered = true; $row('Last delivery to n8n', 'ok', 'Delivered ' . fmt_datetime((string)$q['sent_at'])); }
            elseif ($q['status'] === 'skipped') { $delivered = $lastOk !== null; $row('Last delivery to n8n', 'warn', 'Skipped: a human had taken over the chat'); }
            else {
                $http = (int)$q['last_http_status'];
                $why = match (true) {
                    in_array($http, [401, 403], true) => 'n8n rejected the Header Auth value. N8N_WEBHOOK_SECRET must equal the credential used by the n8n webhook node.',
                    $http === 404 => 'n8n answered 404: the URL is wrong, or the workflow is not active (use the Production URL and activate/publish the workflow).',
                    $http >= 500 => "n8n answered HTTP $http: the workflow ran into an error. Check its Executions list.",
                    $http >= 400 => "n8n answered HTTP $http and refused the event. Check the webhook node settings.",
                    default => 'This server could not reach n8n: ' . ($q['last_error'] ?: 'no answer') . ' (check the URL, DNS/SSL and that n8n is running).',
                };
                $row('Last delivery to n8n', 'bad', ($http ? "HTTP $http" : 'No answer') . ' — ' . ($q['status'] === 'failed' ? 'gave up' : 'will retry') . ' (attempt ' . (int)$q['attempts'] . ')');
                $issues[] = $why;
            }
        } else {
            $row('Last delivery to n8n', 'warn', 'No event has been sent yet (it is sent when a customer writes to a channel in AI mode)');
        }
        $row('Events (last 24 h)', ($counts['f'] ?? 0) > 0 ? 'warn' : 'ok', (int)$counts['s24'] . ' delivered, ' . (int)$counts['p'] . ' waiting/retrying, ' . (int)$counts['f'] . ' failed');

        // 5) what n8n sent back
        $rep = db()->query("SELECT http_status, created_at, response_summary FROM api_logs WHERE direction='in' AND endpoint='api/n8n/reply' ORDER BY id DESC LIMIT 1")->fetch();
        $repOk = db()->query("SELECT COUNT(*) c, MAX(updated_at) t FROM n8n_replies WHERE status='sent'")->fetch();
        $replyWorks = false;
        if ($rep) {
            $code = (int)$rep['http_status'];
            if ($code === 401) { $row('Last reply from n8n', 'bad', 'HTTP 401 — wrong or missing X-Awan-Signature'); $issues[] = 'n8n called /api/n8n/reply with a wrong X-Awan-Signature. Make the HTTP node send the same secret as N8N_WEBHOOK_SECRET.'; }
            elseif ($code === 200) { $replyWorks = true; $row('Last reply from n8n', 'ok', 'Accepted ' . fmt_datetime((string)$rep['created_at']) . ' (' . (int)$repOk['c'] . ' AI replies sent in total)'); }
            else $row('Last reply from n8n', 'warn', "HTTP $code" . ($rep['response_summary'] ? ': ' . $rep['response_summary'] : '') . ' (n8n was refused, e.g. a human has the chat or the 24-hour window is closed)');
        } else {
            $row('Last reply from n8n', 'warn', 'n8n has not sent any reply yet');
        }

        // verdict
        $connected = $configured && (($deliveryKnown && $delivered) || $replyWorks) && !($q && in_array($q['status'], ['pending', 'sending', 'failed'], true));
        if (!$configured) return $done('not_configured', 'bad', 'Not connected — configuration is incomplete');
        if ($q && in_array($q['status'], ['pending', 'sending', 'failed'], true)) return $done('not_connected', 'bad', 'Not connected — n8n is not accepting events');
        if ($connected && $aiNames) return $done('active', 'ok', 'Connected and active — n8n answers on: ' . implode(', ', $aiNames));
        if ($connected) return $done('inactive', 'warn', 'Connected, but inactive — no channel is in AI mode');
        if (!$aiNames) return $done('inactive', 'warn', 'Configured, but inactive — no channel is in AI mode');
        return $done('waiting', 'warn', 'Configured and active — waiting for the first customer message to confirm the connection');
    }

    // ------------------------------------------------------------------ IN: reply from n8n
    /**
     * Validate and send one AI reply. The caller (N8nController) has already verified Header Auth.
     * @return array{0:int,1:array} HTTP status and JSON body
     */
    public static function processReply(array $in): array
    {
        $replyId = $in['reply_id'] ?? null; $convId = $in['conversation_id'] ?? null; $contactId = $in['contact_id'] ?? null;
        $channelId = $in['channel_id'] ?? null; $phone = $in['phone'] ?? null; $text = $in['text'] ?? null;
        $bad = fn(string $field) => [422, ['ok' => false, 'error' => "Invalid or missing field: $field", 'field' => $field]];

        if (!is_string($replyId) || !preg_match('/^[A-Za-z0-9._:\-]{8,100}$/', $replyId)) return $bad('reply_id');
        foreach (['conversation_id' => $convId, 'contact_id' => $contactId, 'channel_id' => $channelId] as $k => $v) {
            if (!(is_int($v) || (is_string($v) && ctype_digit($v))) || (int)$v < 1) return $bad($k);
        }
        if (!is_string($phone) || self::normalizePhone($phone) === '') return $bad('phone');
        if (!is_string($text) || trim($text) === '') return $bad('text');
        $text = trim($text);
        if (mb_strlen($text) > 4096) return $bad('text');
        [$convId, $contactId, $channelId] = [(int)$convId, (int)$contactId, (int)$channelId];
        $requestHash = hash('sha256', json_encode([
            'conversation_id' => $convId, 'contact_id' => $contactId, 'channel_id' => $channelId,
            'phone' => self::normalizePhone($phone), 'text' => $text,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // 1) an already-known reply_id answers from the stored result and NEVER sends again
        $prior = self::findReply($replyId);
        if ($prior) {
            if ((int)$prior['conversation_id'] !== $convId) return [409, ['ok' => false, 'error' => 'reply_id was already used for another conversation', 'reason' => 'reply_id_reused']];
            if (!empty($prior['request_hash']) && !hash_equals((string)$prior['request_hash'], $requestHash)) {
                return [409, ['ok' => false, 'error' => 'reply_id was already used with a different reply', 'reason' => 'reply_id_reused']];
            }
            if ($prior['status'] === 'sent') return [200, self::sentBody($prior, true)];
            if ($prior['status'] === 'reserved') return [409, ['ok' => false, 'error' => 'This reply is already being processed', 'reason' => 'reply_in_progress']];
            if ($prior['status'] === 'failed') {
                return [502, ['ok' => false, 'error' => 'This reply_id has already had a failed send attempt', 'reason' => 'reply_send_failed', 'retryable' => false]];
            }
            // A rejected reply was refused before reaching WhatsApp and may be retried after the refusal is resolved.
        }

        // 2) the conversation must exist and every identifier must belong together
        $conv = self::convState($convId);
        if (!$conv) return [404, ['ok' => false, 'error' => 'Conversation not found']];
        if ((int)$conv['contact_id'] !== $contactId) return $bad('contact_id');
        if ((int)$conv['channel_id'] !== $channelId) return $bad('channel_id');
        if (self::normalizePhone($phone) !== self::normalizePhone((string)$conv['wa_id'])) return $bad('phone');

        // 3) takeover / mode checks, then the 24-hour window (no reservation is consumed by a refusal)
        if ($why = self::aiAllowed($conv)) return [409, ['ok' => false, 'error' => 'AI reply refused: ' . str_replace('_', ' ', $why), 'reason' => $why]];
        // outside the window the number's "after 24 hours" template carries the text (OutboundService); without one, refuse as before
        if (!ConversationService::windowOpen($conv['last_inbound_at']) && !OutboundService::fallbackTemplate($channelId)) {
            return [422, ['ok' => false, 'error' => OutboundService::closedMessage(), 'window_closed' => true]];
        }

        // 4) reserve reply_id (unique) + store the pending AI message — all before anything is sent
        $pdo = db();
        try {
            $mid = (int)db_transaction(function () use ($pdo, $replyId, $requestHash, $conv, $text, $prior) {
                $lock = $pdo->prepare('SELECT ai_paused FROM conversations WHERE id=? FOR UPDATE'); $lock->execute([$conv['id']]);
                $fresh = $lock->fetch();
                if ((int)$fresh['ai_paused'] === 1) throw new \DomainException('paused');
                if ($prior) {
                    $u = $pdo->prepare("UPDATE n8n_replies SET status='reserved', error=NULL, attempts=attempts+1 WHERE reply_id=? AND status='rejected'");
                    $u->execute([$replyId]);
                    if ($u->rowCount() !== 1) throw new \DomainException('reply_in_progress');
                } else {
                    $pdo->prepare("INSERT INTO n8n_replies (reply_id,conversation_id,channel_id,request_hash,status) VALUES (?,?,?,?,'reserved')")
                        ->execute([$replyId, $conv['id'], $conv['channel_id'], $requestHash]);
                }
                $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,is_auto,sender_type) VALUES (?,?,?,?,?,?,?,1,?)')
                    ->execute([$conv['id'], $conv['channel_id'], $conv['contact_id'], 'out', 'text', $text, 'pending', 'ai']);
                $id = (int)$pdo->lastInsertId();
                $pdo->prepare('UPDATE n8n_replies SET message_id=? WHERE reply_id=?')->execute([$id, $replyId]);
                return $id;
            });
        } catch (\DomainException $e) {
            $reason = $e->getMessage();
            return [409, ['ok' => false, 'error' => 'AI reply refused: ' . str_replace('_', ' ', $reason), 'reason' => $reason]];
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) { // two requests with the same reply_id raced: the loser reports the winner's state
                $p = self::findReply($replyId);
                if ($p && $p['status'] === 'sent') return [200, self::sentBody($p, true)];
                return [409, ['ok' => false, 'error' => 'This reply is already being processed', 'reason' => 'reply_in_progress']];
            }
            throw $e;
        }

        // 5) immediately before sending: look at the newest state once more (a human may have just taken over)
        $now = self::convState($convId);
        if (!$now || ($why = self::aiAllowed($now)) !== null) {
            $pdo->prepare('DELETE FROM messages WHERE id=? AND status="pending"')->execute([$mid]); // never sent, so nothing to keep
            self::setReply($replyId, 'rejected', null, 'refused at send time: ' . ($why ?? 'conversation gone'));
            return [409, ['ok' => false, 'error' => 'AI reply refused: ' . str_replace('_', ' ', $why ?? 'conversation_gone'), 'reason' => $why ?? 'conversation_gone']];
        }

        // 6) send through the normal WhatsApp sender
        try {
            $out = OutboundService::sendText($channelId, (string)$now['wa_id'], $text, $now['last_inbound_at'], $now['contact_name'] ?? null);
            $wamid = $out['wamid'];
        } catch (WindowClosedException $e) {
            $pdo->prepare('DELETE FROM messages WHERE id=? AND status="pending"')->execute([$mid]);
            self::setReply($replyId, 'rejected', null, 'window closed');
            return [422, ['ok' => false, 'error' => $e->getMessage(), 'window_closed' => true]];
        } catch (\Throwable $e) {
            ConversationService::markFailed($mid, $e->getMessage());
            self::setReply($replyId, 'failed', null, $e->getMessage());
            AiAgentService::finishConversationTask($convId, 'failed', $replyId, $text, 'WhatsApp send failed: ' . $e->getMessage(), null,
                'Error: the AI reply could not be sent on WhatsApp — ' . mb_strimwidth(redact_secrets($e->getMessage()), 0, 200, '…'), [['inbox_message', $mid]]);
            log_error("n8n reply failed (conv $convId, reply $replyId): " . redact_secrets($e->getMessage()));
            return [502, ['ok' => false, 'error' => 'WhatsApp send failed: ' . mb_substr(redact_secrets($e->getMessage()), 0, 300), 'retryable' => false]];
        }

        // 7) bookkeeping — the customer already has the message, so a failure here must not look like a failed send
        try {
            db_transaction(function () use ($pdo, $mid, $wamid, $conv, $out, $replyId) {
                ConversationService::markSent($mid, $wamid);
                if ($out['type'] === 'template') $pdo->prepare('UPDATE messages SET message_type="template", message_body=? WHERE id=?')->execute([$out['body'], $mid]);
                $pdo->prepare('UPDATE conversations SET last_message_at=NOW(), last_message_preview=? WHERE id=?')->execute([ConversationService::preview($out['type'], $out['body']), $conv['id']]);
                self::setReply($replyId, 'sent', $wamid, null);
            });
        } catch (\Throwable $e) {
            log_error("n8n reply bookkeeping failed (message $mid): " . $e->getMessage());
            try { $pdo->prepare('UPDATE messages SET wamid=?, status="sent" WHERE id=? AND wamid IS NULL')->execute([$wamid, $mid]); self::setReply($replyId, 'sent', $wamid, null); } catch (\Throwable) {}
        }
        $to = ($now['contact_name'] ?? '') ?: '+' . $now['wa_id'];
        AiAgentService::finishConversationTask($convId, 'completed', $replyId, $out['body'], null, 'Replied to ' . $to . ($out['type'] === 'template' ? ' (template, after 24 h)' : ''),
            "Completed: reply delivered to $to on WhatsApp" . ($out['type'] === 'template' ? " inside template “{$out['template']}” (after 24 h)" : '') . ' — accepted by Meta',
            [['inbox_message', $mid], ['whatsapp_message', $wamid]]);
        RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'out']);
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'channel_id' => $channelId]);
        return [200, ['ok' => true, 'duplicate' => false, 'reply_id' => $replyId, 'conversation_id' => $convId, 'message_id' => $mid, 'wamid' => $wamid, 'sent_as' => $out['type'], 'template' => $out['template']]];
    }

    private static function convState(int $convId): ?array
    {
        $st = db()->prepare('SELECT cv.id, cv.channel_id, cv.contact_id, cv.assigned_agent_id, cv.ai_paused, cv.last_inbound_at, ct.wa_id, ct.name AS contact_name, ch.automation_mode, ch.is_active
                             FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id JOIN whatsapp_channels ch ON ch.id=cv.channel_id WHERE cv.id=?');
        $st->execute([$convId]);
        return $st->fetch() ?: null;
    }

    private static function findReply(string $replyId): ?array
    {
        $st = db()->prepare('SELECT * FROM n8n_replies WHERE reply_id=?'); $st->execute([$replyId]);
        return $st->fetch() ?: null;
    }

    private static function setReply(string $replyId, string $status, ?string $wamid, ?string $error): void
    {
        db()->prepare('UPDATE n8n_replies SET status=?, wamid=COALESCE(?, wamid), error=? WHERE reply_id=?')
            ->execute([$status, $wamid, $error !== null ? mb_substr(redact_secrets($error), 0, 500) : null, $replyId]);
    }

    private static function sentBody(array $r, bool $duplicate): array
    {
        return ['ok' => true, 'duplicate' => $duplicate, 'reply_id' => $r['reply_id'], 'conversation_id' => (int)$r['conversation_id'], 'message_id' => $r['message_id'] ? (int)$r['message_id'] : null, 'wamid' => $r['wamid']];
    }
}
