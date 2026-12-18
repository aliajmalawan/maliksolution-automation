<?php
namespace App\Services;

use App\Models\{Channel, Setting, Template};

/**
 * AI lead automation: first-touch + follow-up messages for NEW EduPortal leads, handed over to the AI agent (n8n) once the lead replies.
 *
 * Safety model (every rule is re-checked immediately before each send; nothing is trusted from when the step was scheduled):
 *  - OFF by default. Needs: switched on + an admin's consent confirmation + an active WhatsApp number + at least one configured step.
 *  - Only NEW leads: created after automation was switched on, younger than "max age" (default 24 h), status "new", brand-new contact
 *    (no earlier messages), imported by a webhook / incremental sync — never by the initial import or a retry. Old leads are recorded as
 *    "skipped: historical_lead" and never messaged. A step that is more than 20 h overdue is skipped, never sent late in a burst.
 *  - Business-initiated messages are APPROVED TEMPLATES only (WhatsApp policy); free text is only ever sent by the AI inside the 24-hour
 *    window after the customer writes, through the existing n8n reply path. This class sends no free text.
 *  - Stops on: customer reply (any message), opt-out keyword, human takeover (conversation paused / an agent wrote), human-request keyword,
 *    conversation resolved, lead no longer "new" or archived in EduPortal, automation / AI switched off, channel changed.
 *  - No duplicates: UNIQUE(source, external_id, step) + an atomic claim; an interrupted send is never retried.
 *  - The global switches (Automation Settings → automation on, AI auto-reply on) are honoured; business hours optionally.
 */
final class LeadAutomationService
{
    public const SOURCE = 'eduportal';
    public const LANGS = ['en' => 'English', 'ur' => 'Urdu (اردو)', 'roman' => 'Roman Urdu'];
    public const MAX_STEPS = 4;
    public const MAX_LATE_HOURS = 20;
    public const MIN_GAP_HOURS = 12;
    public const TOKENS = ['name' => 'Customer name', 'institute' => 'Institute name'];

    // ---- configuration ---------------------------------------------------------------------------------------------------
    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try { $ok = (int)db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('lead_followups','contact_optouts')")->fetchColumn() === 2; }
            catch (\Throwable) { $ok = false; }
        }
        return $ok;
    }

    /** @return list<array{delay:float,variants:array<string,int>,vars:list<string>}> */
    public static function steps(): array
    {
        $raw = json_decode(Setting::get('lead_ai_schedule', '[]'), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $s) {
            if (!is_array($s)) continue;
            $v = [];
            foreach (self::LANGS as $k => $_) if (!empty($s['variants'][$k]) && (int)$s['variants'][$k] > 0) $v[$k] = (int)$s['variants'][$k];
            if (!$v) continue;
            $vars = array_values(array_filter((array)($s['vars'] ?? []), fn($t) => isset(self::TOKENS[$t])));
            $out[] = ['delay' => max(0.0, min(720.0, (float)($s['delay'] ?? 0))), 'variants' => $v, 'vars' => $vars];
            if (count($out) >= self::MAX_STEPS) break;
        }
        return $out;
    }

    public static function channelId(): int { return (int)Setting::get('lead_ai_channel_id', '0'); }
    public static function maxAgeHours(): int { return max(1, min(168, (int)Setting::get('lead_ai_max_age_hours', '24'))); }
    public static function defaultLang(): string { $l = Setting::get('lead_ai_default_lang', 'en'); return isset(self::LANGS[$l]) ? $l : 'en'; }

    /** Why automation cannot send right now, or null when it is fully configured and on. */
    public static function inactiveReason(): ?string
    {
        if (!self::ready()) return 'migration_missing';
        if (Setting::get('lead_ai_enabled', '0') !== '1') return 'disabled';
        if (Setting::get('lead_ai_consent', '0') !== '1') return 'no_consent';
        if (Setting::get('lead_ai_since', '') === '') return 'no_start_time';
        if (!self::steps()) return 'no_steps';
        $ch = self::channelId() ? Channel::find(self::channelId()) : null;
        if (!$ch || ($ch['status'] ?? '') !== 'active') return 'channel_unavailable';
        return null;
    }

    /** Global switches owned by Automation Settings: while off nothing automatic goes out (scheduled steps simply wait). */
    private static function globalsOn(): bool
    {
        return Setting::get('automation_enabled', '1') === '1' && N8nService::aiSwitchOn();
    }

    // ---- scheduling (called by the importers) ---------------------------------------------------------------------------------
    /**
     * @param array $lead   the EduPortal lead as received (id, status, archived, created_at, …)
     * @param array $res    LeadImportService::import() result {result, contact_id}
     * @param string $origin webhook | incremental | initial | retry | single — only the first two can ever start automation
     */
    public static function onImported(array $lead, array $res, string $origin): void
    {
        try {
            if (!in_array($origin, ['webhook', 'incremental'], true) || self::inactiveReason() !== null) return;
            $contactId = (int)($res['contact_id'] ?? 0); $ext = (string)(int)($lead['id'] ?? 0);
            if ($contactId < 1 || $ext === '0' || !in_array($res['result'] ?? '', ['created', 'linked'], true)) return;
            if (self::exists($ext)) return;                                        // already decided for this lead

            $created = (int)strtotime((string)($lead['created_at'] ?? ''));
            $since = (int)strtotime(Setting::get('lead_ai_since'));
            $why = null;
            if (($res['result'] ?? '') === 'linked' || self::hasMessages($contactId)) $why = 'existing_customer';
            elseif (!empty($lead['archived'])) $why = 'archived';
            elseif (($lead['status'] ?? 'new') !== 'new') $why = 'lead_not_new';
            elseif ($created <= 0 || time() - $created > self::maxAgeHours() * 3600) $why = 'historical_lead';
            elseif ($created < $since) $why = 'before_automation_enabled';
            elseif (self::optedOut($contactId)) $why = 'opted_out';

            $now = date('Y-m-d H:i:s'); $ins = db()->prepare('INSERT IGNORE INTO lead_followups (source,external_id,contact_id,step,kind,channel_id,scheduled_at,status,reason,created_at,cancelled_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            if ($why !== null) { $ins->execute([self::SOURCE, $ext, $contactId, 0, 'intro', self::channelId(), $now, 'skipped', $why, $now, $now]); return; }
            foreach (self::steps() as $i => $s) {
                $ins->execute([self::SOURCE, $ext, $contactId, $i, $i === 0 ? 'intro' : 'followup', self::channelId(), date('Y-m-d H:i:s', $created + (int)round($s['delay'] * 3600)), 'scheduled', null, $now, null]);
            }
        } catch (\Throwable $e) {
            log_error('lead automation schedule failed: ' . $e->getMessage());        // never break an import
        }
    }

    private static function exists(string $ext): bool
    {
        $st = db()->prepare('SELECT 1 FROM lead_followups WHERE source=? AND external_id=? LIMIT 1'); $st->execute([self::SOURCE, $ext]);
        return (bool)$st->fetchColumn();
    }

    private static function hasMessages(int $contactId): bool
    {
        $st = db()->prepare('SELECT 1 FROM messages WHERE contact_id=? LIMIT 1'); $st->execute([$contactId]);
        return (bool)$st->fetchColumn();
    }

    public static function optedOut(int $contactId): bool
    {
        $st = db()->prepare('SELECT 1 FROM contact_optouts WHERE contact_id=?'); $st->execute([$contactId]);
        return (bool)$st->fetchColumn();
    }

    // ---- stopping ----------------------------------------------------------------------------------------------------------------
    public static function cancelScheduled(int $contactId, string $reason): int
    {
        $st = db()->prepare("UPDATE lead_followups SET status='cancelled', reason=?, cancelled_at=NOW() WHERE contact_id=? AND status='scheduled'");
        $st->execute([mb_substr($reason, 0, 60), $contactId]);
        return $st->rowCount();
    }

    public static function cancelAll(string $reason): int
    {
        $st = db()->prepare("UPDATE lead_followups SET status='cancelled', reason=?, cancelled_at=NOW() WHERE source=? AND status='scheduled'");
        $st->execute([mb_substr($reason, 0, 60), self::SOURCE]);
        return $st->rowCount();
    }

    /** A person takes the lead over from the contact page: stop the schedule, keep the AI out of the chat, assign it. @return ?int conversation id */
    /** @param ?int $conversationId the conversation to take over (the caller has already checked the user may see it); null = the contact's newest, as before */
    public static function handover(int $contactId, int $userId, ?int $conversationId = null): ?int
    {
        self::cancelScheduled($contactId, 'handover');
        if ($conversationId !== null) $conv = $conversationId;
        else {
            $st = db()->prepare('SELECT id FROM conversations WHERE contact_id=? ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 1'); $st->execute([$contactId]);
            $conv = (int)$st->fetchColumn();
        }
        if ($conv < 1) return null;
        N8nService::pauseAi($conv, 'handover');
        ConversationService::assign($conv, $userId, $userId, false);
        return $conv;
    }

    // ---- keyword detection -------------------------------------------------------------------------------------------------------
    /** @return list<string> */
    private static function keywords(string $key): array
    {
        return array_values(array_filter(array_map(fn($k) => mb_strtolower(trim($k)), explode(',', Setting::get($key))), fn($k) => $k !== ''));
    }

    private static function norm(string $t): string { return trim(preg_replace('/[\s\p{P}]+/u', ' ', mb_strtolower($t)) ?? ''); }

    /** Opt-out: the whole (short) message is the keyword, or starts with it ("STOP", "stop messages please"). */
    public static function isOptOut(string $text): bool
    {
        $t = self::norm($text);
        if ($t === '' || mb_strlen($t) > 60) return false;
        foreach (self::keywords('lead_ai_optout_keywords') as $k) {
            $k = self::norm($k);
            if ($k !== '' && ($t === $k || str_starts_with($t, $k . ' '))) return true;
        }
        return false;
    }

    /** Human request: a (short) message that contains one of the keywords as a word. */
    public static function isHandoverRequest(string $text): bool
    {
        $t = self::norm($text);
        if ($t === '' || mb_strlen($t) > 160) return false;
        foreach (self::keywords('lead_ai_handover_keywords') as $k) {
            $k = self::norm($k);
            if ($k !== '' && preg_match('/(^| )' . preg_quote($k, '/') . '( |$)/u', $t)) return true;
        }
        return false;
    }

    /** React to what customers wrote since the last run (cursor in settings). Only contacts with a lead schedule are looked at. */
    public static function scanInbound(): void
    {
        $cur = Setting::get('lead_ai_scan_msg_id');
        $max = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM messages')->fetchColumn();
        if ($cur === '') { Setting::set(['lead_ai_scan_msg_id' => (string)$max]); return; }   // first run: never look at history
        $rows = db()->prepare("SELECT m.id, m.contact_id, m.conversation_id, m.message_type, m.message_body FROM messages m
            WHERE m.id>? AND m.id<=? AND m.direction='in' AND EXISTS (SELECT 1 FROM lead_followups f WHERE f.contact_id=m.contact_id AND f.status IN ('scheduled','sent'))
            ORDER BY m.id LIMIT 500");
        $rows->execute([(int)$cur, $max]);
        $list = $rows->fetchAll(); $last = $max;
        if (count($list) >= 500) $last = (int)end($list)['id'];
        foreach ($list as $m) {
            $cid = (int)$m['contact_id']; $conv = (int)$m['conversation_id']; $text = $m['message_type'] === 'text' ? (string)$m['message_body'] : '';
            if ($text !== '' && self::isOptOut($text)) {
                db()->prepare('INSERT IGNORE INTO contact_optouts (contact_id,reason,created_at) VALUES (?,?,NOW())')->execute([$cid, 'keyword']);
                self::cancelScheduled($cid, 'opted_out');
                N8nService::pauseAi($conv, 'opted_out');
            } elseif ($text !== '' && self::isHandoverRequest($text)) {
                self::cancelScheduled($cid, 'human_requested');
                N8nService::pauseAi($conv, 'human_requested');
                db()->prepare("UPDATE conversations SET follow_up_at=COALESCE(follow_up_at, NOW()), follow_up_reason=COALESCE(follow_up_reason, 'Customer asked for a person') WHERE id=?")->execute([$conv]);
            } else {
                self::cancelScheduled($cid, 'customer_replied');
            }
        }
        Setting::set(['lead_ai_scan_msg_id' => (string)$last]);
    }

    // ---- sending (cron) -------------------------------------------------------------------------------------------------------------
    /** @return int messages sent */
    public static function runDue(int $max = 30): int
    {
        if (!self::ready()) return 0;
        self::scanInbound();
        db()->exec("UPDATE lead_followups SET status='failed', reason='interrupted', error_message='Interrupted while sending — not retried, to avoid a duplicate message.' WHERE status='sending' AND locked_at < NOW() - INTERVAL 15 MINUTE");
        $ids = db()->query("SELECT id FROM lead_followups WHERE source='" . self::SOURCE . "' AND status='scheduled' AND scheduled_at<=NOW() ORDER BY scheduled_at, id LIMIT " . max(1, (int)$max))->fetchAll(\PDO::FETCH_COLUMN);
        $n = 0;
        foreach ($ids as $id) if (self::sendOne((int)$id)) $n++;
        return $n;
    }

    private static function sendOne(int $id): bool
    {
        $c = db()->prepare("UPDATE lead_followups SET status='sending', locked_at=NOW(), attempts=attempts+1 WHERE id=? AND status='scheduled'");
        $c->execute([$id]);
        if ($c->rowCount() !== 1) return false;
        $q = db()->prepare('SELECT * FROM lead_followups WHERE id=?'); $q->execute([$id]); $row = $q->fetch();
        try {
            [$action, $reason, $tpl] = self::verdict($row);
            if ($action === 'wait') { db()->prepare("UPDATE lead_followups SET status='scheduled', locked_at=NULL, attempts=attempts-1 WHERE id=?")->execute([$id]); return false; }
            if ($action !== 'send') { self::settle($id, $action === 'skip' ? 'skipped' : 'cancelled', $reason); return false; }
            return self::deliver($row, $tpl);
        } catch (\Throwable $e) {
            self::settle($id, 'failed', 'error', redact_secrets($e->getMessage()));
            log_error("lead follow-up $id failed: " . redact_secrets($e->getMessage()));
            return false;
        }
    }

    private static function settle(int $id, string $status, string $reason, ?string $error = null): void
    {
        db()->prepare("UPDATE lead_followups SET status=?, reason=?, error_message=?, locked_at=NULL, cancelled_at=IF(? IN ('cancelled','skipped'), NOW(), cancelled_at) WHERE id=?")
            ->execute([$status, mb_substr($reason, 0, 60), $error !== null ? mb_substr(mask_pii($error), 0, 300) : null, $status, $id]);
    }

    /**
     * The single place that decides whether a message may go out NOW.
     * @return array{0:string,1:string,2:?array} [send|wait|cancel|skip, reason, template]
     */
    private static function verdict(array $row): array
    {
        $contact = (int)$row['contact_id'];
        if (($why = self::inactiveReason()) !== null) return ['cancel', 'automation_' . $why, null];
        if ((int)$row['channel_id'] !== self::channelId()) return ['cancel', 'channel_changed', null];
        if (!self::globalsOn()) return ['wait', 'global_switch_off', null];
        if (time() - (int)strtotime((string)$row['scheduled_at']) > self::MAX_LATE_HOURS * 3600) return ['skip', 'overdue', null];

        $l = db()->prepare('SELECT lead_status, archived FROM external_leads WHERE source=? AND external_id=?'); $l->execute([self::SOURCE, $row['external_id']]);
        $lead = $l->fetch();
        if (!$lead || (int)$lead['archived'] === 1) return ['cancel', 'lead_archived', null];
        if (($lead['lead_status'] ?? 'new') !== 'new') return ['cancel', 'lead_status_' . preg_replace('/[^a-z_]/', '', (string)$lead['lead_status']), null];
        if (self::optedOut($contact)) return ['cancel', 'opted_out', null];

        $r = db()->prepare("SELECT 1 FROM messages WHERE contact_id=? AND direction='in' AND created_at >= ? LIMIT 1"); $r->execute([$contact, $row['created_at']]);
        if ($r->fetchColumn()) return ['cancel', 'customer_replied', null];
        $h = db()->prepare("SELECT cv.ai_paused, cv.status FROM conversations cv WHERE cv.contact_id=?"); $h->execute([$contact]);
        foreach ($h->fetchAll() as $cv) {
            if ((int)$cv['ai_paused'] === 1) return ['cancel', 'human_took_over', null];
            if ($cv['status'] === 'closed') return ['cancel', 'conversation_resolved', null];
        }
        $a = db()->prepare("SELECT 1 FROM messages WHERE contact_id=? AND direction='out' AND sender_type='agent' LIMIT 1"); $a->execute([$contact]);
        if ($a->fetchColumn()) return ['cancel', 'human_took_over', null];

        if (Setting::get('lead_ai_business_hours', '1') === '1' && !AutomationService::withinBusinessHours()) return ['wait', 'outside_business_hours', null];
        $g = db()->prepare("SELECT 1 FROM messages WHERE contact_id=? AND direction='out' AND sender_type='automation' AND created_at > NOW() - INTERVAL " . self::MIN_GAP_HOURS . ' HOUR LIMIT 1'); $g->execute([$contact]);
        if ($g->fetchColumn()) return ['wait', 'min_gap', null];

        $step = self::steps()[(int)$row['step']] ?? null;
        if (!$step) return ['cancel', 'schedule_changed', null];
        $lang = self::defaultLang();
        $tid = $step['variants'][$lang] ?? $step['variants']['en'] ?? reset($step['variants']);
        $tpl = $tid ? Template::find((int)$tid) : null;
        if (!$tpl || (int)$tpl['channel_id'] !== self::channelId() || $tpl['status'] !== 'APPROVED' || (int)$tpl['is_hidden'] !== 0 || !Template::analyse($tpl['components_json'] ?? null)['supported']
            || (int)$tpl['param_count'] !== count($step['vars'])) return ['skip', 'template_unavailable', null];
        return ['send', '', $tpl + ['_vars' => $step['vars']]];
    }

    private static function deliver(array $row, array $tpl): bool
    {
        $contactId = (int)$row['contact_id']; $channelId = (int)$row['channel_id'];
        $ct = db()->prepare('SELECT wa_id, name, notes FROM contacts WHERE id=?'); $ct->execute([$contactId]); $contact = $ct->fetch();
        $lead = self::leadFields((string)$contact['notes'], $row['external_id']);
        $val = ['name' => $lead['contact'] ?? ($contact['name'] ?: ''), 'institute' => $lead['institute'] ?? ''];
        $fallback = ['name' => 'there', 'institute' => 'your institute'];
        $params = array_map(fn($t) => trim((string)$val[$t]) !== '' ? trim((string)$val[$t]) : $fallback[$t], $tpl['_vars']);
        $params = WhatsAppService::validateTemplate($tpl['name'], $tpl['language'], $params, (int)$tpl['param_count']);
        $body = Template::render($tpl['body'], $params);

        $convId = (new ConversationService())->upsertConversation($channelId, $contactId);
        $pdo = db();
        $pdo->prepare("INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,is_auto,sender_type) VALUES (?,?,?,'out','template',?,'pending',1,'automation')")
            ->execute([$convId, $channelId, $contactId, $body]);
        $mid = (int)$pdo->lastInsertId();
        try {
            $wamid = Channel::service($channelId)->sendTemplateMessage((string)$contact['wa_id'], $tpl['name'], $tpl['language'], $params, (int)$tpl['param_count']);
        } catch (\Throwable $e) {
            ConversationService::markFailed($mid, $e->getMessage());
            self::settle((int)$row['id'], 'failed', 'send_failed', redact_secrets($e->getMessage()));
            log_error("lead follow-up {$row['id']} send failed: " . redact_secrets($e->getMessage()));
            AiAgentService::recordFromSource('lead_followup', 'followup:' . $row['id'], ['title' => ((int)$row['step'] === 0 ? 'First message to ' : 'Follow-up #' . (int)$row['step'] . ' to ') . ($val['name'] ?: '+' . $contact['wa_id']),
                'kind' => 'followup', 'status' => 'failed', 'conversation_id' => $convId, 'error' => $e->getMessage(), 'refs' => [['lead_followup', $row['id']], ['inbox_message', $mid]]]);
            return false;
        }
        try {
            db_transaction(function () use ($pdo, $mid, $wamid, $convId, $body, $row, $tpl) {
                ConversationService::markSent($mid, $wamid);
                $pdo->prepare('UPDATE conversations SET last_message_at=NOW(), last_message_preview=? WHERE id=?')->execute([ConversationService::preview('template', $body), $convId]);
                $pdo->prepare("UPDATE lead_followups SET status='sent', reason=NULL, message_id=?, template_name=?, language=?, sent_at=NOW(), locked_at=NULL WHERE id=?")->execute([$mid, $tpl['name'], $tpl['language'], $row['id']]);
            });
        } catch (\Throwable $e) {      // the customer already has it: never leave the row in a state that could send again
            log_error('lead follow-up bookkeeping failed: ' . $e->getMessage());
            try { $pdo->prepare("UPDATE lead_followups SET status='sent', message_id=?, sent_at=NOW(), locked_at=NULL WHERE id=?")->execute([$mid, $row['id']]); } catch (\Throwable) {}
        }
        AiAgentService::recordFromSource('lead_followup', 'followup:' . $row['id'], ['title' => ((int)$row['step'] === 0 ? 'First message to ' : 'Follow-up #' . (int)$row['step'] . ' to ') . ($val['name'] ?: '+' . $contact['wa_id']),
            'kind' => 'followup', 'status' => 'completed', 'conversation_id' => $convId, 'input' => 'Template ' . $tpl['name'], 'output' => $body,
            'refs' => [['lead_followup', $row['id']], ['inbox_message', $mid], ['whatsapp_message', $wamid]]]);
        if ((int)$row['step'] === 0) N8nService::enqueueLead($convId, $contactId, $mid, self::SOURCE, (string)$row['external_id']);   // optional, default off; see N8nService::enqueueLead
        RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'out']);
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'channel_id' => $channelId]);
        return true;
    }

    // ---- context for the AI agent --------------------------------------------------------------------------------------------------
    /** Lines of the marked EduPortal block in contacts.notes → ['institute'=>…, 'contact'=>…, 'designation'=>…, 'students'=>…, 'status'=>…, 'source'=>…] */
    public static function leadFields(string $notes, string $externalId): array
    {
        if (!preg_match('/--- EduPortal lead #' . preg_quote($externalId, '/') . ' ---\n(.*?)\n--- end EduPortal lead #' . preg_quote($externalId, '/') . ' ---/s', $notes, $m)) return [];
        $out = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^(Institute|Contact|Designation|Students|Status|Source): (.*)$/', $line, $k)) $out[strtolower($k[1])] = trim($k[2]);
        }
        return $out;
    }

    /**
     * What the AI agent should know about a lead contact (added to message events sent to n8n; null for ordinary contacts):
     * which agent profile to use for this lead source, the product knowledge to load, the language, and the lead's own details.
     */
    public static function contextFor(int $contactId): ?array
    {
        if (!LeadImportService::ready()) return null;
        $st = db()->prepare('SELECT el.source, el.external_id, el.lead_status, el.archived, ct.notes FROM external_leads el JOIN contacts ct ON ct.id=el.contact_id WHERE el.contact_id=? ORDER BY el.id LIMIT 1');
        $st->execute([$contactId]);
        $r = $st->fetch();
        if (!$r || !isset(LeadImportService::SOURCES[$r['source']])) return null;
        $s = $r['source'];
        $ctx = [
            'source' => $s, 'source_label' => LeadImportService::label($s), 'external_lead_id' => $r['external_id'], 'lead_status' => $r['lead_status'], 'archived' => (bool)$r['archived'],
            'agent_profile' => Setting::get("lead_ai_agent_$s") ?: null,
            'knowledge_key' => Setting::get("lead_ai_knowledge_key_$s") ?: null,
            'knowledge' => ($k = trim(Setting::get("lead_ai_knowledge_text_$s"))) !== '' ? mb_substr($k, 0, 4000) : null,
            'language' => self::defaultLang(), 'languages' => array_keys(self::LANGS),
            'details' => self::leadFields((string)$r['notes'], (string)$r['external_id']),
        ];
        if (self::ready()) {
            $f = db()->prepare("SELECT COUNT(*) total, COALESCE(SUM(status='sent'),0) sent, COALESCE(SUM(status='scheduled'),0) pending FROM lead_followups WHERE contact_id=?"); $f->execute([$contactId]);
            $x = $f->fetch();
            $ctx['automation'] = ['messages_sent' => (int)$x['sent'], 'follow_ups_pending' => (int)$x['pending'], 'opted_out' => self::optedOut($contactId)];
        }
        return $ctx;
    }

    // ---- reporting ------------------------------------------------------------------------------------------------------------------
    public static function history(int $limit = 30, ?int $contactId = null): array
    {
        if (!self::ready()) return [];
        $sql = 'SELECT f.*, c.name AS contact_name FROM lead_followups f JOIN contacts c ON c.id=f.contact_id' . ($contactId ? ' WHERE f.contact_id=' . (int)$contactId : '') . ' ORDER BY f.id DESC LIMIT ' . max(1, min(200, $limit));
        return db()->query($sql)->fetchAll();
    }

    /** @return array<string,int> status → count */
    public static function counts(): array
    {
        if (!self::ready()) return [];
        return array_map('intval', db()->query("SELECT status, COUNT(*) FROM lead_followups WHERE source='" . self::SOURCE . "' GROUP BY status")->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
