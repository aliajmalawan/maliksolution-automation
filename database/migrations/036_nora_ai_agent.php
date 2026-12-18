<?php
/**
 * 036 — the AI employee "Nora AI" (AI Customer Support Agent) for the Command Center.
 *
 * ONE row in `ai_agents`: slug nora-ai-csr, department Customer Support, platform n8n, source NULL (so it is a hand-assignable employee,
 * not a built-in automation), status active. It never touches any existing agent (hira-csr-agent = the human CSR, whatsapp-ai = the
 * built-in WhatsApp automation) and does not change their health settings.
 *
 * Idempotent: INSERT IGNORE on the unique slug, and the row is only created when the Customer Support department exists. Re-running
 * never duplicates or overwrites it (a Nora row that people edited or paused stays as it is).
 * Rollback: database/rollback/036_nora_ai_agent_down.sql (removes the row only while it has no tasks).
 */
return static function (PDO $pdo): void {
    $dept = $pdo->prepare('SELECT COUNT(*) FROM ai_departments WHERE name = ?');
    $dept->execute(['Customer Support']);
    if ((int)$dept->fetchColumn() === 0) return;   // no Customer Support department: nothing to attach the employee to

    $pdo->prepare("INSERT IGNORE INTO ai_agents (slug,name,role,department,description,responsibilities,icon,color,model,platform,status,sort,created_at)
                   VALUES (?,?,?,?,?,?,?,?,NULL,'n8n','active',?,NOW())")
        ->execute([
            'nora-ai-csr',
            'Nora AI',
            'AI Customer Support Agent',
            'Customer Support',
            'AI customer support employee. Takes Command Center tasks and returns a written result; it does not message customers from a task.',
            "Draft support answers and summaries from approved company knowledge.\nAnalyse support conversations and suggest next steps.\nPrepare replies for a human to review.",
            'fa-headset',
            '#7C3AED',
            101,
        ]);
};
