<?php
/**
 * 034 — verified health reports of AI employees that run in n8n (for example Hira).
 * One row per report received on POST /api/n8n/agent-task with action "health". `ok` is decided by the SERVER from the checks it
 * received plus the checks it can verify itself (agent id match, agent active, an AI-mode number exists), never taken from the sender.
 * Only the latest 100 reports per agent are kept. Additive and idempotent. Rollback: database/rollback/034_agent_health_reports_down.sql
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_agent_health` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `agent_id` int(11) NOT NULL,
        `ok` tinyint(1) NOT NULL DEFAULT 0,
        `checks` text NOT NULL,
        `failed` varchar(255) NOT NULL DEFAULT '',
        `version` varchar(40) DEFAULT NULL,
        `execution_id` varchar(100) DEFAULT NULL,
        `detail` varchar(200) DEFAULT NULL,
        `reported_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_health_exec` (`agent_id`,`execution_id`),
        KEY `idx_health_agent` (`agent_id`,`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
