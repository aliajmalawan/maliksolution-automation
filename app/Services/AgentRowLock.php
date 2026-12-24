<?php
namespace App\Services;

/**
 * Agent-row lock contract (ARL), Nora AI Master spec rev 6, D1-C.
 *
 * Every code path that creates, claims, dispatches, resumes, decides or reports work for an AI employee runs its writes through run():
 *   1. inside its own database transaction,
 *   2. the employee's ai_agents row is read with a SHARED lock (MariaDB 10.11: LOCK IN SHARE MODE) before the first write,
 *   3. the caller re-checks eligibility on that locked row, and
 *   4. the lock is held until COMMIT / ROLLBACK.
 * An exclusive lock on the same row (SELECT … FOR UPDATE in a maintenance migration, or UPDATE ai_agents … from pause / resume / edit) therefore
 * waits for every writer that already holds the shared lock, and every later writer waits for it and then sees the new status. Nothing here depends
 * on gap locks or on the isolation level: shared and exclusive record locks on a PRIMARY KEY behave the same under REPEATABLE READ and READ COMMITTED.
 *
 * Deadlocks and lock-wait timeouts are never retried silently: the transaction is rolled back (nothing written), the event is logged and
 * AgentRowLockBusy is thrown so the caller fails closed.
 */
final class AgentRowLock
{
    /** The shared-lock read. Executable MariaDB 10.11 SQL: no FOR SHARE. */
    public const LOCK_SQL = 'SELECT id, slug, status, source, name, department FROM ai_agents WHERE id = ? LOCK IN SHARE MODE';

    /** MySQL / MariaDB driver codes: 1213 deadlock, 1205 lock wait timeout. */
    private const BUSY_CODES = [1213, 1205];

    private static int $depth = 0;
    /** true while the outermost run() owns the transaction: last_seen_at updates are then written after COMMIT (see deferTouch()). */
    private static bool $defer = false;
    /** @var array<int,true> */
    private static array $touch = [];

    /**
     * Run $fn inside a transaction that holds a shared lock on agent $agentId (none when null: work that belongs to no employee yet).
     * $fn receives the locked row (id, slug, status, source, name, department) or null when the employee does not exist (any more).
     * Called inside an existing transaction it joins it; the lock is then held until that transaction ends.
     * @template T
     * @param callable(?array):T $fn
     * @return T
     */
    public static function run(?int $agentId, callable $fn): mixed
    {
        $pdo = db();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        $outer = self::$depth === 0;
        if ($outer) { self::$defer = $own; self::$touch = []; }
        self::$depth++;
        try {
            $locked = $agentId ? self::lock($agentId) : null;
            $result = $fn($locked);
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            self::$depth--;
            if ($outer) { self::$touch = []; self::$defer = false; }
            if (self::isBusy($e)) {
                log_error('agent row lock: ' . (self::code($e) === 1213 ? 'deadlock' : 'lock wait timeout') . ' on agent ' . (int)$agentId . ' — rolled back, nothing written');
                throw new AgentRowLockBusy('The AI employee is being changed right now (database lock conflict). Nothing was saved or sent. Please try again.', 0, $e);
            }
            throw $e;
        }
        self::$depth--;
        if ($outer) {
            $ids = array_keys(self::$touch); self::$touch = []; self::$defer = false;
            foreach ($ids as $id) { try { $pdo->prepare('UPDATE ai_agents SET last_seen_at=NOW() WHERE id=?')->execute([$id]); } catch (\Throwable $e) { log_error('agent last_seen_at: ' . $e->getMessage()); } }
        }
        return $result;
    }

    /** The shared lock itself. Only meaningful inside a transaction. @return ?array the locked row, null = no such employee */
    public static function lock(int $agentId): ?array
    {
        $st = db()->prepare(self::LOCK_SQL); $st->execute([$agentId]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * last_seen_at is bookkeeping, not work. Writing it inside the transaction would upgrade the shared lock to an exclusive one, and two
     * concurrent writers for the same employee would deadlock on that upgrade. Inside run() it is therefore written right after COMMIT.
     * @return bool true = deferred, the caller must not write it now
     */
    public static function deferTouch(int $agentId): bool
    {
        if (self::$depth === 0 || !self::$defer) return false;
        self::$touch[$agentId] = true;
        return true;
    }

    public static function isBusy(\Throwable $e): bool
    {
        for ($x = $e; $x; $x = $x->getPrevious()) if ($x instanceof \PDOException && in_array(self::code($x), self::BUSY_CODES, true)) return true;
        return false;
    }

    private static function code(\Throwable $e): int
    {
        for ($x = $e; $x; $x = $x->getPrevious()) if ($x instanceof \PDOException) return (int)($x->errorInfo[1] ?? 0);
        return 0;
    }
}
