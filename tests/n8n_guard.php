<?php
/**
 * N8nService.php is a protected file. The owner approved ONE additive change (rules_ai mode). This guard accepts the file only while
 * every removed line of its diff is one of the six lines the approval covers, i.e. nothing else was rewritten or deleted.
 */
function n8n_change_is_approved(string $root): bool
{
    static $allowed = [
        "public const MODES = ['off', 'ai', 'rules'];",
        "if (($" . "row['automation_mode'] ?? 'rules') !== 'ai') return 'automation_mode_not_ai';",
        "if (!$" . "r || $" . "r['automation_mode'] !== 'ai') return null;",
        "if (!$" . "r || ($" . "r['automation_mode'] ?? 'rules') !== 'ai') return;                    // only channels wired to the AI agent",
        "if (($" . "r['automation_mode'] ?? 'rules') !== 'ai') return; // only channels wired to n8n",
        "$" . "aiNames = db()->query(\"SELECT channel_name FROM whatsapp_channels WHERE automation_mode='ai' AND is_active=1 ORDER BY id\")->fetchAll(\\PDO::FETCH_COLUMN);",
    ];
    $diff = (string)shell_exec('git -C ' . escapeshellarg($root) . ' diff -U0 -- app/Services/N8nService.php');
    foreach (preg_split('/\r?\n/', $diff) as $l) {
        if ($l === '' || $l[0] !== '-' || str_starts_with($l, '---')) continue;
        if (!in_array(trim(substr($l, 1)), $allowed, true)) return false;
    }
    return true;
}
