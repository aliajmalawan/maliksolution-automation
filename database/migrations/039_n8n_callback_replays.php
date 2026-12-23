<?php
/**
 * 039 — Replay store for signed n8n → Inbox AI-task callbacks (N8N_AI_TASKS_CALLBACK_HMAC).
 *
 *   n8n_callback_replays  one row per successfully verified callback signature
 *     sig_hash  CHAR(64) PRIMARY KEY  sha256 of the signature (the signature itself is never stored; no key, no payload, no output)
 *     seen_at   DATETIME              database clock; rows older than 10 minutes are purged
 *
 * The PRIMARY KEY makes "first one wins" atomic: of any number of concurrent identical callbacks exactly one INSERT succeeds, the others get a
 * duplicate-key error and are answered 200 duplicate:true without being processed again.
 * Additive and idempotent (CREATE TABLE IF NOT EXISTS); no existing table or row is touched. With N8N_AI_TASKS_CALLBACK_HMAC=off (default) the
 * table is never used. Rollback: database/rollback/039_n8n_callback_replays_down.sql
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `n8n_callback_replays` (
        `sig_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        `seen_at`  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`sig_hash`),
        KEY `idx_n8n_callback_replays_seen` (`seen_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
