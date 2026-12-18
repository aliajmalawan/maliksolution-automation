<?php
/**
 * 033 — Human handover record.
 * One row per hand-over of a conversation from the AI (or rules) to the human support team: why, a short summary, who is responsible,
 * when it happened, when someone claimed it and when it was closed (AI resumed). It stores NO message text except the short summary.
 * `open_key` is UNIQUE and equals the conversation id while the handover is open, so a chat can never have two open handovers.
 * Additive and idempotent. Rollback: database/rollback/033_handover_events_down.sql (deletes the handover history).
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `handover_events` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `conversation_id` int(11) NOT NULL,
        `channel_id` int(11) DEFAULT NULL,
        `source` varchar(12) NOT NULL DEFAULT 'ai',
        `reason_code` varchar(30) NOT NULL DEFAULT 'other',
        `reason_detail` varchar(200) DEFAULT NULL,
        `summary` text DEFAULT NULL,
        `status` varchar(10) NOT NULL DEFAULT 'open',
        `assignment` varchar(10) NOT NULL DEFAULT 'queued',
        `responsible_agent_id` int(11) DEFAULT NULL,
        `open_key` int(11) DEFAULT NULL,
        `handover_at` datetime NOT NULL,
        `claimed_by` int(11) DEFAULT NULL,
        `claimed_at` datetime DEFAULT NULL,
        `closed_by` int(11) DEFAULT NULL,
        `closed_at` datetime DEFAULT NULL,
        `close_note` varchar(200) DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_handover_open` (`open_key`),
        KEY `idx_handover_conv` (`conversation_id`,`handover_at`),
        KEY `idx_handover_status` (`status`,`handover_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
