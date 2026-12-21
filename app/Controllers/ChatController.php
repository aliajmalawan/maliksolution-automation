<?php
namespace App\Controllers;

use App\Models\{Channel, Conversation, Template};
use App\Services\{AuditService, ConversationService, MediaService};

/** Inbox page + JSON API used by public/assets/js/inbox.js. Every conversation access is channel-scoped. */
class ChatController
{
    /** Thread rows: a message with its (optional) media row and sender name, under the keys inbox.js expects. */
    private const MSG_SELECT = 'SELECT m.id, m.direction, m.message_type AS type, m.message_body AS body, m.status, m.error_message AS error, m.is_auto, m.sender_type,
            m.timestamp AS at_ts, m.media_id, mm.storage_path AS media_path, mm.mime_type AS media_mime, mm.file_name AS media_filename, mm.file_size AS media_size, u.name AS sender
        FROM messages m LEFT JOIN message_media mm ON mm.message_id=m.id LEFT JOIN users u ON u.id=m.sent_by_user_id';
    public function index(): void
    {
        view('inbox/index', [
            'title' => 'Inbox', 'active' => 'inbox', 'fullHeight' => true,
            'channels' => Channel::all(allowed_channel_ids()),
            'me' => auth_user(),
            'openId' => (int)input('c', 0),
            'activeChannel' => active_channel_id(),
            'sources' => \App\Services\LeadImportService::sourcesInUse(), 'source' => \App\Services\LeadImportService::cleanSource(input('source', '')),
            'caps' => [ // drives which controls the inbox shows; the server re-checks every action
                'reply' => can('conversations.reply'), 'attach' => can('conversations.attach'), 'note' => can('conversations.note'),
                'resolve' => can('conversations.resolve'), 'assign' => can('conversations.assign'),
                'delete' => in_array(auth_user()['role'], ['super_admin', 'admin'], true),
            ],
        ]);
    }

    // ---- reads ----------------------------------------------------------------
    public function conversations(): void
    {
        json_out(['ok' => true, 'items' => Conversation::list([
            'filter' => input('filter', 'open'), 'channel_id' => (int)input('channel_id', 0), 'q' => input('q', ''), 'source' => input('source', ''),
        ]), 'unread' => Conversation::totalUnread(), 'counts' => Conversation::counts((int)input('channel_id', 0))]);
    }

    public function unread(): void
    {
        json_out(['ok' => true, 'unread' => Conversation::totalUnread()]);
    }

    /** Messages for one thread. after_id = only newer; before_id = older page. mark_read clears unread. */
    public function messages(): void
    {
        $conv = $this->conv();
        $polling = input('after_id') !== null && input('after_id') !== '';   // incremental refresh of an open thread
        $after = (int)input('after_id', 0);
        $afterNote = (int)input('after_note_id', 0);
        $before = (int)input('before_id', 0);                                  // "load older" page
        $limit = 60;

        $sql = self::MSG_SELECT . ' WHERE m.conversation_id=?';
        $args = [$conv['id']];
        if ($polling) { $sql .= ' AND m.id>?'; $args[] = $after; }
        if ($before) { $sql .= ' AND m.id<?'; $args[] = $before; }
        $sql .= $polling ? ' ORDER BY m.id ASC LIMIT 200' : ' ORDER BY m.id DESC LIMIT ' . ($limit + 1);
        $st = db()->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll();

        $more = false;
        if (!$polling) {
            $more = count($rows) > $limit;
            $rows = array_reverse(array_slice($rows, 0, $limit));
        }

        // Internal notes live in their own table; they are merged into the thread by time.
        $nsql = 'SELECT n.id, n.note, n.created_at, u.name AS sender FROM internal_notes n LEFT JOIN users u ON u.id=n.user_id WHERE n.conversation_id=?';
        $nargs = [$conv['id']];
        if ($polling) { $nsql .= ' AND n.id>?'; $nargs[] = $afterNote; }
        else {
            // a page of history: notes from the same time span as the messages shown (all of them when there is no older page)
            if ($rows && $more) { $nsql .= ' AND n.created_at>=?'; $nargs[] = $rows[0]['at_ts']; }
            if ($before) {
                $bt = db()->prepare('SELECT timestamp FROM messages WHERE id=?'); $bt->execute([$before]);
                $nsql .= ' AND n.created_at<?'; $nargs[] = $bt->fetchColumn() ?: '9999-12-31';
            }
        }
        $st = db()->prepare($nsql . ' ORDER BY n.id ASC LIMIT 200');
        $st->execute($nargs);
        $items = array_map([$this, 'presentMessage'], $rows);
        foreach ($st->fetchAll() as $n) $items[] = $this->presentNote($n);
        usort($items, fn($a, $b) => [$a['at'], (string)$a['id']] <=> [$b['at'], (string)$b['id']]);

        if (input('mark_read') && $conv['unread_count'] > 0) $this->markRead($conv);

        // Status changes on old messages (sent→delivered→read) too: client asks for a refresh of recent ids.
        json_out([
            'ok' => true,
            'conversation' => Conversation::present(Conversation::find($conv['id'])) + ['ai' => \App\Services\N8nService::aiState((int)$conv['id'])],
            'messages' => $items,
            'has_more' => $more,
        ]);
    }

    /** Current status of the newest N outbound messages, so ticks update without reloading the thread. */
    public function statuses(): void
    {
        $conv = $this->conv();
        $st = db()->prepare('SELECT id,status,error_message AS error,wamid FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 40');
        $st->execute([$conv['id']]);
        $items = $st->fetchAll();
        if ($items) { // when each status was reported (from the status history), for the tooltips
            $ids = implode(',', array_map('intval', array_column($items, 'id')));
            $times = [];
            foreach (db()->query("SELECT message_id,status,status_timestamp FROM message_status_logs WHERE message_id IN ($ids)") as $r) {
                $times[$r['message_id']][$r['status']] = $r['status_timestamp'] ? date('c', strtotime($r['status_timestamp'])) : null;
            }
            foreach ($items as &$i) $i['times'] = $times[$i['id']] ?? new \stdClass();
        }
        json_out(['ok' => true, 'items' => $items]);
    }

    public function templates(): void
    {
        $channelId = (int)input('channel_id');
        $this->assertChannel($channelId);
        json_out(['ok' => true, 'items' => Template::forChannel($channelId)]);
    }

    public function agents(): void
    {
        $channelId = (int)input('channel_id');
        $this->assertChannel($channelId);
        // id + name as before; presence / open_chats / unread_chats / available are additive (the same agents, the same rule)
        $teams = db()->query('SELECT id,name FROM teams ORDER BY name')->fetchAll();
        json_out(['ok' => true, 'items' => \App\Services\SupportAssignmentService::eligibleAgents($channelId), 'teams' => $teams]);
    }

    /** Queue size + per-agent workload for the conversations the caller may see. */
    public function workload(): void
    {
        $ch = (int)input('channel_id', 0);
        if ($ch) $this->assertChannel($ch);
        json_out(['ok' => true] + \App\Services\SupportAssignmentService::workload($ch));
    }

    /** Take an unassigned chat for yourself (race-safe; 409 when someone else got it first). */
    public function claim(): void
    {
        $conv = $this->conv();
        $r = \App\Services\SupportAssignmentService::claim($conv, (int)auth_user()['id']);
        if (!$r['ok']) json_out(['ok' => false, 'error' => $r['error'], 'owner' => $r['owner'] ?? null], $r['status']);
        $this->systemNote((int)$conv['id'], 'took this conversation from the queue');
        AuditService::log('conversation.claim', 'conversation', (int)$conv['id'], 'self-assigned from the unassigned queue');
        \App\Services\RealtimePublisher::publish('inbox', ['conversation_id' => (int)$conv['id'], 'channel_id' => (int)$conv['channel_id']]);
        json_out(['ok' => true]);
    }

    /** Who held this conversation and when (only for conversations the caller may open). */
    public function assignments(): void
    {
        $conv = $this->conv();
        json_out(['ok' => true, 'items' => \App\Services\SupportAssignmentService::history((int)$conv['id'])]);
    }

    // ---- sending --------------------------------------------------------------
    public function send(): void
    {
        $conv = $this->conv();
        $text = trim((string)$this->body('text'));
        if ($text === '') json_out(['ok' => false, 'error' => 'Message is empty'], 422);
        if (mb_strlen($text) > 4096) json_out(['ok' => false, 'error' => 'Message too long (max 4096 characters)'], 422);
        $svc = Channel::service((int)$conv['channel_id']);
        if (!ConversationService::windowOpen($conv['last_inbound_at'])) { // window closed: the number's "after 24 hours" template carries the text
            $tpl = \App\Services\OutboundService::fallbackTemplate((int)$conv['channel_id']);
            if (!$tpl) json_out(['ok' => false, 'error' => 'The 24-hour reply window is closed. Send an approved template, or set an "after 24 hours" template under Integrations → WhatsApp.', 'window_closed' => true], 422);
            $params = \App\Services\OutboundService::params($tpl, $text, $conv['contact_name'] ?? null);
            $this->dispatch($conv, 'template', Template::render((string)$tpl['body'], $params), null,
                fn() => $svc->sendTemplateMessage($conv['wa_id'], $tpl['name'], $tpl['language'], $params, (int)$tpl['param_count']));
        }
        $this->dispatch($conv, 'text', $text, null, fn() => $svc->sendTextMessage($conv['wa_id'], $text, $conv['last_inbound_at']));
    }

    public function sendMedia(): void
    {
        if (!can('conversations.reply')) abort(403);
        $conv = $this->conv();
        $this->requireWindow($conv);
        try {
            [$kind, $mime] = MediaService::validateUpload($_FILES['file'] ?? []);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        $file = $_FILES['file'];
        $caption = trim((string)input('caption', ''));
        if ($kind === 'audio' && $caption !== '') json_out(['ok' => false, 'error' => 'WhatsApp audio messages cannot have a caption. Clear the text, or send the text as a separate message.'], 422);
        if (mb_strlen($caption) > 1024) json_out(['ok' => false, 'error' => 'Captions can be at most 1024 characters.'], 422);
        $svc = Channel::service((int)$conv['channel_id']);
        $path = MediaService::storeUpload($file['tmp_name'], $mime, (int)$conv['channel_id']);
        $name = MediaService::safeName($file['name'] ?? '', $mime);

        $this->dispatch($conv, $kind, $caption, ['path' => $path, 'mime' => $mime, 'name' => $name, 'size' => (int)$file['size']], function () use ($svc, $conv, $kind, $file, $mime, $caption, $name) {
            $mediaId = $svc->uploadMedia($file['tmp_name'], $mime);
            return match ($kind) {
                'image' => $svc->sendImageMessage($conv['wa_id'], $mediaId, $conv['last_inbound_at'], $caption),
                'video' => $svc->sendVideoMessage($conv['wa_id'], $mediaId, $conv['last_inbound_at'], $caption),
                'audio' => $svc->sendAudioMessage($conv['wa_id'], $mediaId, $conv['last_inbound_at']),
                default => $svc->sendDocumentMessage($conv['wa_id'], $mediaId, $conv['last_inbound_at'], $caption, $name),
            };
        });
    }

    /** Template message — allowed any time, and the only way to (re)open a conversation outside 24h. */
    public function sendTemplate(): void
    {
        $conv = $this->conv();
        $tpl = Template::find((int)$this->body('template_id'));
        if (!$tpl || (int)$tpl['channel_id'] !== (int)$conv['channel_id'] || $tpl['status'] !== 'APPROVED' || (int)$tpl['is_hidden'] !== 0) {
            json_out(['ok' => false, 'error' => 'Template not available for this number'], 422);
        }
        $an = \App\Models\Template::analyse($tpl['components_json'] ?? null);
        if (!$an['supported']) json_out(['ok' => false, 'error' => 'This template cannot be sent from the inbox: ' . $an['reason'] . '.'], 422);
        $params = array_slice(array_values((array)$this->body('params', [])), 0, (int)$tpl['param_count']);
        try { // name / language / variable count, emptiness, length and forbidden characters
            $params = \App\Services\WhatsAppService::validateTemplate($tpl['name'], $tpl['language'], $params, (int)$tpl['param_count']);
        } catch (\InvalidArgumentException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        $svc = Channel::service((int)$conv['channel_id']);
        $rendered = Template::render($tpl['body'], $params);
        $this->dispatch($conv, 'template', $rendered, null, fn() => $svc->sendTemplateMessage($conv['wa_id'], $tpl['name'], $tpl['language'], $params, (int)$tpl['param_count']));
    }

    public function note(): void
    {
        $conv = $this->conv();
        $text = trim((string)$this->body('text'));
        if ($text === '') json_out(['ok' => false, 'error' => 'Note is empty'], 422);
        db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,?,?)')->execute([$conv['id'], auth_user()['id'], $text]);
        json_out(['ok' => true]);
    }

    /** Start (or reuse) a conversation with a phone number on a given channel. */
    public function start(): void
    {
        $channelId = (int)$this->body('channel_id');
        $this->assertChannel($channelId);
        $wa = preg_replace('/\D/', '', (string)$this->body('phone'));
        if (strlen($wa) < 8 || strlen($wa) > 15) json_out(['ok' => false, 'error' => 'Enter the number in international format, e.g. 923001234567'], 422);
        $svc = new ConversationService();
        $contactId = $svc->upsertContact($wa, trim((string)$this->body('name')) ?: null);
        $convId = $svc->upsertConversation($channelId, $contactId);
        if (conv_scope('x') !== '' && !can('conversations.view_all')) ConversationService::assign($convId, (int)auth_user()['id'], (int)auth_user()['id'], true);
        json_out(['ok' => true, 'id' => $convId]);
    }

    // ---- workflow -------------------------------------------------------------
    public function assign(): void
    {
        $conv = $this->conv();
        $none = '__absent__';

        // Team (optional key)
        $teamId = $this->body('team_id', $none);
        if ($teamId !== $none) {
            $teamId = ($teamId === null || $teamId === '') ? null : (int)$teamId;
            if ($teamId !== null) {
                $st = db()->prepare('SELECT name FROM teams WHERE id=?');
                $st->execute([$teamId]);
                $tname = $st->fetchColumn();
                if ($tname === false) json_out(['ok' => false, 'error' => 'Team not found'], 422);
            }
            db()->prepare('UPDATE conversations SET team_id=? WHERE id=?')->execute([$teamId, $conv['id']]);
            $this->systemNote($conv['id'], $teamId ? "moved to team $tname" : 'removed the team');
            \App\Services\AuditService::log('conversation.team', 'conversation', (int)$conv['id'], $teamId ? "team $tname" : 'cleared');
        }

        // Agent (optional key)
        $agentId = $this->body('agent_id', $none);
        if ($agentId !== $none) {
            $agentId = ($agentId === null || $agentId === '' || $agentId === 'none') ? null : (int)$agentId;
            if ($agentId !== null) {
                if (!\App\Services\SupportAssignmentService::canTake($agentId, (int)$conv['channel_id'])) json_out(['ok' => false, 'error' => 'That agent cannot access this number'], 422);
                if ((int)($conv['agent_id'] ?? 0) === $agentId) json_out(['ok' => true, 'unchanged' => true]);   // already theirs: no duplicate history, note or audit row (a team change in the same call was applied above)
            } elseif (empty($conv['agent_id'])) {
                json_out(['ok' => true, 'unchanged' => true]);   // already unassigned
            }
            $transfer = $agentId !== null && !empty($conv['agent_id']) && (int)$conv['agent_id'] !== $agentId; // handed from one agent to another
            ConversationService::assign((int)$conv['id'], $agentId, (int)auth_user()['id']);
            $verb = $transfer ? 'transferred to ' : 'assigned to ';
            $this->systemNote($conv['id'], $agentId ? $verb . $this->userName($agentId) : 'unassigned');
            if ($transfer && ($why = trim((string)$this->body('note', ''))) !== '') {
                db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,?,?)')
                    ->execute([$conv['id'], auth_user()['id'], 'Transfer note: ' . mb_substr($why, 0, 1000)]);
            }
            \App\Services\AuditService::log($transfer ? 'conversation.transfer' : 'conversation.assign', 'conversation', (int)$conv['id'], $agentId ? 'to ' . $this->userName($agentId) : 'unassigned');
        }
        json_out(['ok' => true]);
    }

    public function setStatus(): void
    {
        $conv = $this->conv();
        $status = (string)$this->body('status');
        if (!in_array($status, ['open', 'pending', 'closed'], true)) json_out(['ok' => false, 'error' => 'Invalid status'], 422);
        // resolved_at / resolved_by feed the reports: set when resolving, cleared on reopen (a pending/open switch keeps them untouched when already open)
        if ($status === 'closed') {
            db()->prepare('UPDATE conversations SET resolved_at=IF(status="closed", resolved_at, NOW()), resolved_by_user_id=IF(status="closed", resolved_by_user_id, ?), status=?, follow_up_at=NULL, follow_up_reason=NULL WHERE id=?')  // resolved_* first: they read the OLD status
                ->execute([auth_user()['id'], $status, $conv['id']]);
        } else {
            db()->prepare('UPDATE conversations SET status=?, resolved_at=NULL, resolved_by_user_id=NULL WHERE id=?')->execute([$status, $conv['id']]);
        }
        $this->systemNote($conv['id'], $status === 'closed' ? 'marked the conversation resolved' : ($conv['status'] === 'closed' ? 'reopened the conversation' : "set the status to $status"));
        \App\Services\AuditService::log('conversation.status', 'conversation', (int)$conv['id'], $status);
        json_out(['ok' => true]);
    }

    /** Permanently purge a conversation and its local history. Contacts and other conversations remain intact. */
    public function deleteConversation(): void
    {
        if (!in_array(auth_user()['role'], ['super_admin', 'admin'], true)) {
            json_out(['ok' => false, 'error' => 'Only Admins and Super Admins can delete conversations.'], 403);
        }
        $conv = $this->conv();
        $pdo = db();
        $paths = db_transaction(function () use ($pdo, $conv) {
            $lock = $pdo->prepare('SELECT id FROM conversations WHERE id=? FOR UPDATE');
            $lock->execute([$conv['id']]);
            if (!$lock->fetchColumn()) return null;

            $st = $pdo->prepare('SELECT mm.storage_path FROM message_media mm JOIN messages m ON m.id=mm.message_id
                                 WHERE m.conversation_id=? AND mm.storage_path IS NOT NULL');
            $st->execute([$conv['id']]);
            $mediaPaths = array_column($st->fetchAll(), 'storage_path');

            $pdo->prepare('DELETE FROM messages WHERE conversation_id=?')->execute([$conv['id']]);
            $del = $pdo->prepare('DELETE FROM conversations WHERE id=?');
            $del->execute([$conv['id']]);
            if ($del->rowCount() !== 1) throw new \RuntimeException('Conversation could not be deleted.');
            return $mediaPaths;
        });
        if ($paths === null) json_out(['ok' => false, 'error' => 'Conversation not found.'], 404);

        $cleanupFailed = false;
        foreach (array_unique($paths) as $relativePath) {
            $absolutePath = MediaService::absolute((string)$relativePath);
            if ($absolutePath && is_file($absolutePath) && !@unlink($absolutePath)) $cleanupFailed = true;
        }
        AuditService::log('conversation.delete', 'conversation', (int)$conv['id'], 'channel ' . (int)$conv['channel_id']);
        \App\Services\RealtimePublisher::publish('inbox', [
            'event' => 'conversation.deleted', 'conversation_id' => (int)$conv['id'], 'channel_id' => (int)$conv['channel_id'],
        ]);
        json_out([
            'ok' => true,
            'warning' => $cleanupFailed ? 'Conversation deleted, but some stored media files could not be removed.' : null,
        ]);
    }

    /**
     * Clear the chat HISTORY only: removes the messages (and their stored media) and the notes shown in the thread,
     * but keeps the conversation itself: contact, channel, assignment, team, status and the 24-hour window (last_inbound_at).
     */
    public function clearMessages(): void
    {
        if (!in_array(auth_user()['role'], ['super_admin', 'admin'], true)) {
            json_out(['ok' => false, 'error' => 'Only Admins and Super Admins can clear chat history.'], 403);
        }
        $conv = $this->conv();
        $pdo = db();
        $result = db_transaction(function () use ($pdo, $conv) {
            $lock = $pdo->prepare('SELECT id FROM conversations WHERE id=? FOR UPDATE');
            $lock->execute([$conv['id']]);
            if (!$lock->fetchColumn()) return null;

            $st = $pdo->prepare('SELECT mm.storage_path FROM message_media mm JOIN messages m ON m.id=mm.message_id
                                 WHERE m.conversation_id=? AND mm.storage_path IS NOT NULL');
            $st->execute([$conv['id']]);
            $paths = array_column($st->fetchAll(), 'storage_path');

            $dm = $pdo->prepare('DELETE FROM messages WHERE conversation_id=?'); $dm->execute([$conv['id']]);   // media rows and status logs cascade
            $pdo->prepare('DELETE FROM internal_notes WHERE conversation_id=?')->execute([$conv['id']]);
            $pdo->prepare("UPDATE conversations SET last_message_preview='', unread_count=0, follow_up_at=NULL, follow_up_reason=NULL WHERE id=?")->execute([$conv['id']]);
            return ['paths' => $paths, 'count' => $dm->rowCount()];
        });
        if ($result === null) json_out(['ok' => false, 'error' => 'Conversation not found.'], 404);

        $cleanupFailed = false;
        foreach (array_unique($result['paths']) as $rel) {
            $abs = MediaService::absolute((string)$rel);
            if ($abs && is_file($abs) && !@unlink($abs)) $cleanupFailed = true;
        }
        $this->systemNote((int)$conv['id'], 'cleared the chat history');   // one visible trace of who emptied the thread
        AuditService::log('conversation.clear', 'conversation', (int)$conv['id'], $result['count'] . ' message(s) removed');
        \App\Services\RealtimePublisher::publish('inbox', ['event' => 'conversation.cleared', 'conversation_id' => (int)$conv['id'], 'channel_id' => (int)$conv['channel_id']]);
        json_out(['ok' => true, 'removed' => $result['count'], 'warning' => $cleanupFailed ? 'Chat cleared, but some stored media files could not be removed.' : null]);
    }
    /** Explicit human takeover ("Take over"): the AI stops answering this conversation until someone resumes it. Assignment alone never does this. */
    public function pauseAi(): void
    {
        $conv = $this->conv();
        \App\Services\N8nService::pauseAi((int)$conv['id'], 'agent_takeover');
        $this->systemNote((int)$conv['id'], 'took over from the AI assistant');
        AuditService::log('conversation.ai_pause', 'conversation', (int)$conv['id']);
        json_out(['ok' => true]);
    }

    /** Release: hand the conversation back to the AI after a takeover (clears the pause; assignment does not matter). */
    public function resumeAi(): void
    {
        $conv = $this->conv();
        if (($deny = \App\Services\HandoverService::resumeDenied($conv, (int)auth_user()['id'], (string)$this->body('confirm', '') === '1')) !== null) json_out($deny[1], $deny[0]);
        \App\Services\N8nService::resumeAi((int)$conv['id']);
        \App\Services\HandoverService::closeResumed();
        $this->systemNote((int)$conv['id'], 'resumed the AI assistant');
        AuditService::log('conversation.ai_resume', 'conversation', (int)$conv['id']);
        json_out(['ok' => true]);
    }

    /** Mark / clear "needs follow-up" on a conversation. */
    public function setFollowUp(): void
    {
        $conv = $this->conv();
        $on = filter_var($this->body('on'), FILTER_VALIDATE_BOOLEAN);
        if ($on && $conv['status'] === 'closed') json_out(['ok' => false, 'error' => 'Reopen the conversation before marking it for follow-up.'], 422);
        if ($on) db()->prepare('UPDATE conversations SET follow_up_at=NOW(), follow_up_reason=? WHERE id=?')->execute(['Marked by ' . auth_user()['name'], $conv['id']]);
        else db()->prepare('UPDATE conversations SET follow_up_at=NULL, follow_up_reason=NULL WHERE id=?')->execute([$conv['id']]);
        $this->systemNote($conv['id'], $on ? 'marked the conversation for follow-up' : 'cleared the follow-up flag');
        \App\Services\AuditService::log('conversation.followup', 'conversation', (int)$conv['id'], $on ? 'on' : 'off');
        json_out(['ok' => true]);
    }

    // ---- media ----------------------------------------------------------------
    /** Authenticated media streaming; files live outside the web root. */
    /** One message's media row, only when the signed-in user may see that conversation (conv_scope keeps agents out of chats that are not theirs, even with a guessed id). */
    private function mediaRow(int $id): array|false
    {
        $st = db()->prepare('SELECT m.id, m.media_id, m.direction, m.channel_id, m.message_type, mm.storage_path AS media_path, mm.mime_type AS media_mime, mm.file_name AS media_filename
                             FROM messages m JOIN conversations cv ON cv.id=m.conversation_id LEFT JOIN message_media mm ON mm.message_id=m.id WHERE m.id=?' . conv_scope('cv'));
        $st->execute([$id]);
        return $st->fetch();
    }

    /** Retry fetching a customer's attachment from Meta (the thread's "Retry" button). Same access rule as media(). */
    public function mediaRetry(): void
    {
        if (!rate_limit('media-retry:' . (int)(auth_user()['id'] ?? 0), 30, 60, $wait)) json_out(['ok' => false, 'error' => 'Too many retries, try again in a moment.'], 429);
        $m = $this->mediaRow((int)input('id'));
        if (!$m) json_out(['ok' => false, 'error' => 'Not found'], 404);
        $abs = MediaService::ensureLocal($m, Channel::find((int)$m['channel_id']));
        if ($abs) json_out(['ok' => true, 'state' => 'ready']);
        json_out(['ok' => false, 'state' => 'failed', 'error' => MediaService::$lastError ?: 'The file could not be downloaded.']);
    }

    public function media(): void
    {
        $m = $this->mediaRow((int)input('id'));
        if (!$m) { http_response_code(404); exit('Not found'); }

        $abs = MediaService::ensureLocal($m, Channel::find((int)$m['channel_id']));
        if (!$abs) { http_response_code(404); exit('Media unavailable'); }

        // Served type = the type verified when the file was stored (never anything the browser could execute).
        $mime = (MediaService::info($m['media_mime'] ?? '') ? strtolower($m['media_mime']) : 'application/octet-stream');
        $inline = MediaService::isInline($mime) && !input('download');
        $name = MediaService::safeName($m['media_filename'] ?: basename($abs), $mime);
        $size = filesize($abs);
        header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        if ($mime !== 'application/pdf') header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox"); // the PDF viewer needs to run
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename=\"$name\"; filename*=UTF-8''" . rawurlencode($name));
        header('Cache-Control: private, max-age=86400');
        header('Accept-Ranges: bytes'); // browsers need this to seek in audio/video
        $start = 0; $end = $size - 1;
        if (preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $r) && ($r[1] !== '' || $r[2] !== '')) {
            if ($r[1] === '') { $start = max(0, $size - (int)$r[2]); } else { $start = (int)$r[1]; if ($r[2] !== '') $end = min($end, (int)$r[2]); }
            if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Length: ' . ($end - $start + 1));
        $fh = fopen($abs, 'rb'); fseek($fh, $start);
        for ($left = $end - $start + 1; $left > 0 && !feof($fh); ) { $chunk = fread($fh, min(8192 * 8, $left)); if ($chunk === false) break; echo $chunk; $left -= strlen($chunk); }
        fclose($fh);
        exit;
    }

    // ---- internals --------------------------------------------------------------
    /**
     * Persist the outgoing message first (so nothing is lost), call WhatsApp, then record the outcome.
     * Replying claims an unassigned conversation for the sender.
     */
    private function dispatch(array $conv, string $type, string $body, ?array $media, callable $send): never
    {
        $st = db()->prepare('SELECT is_active FROM whatsapp_channels WHERE id=?'); $st->execute([$conv['channel_id']]);
        if ((int)$st->fetchColumn() !== 1) json_out(['ok' => false, 'error' => 'This channel is inactive. Reactivate it under WhatsApp Channels to send messages.'], 422);
        $uid = auth_user()['id'];
        $pdo = db();
        // The message (and its media row) is stored BEFORE calling WhatsApp so nothing is lost; no transaction is held open during the HTTP call.
        $mid = (int)db_transaction(function () use ($pdo, $conv, $type, $body, $media, $uid) {
            $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,sent_by_user_id,sender_type) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$conv['id'], $conv['channel_id'], $conv['contact_id'], 'out', $type, $body, 'pending', $uid, 'agent']);
            $id = (int)$pdo->lastInsertId();
            if ($media) {
                $pdo->prepare('INSERT INTO message_media (message_id,file_name,mime_type,file_size,storage_path) VALUES (?,?,?,?,?)')
                    ->execute([$id, $media['name'], $media['mime'], $media['size'] ?? null, $media['path']]);
            }
            return $id;
        });

        try {
            $waId = $send();
            // WhatsApp accepted the message: record its wamid. From here on ONLY webhook events (delivered / read / failed) change the status.
            try {
                db_transaction(function () use ($pdo, $mid, $waId, $type, $body, $conv, $uid) {
                    ConversationService::markSent($mid, $waId);
                    $pdo->prepare('UPDATE conversations SET last_message_at=NOW(), last_message_preview=?, resolved_at=IF(status="closed",NULL,resolved_at), resolved_by_user_id=IF(status="closed",NULL,resolved_by_user_id), status=IF(status="closed","open",status) WHERE id=?')
                        ->execute([ConversationService::preview($type, $body), $conv['id']]);
                    ConversationService::assign((int)$conv['id'], (int)$uid, (int)$uid, true); // replying claims an unassigned chat
                });
            } catch (\Throwable $e) { // the customer already got it: never show it as failed; at least keep the wamid so webhooks can match
                log_error("post-send bookkeeping failed (message $mid): " . $e->getMessage());
                try { $pdo->prepare('UPDATE messages SET wamid=?, status="sent" WHERE id=? AND wamid IS NULL')->execute([$waId, $mid]); } catch (\Throwable $e2) { log_error('wamid save failed: ' . $e2->getMessage()); }
            }
            $ok = true; $err = null;
            if (\App\Services\N8nService::configured()) { // a human answered: the AI stays out until someone resumes it, and n8n is told (agent messages only)
                \App\Services\N8nService::pauseAi((int)$conv['id'], 'agent_reply');
                \App\Services\N8nService::enqueueAgentMessage($mid);
            }
        } catch (\Throwable $e) {
            $err = $e->getMessage();
            ConversationService::markFailed($mid, $err);
            log_error("send failed (conv {$conv['id']}): $err");
            $ok = false;
        }
        \App\Services\RealtimePublisher::publish("conversation.{$conv['id']}", ['event' => 'message.created', 'direction' => 'out']);
        \App\Services\RealtimePublisher::publish('inbox', ['conversation_id' => (int)$conv['id'], 'channel_id' => (int)$conv['channel_id']]);
        $st = $pdo->prepare(self::MSG_SELECT . ' WHERE m.id=?');
        $st->execute([$mid]);
        json_out(['ok' => $ok, 'error' => $err, 'message' => $this->presentMessage($st->fetch())], $ok ? 200 : 502);
    }

    private function requireWindow(array $conv): void
    {
        if (!ConversationService::windowOpen($conv['last_inbound_at'])) {
            json_out(['ok' => false, 'error' => 'The 24-hour reply window is closed. Send an approved template to restart the conversation.', 'window_closed' => true], 422);
        }
    }

    private function markRead(array $conv): void
    {
        $st = db()->prepare('SELECT wamid FROM messages WHERE conversation_id=? AND direction="in" AND status="received" ORDER BY id DESC LIMIT 1');
        $st->execute([$conv['id']]);
        $wamid = $st->fetchColumn();
        db()->prepare('UPDATE conversations SET unread_count=0 WHERE id=?')->execute([$conv['id']]);
        db()->prepare('UPDATE messages SET status="read" WHERE conversation_id=? AND direction="in" AND status="received"')->execute([$conv['id']]);
        if ($wamid) { // blue ticks for the customer
            try { Channel::service((int)$conv['channel_id'])->markRead($wamid); } catch (\Throwable $e) { log_error('markRead: ' . $e->getMessage()); }
        }
    }

    private function systemNote(int $convId, string $what): void
    {
        db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,?,?)')
            ->execute([$convId, auth_user()['id'], auth_user()['name'] . ' ' . $what]);
    }

    private function userName(int $id): string
    {
        $st = db()->prepare('SELECT name FROM users WHERE id=?');
        $st->execute([$id]);
        return (string)$st->fetchColumn();
    }

    private function conv(): array
    {
        $c = Conversation::find((int)$this->body('conversation_id', input('conversation_id', 0)));
        if (!$c) json_out(['ok' => false, 'error' => 'Conversation not found'], 404);
        return $c;
    }

    private function assertChannel(int $channelId): void
    {
        $allowed = allowed_channel_ids();
        if (!Channel::find($channelId) || ($allowed !== null && !in_array($channelId, $allowed, true))) {
            json_out(['ok' => false, 'error' => 'Number not available'], 403);
        }
    }

    /** Request value from JSON body, form body, or query string. */
    private function body(string $key, $default = null)
    {
        static $json = null;
        if ($json === null) {
            $json = [];
            if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) $json = json_decode(file_get_contents('php://input'), true) ?: [];
        }
        return $json[$key] ?? $_POST[$key] ?? $default;
    }

    private function presentNote(array $n): array
    {
        return [
            'id' => 'n' . (int)$n['id'], 'dir' => 'out', 'type' => 'note', 'body' => $n['note'], 'status' => null, 'error' => null,
            'internal' => true, 'auto' => false, 'sender' => $n['sender'] ?? null, 'at' => date('c', strtotime($n['created_at'])),
            'media_url' => null, 'media_mime' => null, 'filename' => null,
        ];
    }

    private function presentMessage(array $m): array
    {
        $hasMedia = $m['media_path'] || $m['media_id'];
        $isMediaType = in_array($m['type'], ['image', 'video', 'audio', 'document', 'sticker'], true);
        // ready = file is on disk; pending = customer media still to be (re)downloaded from Meta; unavailable = nothing to fetch (no media id / refused)
        $state = $m['media_path'] ? 'ready' : (($m['media_id'] && $m['direction'] === 'in') ? 'pending' : ($isMediaType ? 'unavailable' : null));
        return [
            'id' => (int)$m['id'],
            'dir' => $m['direction'],
            'type' => $m['type'],
            'body' => $m['body'],
            'status' => $m['status'],
            'error' => $m['error'],
            'internal' => false,
            'auto' => (bool)($m['is_auto'] ?? 0),
            'sender' => $m['sender'] ?? null,
            'by' => $m['sender_type'] ?? null, // customer | agent | automation | ai (agent without a user = sent from the WhatsApp app)
            'at' => date('c', strtotime($m['at_ts'])),
            'media_url' => $hasMedia ? url('/media?id=' . (int)$m['id']) : null,
            'media_state' => $state,
            'media_mime' => $m['media_mime'],
            'filename' => $m['media_filename'],
            'media_size' => $m['media_size'] !== null ? (int)$m['media_size'] : null,
        ];
    }
}
