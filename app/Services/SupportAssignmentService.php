<?php
namespace App\Services;

use App\Models\Permissions;

/**
 * Read/claim helpers for the Customer Support queue. It builds on the EXISTING tables (users, roles, agent_channels, conversations,
 * conversation_assignments) and the existing ConversationService::assign() — there is no second agent system here.
 *
 * Who may take a chat: an active user whose role holds `conversations.reply` and who can use the chat's number
 * (Super Admin / Admin: every number; others: a row in agent_channels). That is the same rule POST /api/assign always used.
 */
final class SupportAssignmentService
{
    /** An agent counts as available while their browser keeps pinging (same 90 s rule as auto-assign). */
    public const ONLINE_SECONDS = 90;

    /** Eligible assignees for a number, with live presence and current workload. */
    public static function eligibleAgents(int $channelId): array
    {
        $st = db()->prepare(
            'SELECT u.id, u.name, r.name AS role,
                    IF(u.last_seen_at > NOW() - INTERVAL ' . self::ONLINE_SECONDS . " SECOND, u.presence, 'offline') AS presence,
                    (SELECT COUNT(*) FROM conversations c WHERE c.assigned_agent_id=u.id AND c.status<>'closed') AS open_chats,
                    (SELECT COUNT(*) FROM conversations c WHERE c.assigned_agent_id=u.id AND c.status<>'closed' AND c.unread_count>0) AS unread_chats
               FROM users u JOIN roles r ON r.id=u.role_id
          LEFT JOIN agent_channels ac ON ac.user_id=u.id AND ac.channel_id=?
              WHERE u.status='active' AND r.name IN (" . Permissions::sqlRoles('conversations.reply') . ")
                AND (r.name IN ('super_admin','admin') OR ac.channel_id IS NOT NULL)
           GROUP BY u.id ORDER BY u.name");
        $st->execute([$channelId]);
        return array_map(fn($a) => [
            'id' => (int)$a['id'], 'name' => $a['name'], 'role' => $a['role'], 'presence' => $a['presence'],
            'available' => $a['presence'] === 'online', 'open_chats' => (int)$a['open_chats'], 'unread_chats' => (int)$a['unread_chats'],
        ], $st->fetchAll());
    }

    /** May this user be given a chat on this number? (server-side check for assign / transfer) */
    public static function canTake(int $userId, int $channelId): bool
    {
        foreach (self::eligibleAgents($channelId) as $a) if ($a['id'] === $userId) return true;
        return false;
    }

    /**
     * Queue + per-agent workload, limited to conversations the CURRENT user may see (conv_scope).
     * @return array{queue:array{unassigned:int,oldest_waiting_at:?string},agents:array<int,array>}
     */
    public static function workload(int $channelId = 0): array
    {
        $scope = conv_scope('cv') . ($channelId ? ' AND cv.channel_id=' . (int)$channelId : '');
        $q = db()->query("SELECT COUNT(*) n, MIN(cv.last_inbound_at) oldest FROM conversations cv WHERE cv.assigned_agent_id IS NULL AND cv.status<>'closed'$scope")->fetch();
        $rows = db()->query(
            "SELECT u.id, u.name, r.name AS role,
                    IF(u.last_seen_at > NOW() - INTERVAL " . self::ONLINE_SECONDS . " SECOND, u.presence, 'offline') AS presence,
                    COUNT(cv.id) AS open_chats, COALESCE(SUM(cv.unread_count>0),0) AS unread_chats, COALESCE(SUM(cv.status='pending'),0) AS pending_chats
               FROM users u JOIN roles r ON r.id=u.role_id
          LEFT JOIN conversations cv ON cv.assigned_agent_id=u.id AND cv.status<>'closed'$scope
              WHERE u.status='active' AND r.name IN (" . Permissions::sqlRoles('conversations.reply') . ')
           GROUP BY u.id ORDER BY open_chats DESC, u.name')->fetchAll();
        return [
            'queue' => ['unassigned' => (int)$q['n'], 'oldest_waiting_at' => $q['oldest'] ? date('c', strtotime($q['oldest'])) : null],
            'agents' => array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'role' => $a['role'], 'presence' => $a['presence'],
                'open_chats' => (int)$a['open_chats'], 'unread_chats' => (int)$a['unread_chats'], 'pending_chats' => (int)$a['pending_chats']], $rows),
        ];
    }

    /**
     * Take an UNASSIGNED chat for yourself. Race-safe: the UPDATE only succeeds while nobody holds the chat (ConversationService::assign
     * with $onlyIfUnassigned), so two agents clicking at once cannot both win.
     * @param array $conv a conversation row already visible to the caller (Conversation::find applies conv_scope)
     * @return array{ok:bool,status:int,error?:string,owner?:?string}
     */
    public static function claim(array $conv, int $userId): array
    {
        if (!self::canTake($userId, (int)$conv['channel_id'])) return ['ok' => false, 'status' => 403, 'error' => 'You cannot take chats on this number.'];
        if (!empty($conv['agent_id'])) return self::taken((int)$conv['id']);
        if (!ConversationService::assign((int)$conv['id'], $userId, $userId, true)) return self::taken((int)$conv['id']);   // lost the race
        return ['ok' => true, 'status' => 200];
    }

    private static function taken(int $convId): array
    {
        $st = db()->prepare('SELECT u.name FROM conversations c LEFT JOIN users u ON u.id=c.assigned_agent_id WHERE c.id=?');
        $st->execute([$convId]);
        $owner = $st->fetchColumn() ?: null;
        return ['ok' => false, 'status' => 409, 'error' => $owner ? "Already taken by $owner." : 'The conversation could not be taken. Reload and try again.', 'owner' => $owner];
    }

    /** Newest first. Caller must already have checked that the conversation is visible to them. */
    public static function history(int $convId, int $limit = 50): array
    {
        $st = db()->prepare('SELECT a.id, a.assigned_at, a.agent_id, ag.name AS agent_name, a.assigned_by, ab.name AS by_name
                               FROM conversation_assignments a
                          LEFT JOIN users ag ON ag.id=a.agent_id LEFT JOIN users ab ON ab.id=a.assigned_by
                              WHERE a.conversation_id=? ORDER BY a.id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute([$convId]);
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'at' => date('c', strtotime($r['assigned_at'])),
            'agent_id' => $r['agent_id'] !== null ? (int)$r['agent_id'] : null, 'agent' => $r['agent_name'],
            'by_id' => $r['assigned_by'] !== null ? (int)$r['assigned_by'] : null,
            'by' => $r['assigned_by'] === null ? 'System' : ($r['by_name'] ?? 'Deleted user'),
            'action' => $r['agent_id'] === null ? 'unassigned' : ($r['assigned_by'] !== null && (int)$r['assigned_by'] === (int)$r['agent_id'] ? 'took' : 'assigned'),
        ], $st->fetchAll());
    }
}
