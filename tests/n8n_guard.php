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
    $out = trim($g('status --porcelain -- ' . $paths) . "\n" . $g('diff --name-only ' . release_base($root) . ' -- ' . $paths));
    // N8nController: the owner approved two changes (the callback-HMAC hook and Nora's own credential on agent-task). Accepted only while it is exactly those.
    if (str_contains($out, 'app/Controllers/N8nController.php') && n8n_controller_change_is_approved($root)) {
        $out = trim(implode("\n", array_filter(preg_split('/\r?\n/', $out), fn($l) => !str_contains($l, 'app/Controllers/N8nController.php'))));
    }
    return $out;
}

/**
 * The ONLY changes N8nController.php may have against the release base. Each entry replaces the listed original line(s), which must occur exactly once, by the
 * listed new ones; the result must equal the current file line by line (whitespace at the ends ignored). Anything else is refused.
 *  1. callback-HMAC hook in agentTask() (N8N_AI_TASKS_CALLBACK_HMAC)
 *  2. Nora's own credential on agent-task only (N8N_NORA_TASK_SECRET, NoraTaskAuth): the refusal block, the opt-in parameter and the one extra check
 */
const N8N_CONTROLLER_EDITS = [
    [
        ['$in = $this->authenticatedJson(\'api/n8n/agent-task\');', '[$code, $body] = AiAgentService::handleApi($in);'],
        [
            '$in = $this->authenticatedJson(\'api/n8n/agent-task\', true);',
            '$deny = \App\Services\NoraTaskAuth::refusal($in, $_SERVER[\'HTTP_X_AWAN_SIGNATURE\'] ?? null);   // Nora has her own secret (N8N_NORA_TASK_SECRET); the shared one never acts for her',
            'if ($deny !== null) {',
            'log_error(\'n8n api/n8n/agent-task rejected: \' . $deny[1][\'reason\']);',
            'ApiLogService::record(\'in\', \'POST\', \'api/n8n/agent-task\', $deny[0], null, (string)$deny[1][\'error\']);',
            'json_out($deny[1], $deny[0]);',
            '}',
            '$cb = \App\Services\AiTaskCallbackAuth::gate($in, $_SERVER);   // extra HMAC layer for nora-ai-csr task callbacks only (N8N_AI_TASKS_CALLBACK_HMAC, default off)',
            'if ($cb[\'respond\'] !== null) {',
            '[$rc, $rb] = $cb[\'respond\'];',
            'ApiLogService::record(\'in\', \'POST\', \'api/n8n/agent-task\', $rc, null, $rc >= 400 ? (string)($rb[\'error\'] ?? \'\') : null);',
            'json_out($rb, $rc);',
            '}',
            'try { [$code, $body] = AiAgentService::handleApi($in); }',
            'catch (\Throwable $e) { \App\Services\AiTaskCallbackAuth::finish($cb[\'claim\'], 500); throw $e; }',
            '\App\Services\AiTaskCallbackAuth::finish($cb[\'claim\'], $code);',
        ],
    ],
    [['private function authenticatedJson(string $endpoint): array'], ['private function authenticatedJson(string $endpoint, bool $allowNora = false): array']],
    [['if (!N8nService::verify($sig)) {'], ['if (!N8nService::verify($sig) && !($allowNora && \App\Services\NoraTaskAuth::verify($sig))) {']],
];

/** Pure comparison of two file contents (also used by tests/n8n_guard_selftest.php). */
function n8n_controller_diff_is_approved(string $base, string $current): bool
{
    $b = array_map('trim', preg_split('/\r?\n/', $base)); $c = array_map('trim', preg_split('/\r?\n/', $current));
    if ($b === $c) return true;                                   // no change at all
    foreach (N8N_CONTROLLER_EDITS as [$old, $new]) {
        $at = array_values(array_filter(array_keys($b), fn($i) => array_slice($b, $i, count($old)) === $old));
        if (count($at) !== 1) return false;
        array_splice($b, $at[0], count($old), $new);
    }
    return $b === $c;
}

function n8n_controller_change_is_approved(string $root): bool
{
    $file = 'app/Controllers/N8nController.php';
    $base = (string)shell_exec('git -C ' . escapeshellarg($root) . ' show ' . release_base($root) . ':' . $file . ' 2>NUL');
    $cur = (string)@file_get_contents($root . '/' . $file);
    return $base !== '' && $cur !== '' && n8n_controller_diff_is_approved($base, $cur);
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
