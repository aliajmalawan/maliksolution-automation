<?php
/**
 * 035 — new automation mode "rules_ai" for a WhatsApp number: the Rules Assistant answers first; a message that matches no rule goes to the
 * CSR Agent (n8n). Only widens the ENUM of whatsapp_channels.automation_mode; no row is changed. Idempotent.
 * Rollback: database/rollback/035_rules_ai_mode_down.sql (numbers in rules_ai fall back to "rules", i.e. the AI stops on them).
 */
return static function (PDO $pdo): void {
    $c = $pdo->query("SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode'")->fetch();
    if (!$c) return;                                         // migration 012 not applied: nothing to widen
    if (str_contains((string)$c['Type'], 'rules_ai')) return; // already done
    $pdo->exec("ALTER TABLE whatsapp_channels MODIFY COLUMN automation_mode ENUM('off','ai','rules','rules_ai') NOT NULL DEFAULT 'rules'");
};
