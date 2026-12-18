<?php
/**
 * 027 — AI Task Command Center (server side).
 *
 * One row per instruction an administrator gives the AI team (text, voice or both). It holds the submission, the routing decision and the
 * hand-off to n8n. The EXECUTION itself is not stored here: once an AI employee has the task it lives in `ai_agent_tasks` (same external_id
 * = command_uuid), which n8n updates through the existing /api/n8n/agent-task contract. Status shown to people = that task's status once it
 * exists, otherwise this row's (draft | queued | failed | cancelled).
 *
 * Idempotent. Number 027 on purpose: 021 (feature/command-center) and 022-026 (feature/desktop-api) are used by other branches.
 *
 * TABLE NAME on purpose: `ai_task_requests`, NOT `ai_task_commands`. A table called ai_task_commands already exists in databases that ran the earlier
 * 021_ai_task_commands migration (8 columns, removed from the repository since), and feature/desktop-api (023) alters that same table with a different
 * set of columns. CREATE TABLE IF NOT EXISTS ai_task_commands would silently keep the old shape and every query here would fail. This migration never
 * reads, alters or drops the legacy table; its rows (the old Draft submissions) stay where they are and are not imported.
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_task_requests` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `command_uuid` char(36) NOT NULL,
        `user_id` int(11) DEFAULT NULL,
        `instruction` varchar(3000) NOT NULL DEFAULT '',
        `input_type` varchar(10) NOT NULL DEFAULT 'text',
        `audio_path` varchar(300) DEFAULT NULL,
        `audio_mime` varchar(100) DEFAULT NULL,
        `audio_size` int(10) unsigned DEFAULT NULL,
        `requested_agent_id` int(11) DEFAULT NULL,
        `requested_department` varchar(80) DEFAULT NULL,
        `agent_id` int(11) DEFAULT NULL,
        `department` varchar(80) DEFAULT NULL,
        `routing_method` varchar(20) DEFAULT NULL,
        `routing_reason` varchar(300) DEFAULT NULL,
        `status` varchar(20) NOT NULL DEFAULT 'queued',
        `dispatch_status` varchar(20) NOT NULL DEFAULT 'pending',
        `dispatch_attempts` smallint(5) unsigned NOT NULL DEFAULT 0,
        `next_attempt_at` datetime DEFAULT NULL,
        `dispatch_locked_at` datetime DEFAULT NULL,
        `dispatched_at` datetime DEFAULT NULL,
        `dispatch_http` smallint(6) DEFAULT NULL,
        `dispatch_error` varchar(500) DEFAULT NULL,
        `run` smallint(5) unsigned NOT NULL DEFAULT 1,
        `retries` smallint(5) unsigned NOT NULL DEFAULT 0,
        `error` varchar(500) DEFAULT NULL,
        `idempotency_key` varchar(64) DEFAULT NULL,
        `cancelled_by` int(11) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `submitted_at` datetime DEFAULT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ai_cmd_uuid` (`command_uuid`),
        UNIQUE KEY `uq_ai_cmd_idem` (`user_id`,`idempotency_key`),
        KEY `idx_ai_cmd_user` (`user_id`,`id`),
        KEY `idx_ai_cmd_dispatch` (`status`,`dispatch_status`,`next_attempt_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
