<?php
namespace App\Controllers;

use App\Models\Channel;

/** Small JSON endpoints used by the top bar: search, notifications, presence, active channel. */
class ApiController
{
    /** Cross-entity search, always limited to numbers the user may access. */
    public function search(): void
    {
        $q = trim((string)input('q', ''));
        if (mb_strlen($q) < 2) json_out(['ok' => true, 'items' => []]);
        $scope = conv_scope('cv'); // permitted numbers; without view_all, only chats assigned to me
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $items = [];

        $st = db()->prepare("SELECT cv.id, ct.name, ct.wa_id, ch.channel_name AS channel FROM conversations cv
                JOIN contacts ct ON ct.id=cv.contact_id JOIN whatsapp_channels ch ON ch.id=cv.channel_id
                WHERE (ct.name LIKE ? OR ct.wa_id LIKE ?)$scope ORDER BY cv.last_message_at DESC LIMIT 6");
        $st->execute([$like, $like]);
        foreach ($st->fetchAll() as $r) {
            $items[] = ['type' => 'Chat', 'icon' => 'fa-comments', 'title' => $r['name'] ?: '+' . $r['wa_id'], 'sub' => '+' . $r['wa_id'] . ' · ' . $r['channel'], 'url' => url('/inbox?c=' . $r['id'])];
        }
        if (mb_strlen($q) >= 3) {
            $st = db()->prepare("SELECT m.id, m.message_body AS body, cv.id AS cid, ct.name, ct.wa_id FROM messages m
                    JOIN conversations cv ON cv.id=m.conversation_id JOIN contacts ct ON ct.id=cv.contact_id
                    WHERE m.message_body LIKE ?$scope ORDER BY m.id DESC LIMIT 6");
            $st->execute([$like]);
            foreach ($st->fetchAll() as $r) {
                $items[] = ['type' => 'Message', 'icon' => 'fa-message', 'title' => mb_strimwidth((string)$r['body'], 0, 70, '…'), 'sub' => 'in chat with ' . ($r['name'] ?: '+' . $r['wa_id']), 'url' => url('/inbox?c=' . $r['cid'])];
            }
        }
        json_out(['ok' => true, 'items' => $items]);
    }

    /** Bell dropdown: unread chats (mine + unassigned first) and recent delivery failures. */
    public function notifications(): void
    {
        $scope = conv_scope('cv');
        $me = auth_user()['id'];

        $st = db()->prepare("SELECT cv.id, cv.unread_count, cv.last_message_preview, cv.last_message_at, cv.assigned_agent_id, ct.name, ct.wa_id, ch.channel_name AS channel, ch.color
                FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id JOIN whatsapp_channels ch ON ch.id=cv.channel_id
                WHERE cv.unread_count>0 AND (cv.assigned_agent_id IS NULL OR cv.assigned_agent_id=?)$scope
                ORDER BY cv.assigned_agent_id=? DESC, cv.last_message_at DESC LIMIT 8");
        $st->execute([$me, $me]);
        $items = array_map(fn($r) => [
            'title' => ($r['name'] ?: '+' . $r['wa_id']) . ($r['assigned_agent_id'] ? '' : ' (unassigned)'),
            'body' => $r['last_message_preview'], 'unread' => (int)$r['unread_count'], 'channel' => $r['channel'], 'color' => $r['color'],
            'at' => $r['last_message_at'] ? date('c', strtotime($r['last_message_at'])) : null, 'url' => url('/inbox?c=' . $r['id']),
        ], $st->fetchAll());

        $failed = (int)db()->query("SELECT COUNT(*) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id
                WHERE m.status='failed' AND m.timestamp>=NOW()-INTERVAL 1 DAY$scope")->fetchColumn();
        $out = ['ok' => true, 'count' => array_sum(array_column($items, 'unread')), 'items' => $items, 'failed' => $failed];
        if (\App\Services\HandoverNotifyService::allowed()) $out['handover'] = \App\Services\HandoverNotifyService::forUser((int)$me);   // additive: handovers waiting for a person
        json_out($out);
    }

    /** Heartbeat + optional state change (online | away | offline). */
    public function presence(): void
    {
        $uid = auth_user()['id'];
        $state = (string)input('state', '');
        if (in_array($state, ['online', 'away', 'offline'], true)) {
            db()->prepare('UPDATE users SET presence=?, last_seen_at=NOW() WHERE id=?')->execute([$state, $uid]);
        } else {
            db()->prepare('UPDATE users SET last_seen_at=NOW() WHERE id=?')->execute([$uid]);
        }
        $st = db()->prepare('SELECT presence FROM users WHERE id=?');
        $st->execute([$uid]);
        json_out(['ok' => true, 'state' => $st->fetchColumn()]);
    }

    public function activeChannel(): void
    {
        $id = (int)input('channel_id', 0);
        if ($id) {
            $allowed = allowed_channel_ids();
            if (!Channel::find($id) || ($allowed !== null && !in_array($id, $allowed, true))) json_out(['ok' => false, 'error' => 'Number not available'], 403);
        }
        $_SESSION['active_channel'] = $id;
        json_out(['ok' => true]);
    }
}
