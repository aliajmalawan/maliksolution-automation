<?php
namespace App\Services;

/**
 * Migration 040 (Nora AI Master identity) and its rollback R040 — Nora AI Master spec rev 6, D1-A / D1-C / D1-R.
 *
 * DML only, one InnoDB transaction each way. Renames Nora's existing row (same id) from nora-ai-csr / Customer Support to
 * nora-ai-master / "Nora AI Master" / "Central AI Workforce Manager" / AI Operations, adds the AI Operations department when it is missing and keeps
 * the previous values in settings.nora_master_040_backup. `status` is never assigned (it appears only in WHERE clauses), so paused stays paused.
 * Hira (hira-csr-agent) and every other row are never written.
 *
 * Used by database/migrations/040_nora_ai_master.php (local migrate.php; the migrations row is then written by migrate.php) and by the production
 * runner bin/prod_nora_master_040.php (dry-run / --apply --plan / --rollback --plan; the migrations row is written inside the same transaction).
 * Nothing here reads or writes .env, n8n, the HMAC mode or any credential.
 */
final class NoraMasterMigration
{
    public const MIGRATION = '040_nora_ai_master.php';
    public const REQUIRES = '036_nora_ai_agent.php';
    public const BACKUP_KEY = 'nora_master_040_backup';
    public const LOCK_NAME = 'awan_mig_040';
    public const HIRA_SLUG = 'hira-csr-agent';
    public const OLD_SLUG = 'nora-ai-csr';
    public const NEW_SLUG = 'nora-ai-master';
    public const NEW_NAME = 'Nora AI Master';
    public const NEW_ROLE = 'Central AI Workforce Manager';
    public const DEPT_NAME = 'AI Operations';
    public const DEPT_SLUG = 'ai-operations';
    /** P3: every table 040 reads or writes inside its transaction must be transactional. */
    public const TABLES = ['ai_agents', 'ai_departments', 'settings', 'migrations', 'ai_task_requests', 'ai_agent_tasks'];

    // ------------------------------------------------------------------ observation (Phase 0 unlocked, Phase 1 the same reads under lock)
    /**
     * Everything the prechecks need. With $lock = true it must run inside a transaction: the reads are then locking reads in the D1-A order
     * (migrations → Nora's row FOR UPDATE → department → settings → P8 LOCK IN SHARE MODE → Hira LOCK IN SHARE MODE).
     */
    public static function observe(\PDO $pdo, bool $lock = false): array
    {
        $x = $lock ? ' FOR UPDATE' : '';
        $s = $lock ? ' LOCK IN SHARE MODE' : '';
        $q = function (string $sql, array $a = []) use ($pdo): array { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchAll(\PDO::FETCH_ASSOC); };
        $st = ['db' => (string)$pdo->query('SELECT DATABASE()')->fetchColumn()];
        $have = array_column($q("SELECT TABLE_NAME t, ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('" . implode("','", self::TABLES) . "')"), 'e', 't');
        $st['engines'] = []; foreach (self::TABLES as $t) $st['engines'][$t] = $have[$t] ?? null;
        $st['has_migrations'] = $st['engines']['migrations'] !== null;
        $rec = $st['has_migrations'] ? array_column($q('SELECT name FROM migrations WHERE name IN (?,?)' . $x, [self::REQUIRES, self::MIGRATION]), 'name') : [];
        $st['rec036'] = in_array(self::REQUIRES, $rec, true);
        $st['rec040'] = in_array(self::MIGRATION, $rec, true);
        $st['nora'] = $q('SELECT id, slug, status, name, role, department, updated_at FROM ai_agents WHERE slug IN (?,?) ORDER BY id' . $x, [self::OLD_SLUG, self::NEW_SLUG]);
        $st['dept'] = $q('SELECT id, slug, name, requires FROM ai_departments WHERE name=? OR slug=? ORDER BY id' . $x, [self::DEPT_NAME, self::DEPT_SLUG]);
        $b = $q('SELECT skey, svalue FROM settings WHERE skey=?' . $x, [self::BACKUP_KEY]);
        $st['backup'] = $b ? (json_decode((string)$b[0]['svalue'], true) ?: ['_invalid' => true]) : null;
        $st['backup_sha'] = $b ? hash('sha256', (string)$b[0]['svalue']) : null;
        $id = count($st['nora']) === 1 ? (int)$st['nora'][0]['id'] : null;
        $st['p8'] = $id ? self::idleCounts($pdo, $id, $s) : null;
        $st['hira'] = self::hiraChecksum($pdo, $lock);
        $r = $q("SELECT svalue FROM settings WHERE skey='ai_command_routing'");
        $st['routing'] = $r ? (string)$r[0]['svalue'] : null;
        $st['has041'] = (bool)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_task_requests' AND COLUMN_NAME='parent_command_id'")->fetchColumn();
        $st['children'] = $st['has041'] ? (int)$pdo->query('SELECT COUNT(*) FROM ai_task_requests WHERE parent_command_id IS NOT NULL')->fetchColumn() : 0;
        return $st;
    }

    /** P8 (D1-C, verbatim conditions): Nora's in-flight commands, tasks and decision notices. $suffix = '' or ' LOCK IN SHARE MODE'. */
    public static function idleCounts(\PDO $pdo, int $nora, string $suffix = ''): array
    {
        $c = function (string $sql) use ($pdo, $nora): int { $st = $pdo->prepare($sql); $st->execute([':nora' => $nora]); return (int)$st->fetchColumn(); };
        return [
            'commands' => $c("SELECT COUNT(*) FROM ai_task_requests WHERE agent_id=:nora AND (status IN ('queued','running','awaiting_approval') OR dispatch_status IN ('pending','sending','retry','not_configured'))$suffix"),
            'tasks' => $c("SELECT COUNT(*) FROM ai_agent_tasks WHERE agent_id=:nora AND status IN ('queued','running','needs_approval')$suffix"),
            'notices' => $c("SELECT COUNT(*) FROM ai_task_approvals p JOIN ai_task_requests r ON r.id=p.command_id WHERE r.agent_id=:nora AND p.notify_status IN ('pending','sending','retry','not_configured')$suffix"),
        ];
    }

    /** P9: SHA2(CONCAT_WS('|', every column), 256) of Hira's row, columns in table order; 'absent' when there is no such row. Never writes. */
    public static function hiraChecksum(\PDO $pdo, bool $lock = false): string
    {
        $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_agents' ORDER BY ORDINAL_POSITION")->fetchAll(\PDO::FETCH_COLUMN);
        if (!$cols) return 'absent';
        $st = $pdo->prepare("SELECT SHA2(CONCAT_WS('|', `" . implode('`,`', $cols) . "`), 256) FROM ai_agents WHERE slug=?" . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $st->execute([self::HIRA_SLUG]);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? 'absent' : (string)$v;
    }

    // ------------------------------------------------------------------ classification
    /**
     * State for 040. @return array{state:string, problems:string[]}
     *   ready        P1–P8 pass (P9 is compared with the Phase 0 snapshot by the caller)
     *   applied      040 is recorded → "already applied", nothing to do
     *   record_only  rename and backup present, 040 not recorded (D1-A recovery): only the migrations row may be written
     *   blocked      at least one precondition failed → nothing is written
     */
    public static function classify(array $st, ?string $configuredDb = null): array
    {
        $p = [];
        if ($configuredDb !== null && $st['db'] !== $configuredDb) $p[] = 'P1: connected database is not the configured database';
        if (!$st['has_migrations']) $p[] = 'P2: table migrations is missing';
        elseif ($st['rec040']) return ['state' => 'applied', 'problems' => []];
        elseif (!$st['rec036']) $p[] = 'P2: 036_nora_ai_agent.php is not recorded';
        foreach ($st['engines'] as $t => $e) if ($e !== 'InnoDB') $p[] = "P3: table $t is " . ($e === null ? 'missing' : "not InnoDB ($e)");
        $old = array_values(array_filter($st['nora'], fn($r) => strtolower($r['slug']) === self::OLD_SLUG));
        $new = array_values(array_filter($st['nora'], fn($r) => strtolower($r['slug']) === self::NEW_SLUG));
        $recordOnly = !$old && count($new) === 1 && $st['backup'] !== null && !isset($st['backup']['_invalid']) && (int)($st['backup']['agent_id'] ?? 0) === (int)$new[0]['id'];
        if (!$recordOnly && !(count($old) === 1 && !$new)) $p[] = 'P4: expected exactly 1 row ' . self::OLD_SLUG . ' and 0 rows ' . self::NEW_SLUG . ' (found ' . count($old) . ' and ' . count($new) . ')';
        $row = $recordOnly ? $new[0] : ($old[0] ?? null);
        if ($row && $row['status'] !== 'paused') $p[] = 'P5: Nora is not paused (status ' . $row['status'] . ') — 040 never changes the status';
        $d = $st['dept'];
        if (count($d) > 1 || ($d && !($d[0]['name'] === self::DEPT_NAME && $d[0]['slug'] === self::DEPT_SLUG && $d[0]['requires'] === null)))
            $p[] = 'P6: the AI Operations department conflicts (two rows, a name/slug mismatch, or it is locked by a requirement)';
        if ($st['backup'] !== null && !$recordOnly) $p[] = 'P7: settings.' . self::BACKUP_KEY . ' already exists';
        if ($row && $st['p8'] !== null && array_sum($st['p8']) > 0) $p[] = 'P8: Nora is not idle (commands ' . $st['p8']['commands'] . ', tasks ' . $st['p8']['tasks'] . ', decision notices ' . $st['p8']['notices'] . ')';
        if ($p) return ['state' => 'blocked', 'problems' => $p];
        return ['state' => $recordOnly ? 'record_only' : 'ready', 'problems' => []];
    }

    /**
     * State for R040 (D1-R). @return array{state:string, problems:string[]}
     *   R-1 applied → full rollback, R-2 rolled back but still recorded → record-only cleanup, R-3 already rolled back → no-op, R-4 inconsistent → abort.
     */
    public static function classifyRollback(array $st, ?string $configuredDb = null): array
    {
        $p = [];
        if ($configuredDb !== null && $st['db'] !== $configuredDb) return ['state' => 'R-4', 'problems' => ['P1: connected database is not the configured database']];
        foreach ($st['engines'] as $t => $e) if ($e !== 'InnoDB') return ['state' => 'R-4', 'problems' => ["P3: table $t is " . ($e === null ? 'missing' : "not InnoDB ($e)")]];
        $old = array_values(array_filter($st['nora'], fn($r) => strtolower($r['slug']) === self::OLD_SLUG));
        $new = array_values(array_filter($st['nora'], fn($r) => strtolower($r['slug']) === self::NEW_SLUG));
        $b = $st['backup'];
        if (count($new) === 1 && !$old && $b !== null && $st['rec040']) {
            if (isset($b['_invalid']) || (int)($b['agent_id'] ?? 0) !== (int)$new[0]['id'] || ($b['old_slug'] ?? null) !== self::OLD_SLUG)
                return ['state' => 'R-4', 'problems' => ['the backup does not describe this row (agent id or old slug differs)']];
            if ($new[0]['status'] !== 'paused') $p[] = 'P5: Nora is not paused (status ' . $new[0]['status'] . ')';
            if ($st['p8'] !== null && array_sum($st['p8']) > 0) $p[] = 'P8: Nora is not idle (commands ' . $st['p8']['commands'] . ', tasks ' . $st['p8']['tasks'] . ', decision notices ' . $st['p8']['notices'] . ')';
            if ($st['routing'] !== null && $st['routing'] !== 'direct') $p[] = 'ai_command_routing is not direct';
            if ($st['has041'] && $st['children'] > 0) $p[] = 'migration 041 has child commands (' . $st['children'] . ')';
            return ['state' => 'R-1', 'problems' => $p];
        }
        if (count($old) === 1 && !$new && $b === null) return ['state' => $st['rec040'] ? 'R-2' : 'R-3', 'problems' => []];
        return ['state' => 'R-4', 'problems' => ['inconsistent: ' . count($old) . ' ' . self::OLD_SLUG . ', ' . count($new) . ' ' . self::NEW_SLUG . ', backup ' . ($b === null ? 'absent' : 'present') . ', 040 ' . ($st['rec040'] ? 'recorded' : 'not recorded')]];
    }

    /** Plan token (D1-P): SHA-256 of the observed state. Any change between the dry-run and --apply/--rollback changes it. */
    public static function planToken(array $st, string $mode, string $extra = ''): string
    {
        $nora = array_map(fn($r) => [$r['id'], $r['slug'], $r['status'], $r['name'], $r['role'], $r['department']], $st['nora']);
        return hash('sha256', json_encode([$mode, $st['db'], $st['engines'], $st['rec036'], $st['rec040'], $nora, $st['dept'], $st['backup_sha'], $st['p8'], $st['hira'], $st['routing'], $st['has041'], $st['children'], $extra]));
    }

    // ------------------------------------------------------------------ advisory lock L-A
    public static function lockRun(\PDO $pdo): bool { return (int)$pdo->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)")->fetchColumn() === 1; }
    public static function unlockRun(\PDO $pdo): void { try { $pdo->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')")->fetchColumn(); } catch (\Throwable) { } }

    // ------------------------------------------------------------------ Phase 1: apply
    /**
     * One transaction: every precheck again under lock, then the rename. Throws NoraMasterRefused (rolled back, nothing written) when a check fails.
     * @param bool    $record   true = also INSERT the migrations row in this transaction (runner); false = migrate.php records it after we return
     * @param ?string $hira     Phase 0 Hira checksum that Phase 1 must see again (null = take the value read under lock)
     * @param ?callable $beforeCommit  test seam only (concurrency tests T-C2/T-C5/T-C6): called after the writes, before COMMIT, while every lock is held
     * @return string 'applied' (already recorded, nothing done) | 'renamed' | 'recorded' (record-only recovery)
     */
    public static function apply(\PDO $pdo, bool $record, ?string $hira = null, ?string $configuredDb = null, ?callable $beforeCommit = null): string
    {
        $pdo->beginTransaction();
        try {
            $st = self::observe($pdo, true);
            $c = self::classify($st, $configuredDb);
            if ($hira !== null && $st['hira'] !== $hira) $c = ['state' => 'blocked', 'problems' => array_merge($c['problems'], ['P9: Hira\'s row changed since the dry-run'])];
            if ($c['state'] === 'applied') { $pdo->rollBack(); return 'applied'; }
            if ($c['state'] === 'blocked') throw new NoraMasterRefused($c['problems']);
            if ($c['state'] === 'record_only') {
                if ($record) $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([self::MIGRATION]);
                $pdo->commit();
                return 'recorded';
            }
            $nora = $st['nora'][0];
            $deptCreated = 0;
            if (!$st['dept']) {
                $pdo->prepare("INSERT INTO ai_departments (slug,name,description,icon,color,requires,sort,created_at) VALUES (?,?,?,?,?,NULL,5,NOW())")
                    ->execute([self::DEPT_SLUG, self::DEPT_NAME, 'Central AI workforce management and orchestration', 'fa-diagram-project', '#7C3AED']);
                $deptCreated = 1;
            }
            $backup = ['agent_id' => (int)$nora['id'], 'old_slug' => $nora['slug'], 'old_name' => $nora['name'], 'old_role' => $nora['role'], 'old_department' => $nora['department'],
                'status_at_rename' => $nora['status'], 'dept_created' => $deptCreated, 'hira_checksum' => $st['hira'], 'at' => gmdate('c')];
            $pdo->prepare('INSERT INTO settings (skey, svalue) VALUES (?, ?)')->execute([self::BACKUP_KEY, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $u = $pdo->prepare("UPDATE ai_agents SET slug=?, name=?, role=?, department=? WHERE id=? AND slug=? AND status='paused'");
            $u->execute([self::NEW_SLUG, self::NEW_NAME, self::NEW_ROLE, self::DEPT_NAME, (int)$nora['id'], self::OLD_SLUG]);
            if ($u->rowCount() !== 1) throw new NoraMasterRefused(['the rename did not affect exactly one row']);
            if ($record) $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([self::MIGRATION]);
            if ($beforeCommit) $beforeCommit();
            $pdo->commit();
            return 'renamed';
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Phase 2 post-check after 040 (read-only). @return string[] problems ([] = PASS)
     */
    public static function postCheck(\PDO $pdo, string $hira): array
    {
        $st = self::observe($pdo);
        $p = [];
        $new = array_values(array_filter($st['nora'], fn($r) => strtolower($r['slug']) === self::NEW_SLUG));
        if (count($st['nora']) !== 1 || !$new) $p[] = 'Nora does not have exactly the new identity';
        elseif ($new[0]['status'] !== 'paused' || $new[0]['name'] !== self::NEW_NAME || $new[0]['role'] !== self::NEW_ROLE || $new[0]['department'] !== self::DEPT_NAME) $p[] = 'Nora\'s new row differs from the expected values or is not paused';
        if ($st['hira'] !== $hira) $p[] = 'Hira\'s checksum changed';
        if (count($st['dept']) !== 1 || $st['dept'][0]['requires'] !== null) $p[] = 'the AI Operations department is missing or locked';
        if ($st['backup'] === null) $p[] = 'the backup row is missing';
        if (!$st['rec040']) $p[] = '040 is not recorded';
        return $p;
    }

    // ------------------------------------------------------------------ R040
    /**
     * One transaction (D1-R): state detection and preconditions again under lock, then restore. Throws NoraMasterRefused when refused.
     * @return string 'R-1' (restored) | 'R-2' (record cleaned up) | 'R-3' (already rolled back, nothing done)
     */
    public static function rollback(\PDO $pdo, ?string $hira = null, ?string $configuredDb = null): string
    {
        $pdo->beginTransaction();
        try {
            $st = self::observe($pdo, true);
            $c = self::classifyRollback($st, $configuredDb);
            if ($hira !== null && $st['hira'] !== $hira) $c['problems'][] = 'Hira\'s row changed since the dry-run';
            if ($c['state'] === 'R-4' || $c['problems']) throw new NoraMasterRefused($c['problems'] ?: ['inconsistent state']);
            if ($c['state'] === 'R-3') { $pdo->rollBack(); return 'R-3'; }
            if ($c['state'] === 'R-2') {
                $pdo->prepare('DELETE FROM migrations WHERE name=?')->execute([self::MIGRATION]);
                $pdo->commit();
                return 'R-2';
            }
            $b = $st['backup'];
            $u = $pdo->prepare("UPDATE ai_agents SET slug=?, name=?, role=?, department=? WHERE id=? AND slug=? AND status='paused'");
            $u->execute([$b['old_slug'], $b['old_name'], $b['old_role'], $b['old_department'], (int)$b['agent_id'], self::NEW_SLUG]);
            if ($u->rowCount() !== 1) throw new NoraMasterRefused(['the restore did not affect exactly one row']);
            if ((int)($b['dept_created'] ?? 0) === 1) {
                $o = $pdo->prepare('SELECT COUNT(*) FROM ai_agents WHERE department=? AND id<>?' . ' LOCK IN SHARE MODE'); $o->execute([self::DEPT_NAME, (int)$b['agent_id']]);
                if ((int)$o->fetchColumn() === 0) $pdo->prepare('DELETE FROM ai_departments WHERE slug=? AND name=?')->execute([self::DEPT_SLUG, self::DEPT_NAME]);
            }
            $pdo->prepare('DELETE FROM settings WHERE skey=?')->execute([self::BACKUP_KEY]);
            $pdo->prepare('DELETE FROM migrations WHERE name=?')->execute([self::MIGRATION]);
            $pdo->commit();
            return 'R-1';
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** Post-check after R040 (read-only). $stored = the Hira checksum stored at rename time (from the backup), when known. */
    public static function rollbackPostCheck(\PDO $pdo, string $hira, ?string $stored): array
    {
        $st = self::observe($pdo);
        $p = [];
        $old = array_values(array_filter($st['nora'], fn($r) => strtolower($r['slug']) === self::OLD_SLUG));
        if (count($st['nora']) !== 1 || !$old) $p[] = 'Nora does not have exactly the old identity';
        elseif ($old[0]['status'] !== 'paused') $p[] = 'Nora is not paused';
        if ($st['hira'] !== $hira || ($stored !== null && $st['hira'] !== $stored)) $p[] = 'Hira\'s checksum changed';
        if ($st['backup'] !== null) $p[] = 'the backup row is still present';
        if ($st['rec040']) $p[] = '040 is still recorded';
        return $p;
    }

    // ------------------------------------------------------------------ local migrate.php
    /**
     * Entry point of database/migrations/040_nora_ai_master.php. Returns null when migrate.php may record 040 (renamed, or record-only recovery),
     * or "deferred: …" when a precondition is not met: then nothing was written and migrate.php does not record 040 (a fresh install has Nora active,
     * so 040 waits until she is paused and idle and is then applied by migrate.php in development, or by the production runner).
     *
     * R1 (production safety): migrate.php applies 040 only in an explicit development environment (APP_ENV in AUTO_APPLY_ENVS). Everywhere else —
     * APP_ENV=production/prod/live, any other value, or APP_ENV not set at all (production .env files carry no APP_ENV, see bin/preflight.php) —
     * 040 is always deferred before the database is touched, whatever Nora's status, and can only be applied with bin/prod_nora_master_040.php
     * (manifest, plan token, P1–P9). Deferring 040 never stops migrate.php from running the other migrations.
     */
    public const AUTO_APPLY_ENVS = ['testing', 'local', 'development', 'dev'];

    /** True only when APP_ENV explicitly names a development environment; fail closed otherwise. */
    public static function autoApplyAllowed(): bool
    {
        return in_array(strtolower(trim((string)env('APP_ENV', ''))), self::AUTO_APPLY_ENVS, true);
    }

    public static function forMigrate(\PDO $pdo): ?string
    {
        if (!self::autoApplyAllowed()) {
            $e = trim((string)env('APP_ENV', ''));
            return 'deferred: automatic 040 is disabled outside development (APP_ENV=' . ($e === '' ? 'not set' : $e) . ') — apply it only with bin/prod_nora_master_040.php (dry-run, then --apply --plan)';
        }
        if (!self::lockRun($pdo)) return 'deferred: another 040 run holds the lock';
        try {
            $c = self::classify(self::observe($pdo));
            if ($c['state'] === 'blocked') return 'deferred: ' . implode('; ', $c['problems']);
            try { self::apply($pdo, false); } catch (NoraMasterRefused $e) { return 'deferred: ' . implode('; ', $e->problems); }
            return null;
        } finally { self::unlockRun($pdo); }
    }
}
