<?php
namespace App\Services;

/**
 * Customer Support dashboard numbers. Every figure is counted live from conversations / messages; nothing is estimated or defaulted.
 *
 * Scope: the numbers (and, for roles without conversations.view_all, the chats) the signed-in user may see — the same rules as the
 * inbox (conv_scope + the top-bar number selector). The web app has no organization table: a "number" (WhatsApp channel) is its unit of isolation.
 *
 * Definitions
 *  - Open = status 'open'; Pending = status 'pending'; Resolved = status 'closed'; Total = all three.
 *  - Unassigned = not resolved and nobody assigned.  Unread = conversations with unread_count > 0 (the message total is returned too).
 *  - Failed outgoing = outbound messages whose status is 'failed' (last 24 h, and all that exist).
 *  - First response time (last 30 days) = first customer message of a conversation → first reply by a human agent (automatic replies never
 *    count). The same definition as Reports. null when no conversation in the window has been answered — the page then says so.
 */
class SupportDashboardService
{
    public const RESPONSE_DAYS = 30;

    /** @return array{stats:array,perAgent:array} */
    public static function metrics(): array
    {
        $ids = scope_channel_ids();
        $list = $ids === null ? null : ($ids ? implode(',', array_map('intval', $ids)) : '0');
        $scope = ($list === null ? '' : " AND cv.channel_id IN ($list)") . conv_scope('cv');
        $pdo = db();
        $row = $pdo->query("SELECT COUNT(*) total, COALESCE(SUM(cv.status='open'),0) open_c, COALESCE(SUM(cv.status='pending'),0) pending_c,
                                   COALESCE(SUM(cv.status='closed'),0) resolved_c,
                                   COALESCE(SUM(cv.status<>'closed' AND cv.assigned_agent_id IS NULL),0) unassigned_c,
                                   COALESCE(SUM(cv.unread_count>0),0) unread_c, COALESCE(SUM(cv.unread_count),0) unread_msgs
                            FROM conversations cv WHERE 1=1$scope")->fetch();
        $msg = fn(string $where) => (int)$pdo->query("SELECT COUNT(*) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE $where$scope")->fetchColumn();
        $stats = [
            'total' => (int)$row['total'], 'open' => (int)$row['open_c'], 'pending' => (int)$row['pending_c'], 'resolved' => (int)$row['resolved_c'],
            'unassigned' => (int)$row['unassigned_c'], 'unread' => (int)$row['unread_c'], 'unread_messages' => (int)$row['unread_msgs'],
            'in_today' => $msg("m.direction='in' AND m.timestamp>=CURDATE()"),
            'out_today' => $msg("m.direction='out' AND m.status<>'failed' AND m.timestamp>=CURDATE()"),
            'failed' => $msg("m.direction='out' AND m.status='failed' AND m.timestamp>=NOW()-INTERVAL 1 DAY"),
            'failed_total' => $msg("m.direction='out' AND m.status='failed'"),
        ];

        // average first response (human) over the last RESPONSE_DAYS days
        $st = $pdo->prepare("SELECT AVG(TIMESTAMPDIFF(SECOND, fi.t, fo.t)) avg_s, COUNT(*) n FROM
                (SELECT conversation_id, MIN(timestamp) t FROM messages WHERE direction='in' GROUP BY conversation_id) fi
                JOIN (SELECT conversation_id, MIN(timestamp) t FROM messages
                      WHERE direction='out' AND is_auto=0 AND sent_by_user_id IS NOT NULL AND status<>'failed' GROUP BY conversation_id) fo
                  ON fo.conversation_id=fi.conversation_id AND fo.t>=fi.t
                JOIN conversations cv ON cv.id=fi.conversation_id
                WHERE fi.t>=NOW()-INTERVAL " . self::RESPONSE_DAYS . " DAY$scope");
        $st->execute(); $r = $st->fetch();
        $stats['frt_seconds'] = ($r && $r['avg_s'] !== null) ? (int)round((float)$r['avg_s']) : null;
        $stats['frt_samples'] = $r ? (int)$r['n'] : 0;

        $perAgent = [];
        if (can('agents.monitor') || can('conversations.view_all')) {
            $join = ($list === null ? '' : " AND cv.channel_id IN ($list)") . conv_scope('cv');
            $has = $list === null ? "u.role_id=(SELECT id FROM roles WHERE name='agent')"
                : "EXISTS (SELECT 1 FROM agent_channels ac WHERE ac.user_id=u.id AND ac.channel_id IN ($list))";
            $perAgent = $pdo->query("SELECT u.id, u.name, COUNT(cv.id) total, COALESCE(SUM(cv.status='open'),0) open_c, COALESCE(SUM(cv.status='pending'),0) pending_c,
                                            COALESCE(SUM(cv.status='closed'),0) resolved_c, COALESCE(SUM(cv.unread_count>0),0) unread_c
                                     FROM users u
                                     LEFT JOIN conversations cv ON cv.assigned_agent_id=u.id$join
                                     WHERE u.status='active'
                                     GROUP BY u.id, u.name, u.role_id HAVING COUNT(cv.id)>0 OR ($has)
                                     ORDER BY (COALESCE(SUM(cv.status<>'closed'),0)) DESC, u.name")->fetchAll();
            foreach ($perAgent as &$a) foreach (['total', 'open_c', 'pending_c', 'resolved_c', 'unread_c'] as $k) $a[$k] = (int)$a[$k];
            unset($a);
        }
        return ['stats' => $stats, 'perAgent' => $perAgent];
    }

    /** 90 s → "1m 30s"; null → "—". */
    public static function duration(?int $s): string
    {
        if ($s === null) return '—';
        if ($s < 60) return $s . 's';
        if ($s < 3600) return intdiv($s, 60) . 'm ' . ($s % 60) . 's';
        if ($s < 86400) return intdiv($s, 3600) . 'h ' . intdiv($s % 3600, 60) . 'm';
        return intdiv($s, 86400) . 'd ' . intdiv($s % 86400, 3600) . 'h';
    }
}
