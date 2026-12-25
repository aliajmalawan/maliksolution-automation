<?php
/**
 * 040 — Nora AI Master identity (spec rev 6, D1-A). DML only, one transaction; the logic is App\Services\NoraMasterMigration.
 *
 *   Nora's existing row (same id, same tasks, events, approvals and credentials) is renamed nora-ai-csr → nora-ai-master,
 *   "Nora AI Master" / "Central AI Workforce Manager" / department AI Operations (added when missing). `status` is never assigned: paused stays paused.
 *   The previous values are kept in settings.nora_master_040_backup. Hira (hira-csr-agent) and every other row are never written.
 *
 * Preconditions P1–P9 are checked before and again under lock (FOR UPDATE on Nora's row; the agent-row lock of PR #2 serialises every writer).
 * When one is not met (e.g. Nora is active, or not idle) NOTHING is written and the function returns "deferred: …": database/migrate.php then
 * does not record 040, so it is attempted again on the next run.
 *
 * PRODUCTION: never through database/migrate.php — enforced: unless APP_ENV is explicitly testing/local/development/dev (APP_ENV unset counts
 * as production), this file always returns "deferred" without touching the database, and the other migrations still run. Use bin/prod_nora_master_040.php (dry-run, --apply --plan, --rollback --plan).
 * Rollback: bin/prod_nora_master_040.php --rollback (reference SQL: database/rollback/040_nora_ai_master_down.sql).
 */
return static function (PDO $pdo): ?string {
    return \App\Services\NoraMasterMigration::forMigrate($pdo);
};
