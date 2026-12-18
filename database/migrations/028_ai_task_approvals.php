<?php
/**
 * 028 — Approval history for Command Center tasks.
 *
 * One row per human decision on a task that was waiting for approval: approved | rejected | changes (changes requested), who decided
 * (id + a name snapshot, so the record survives a renamed or deleted user), when, the reason, and whether n8n has been told
 * (ai.task.decision event: retried like task deliveries). The live state stays on ai_agent_tasks (decision, decided_by, decided_at).
 * Additive and idempotent.
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_task_approvals` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `command_id` bigint(20) NOT NULL,
        `task_id` bigint(20) DEFAULT NULL,
        `run` int(11) NOT NULL DEFAULT 1,
        `decision` varchar(10) NOT NULL,
        `note` varchar(500) DEFAULT NULL,
        `decided_by` int(11) DEFAULT NULL,
        `decided_by_name` varchar(100) NOT NULL DEFAULT '',
        `decided_at` datetime NOT NULL,
        `notify_status` varchar(14) NOT NULL DEFAULT 'pending',
        `notify_attempts` int(11) NOT NULL DEFAULT 0,
        `notify_next_at` datetime DEFAULT NULL,
        `notify_locked_at` datetime DEFAULT NULL,
        `notify_http` smallint(6) DEFAULT NULL,
        `notify_error` varchar(500) DEFAULT NULL,
        `notified_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_ai_appr_cmd` (`command_id`,`id`),
        KEY `idx_ai_appr_notify` (`notify_status`,`notify_next_at`),
        CONSTRAINT `fk_ai_appr_cmd` FOREIGN KEY (`command_id`) REFERENCES `ai_task_requests` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};