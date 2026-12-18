<?php
/**
 * 030 — CSR Agent support tables.
 *
 *   csr_knowledge     company knowledge the CSR Agent may answer from. Written by people, APPROVED by a different person, versioned.
 *                     Only status = 'approved' rows are ever given to the AI; a changed entry goes back to draft until approved again.
 *   csr_interactions  one line per answer the CSR Agent classified (intent, category, language, outcome, which knowledge entries it used).
 *                     It stores NO customer text: the conversation itself stays in `messages`.
 *
 * Additive and idempotent. Rollback: database/rollback/030_csr_agent_down.sql (deletes the knowledge base and the interaction log).
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `csr_knowledge` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `title` varchar(160) NOT NULL,
        `category` varchar(30) NOT NULL DEFAULT 'general',
        `lang` varchar(10) NOT NULL DEFAULT 'any',
        `keywords` varchar(600) NOT NULL DEFAULT '',
        `body` text NOT NULL,
        `source_ref` varchar(200) DEFAULT NULL,
        `status` varchar(12) NOT NULL DEFAULT 'draft',
        `version` int(11) NOT NULL DEFAULT 1,
        `created_by` int(11) DEFAULT NULL,
        `updated_by` int(11) DEFAULT NULL,
        `approved_by` int(11) DEFAULT NULL,
        `approved_at` datetime DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_csr_kn_status` (`status`,`category`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `csr_interactions` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `conversation_id` int(11) NOT NULL,
        `reply_id` varchar(80) NOT NULL DEFAULT '',
        `intent` varchar(40) NOT NULL DEFAULT 'other',
        `category` varchar(20) NOT NULL DEFAULT 'general',
        `lang` varchar(12) NOT NULL DEFAULT 'unknown',
        `outcome` varchar(20) NOT NULL DEFAULT 'answered',
        `confidence` tinyint(3) unsigned DEFAULT NULL,
        `knowledge_ids` varchar(100) DEFAULT NULL,
        `topic` varchar(80) DEFAULT NULL,
        `note` varchar(300) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_csr_inter_reply` (`conversation_id`,`reply_id`),
        KEY `idx_csr_inter_time` (`created_at`),
        KEY `idx_csr_inter_conv` (`conversation_id`,`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
