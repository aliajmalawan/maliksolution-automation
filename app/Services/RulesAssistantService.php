<?php
namespace App\Services;

use App\Models\Setting;

/**
 * Rules Assistant: decides whether an enabled rule answers a customer message, and explains why (simulation uses the same code).
 *
 * - A rule only fires when it MATCHES. Messages that match nothing are logged as "no_match" and left alone.
 * - One rule reply per message at most: rules are ordered by priority (lower number first), a rule for one number before an "all numbers" rule, then id.
 * - Duplicate guard: rules_log has UNIQUE (message_id, rule_key); the row is claimed BEFORE sending, so a re-processed webhook cannot answer twice.
 *   A per-conversation cooldown (cooldown_minutes) stops the same rule repeating inside the cooldown.
 * - The message template system is not involved: rules send plain text inside the 24-hour window an inbound message guarantees.
 */
class RulesAssistantService
{
    public const TYPES = ['keyword' => 'Keyword', 'greeting' => 'Greeting', 'faq' => 'FAQ', 'instruction' => 'Support instruction', 'welcome' => 'Welcome (first message)', 'away' => 'Away (outside hours)'];
    public const MATCH = ['word' => 'contains the whole word / phrase', 'exact' => 'is exactly', 'starts_with' => 'starts with', 'contains' => 'contains the text anywhere (careful)'];
    public const HOURS = ['any' => 'Any time', 'inside' => 'Only inside business hours', 'outside' => 'Only outside business hours'];
    private const CONDITION_ONLY = ['welcome', 'away']; // no phrases needed

    // ------------------------------------------------------------------ text matching
    /** Lower-case, strip punctuation (keeps letters/digits of every script) and collapse spaces. */
    public static function normalize(string $s): string
    {
        $s = mb_strtolower($s);
        $s = preg_replace('/[^\p{L}\p{N}\p{M}\s]+/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** @return string[] every phrase of a rule (the legacy keyword column first, then one per line), normalised and de-duplicated */
    public static function phrases(array $rule): array
    {
        $raw = array_merge([(string)($rule['keyword'] ?? '')], preg_split('/\R/u', (string)($rule['phrases'] ?? '')) ?: []);
        $out = [];
        foreach ($raw as $p) { $n = self::normalize($p); if ($n !== '') $out[$n] = true; }
        return array_keys($out);
    }

    /** @return ?string the phrase that matched, or null */
    public static function matchText(array $rule, string $text): ?string
    {
        $t = self::normalize($text);
        if ($t === '') return null;
        foreach (self::phrases($rule) as $p) {
            $hit = match ((string)$rule['match_type']) {
                'exact' => $t === $p,
                'starts_with' => $t === $p || str_starts_with($t, $p . ' '),
                'contains' => str_contains($t, $p),
                default => (bool)preg_match('/(?<![\p{L}\p{N}])' . preg_quote($p, '/') . '(?![\p{L}\p{N}])/u', $t), // 'word'
            };
            if ($hit) return $p;
        }
        return null;
    }

    // ------------------------------------------------------------------ business hours (timezone aware)
    public static function config(): array
    {
        $tz = (string)Setting::get('timezone');
        if (!in_array($tz, timezone_identifiers_list(), true)) $tz = date_default_timezone_get();
        return ['timezone' => $tz, 'days' => array_values(array_filter(array_map('intval', explode(',', (string)Setting::get('hours_days'))))),
                'start' => (string)Setting::get('hours_start'), 'end' => (string)Setting::get('hours_end')];
    }

    public static function isOpen(int $ts, ?array $cfg = null): bool
    {
        $cfg ??= self::config();
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($cfg['timezone']));
        if (!in_array((int)$d->format('N'), $cfg['days'], true)) return false;
        $now = $d->format('H:i'); $s = $cfg['start']; $e = $cfg['end'];
        return $s <= $e ? ($now >= $s && $now < $e) : ($now >= $s || $now < $e);
    }

    // ------------------------------------------------------------------ evaluation
    /** Rules that could apply to this number, in decision order. */
    public static function candidates(?int $channelId): array
    {
        $st = db()->prepare('SELECT r.*, c.channel_name FROM automation_rules r LEFT JOIN whatsapp_channels c ON c.id=r.channel_id
                             WHERE (r.channel_id IS NULL OR r.channel_id=?) ORDER BY r.priority, r.channel_id IS NULL, r.id');
        $st->execute([(int)$channelId]);
        return $st->fetchAll();
    }

    /**
     * Pure decision (no sending, no writing): walks every rule and says why it did or did not apply.
     * @param array $ctx text, channel_id, first_contact (bool), ts (int)
     * @return array{trace: array<int,array>, winner: ?array, matched: ?string, open: bool}
     */
    public static function evaluate(array $ctx): array
    {
        $open = self::isOpen((int)$ctx['ts']);
        $trace = []; $winner = null; $matched = null; $matches = [];
        foreach (self::candidates($ctx['channel_id'] ?? null) as $r) {
            $row = ['id' => (int)$r['id'], 'name' => self::label($r), 'type' => $r['rule_type'], 'priority' => (int)$r['priority'], 'result' => 'no', 'why' => ''];
            $type = (string)$r['rule_type'];
            if (!(int)$r['active']) $row['why'] = 'disabled';
            elseif ($r['hours_scope'] === 'inside' && !$open) $row['why'] = 'only applies inside business hours (closed now)';
            elseif ($r['hours_scope'] === 'outside' && $open) $row['why'] = 'only applies outside business hours (open now)';
            elseif ($type === 'welcome' && empty($ctx['first_contact'])) $row['why'] = 'welcome rules only answer a customer\'s first message';
            elseif ($type === 'away' && $open) $row['why'] = 'away rules only apply outside business hours';
            elseif (in_array($type, self::CONDITION_ONLY, true)) { $row['result'] = 'match'; $row['why'] = 'condition met'; }
            elseif (($m = self::matchText($r, (string)$ctx['text'])) !== null) { $row['result'] = 'match'; $row['why'] = 'matched “' . $m . '”'; $row['matched'] = $m; }
            else $row['why'] = 'no phrase matched';
            if ($row['result'] === 'match') $matches[] = [$r, $row['matched'] ?? null];
            if ($row['result'] === 'match' && $winner === null) { $winner = $r; $matched = $row['matched'] ?? null; $row['result'] = 'winner'; }
            elseif ($row['result'] === 'match') $row['why'] .= ' — but a higher-priority rule already answers';
            $trace[] = $row;
        }
        return ['trace' => $trace, 'winner' => $winner, 'matched' => $matched, 'open' => $open, 'matches' => $matches];
    }

    public static function label(array $r): string
    {
        $n = trim((string)($r['name'] ?? ''));
        return $n !== '' ? $n : mb_strimwidth((string)$r['keyword'], 0, 40, '…');
    }

    /** Simulation: same evaluation as live traffic, plus the cooldown check for an existing conversation. Never sends, never logs. */
    public static function simulate(array $in): array
    {
        $ctx = ['text' => mb_substr((string)($in['text'] ?? ''), 0, 1000), 'channel_id' => ((int)($in['channel_id'] ?? 0)) ?: null,
                'first_contact' => !empty($in['first_contact']), 'ts' => (int)($in['ts'] ?? time())];
        $ev = self::evaluate($ctx);
        $mode = $ctx['channel_id'] ? N8nService::channelMode($ctx['channel_id']) : 'rules';
        $notes = [];
        if (Setting::get('automation_enabled') !== '1') $notes[] = 'Automation is switched OFF (master switch): nothing would be sent.';
        if ($ctx['channel_id'] && !in_array($mode, ['rules', 'rules_ai'], true)) $notes[] = 'This number is set to “' . $mode . '”, not “rules”: the Rules Assistant would not run on it.';
        $w = $ev['winner'];
        if ($w && (int)$w['cooldown_minutes'] > 0 && !empty($in['conversation_id'])) {
            if (self::onCooldown((int)$in['conversation_id'], 'rule:' . $w['id'], (int)$w['cooldown_minutes'])) $notes[] = 'This rule already replied in that conversation inside its ' . (int)$w['cooldown_minutes'] . '-minute cooldown, so it would stay silent.';
        }
        return ['open_now' => $ev['open'], 'timezone' => self::config()['timezone'], 'trace' => $ev['trace'], 'notes' => $notes,
                'reply' => $w ? (string)$w['reply'] : null, 'rule' => $w ? ['id' => (int)$w['id'], 'name' => self::label($w)] : null, 'matched' => $ev['matched'],
                'no_match' => $w === null, 'no_match_action' => $mode === 'rules_ai' ? 'No rule answers it: the message is handed to the CSR Agent.' : 'The message stays in the inbox for a human agent (no reply is sent).'];
    }

    // ------------------------------------------------------------------ live handling
    public static function onCooldown(int $convId, string $ruleKey, int $minutes): bool
    {
        if ($minutes < 1) return false;
        $st = db()->prepare("SELECT 1 FROM rules_log WHERE conversation_id=? AND rule_key=? AND outcome IN ('replied','pending') AND created_at > NOW() - INTERVAL ? MINUTE LIMIT 1");
        $st->execute([$convId, $ruleKey, $minutes]);
        return (bool)$st->fetchColumn();
    }

    /** Insert the decision row. Returns false when this (message, rule) pair was already decided: the caller must then do nothing. */
    public static function claim(int $convId, int $msgId, ?int $channelId, string $key, ?array $rule, ?string $matched, string $outcome, ?string $detail = null): bool
    {
        $st = db()->prepare('INSERT IGNORE INTO rules_log (conversation_id,message_id,channel_id,rule_key,rule_id,rule_name,matched,outcome,detail,created_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())');
        $st->execute([$convId, $msgId, $channelId, $key, $rule ? (int)$rule['id'] : null, $rule ? mb_substr(self::label($rule), 0, 120) : null, $matched !== null ? mb_substr($matched, 0, 190) : null, $outcome, $detail]);
        return $st->rowCount() === 1;
    }

    public static function finish(int $convId, int $msgId, string $key, string $outcome, ?int $replyMsgId = null, ?string $detail = null): void
    {
        db()->prepare('UPDATE rules_log SET outcome=?, reply_message_id=?, detail=COALESCE(?,detail) WHERE message_id=? AND rule_key=?')->execute([$outcome, $replyMsgId, $detail, $msgId, $key]);
    }

    /**
     * Called by AutomationService for a stored inbound text message on a number in "rules" mode.
     * @param callable $send fn(string $text): ?int  sends the reply and returns the new messages.id (null when it failed)
     */
    public static function handle(array $channel, int $convId, int $msgId, string $text, bool $first, callable $send): void
    {
        $ev = self::evaluate(['text' => $text, 'channel_id' => (int)$channel['id'], 'first_contact' => $first, 'ts' => time()]);
        $w = $ev['winner'];
        if (!$w) { self::claim($convId, $msgId, (int)$channel['id'], 'none', null, null, 'no_match', 'no enabled rule matched; left for a human agent'); return; }

        // the winner may be on cooldown: fall through to the next matching rule instead of going silent for no reason
        foreach ($ev['matches'] as [$rule, $matched]) {
            $key = 'rule:' . $rule['id'];
            if (self::onCooldown($convId, $key, (int)$rule['cooldown_minutes'])) { self::claim($convId, $msgId, (int)$channel['id'], $key, $rule, $matched, 'skipped_cooldown', 'cooldown ' . (int)$rule['cooldown_minutes'] . ' min'); continue; }
            if (!self::claim($convId, $msgId, (int)$channel['id'], $key, $rule, $matched, 'pending')) return; // already decided for this message: never answer twice
            $mid = $send((string)$rule['reply']);
            self::finish($convId, $msgId, $key, $mid ? 'replied' : 'failed', $mid);
            return; // one rule reply per message
        }
    }

    /**
     * rules_ai: hand a message that no rule answered to the CSR Agent. At most once per message (unique claim on rules_log, plus the
     * deterministic n8n event id), and never when a rule or a built-in welcome/away message already answered it (or tried to).
     * Returns the outcome written to the log: routed_csr | csr_not_sent | already_answered | duplicate.
     */
    public static function routeToCsr(int $channelId, int $convId, int $msgId): string
    {
        if ($msgId < 1) return 'csr_not_sent';
        $st = db()->prepare("SELECT COUNT(*) FROM rules_log WHERE message_id=? AND (outcome IN ('replied','pending','failed') OR rule_key LIKE 'builtin:%')");
        $st->execute([$msgId]);
        if ((int)$st->fetchColumn() > 0) return 'already_answered';
        if (!self::claim($convId, $msgId, $channelId, 'route:csr', null, null, 'routed_csr', 'no rule answered: forwarded to the CSR Agent')) return 'duplicate';
        $why = N8nService::enqueueAfterNoMatch($msgId);
        if ($why !== null) { self::finish($convId, $msgId, 'route:csr', 'csr_not_sent', null, 'CSR Agent not reached: ' . $why); return 'csr_not_sent'; }
        return 'routed_csr';
    }

    /** Log a built-in (welcome / away setting) reply the same way, so every automatic answer is traceable. */
    public static function logBuiltin(int $convId, int $msgId, int $channelId, string $name, string $outcome, ?int $replyMsgId): void
    {
        if (self::claim($convId, $msgId, $channelId, 'builtin:' . $name, null, null, $outcome)) {
            if ($replyMsgId) self::finish($convId, $msgId, 'builtin:' . $name, $outcome, $replyMsgId);
        }
    }

    // ------------------------------------------------------------------ agent, channels, readiness
    /** Migration 035 applied? rules_ai may only be chosen when the column accepts it (an unknown ENUM value would be stored as an empty mode). */
    public static function csrFallbackReady(): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        try { $c = db()->query("SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode'")->fetch(); return $ok = $c && str_contains((string)$c['Type'], 'rules_ai'); }
        catch (\Throwable) { return $ok = false; }
    }

    /** The Rules Assistant record on the AI Employees page (source 'rules'), or null when AI Employees is not installed. */
    public static function agent(): ?array
    {
        try { $r = db()->query("SELECT * FROM ai_agents WHERE source='rules' ORDER BY id LIMIT 1")->fetch(); return $r ?: null; } catch (\Throwable) { return null; }
    }

    /** No record at all (AI Employees not installed) keeps the legacy behaviour: enabled. A paused agent sends nothing. */
    public static function agentEnabled(): bool
    {
        $a = self::agent();
        return !$a || $a['status'] === 'active';
    }

    public static function maskPhone(?string $p): string
    {
        $d = preg_replace('/\D/', '', (string)$p);
        if ($d === '') return '—';
        return '+' . substr($d, 0, 2) . str_repeat('•', max(2, strlen($d) - 5)) . substr($d, -3);
    }

    /** Every channel with what matters for assignment. Tokens are never selected. */
    public static function channels(): array
    {
        $rows = db()->query("SELECT id, channel_name, display_phone_number, phone_number_id, is_active, automation_mode, api_status, api_error, webhook_status, last_webhook_at,
                                    (encrypted_access_token IS NOT NULL AND encrypted_access_token<>'') AS has_token FROM whatsapp_channels ORDER BY id")->fetchAll();
        foreach ($rows as &$r) {
            $r['masked_phone'] = self::maskPhone($r['display_phone_number']);
            $r['masked_pnid'] = $r['phone_number_id'] ? '…' . substr((string)$r['phone_number_id'], -4) : '—';
            $r['assigned'] = in_array($r['automation_mode'], ['rules', 'rules_ai'], true);
            $r['csr_fallback'] = $r['automation_mode'] === 'rules_ai';
        }
        return $rows;
    }

    /**
     * Assign the Rules Assistant to exactly this set of numbers. A number's mode is exclusive (off | ai | rules), so assigning means mode "rules"
     * and un-assigning means "off". Numbers answered by the AI are only moved when $confirmMoveFromAi is true.
     * @param int[] $ids channel ids   @param ?int[] $allowed channel ids the user may touch (null = all)
     * @return array{ok:bool,error?:string,assigned?:int[],removed?:int[]}
     */
    public static function assignChannels(array $ids, bool $confirmMoveFromAi, ?array $allowed, bool $csrFallback = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        $byId = []; foreach (self::channels() as $c) $byId[(int)$c['id']] = $c;
        foreach ($ids as $i) {
            if (!isset($byId[$i])) return ['ok' => false, 'error' => 'Unknown WhatsApp number (id ' . $i . ').'];
            if ($allowed !== null && !in_array($i, $allowed, true)) return ['ok' => false, 'error' => 'You do not have access to “' . $byId[$i]['channel_name'] . '”.'];
            if (!(int)$byId[$i]['is_active']) return ['ok' => false, 'error' => '“' . $byId[$i]['channel_name'] . '” is inactive. Activate the number first.'];
            if (!$byId[$i]['phone_number_id']) return ['ok' => false, 'error' => '“' . $byId[$i]['channel_name'] . '” has no Phone Number ID.'];
        }
        $fromAi = array_values(array_filter($ids, fn($i) => $byId[$i]['automation_mode'] === 'ai'));
        if ($fromAi && !$confirmMoveFromAi) {
            return ['ok' => false, 'needs_confirmation' => true, 'error' => 'These numbers are answered by the AI (CSR Agent) now: ' . implode(', ', array_map(fn($i) => $byId[$i]['channel_name'], $fromAi))
                . '. A number is either AI or Rules, so assigning it here stops the AI on it. Tick the confirmation box to continue.'];
        }
        $removed = [];
        foreach ($byId as $i => $c) {
            if ($c['assigned'] && !in_array($i, $ids, true)) {
                if ($allowed !== null && !in_array($i, $allowed, true)) continue;       // never touch a number the user cannot access
                N8nService::setChannelMode($i, 'off'); $removed[] = $i;
            }
        }
        $assigned = [];
        $want = $csrFallback ? 'rules_ai' : 'rules';
        if ($want === 'rules_ai' && !self::csrFallbackReady()) return ['ok' => false, 'error' => 'Rules, then CSR Agent needs migration 035_rules_ai_mode. Apply it first.'];
        foreach ($ids as $i) {
            if ($byId[$i]['automation_mode'] === $want) continue;
            try { if (!N8nService::setChannelMode($i, $want)) throw new \RuntimeException('mode refused'); }
            catch (\Throwable) { return ['ok' => false, 'error' => 'The mode “' . $want . '” could not be saved. Apply migration 035_rules_ai_mode first.']; }
            $assigned[] = $i;
        }
        return ['ok' => true, 'assigned' => $assigned, 'removed' => $removed];
    }

    /**
     * Truthful state of the Rules Assistant. Choosing a number is not enough.
     *   not_configured  no active number is assigned, or there is nothing to answer with (no enabled rule and no welcome/away message)
     *   error           the last automatic send failed, or an assigned number's Meta connection is in error
     *   configured      everything is set up but the agent or the Automation master switch is OFF
     *   enabled         switched on and configured, but the Meta connection of an assigned number is not verified
     *   connected       switched on, configured, every assigned number verified with Meta by the Channels module
     *   available       connected AND a real automatic reply was sent successfully (proof from live traffic) and the latest one did not fail
     * @return array{state:string,label:string,checks:array<int,array{key:string,label:string,ok:?bool,detail:string}>,assigned:array}
     */
    public static function readiness(): array
    {
        $chs = array_values(array_filter(self::channels(), fn($c) => $c['assigned']));
        $active = array_values(array_filter($chs, fn($c) => (int)$c['is_active'] === 1));
        $agent = self::agent();
        $enabled = self::agentEnabled();
        $master = Setting::get('automation_enabled') === '1';
        $nRules = (int)db()->query('SELECT COUNT(*) FROM automation_rules WHERE active=1')->fetchColumn();
        $builtin = Setting::get('auto_welcome_enabled') === '1' || Setting::get('auto_away_enabled') === '1';
        $cfg = self::config();
        $hoursOk = $cfg['days'] && $cfg['start'] !== $cfg['end'] && preg_match('/^\d\d:\d\d$/', $cfg['start'] . '') && preg_match('/^\d\d:\d\d$/', $cfg['end'] . '');
        $apiErr = array_values(array_filter($active, fn($c) => $c['api_status'] === 'error'));
        $unverified = array_values(array_filter($active, fn($c) => $c['api_status'] !== 'connected'));
        $noCred = array_values(array_filter($active, fn($c) => !(int)$c['has_token'] || !$c['phone_number_id']));
        $last = null; $lastOk = null;
        try {
            $last = db()->query("SELECT outcome, created_at FROM rules_log WHERE outcome IN ('replied','failed') ORDER BY id DESC LIMIT 1")->fetch() ?: null;
            $lastOk = db()->query("SELECT created_at FROM rules_log WHERE outcome='replied' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: null;
        } catch (\Throwable) {}
        $sendFailing = $last && $last['outcome'] === 'failed' && strtotime((string)$last['created_at']) > time() - 86400;

        $checks = [
            ['key' => 'number', 'label' => 'A WhatsApp number is assigned', 'ok' => (bool)$active, 'detail' => $active ? implode(', ', array_map(fn($c) => $c['channel_name'], $active)) : ($chs ? 'the assigned number is inactive' : 'no number is set to Rules')],
            ['key' => 'credentials', 'label' => 'The number has a Phone Number ID and a stored access token', 'ok' => $active ? !$noCred : null, 'detail' => $noCred ? 'missing on: ' . implode(', ', array_map(fn($c) => $c['channel_name'], $noCred)) : ''],
            ['key' => 'meta', 'label' => 'Meta connection verified (Channels page check)', 'ok' => $active ? !$unverified : null, 'detail' => $unverified ? implode(', ', array_map(fn($c) => $c['channel_name'] . ' (' . ($c['api_status'] ?: 'not checked') . ')', $unverified)) : ''],
            ['key' => 'rules', 'label' => 'There is something to answer with', 'ok' => $nRules > 0 || $builtin, 'detail' => $nRules . ' enabled rule(s)' . ($builtin ? ' + welcome/away setting' : '')],
            ['key' => 'hours', 'label' => 'Business hours and timezone are valid', 'ok' => (bool)$hoursOk, 'detail' => $cfg['timezone'] . ' ' . $cfg['start'] . '–' . $cfg['end']],
            ['key' => 'agent', 'label' => 'The Rules Assistant agent is switched on', 'ok' => $enabled, 'detail' => $agent ? 'status: ' . $agent['status'] : 'AI Employees record not installed (legacy: on)'],
            ['key' => 'master', 'label' => 'Automation master switch is on', 'ok' => $master, 'detail' => ''],
            ...(array_filter($active, fn($c) => $c['csr_fallback']) ? [['key' => 'csr', 'label' => 'A message no rule answers is handed to the CSR Agent', 'ok' => N8nService::configured() && N8nService::aiSwitchOn(), 'detail' => N8nService::configured() ? (N8nService::aiSwitchOn() ? '' : 'AI auto-reply is switched off') : 'n8n is not configured']] : []),
            ['key' => 'send', 'label' => 'The last automatic reply was delivered', 'ok' => $last ? !$sendFailing : null, 'detail' => $last ? ($last['outcome'] === 'replied' ? 'last success ' . $last['created_at'] : 'FAILED ' . $last['created_at']) : 'no automatic reply sent yet'],
        ];
        if (!$active || ($nRules < 1 && !$builtin)) { $state = 'not_configured'; $label = $active ? 'Not configured: nothing to answer with' : 'No number set to Rules'; }
        elseif ($sendFailing || $apiErr) { $state = 'error'; $label = $sendFailing ? 'Error: the last automatic reply failed' : 'Error: Meta connection of ' . $apiErr[0]['channel_name']; }
        elseif (!$enabled || !$master) { $state = 'configured'; $label = 'Configured, but switched off (' . (!$enabled ? 'agent paused' : 'automation off') . ')'; }
        elseif ($noCred || $unverified || !$hoursOk) { $state = 'enabled'; $label = 'Enabled, not verified' . ($unverified ? ': Meta connection not verified' : ($noCred ? ': credentials missing' : ': check business hours')); }
        elseif (!$lastOk) { $state = 'connected'; $label = 'Connected (no reply sent yet)'; }
        else { $state = 'available'; $label = 'Available'; }
        return ['state' => $state, 'label' => $label, 'checks' => $checks, 'assigned' => $chs];
    }

    /** The [tone, label] pair the AI Employees dashboard uses. */
    public static function connectionPair(): array
    {
        $r = self::readiness();
        $nums = implode(', ', array_map(fn($c) => $c['channel_name'] . ' ' . $c['masked_phone'] . ($c['csr_fallback'] ? ' (then CSR Agent)' : ''), $r['assigned']));
        if ($r['state'] === 'not_configured' && !$r['assigned']) return ['warn', 'No number assigned'];
        $r['label'] = $nums !== '' ? $r['label'] . ' · ' . $nums : $r['label'];
        return match ($r['state']) {
            'available', 'connected' => ['ok', ($r['state'] === 'available' ? 'Available' : 'Connected') . ' · ' . $nums],
            'error' => ['bad', $r['label']],
            default => ['warn', $r['label']],
        };
    }

    // ------------------------------------------------------------------ management
    /** Validate and store a rule. @return array{ok:bool,error?:string,id?:int} */
    public static function save(array $in, ?int $userId): array
    {
        $type = array_key_exists((string)($in['rule_type'] ?? ''), self::TYPES) ? (string)$in['rule_type'] : 'keyword';
        $match = array_key_exists((string)($in['match_type'] ?? ''), self::MATCH) ? (string)$in['match_type'] : 'word';
        $hours = array_key_exists((string)($in['hours_scope'] ?? ''), self::HOURS) ? (string)$in['hours_scope'] : 'any';
        $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 120);
        $reply = trim((string)($in['reply'] ?? ''));
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($in['phrases'] ?? '')) ?: []), fn($l) => $l !== ''));
        $channel = ((int)($in['channel_id'] ?? 0)) ?: null;
        $priority = max(1, min(9999, (int)($in['priority'] ?? 100)));
        $cool = max(0, min(10080, (int)($in['cooldown_minutes'] ?? 0)));
        if ($reply === '') return ['ok' => false, 'error' => 'The reply text is required.'];
        if (mb_strlen($reply) > 1000) return ['ok' => false, 'error' => 'The reply is longer than 1000 characters.'];
        if ($channel && !\App\Models\Channel::find($channel)) return ['ok' => false, 'error' => 'Unknown number.'];
        $keyword = '';
        if (in_array($type, self::CONDITION_ONLY, true)) { $match = 'exact'; $keyword = $type === 'welcome' ? '(first message)' : '(outside hours)'; $lines = []; if ($hours === 'any') $hours = $type === 'away' ? 'outside' : 'inside'; } // a welcome is for open hours; outside them the away rule answers instead
        else {
            if (!$lines) return ['ok' => false, 'error' => 'Enter at least one keyword or phrase.'];
            foreach ($lines as $l) {
                $n = self::normalize($l);
                if ($n === '') return ['ok' => false, 'error' => 'A phrase contains no letters or digits.'];
                if ($match === 'contains' && mb_strlen($n) < 4) return ['ok' => false, 'error' => 'For “contains anywhere” every phrase needs at least 4 characters (“' . $l . '” would match inside many words). Use “whole word” instead.'];
                if (mb_strlen($l) > 190) return ['ok' => false, 'error' => 'A phrase is longer than 190 characters.'];
            }
            $keyword = array_shift($lines);
        }
        $rest = $lines ? implode("\n", $lines) : null;
        if (!empty($in['id'])) {
            $st = db()->prepare('UPDATE automation_rules SET name=?,rule_type=?,match_type=?,keyword=?,phrases=?,reply=?,channel_id=?,priority=?,hours_scope=?,cooldown_minutes=?,updated_by=?,updated_at=NOW() WHERE id=?');
            $st->execute([$name ?: null, $type, $match, mb_substr($keyword, 0, 190), $rest, $reply, $channel, $priority, $hours, $cool, $userId, (int)$in['id']]);
            return ['ok' => true, 'id' => (int)$in['id']];
        }
        db()->prepare('INSERT INTO automation_rules (name,rule_type,match_type,keyword,phrases,reply,channel_id,priority,hours_scope,cooldown_minutes,active,updated_by,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,?,NOW())')
            ->execute([$name ?: null, $type, $match, mb_substr($keyword, 0, 190), $rest, $reply, $channel, $priority, $hours, $cool, $userId]);
        return ['ok' => true, 'id' => (int)db()->lastInsertId()];
    }

    /** Validate and store business hours + timezone. @return ?string error message */
    public static function saveHours(array $in): ?string
    {
        $tz = (string)($in['timezone'] ?? '');
        if (!in_array($tz, timezone_identifiers_list(), true)) return 'Choose a valid timezone.';
        $t = fn($v) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) === 1;
        if (!$t($in['hours_start'] ?? '') || !$t($in['hours_end'] ?? '')) return 'Enter business hours as HH:MM.';
        if ($in['hours_start'] === $in['hours_end']) return 'Opening and closing time cannot be the same.';
        $days = array_values(array_unique(array_filter(array_map('intval', (array)($in['days'] ?? [])), fn($d) => $d >= 1 && $d <= 7))); sort($days);
        if (!$days) return 'Select at least one working day.';
        Setting::set(['timezone' => $tz, 'hours_start' => $in['hours_start'], 'hours_end' => $in['hours_end'], 'hours_days' => implode(',', $days)]);
        return null;
    }

    public static function recentLog(int $limit = 60): array
    {
        $st = db()->prepare('SELECT l.*, c.channel_name FROM rules_log l LEFT JOIN whatsapp_channels c ON c.id=l.channel_id ORDER BY l.id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute();
        return $st->fetchAll();
    }

    public static function stats(): array
    {
        $r = db()->query("SELECT COUNT(*) total, SUM(outcome='replied') replied, SUM(outcome='no_match') no_match, SUM(outcome IN ('skipped_cooldown')) skipped, SUM(outcome='failed') failed FROM rules_log WHERE created_at > NOW() - INTERVAL 7 DAY")->fetch();
        return array_map('intval', $r ?: []);
    }
}
