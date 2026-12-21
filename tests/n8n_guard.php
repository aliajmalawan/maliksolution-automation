<?php
/**
 * Protected-file guards for the release tree. All comparisons are against the release base (the pre-release commit 8506d95 of main), so they stay meaningful
 * after the work is committed (git status alone is empty once everything is committed).
 *
 *  - N8nService.php: the owner approved TWO changes (rules_ai mode; connection saved from Integrations → n8n). Accepted only while every
 *    REMOVED line is one of the ten lines those approvals cover.
 *  - ChatController.php: the owner approved the audited Customer Support additions (eligibleAgents, claim, workload, assignment history,
 *    support assignment integration). Accepted only while every removed line is one of the audited ten and no line added or removed touches
 *    the AI pause / resume code.
 *  - protected_changed(): every other protected path must be byte-identical to the base.
 */
function release_base(string $root): string
{
    // Fixed pre-release baseline: main before the AI Employees + Customer Support release (8506d95). A merge-base with main would equal HEAD
    // once the release is merged into main, and every guard would then compare the tree with itself.
    $fixed = '8506d9552ae369d4d84bd2751199e6032720c554';
    if (trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' cat-file -t ' . $fixed . ' 2>NUL')) === 'commit') return $fixed;
    $b = trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' merge-base HEAD main 2>NUL'));
    return $b !== '' ? $b : 'HEAD';
}

/** Paths (space separated) that differ from the release base, committed or not. '' = none changed. */
function protected_changed(string $root, string $paths): string
{
    $g = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' ' . $a));
    return trim($g('status --porcelain -- ' . $paths) . "\n" . $g('diff --name-only ' . release_base($root) . ' -- ' . $paths));
}

function removed_lines(string $root, string $file): array
{
    $diff = (string)shell_exec('git -C ' . escapeshellarg($root) . ' diff -U0 ' . release_base($root) . ' -- ' . escapeshellarg($file));
    $out = [];
    foreach (preg_split('/\r?\n/', $diff) as $l) if ($l !== '' && $l[0] === '-' && !str_starts_with($l, '---')) $out[] = trim(substr($l, 1));
    return $out;
}

function n8n_change_is_approved(string $root): bool
{
    $allowed = [
        "public const MODES = ['off', 'ai', 'rules'];",
        "if (($" . "row['automation_mode'] ?? 'rules') !== 'ai') return 'automation_mode_not_ai';",
        "if (!$" . "r || $" . "r['automation_mode'] !== 'ai') return null;",
        "if (!$" . "r || ($" . "r['automation_mode'] ?? 'rules') !== 'ai') return;                    // only channels wired to the AI agent",
        "if (($" . "r['automation_mode'] ?? 'rules') !== 'ai') return; // only channels wired to n8n",
        "$" . "aiNames = db()->query(\"SELECT channel_name FROM whatsapp_channels WHERE automation_mode='ai' AND is_active=1 ORDER BY id\")->fetchAll(\\PDO::FETCH_COLUMN);",
        // web-based n8n connection: url(), secret() and status() read the saved value first, then .env
        <<<'PHP'
public static function secret(): string { return (string)env('N8N_WEBHOOK_SECRET', ''); }
PHP,
        <<<'PHP'
$u = trim((string)env('N8N_WEBHOOK_URL', ''));
PHP,
        <<<'PHP'
$inUse = trim((string)env('N8N_WEBHOOK_URL', '')) !== '' || self::secret() !== '';
PHP,
        <<<'PHP'
$rawUrl = trim((string)env('N8N_WEBHOOK_URL', ''));
PHP,
    ];
    foreach (removed_lines($root, 'app/Services/N8nService.php') as $l) if (!in_array($l, $allowed, true)) return false;
    return true;
}

function chat_change_is_approved(string $root): bool
{
    $allowed = [
        "$" . "st = db()->prepare('SELECT DISTINCT u.id,u.name FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN agent_channels ac ON ac.user_id=u.id",
        "WHERE u.status=\"active\" AND r.name IN (' . \\App\\Models\\Permissions::sqlRoles('conversations.reply') . ')",
        "AND (r.name IN (\"super_admin\",\"admin\") OR ac.channel_id=?) ORDER BY u.name');",
        "$" . "st->execute([$" . "channelId]);",
        "json_out(['ok' => true, 'items' => $" . "st->fetchAll(), 'teams' => $" . "teams]);",
        "$" . "st = db()->prepare('SELECT 1 FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN agent_channels ac ON ac.user_id=u.id AND ac.channel_id=?",
        "WHERE u.id=? AND u.status=\"active\" AND r.name IN (' . \\App\\Models\\Permissions::sqlRoles('conversations.reply') . ')",
        "AND (r.name IN (\"super_admin\",\"admin\") OR ac.channel_id IS NOT NULL)');",
        "$" . "st->execute([$" . "conv['channel_id'], $" . "agentId]);",
        "if (!$" . "st->fetchColumn()) json_out(['ok' => false, 'error' => 'That agent cannot access this number'], 422);",
    ];
    foreach (removed_lines($root, 'app/Controllers/ChatController.php') as $l) if (!in_array($l, $allowed, true)) return false;
    // Human Workforce Phase 1 review: the only added pause/resume lines allowed in ChatController (the Resume AI button's authorization and housekeeping).
    $approvedResume = [
        "if ((" . "$" . "deny = \\App\\Services\\HandoverService::resumeDenied(" . "$" . "conv, (int)auth_user()['id'], (string)" . "$" . "this->body('confirm', '') === '1')) !== null) json_out(" . "$" . "deny[1], " . "$" . "deny[0]);",
        '\\App\\Services\\HandoverService::closeResumed();',
    ];
    $diff = (string)shell_exec('git -C ' . escapeshellarg($root) . ' diff -U0 ' . release_base($root) . ' -- app/Controllers/ChatController.php');
    foreach (preg_split('/\r?\n/', $diff) as $l) if ($l !== '' && in_array($l[0], ['+', '-'], true) && !str_starts_with($l, '+++') && !str_starts_with($l, '---') && preg_match('/pauseAi|resumeAi|ai_paused|aiAllowed|resume|pause|HandoverService/i', $l) && !in_array(ltrim(substr($l, 1)), $approvedResume, true)) return false;
    return true;
}

/**
 * Agent password management (owner-approved): AgentController.php and AuthMiddleware.php may differ from the release base ONLY by the approved
 * changes. Accepted while every REMOVED line is one of the approved replacements (the Passwords tab list and the user lookup that now also reads
 * password_reset_at); every other existing line, i.e. all authorization, CSRF, role-management, session-timeout, user-agent binding, deactivation
 * and forced-password-change code, must be unchanged.
 */
function password_change_is_approved(string $root): bool
{
    $allowed = [
        'app/Controllers/AgentController.php' => [
            "$" . "tabs = ['agents', 'teams'] + (can('permissions.manage') ? [2 => 'roles'] : []);",
        ],
        'app/Middleware/AuthMiddleware.php' => [
            "$" . "st = db()->prepare('SELECT u.status, r.name AS role, u.name, u.must_change_password FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');",
            "$" . "st->execute([$" . "_SESSION['user_id']]);",
        ],
    ];
    foreach ($allowed as $file => $ok) foreach (removed_lines($root, $file) as $l) if (!in_array($l, $ok, true)) return false;
    return true;
}

/** Migration files changed relative to the release base (committed or not), as "STATUS path" lines. */
function migration_changes(string $root): string
{
    $g = fn(string $a) => trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' ' . $a));
    return trim($g('status --porcelain -- database/migrations') . "\n" . $g('diff --name-status ' . release_base($root) . ' -- database/migrations'));
}
