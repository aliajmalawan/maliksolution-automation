<?php
/**
 * 032 — topic for CSR knowledge entries.
 * Adds csr_knowledge.topic (malik_solution, unified_inbox, eduportal, whatsapp, account_login, troubleshooting, billing, technical_procedures, escalation)
 * so the admin page can show which subjects are covered by APPROVED entries and which still need the owner's input.
 * Additive and idempotent. Rollback: database/rollback/032_csr_knowledge_topics_down.sql
 */
return static function (PDO $pdo): void {
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='csr_knowledge'");
    if ((int)$st->fetchColumn() === 0) return; // 030 not applied on this database
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='csr_knowledge' AND COLUMN_NAME='topic'");
    if ((int)$st->fetchColumn() === 0) $pdo->exec("ALTER TABLE `csr_knowledge` ADD COLUMN `topic` varchar(30) NOT NULL DEFAULT '' AFTER `category`, ADD KEY `idx_csr_kn_topic` (`topic`,`status`)");
};
