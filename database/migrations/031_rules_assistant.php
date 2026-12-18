<?php
/**
 * 031 — Rules Assistant.
 *
 * Extends the existing `automation_rules` table (nothing is dropped; old rows keep working exactly as before):
 *   name, rule_type (keyword|greeting|faq|instruction|welcome|away), phrases (extra phrases, one per line), priority (lower = first),
 *   hours_scope (any|inside|outside business hours), cooldown_minutes (per conversation; 0 = no cooldown = legacy behaviour),
 *   match_type gains 'word' (whole word / whole phrase, safe for Urdu and Roman Urdu).
 * Adds `rules_log`: one row per decision (which rule matched which message, or none). It stores the matched phrase, never the customer's text.
 *   UNIQUE (message_id, rule_key) is the duplicate-response guard: the same message can never be answered twice by the same rule.
 *
 * Additive and idempotent. Rollback: database/rollback/031_rules_assistant_down.sql
 */
return static function (PDO $pdo): void {
    $has = function (string $col) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $st->execute(['automation_rules', $col]);
        return (int)$st->fetchColumn() > 0;
    };
    $add = [
        'name'             => "`name` varchar(120) DEFAULT NULL",
        'rule_type'        => "`rule_type` varchar(16) NOT NULL DEFAULT 'keyword'",
        'phrases'          => "`phrases` text DEFAULT NULL",
        'priority'         => "`priority` int(11) NOT NULL DEFAULT 100",
        'hours_scope'      => "`hours_scope` varchar(8) NOT NULL DEFAULT 'any'",
        'cooldown_minutes' => "`cooldown_minutes` int(11) NOT NULL DEFAULT 0",
        'updated_by'       => "`updated_by` int(11) DEFAULT NULL",
        'updated_at'       => "`updated_at` datetime DEFAULT NULL",
    ];
    foreach ($add as $col => $ddl) {
        if (!$has($col)) $pdo->exec("ALTER TABLE `automation_rules` ADD COLUMN $ddl");
    }
    $pdo->exec("ALTER TABLE `automation_rules` MODIFY `match_type` enum('contains','exact','starts_with','word') NOT NULL DEFAULT 'contains'");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `rules_log` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `conversation_id` int(11) NOT NULL,
        `message_id` int(11) NOT NULL,
        `channel_id` int(11) DEFAULT NULL,
        `rule_key` varchar(24) NOT NULL,
        `rule_id` int(11) DEFAULT NULL,
        `rule_name` varchar(120) DEFAULT NULL,
        `matched` varchar(190) DEFAULT NULL,
        `outcome` varchar(20) NOT NULL,
        `detail` varchar(190) DEFAULT NULL,
        `reply_message_id` int(11) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_rules_log_msg_rule` (`message_id`,`rule_key`),
        KEY `idx_rules_log_conv_rule` (`conversation_id`,`rule_key`,`created_at`),
        KEY `idx_rules_log_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
