<?php
/**
 * 037 — Human handover, phase 1: priority, SLA and Inbox notification records.
 *
 *   handover_events        + priority ('normal'|'urgent'), sla_due_at (when an answer is due), acknowledged_at (set when an agent claims it)
 *   handover_notifications one row per Inbox notification of a handover (who it is for, whether it was seen / resolved).
 *                          UNIQUE(handover_id, kind, channel, recipient_user_id) so a handover can never notify twice.
 *                          recipient_user_id 0 = the waiting queue (everybody who may take the chat).
 *                          `channel` is 'inbox' only in phase 1; WhatsApp/staff notification is deliberately not part of this migration.
 *
 * Additive and idempotent: existing rows keep working (priority 'normal', no SLA). It changes no conversation, assignment or AI-pause data.
 * Rollback: database/rollback/037_handover_phase1_down.sql (drops the notification rows and the three columns).
 */
return static function (PDO $pdo): void {
    $has = fn(string $t, string $c): bool => (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE '$c'")->fetch();
    $table = fn(string $t): bool => (bool)$pdo->query("SHOW TABLES LIKE '$t'")->fetch();
    if (!$table('handover_events')) return;   // 033 not applied: nothing to extend (the runner applies files in order, so this only happens on a hand-picked run)

    if (!$has('handover_events', 'priority')) {
        $pdo->exec("ALTER TABLE `handover_events`
            ADD COLUMN `priority` varchar(10) NOT NULL DEFAULT 'normal' AFTER `reason_detail`,
            ADD COLUMN `sla_due_at` datetime DEFAULT NULL AFTER `handover_at`,
            ADD COLUMN `acknowledged_at` datetime DEFAULT NULL AFTER `claimed_at`,
            ADD KEY `idx_handover_sla` (`status`,`sla_due_at`)");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS `handover_notifications` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `handover_id` bigint(20) NOT NULL,
        `kind` varchar(12) NOT NULL,
        `channel` varchar(10) NOT NULL DEFAULT 'inbox',
        `recipient_user_id` int(11) NOT NULL DEFAULT 0,
        `status` varchar(10) NOT NULL DEFAULT 'recorded',
        `created_at` datetime NOT NULL,
        `seen_at` datetime DEFAULT NULL,
        `resolved_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_handover_notify` (`handover_id`,`kind`,`channel`,`recipient_user_id`),
        KEY `idx_hn_recipient` (`recipient_user_id`,`status`),
        CONSTRAINT `fk_hn_handover` FOREIGN KEY (`handover_id`) REFERENCES `handover_events` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
