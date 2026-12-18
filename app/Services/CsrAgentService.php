<?php
namespace App\Services;

/**
 * CSR Agent — the PHP side of the customer service assistant.
 *
 * The conversation itself (understanding Urdu / Roman Urdu / English, deciding what to say) is done by Claude inside the existing n8n Master
 * AI Automation. This class gives that workflow what it must NOT make up or guess, through the existing authenticated endpoint
 * POST /api/n8n/action:
 *
 *   csr_knowledge   approved company knowledge only (search). Nothing found = the AI must say so and escalate.
 *   csr_context     the recent turns of ONE conversation + whether the AI may answer now (pause / human takeover) + what was already answered.
 *   csr_record      the classification of an answer (intent, complaint / technical, language, outcome) for history and reporting.
 *   escalate        (already existed) hand the chat to a human and pause the AI.
 *
 * Nothing here sends a message, calls Claude or n8n, or changes who owns a conversation.
 */
class CsrAgentService
{
    public const CATEGORIES = ['general', 'company', 'software', 'troubleshooting', 'pricing', 'policy', 'contact'];
    public const LANGS = ['any', 'en', 'ur', 'roman'];
    public const INTENTS = ['greeting', 'company_info', 'software_question', 'troubleshooting', 'pricing_question', 'complaint', 'technical_issue', 'request_human', 'follow_up', 'thanks', 'out_of_scope', 'other'];
    public const KINDS = ['general', 'complaint', 'technical', 'billing', 'other'];
    public const OUTCOMES = ['answered', 'asked_followup', 'escalated', 'no_knowledge'];
    public const REPLY_LANGS = ['en', 'ur', 'roman_ur', 'mixed', 'unknown'];

    private static ?bool $ready = null;
    /** words that carry no meaning for matching (English, Roman Urdu, Urdu) */
    private const STOP = ['the', 'is', 'are', 'a', 'an', 'of', 'to', 'in', 'on', 'for', 'and', 'or', 'do', 'does', 'what', 'how', 'can', 'i', 'my', 'me', 'you', 'your', 'it', 'this', 'that',
        'hai', 'hain', 'ka', 'ki', 'ke', 'ko', 'se', 'me', 'mein', 'main', 'kya', 'kaise', 'kis', 'aur', 'ya', 'to', 'ap', 'aap', 'hum', 'mera', 'meri', 'koi', 'bhi',
        'ہے', 'ہیں', 'کا', 'کی', 'کے', 'کو', 'سے', 'میں', 'کیا', 'اور', 'یا', 'آپ', 'ہم', 'میرا', 'میری', 'کوئی', 'بھی'];

    public static function ready(): bool
    {
        if (self::$ready !== null) return self::$ready;
        try { db()->query('SELECT 1 FROM csr_knowledge LIMIT 1'); db()->query('SELECT 1 FROM csr_interactions LIMIT 1'); return self::$ready = true; }
        catch (\Throwable) { return self::$ready = false; }
    }

    // ------------------------------------------------------------------ knowledge (people write, a different person approves)
    public static function knowledge(?string $status = null): array
    {
        if (!self::ready()) return [];
        $sql = 'SELECT k.*, cu.name AS created_by_name, uu.name AS updated_by_name, au.name AS approved_by_name FROM csr_knowledge k
                LEFT JOIN users cu ON cu.id=k.created_by LEFT JOIN users uu ON uu.id=k.updated_by LEFT JOIN users au ON au.id=k.approved_by'
             . ($status ? ' WHERE k.status=?' : '') . " ORDER BY FIELD(k.status,'draft','approved','archived'), k.category, k.title";
        $st = db()->prepare($sql); $st->execute($status ? [$status] : []);
        return $st->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $st = db()->prepare('SELECT * FROM csr_knowledge WHERE id=?'); $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Create (draft) or edit. Editing an approved entry returns it to draft: the new wording must be approved again. */
    public static function save(?int $id, array $f, int $userId): int
    {
        if (!self::ready()) throw new \InvalidArgumentException('Needs migration 030_csr_agent. Run the migration first.');
        $clean = fn(string $k, int $max) => trim(mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)($f[$k] ?? '')) ?? '', 0, $max));
        $title = $clean('title', 160); $body = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)($f['body'] ?? '')) ?? '');
        $keywords = $clean('keywords', 600); $source = $clean('source_ref', 200);
        $cat = (string)($f['category'] ?? 'general'); $lang = (string)($f['lang'] ?? 'any');
        if (mb_strlen($title) < 3) throw new \InvalidArgumentException('Give the entry a short title (at least 3 characters).');
        if (mb_strlen($body) < 10) throw new \InvalidArgumentException('Write the approved answer (at least 10 characters).');
        if (mb_strlen($body) > 4000) throw new \InvalidArgumentException('The answer is too long (max 4000 characters). Split it into several entries.');
        if (!in_array($cat, self::CATEGORIES, true)) throw new \InvalidArgumentException('Choose a valid category.');
        if (!in_array($lang, self::LANGS, true)) throw new \InvalidArgumentException('Choose a valid language.');
        $topic = (string)($f['topic'] ?? '');
        if ($topic !== '' && !array_key_exists($topic, CsrStarterKnowledge::TOPICS)) throw new \InvalidArgumentException('Choose a valid topic.');
        foreach ([$title, $body, $keywords, $source] as $t) if (redact_secrets($t) !== $t) throw new \InvalidArgumentException('This text looks like it contains a password, key or token. Knowledge entries are shown to customers: remove it.');
        if ($id === null) {
            db()->prepare("INSERT INTO csr_knowledge (title,category,lang,keywords,body,source_ref,status,version,created_by,updated_by,created_at,updated_at) VALUES (?,?,?,?,?,?, 'draft',1,?,?,NOW(),NOW())")
                ->execute([$title, $cat, $lang, $keywords, $body, $source ?: null, $userId ?: null, $userId ?: null]);
            $id = (int)db()->lastInsertId();
            self::setTopic($id, $topic);
            AuditService::log('csr.knowledge_create', 'csr_knowledge', $id, mb_substr($title, 0, 120));
            return $id;
        }
        $old = self::find($id);
        if (!$old) throw new \InvalidArgumentException('Entry not found.');
        if ($old['status'] === 'archived') throw new \InvalidArgumentException('An archived entry cannot be edited.');
        self::setTopic($id, $topic); // the topic is a filing label, not wording: changing it does not need a new approval
        $changed = $old['title'] !== $title || $old['body'] !== $body || $old['keywords'] !== $keywords || $old['category'] !== $cat || $old['lang'] !== $lang || (string)$old['source_ref'] !== $source;
        if (!$changed) return $id;
        db()->prepare("UPDATE csr_knowledge SET title=?,category=?,lang=?,keywords=?,body=?,source_ref=?,status='draft',version=version+1,updated_by=?,approved_by=NULL,approved_at=NULL,updated_at=NOW() WHERE id=?")
            ->execute([$title, $cat, $lang, $keywords, $body, $source ?: null, $userId ?: null, $id]);
        AuditService::log('csr.knowledge_edit', 'csr_knowledge', $id, ($old['status'] === 'approved' ? 'approved entry changed, back to draft' : 'draft changed'));
        return $id;
    }

    public static function topicReady(): bool
    {
        static $r = null;
        if ($r !== null) return $r;
        try { db()->query('SELECT topic FROM csr_knowledge LIMIT 1'); return $r = true; } catch (\Throwable) { return $r = false; }
    }

    private static function setTopic(int $id, string $topic): void
    {
        if (self::topicReady()) db()->prepare('UPDATE csr_knowledge SET topic=? WHERE id=?')->execute([$topic, $id]);
    }

    /**
     * Which subjects are covered by APPROVED entries. A topic with no approved entry is a gap: the AI will say it does not know and escalate.
     * @return array<string,array{label:string,approved:int,draft:int,needs:string}>
     */
    public static function coverage(): array
    {
        $out = [];
        foreach (CsrStarterKnowledge::TOPICS as $k => [$label, $needs]) $out[$k] = ['label' => $label, 'approved' => 0, 'draft' => 0, 'needs' => $needs];
        if (!self::ready() || !self::topicReady()) return $out;
        foreach (db()->query("SELECT topic, status, COUNT(*) n FROM csr_knowledge WHERE status IN ('approved','draft') AND topic<>'' GROUP BY topic, status")->fetchAll() as $r) {
            if (isset($out[$r['topic']])) $out[$r['topic']][$r['status']] = (int)$r['n'];
        }
        return $out;
    }

    /** Add the starter DRAFTS (see CsrStarterKnowledge). Idempotent per source; never approves anything. @return int entries added */
    public static function importStarter(int $userId): int
    {
        if (!self::ready()) throw new \InvalidArgumentException('Needs migration 030_csr_agent. Run the migration first.');
        $n = 0;
        foreach (CsrStarterKnowledge::drafts() as $d) {
            $ex = db()->prepare('SELECT 1 FROM csr_knowledge WHERE title=? AND source_ref=?'); $ex->execute([$d['title'], $d['source']]);
            if ($ex->fetchColumn()) continue;
            self::save(null, ['title' => $d['title'], 'category' => $d['category'], 'lang' => 'en', 'keywords' => $d['keywords'], 'body' => $d['body'], 'source_ref' => $d['source'], 'topic' => $d['topic']], $userId);
            $n++;
        }
        AuditService::log('csr.knowledge_starter', 'csr_knowledge', null, "$n starter draft(s) added");
        return $n;
    }

    /** Four-eyes: the person who last wrote the entry cannot be the one who approves it. */
    public static function approve(int $id, int $userId): void
    {
        $k = self::find($id);
        if (!$k) throw new \InvalidArgumentException('Entry not found.');
        if ($k['status'] !== 'draft') throw new \InvalidArgumentException('Only a draft can be approved.');
        if ($userId > 0 && (int)$k['updated_by'] === $userId) {
            AuditService::log('csr.knowledge_self_approval_refused', 'csr_knowledge', $id, 'author tried to approve own text');
            throw new SelfApprovalException('You wrote this text, so you cannot approve it. Another administrator must approve it.');
        }
        $u = db()->prepare("UPDATE csr_knowledge SET status='approved', approved_by=?, approved_at=NOW(), updated_at=NOW() WHERE id=? AND status='draft'");
        $u->execute([$userId ?: null, $id]);
        if ($u->rowCount() !== 1) throw new \InvalidArgumentException('This entry was changed a moment ago. Reload and check it again.');
        AuditService::log('csr.knowledge_approve', 'csr_knowledge', $id, 'v' . (int)$k['version']);
    }

    public static function archive(int $id, int $userId): void
    {
        $u = db()->prepare("UPDATE csr_knowledge SET status='archived', updated_by=?, updated_at=NOW() WHERE id=? AND status<>'archived'");
        $u->execute([$userId ?: null, $id]);
        if ($u->rowCount() !== 1) throw new \InvalidArgumentException('Entry not found or already archived.');
        AuditService::log('csr.knowledge_archive', 'csr_knowledge', $id, '');
    }

    /** @return list<string> */
    public static function tokens(string $s): array
    {
        $w = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique(array_filter($w, fn($t) => mb_strlen($t) >= 2 && !in_array($t, self::STOP, true))));
    }

    /**
     * Approved entries that match a question. Matching is on words (any script): keywords weigh 3, title 2, body 1; an entry needs a score of 3+.
     * Drafts and archived entries are never returned.
     */
    public static function search(string $query, int $limit = 3): array
    {
        $q = self::tokens(mb_substr($query, 0, 300));
        $out = ['found' => false, 'entries' => [], 'rules' => 'Answer ONLY from these entries. Do not add prices, features, dates, policies or promises that are not written here. Do not read out internal notes.',
                'if_not_found' => 'Say plainly that you do not have that information, ask at most one short clarifying question, and if it is still unanswered call the escalate action. Never guess.'];
        if (!$q || !self::ready()) return $out;
        $rows = db()->query("SELECT id,title,category,lang,keywords,body,version,approved_at FROM csr_knowledge WHERE status='approved'")->fetchAll();
        $hits = [];
        foreach ($rows as $r) {
            $kw = self::tokens($r['keywords']); $ti = self::tokens($r['title']); $bo = self::tokens($r['body']); $score = 0; $matched = [];
            foreach ($q as $t) {
                if (in_array($t, $kw, true)) { $score += 3; $matched[] = $t; }
                elseif (in_array($t, $ti, true)) { $score += 2; $matched[] = $t; }
                elseif (in_array($t, $bo, true)) { $score += 1; $matched[] = $t; }
            }
            if ($score >= 3) $hits[] = ['score' => $score, 'r' => $r, 'matched' => array_values(array_unique($matched))];
        }
        usort($hits, fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['r']['id'] <=> $b['r']['id']);
        foreach (array_slice($hits, 0, max(1, min(5, $limit))) as $h) {
            $r = $h['r'];
            $out['entries'][] = ['id' => (int)$r['id'], 'title' => $r['title'], 'category' => $r['category'], 'language' => $r['lang'], 'version' => (int)$r['version'],
                'answer' => mb_substr($r['body'], 0, 1500), 'score' => $h['score'], 'matched' => $h['matched']];
        }
        $out['found'] = $out['entries'] !== [];
        return $out;
    }

    // ------------------------------------------------------------------ context for one conversation
    /** @return ?array null when the conversation does not exist */
    public static function context(int $conversationId, int $limit = 12): ?array
    {
        $st = db()->prepare('SELECT cv.id, cv.status, cv.ai_paused, cv.ai_paused_reason, cv.assigned_agent_id, ch.automation_mode, ch.is_active, ct.name AS contact_name
                             FROM conversations cv JOIN whatsapp_channels ch ON ch.id=cv.channel_id JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.id=?');
        $st->execute([$conversationId]); $cv = $st->fetch();
        if (!$cv) return null;
        $limit = max(1, min(30, $limit));
        $m = db()->prepare('SELECT id, direction, message_type, message_body, sender_type, timestamp FROM messages WHERE conversation_id=? ORDER BY id DESC LIMIT ' . $limit);
        $m->execute([$conversationId]);
        $role = ['customer' => 'customer', 'ai' => 'assistant', 'agent' => 'human_agent', 'automation' => 'automatic_rule'];
        $turns = []; $aiRecent = []; $humanSpoke = false;
        foreach (array_reverse($m->fetchAll()) as $r) {
            $who = $role[(string)$r['sender_type']] ?? ($r['direction'] === 'in' ? 'customer' : 'human_agent');
            if ($who === 'human_agent') $humanSpoke = true;
            $text = (string)$r['message_body']; $text = $text !== '' ? redact_secrets(mb_substr($text, 0, 800)) : '[' . $r['message_type'] . ']';
            $turns[] = ['id' => (int)$r['id'], 'from' => $who, 'type' => $r['message_type'], 'text' => $text, 'at' => date('c', strtotime((string)$r['timestamp']))];
            if ($who === 'assistant') $aiRecent[] = mb_substr($text, 0, 300);
        }
        $why = N8nService::aiAllowed(['automation_mode' => $cv['automation_mode'], 'is_active' => $cv['is_active'], 'ai_paused' => $cv['ai_paused']]);
        $prior = [];
        if (self::ready()) {
            $p = db()->prepare('SELECT intent, category, lang, outcome, topic, created_at FROM csr_interactions WHERE conversation_id=? ORDER BY id DESC LIMIT 5'); $p->execute([$conversationId]);
            $prior = array_reverse($p->fetchAll());
        }
        return [
            'conversation_id' => (int)$cv['id'], 'customer_name' => $cv['contact_name'], 'status' => $cv['status'],
            'ai_may_reply' => $why === null, 'ai_blocked_reason' => $why ?? ($cv['ai_paused'] ? $cv['ai_paused_reason'] : null),
            'human_involved' => $cv['assigned_agent_id'] !== null || $humanSpoke, 'turns' => $turns,
            'recent_ai_replies' => array_slice(array_reverse($aiRecent), 0, 3),
            'already_handled' => $prior,
            'guidance' => ($why !== null ? 'Do NOT reply: the AI is not allowed in this conversation (' . $why . '). ' : '') . 'Do not repeat an answer you already gave in recent_ai_replies; refer to it briefly or add only what is new.',
        ];
    }

    // ------------------------------------------------------------------ classification record
    public static function record(array $p): array
    {
        if (!self::ready()) throw new \InvalidArgumentException('Needs migration 030_csr_agent.');
        $conv = (int)($p['conversation_id'] ?? 0);
        $st = db()->prepare('SELECT id FROM conversations WHERE id=?'); $st->execute([$conv]);
        if ($conv < 1 || !$st->fetchColumn()) throw new \InvalidArgumentException('conversation_id: conversation not found');
        $reply = trim((string)($p['reply_id'] ?? ''));
        if ($reply === '' || mb_strlen($reply) > 80) throw new \InvalidArgumentException('reply_id is required (max 80 characters): the same id sent twice is stored once');
        $pick = function (string $k, array $allowed, string $default) use ($p) {
            $v = isset($p[$k]) ? strtolower(trim((string)$p[$k])) : $default;
            if (!in_array($v, $allowed, true)) throw new \InvalidArgumentException("$k must be one of: " . implode(', ', $allowed));
            return $v;
        };
        $intent = $pick('intent', self::INTENTS, 'other'); $cat = $pick('category', self::KINDS, 'general'); $lang = $pick('language', self::REPLY_LANGS, 'unknown'); $out = $pick('outcome', self::OUTCOMES, 'answered');
        $conf = null; if (isset($p['confidence'])) { if (!is_numeric($p['confidence']) || $p['confidence'] < 0 || $p['confidence'] > 100) throw new \InvalidArgumentException('confidence must be 0-100'); $conf = (int)$p['confidence']; }
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($p['knowledge_ids'] ?? [])), fn($i) => $i > 0))), 0, 10);
        $topic = trim(mb_substr(redact_secrets(preg_replace('/\s+/', ' ', (string)($p['topic'] ?? '')) ?? ''), 0, 80));
        $note = trim(mb_substr(redact_secrets(preg_replace('/\s+/', ' ', (string)($p['note'] ?? '')) ?? ''), 0, 300));
        $ins = db()->prepare('INSERT IGNORE INTO csr_interactions (conversation_id,reply_id,intent,category,lang,outcome,confidence,knowledge_ids,topic,note,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())');
        $ins->execute([$conv, $reply, $intent, $cat, $lang, $out, $conf, $ids ? implode(',', $ids) : null, $topic !== '' ? $topic : null, $note !== '' ? $note : null]);
        return ['recorded' => $ins->rowCount() === 1, 'duplicate' => $ins->rowCount() !== 1];
    }

    // ------------------------------------------------------------------ reporting for the page
    public static function summary(int $days = 7): array
    {
        $o = ['total' => 0, 'by_outcome' => [], 'by_category' => [], 'by_lang' => [], 'escalation_rate' => null, 'gaps' => [], 'knowledge' => ['draft' => 0, 'approved' => 0, 'archived' => 0]];
        if (!self::ready()) return $o;
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        foreach (['by_outcome' => 'outcome', 'by_category' => 'category', 'by_lang' => 'lang'] as $k => $col) {
            $st = db()->prepare("SELECT $col k, COUNT(*) n FROM csr_interactions WHERE created_at>=? GROUP BY $col ORDER BY n DESC"); $st->execute([$since]);
            $o[$k] = $st->fetchAll(\PDO::FETCH_KEY_PAIR);
        }
        $o['total'] = array_sum($o['by_outcome']);
        $o['escalation_rate'] = $o['total'] ? (int)round(($o['by_outcome']['escalated'] ?? 0) * 100 / $o['total']) : null;
        $g = db()->prepare("SELECT topic, COUNT(*) n FROM csr_interactions WHERE created_at>=? AND outcome='no_knowledge' AND topic IS NOT NULL GROUP BY topic ORDER BY n DESC LIMIT 8"); $g->execute([$since]);
        $o['gaps'] = $g->fetchAll();
        foreach (db()->query('SELECT status, COUNT(*) n FROM csr_knowledge GROUP BY status')->fetchAll(\PDO::FETCH_KEY_PAIR) as $s => $n) $o['knowledge'][$s] = (int)$n;
        return $o;
    }
}
