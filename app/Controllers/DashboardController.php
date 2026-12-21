<?php
namespace App\Controllers;

class DashboardController
{
    public function index(): void
    {
        $ids = scope_channel_ids(); // access list narrowed by the top-bar channel selector
        $list = $ids === null ? null : ($ids ? implode(',', array_map('intval', $ids)) : '0');
        $m = \App\Services\SupportDashboardService::metrics(); // live counts, same scope rules as the inbox
        $stats = $m['stats'];
        $pdo = db();

        $perChannel = $pdo->query(
            "SELECT ch.channel_name AS name, ch.color, ch.display_phone_number AS display_phone,
                    COALESCE(SUM(cv.status='open'),0) AS open_count, COALESCE(SUM(cv.status='pending'),0) AS pending_count, COALESCE(SUM(cv.unread_count>0),0) AS unread
             FROM whatsapp_channels ch LEFT JOIN conversations cv ON cv.channel_id=ch.id" . conv_scope('cv')
             . ($list === null ? '' : " WHERE ch.id IN ($list)") . '
             GROUP BY ch.id ORDER BY ch.channel_name')->fetchAll();

        view('dashboard/index', ['title' => 'Dashboard', 'active' => 'dashboard', 'stats' => $stats, 'perChannel' => $perChannel, 'perAgent' => $m['perAgent'], 'pwPending' => self::passwordsPending()]);
    }

    /** Super Admin only: return N8N_WEBHOOK_SECRET on request (never part of the page HTML). POST + CSRF, rate-limited, no-store, audited without the value. */
    public function revealN8nSecret(): void
    {
        $u = auth_user();
        if (($u['role'] ?? '') !== 'super_admin') json_out(['ok' => false, 'error' => 'Only a Super Admin can reveal the n8n secret.'], 403);
        if (!rate_limit('n8n-secret-reveal:' . (int)($u['id'] ?? 0), 12, 60, $wait)) json_out(['ok' => false, 'error' => 'Too many requests, try again in a moment.'], 429);
        $s = \App\Services\N8nService::secret();
        if ($s === '') json_out(['ok' => false, 'error' => 'N8N_WEBHOOK_SECRET is not configured'], 404);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0'); header('Pragma: no-cache');
        \App\Services\AuditService::log('n8n.secret_reveal', 'settings', null, 'Super Admin revealed or copied the n8n webhook secret');
        json_out(['ok' => true, 'secret' => $s]);
    }

    /** Active accounts (below the viewer's role) that still have to choose their own password; null when the viewer may not manage users. */
    private static function passwordsPending(): ?int
    {
        if (!can('users.manage')) return null;
        $roles = \App\Models\Permissions::MANAGES[auth_user()['role']] ?? [];
        if (!$roles) return 0;
        $st = db()->prepare("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE u.must_change_password=1 AND u.status='active' AND u.id<>? AND r.name IN (" . implode(',', array_fill(0, count($roles), '?')) . ')');
        $st->execute(array_merge([auth_user()['id']], array_values($roles)));
        return (int)$st->fetchColumn();
    }
}
