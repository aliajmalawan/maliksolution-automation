<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Optional HMAC check for n8n → Inbox callbacks of the AI employee Nora (canonical slug nora-ai-master, legacy alias nora-ai-csr; POST /api/n8n/agent-task, action task).
 * The shared-secret check (X-Awan-Signature) in N8nController stays and always runs first; this is an additional layer.
 *
 * N8N_AI_TASKS_CALLBACK_HMAC:  off (default, also when unset) → nothing changes
 *                              optional → a callback WITHOUT X-Awan-Callback-Signature is accepted as before; one WITH it must be valid
 *                              required → every Nora task callback must carry a valid signature
 *                              anything else → treated as required (a typo must never weaken a security setting)
 * Applies ONLY to Nora (either slug, see NORA_SLUGS) with action "task" (the default action). Hira, other agents, heartbeat, health, log, get and every other
 * endpoint are never touched.
 *
 * Contract: see AiTaskSignature (callback section). A verified signature is remembered for 10 minutes (table n8n_callback_replays, migration 039);
 * the same signature again is answered 200 {ok:true, duplicate:true} and NOT processed again. The claim is atomic (PRIMARY KEY) and is released
 * when processing itself failed with a 5xx/exception, so a genuine retry of the same bytes is not lost. Keys, signatures and output are never logged.
 */
final class AiTaskCallbackAuth
{
    /**
     * Nora's identity (spec rev 6, C1 / D7). Canonical slug after migration 040: nora-ai-master. The legacy slug nora-ai-csr stays an alias until a
     * cleanup PR: before 040 it is the row's slug, after 040 AiAgentService::findBySlug() resolves it to the renamed row. Both are reserved for Nora.
     * The callback signature always covers the literal agent string of the body (E6): nothing is normalised or re-signed here.
     */
    public const NORA_SLUG = 'nora-ai-master';
    public const NORA_LEGACY_SLUG = 'nora-ai-csr';
    public const NORA_SLUGS = [self::NORA_SLUG, self::NORA_LEGACY_SLUG];
    /** @deprecated alias of NORA_SLUG; compare with isNoraSlug() instead (a row may still carry the legacy slug before 040). */
    public const AGENT_SLUG = self::NORA_SLUG;
    public const RETENTION_MINUTES = 10;

    public static function mode(): string
    {
        $m = strtolower(trim((string)env('N8N_AI_TASKS_CALLBACK_HMAC', '')));
        if ($m === '') return 'off';
        return in_array($m, ['off', 'optional', 'required'], true) ? $m : 'required';
    }

    /** Nora (slug compared the way the database resolves it) and action task (missing / non-string action = task, as in AiAgentService::handleApi). */
    public static function applies(array $in): bool
    {
        if ((is_string($in['action'] ?? null) ? $in['action'] : 'task') !== 'task') return false;
        return self::isNora($in);
    }

    /** Is this one of Nora's slugs (canonical or legacy alias)? Case-insensitive, like the slug column's collation. */
    public static function isNoraSlug(?string $slug): bool
    {
        return $slug !== null && in_array(strtolower(trim($slug)), self::NORA_SLUGS, true);
    }

    /** Does this request act for Nora (either slug)? Any action; the slug is compared the way the database resolves it, so a spelling variant cannot dodge the check. */
    public static function isNora(array $in): bool
    {
        if (!is_string($in['agent'] ?? null)) return false;
        $slug = trim($in['agent']);
        if (self::isNoraSlug($slug)) return true;
        if ($slug === '' || !AiAgentService::ready()) return false;
        $a = AiAgentService::findBySlug($slug);
        return $a !== null && self::isNoraSlug((string)$a['slug']);
    }

    /**
     * @param array $in      decoded callback body
     * @param array $server  $_SERVER
     * @return array{respond:?array{0:int,1:array},claim:?string}  respond = answer immediately (HTTP code, body); claim = replay token to pass to finish()
     */
    public static function gate(array $in, array $server, ?int $now = null): array
    {
        $pass = ['respond' => null, 'claim' => null];
        $mode = self::mode();
        if ($mode === 'off' || !self::applies($in)) return $pass;

        if (!array_key_exists('HTTP_X_AWAN_CALLBACK_SIGNATURE', $server)) {
            return $mode === 'optional' ? $pass : self::reject(401, 'missing_signature', 'A callback signature is required');
        }
        $sig = (string)$server['HTTP_X_AWAN_CALLBACK_SIGNATURE'];
        $ts = (string)($server['HTTP_X_AWAN_TIMESTAMP'] ?? '');
        $eid = (string)($server['HTTP_X_AWAN_EVENT_ID'] ?? '');
        $ver = (string)($server['HTTP_X_AWAN_CALLBACK_VERSION'] ?? '');
        $rid = (string)($server['HTTP_X_AWAN_RUN_EVENT_ID'] ?? '');

        if (AiTaskSignature::keyProblem() !== '') return ['respond' => [503, ['ok' => false, 'error' => 'Callback signature check is not configured on this server', 'reason' => 'hmac_not_configured']], 'claim' => null];
        if (!in_array($ver, ['', '1', '2'], true)) return self::reject(401, 'unsupported_contract_version', 'Unsupported callback contract version');
        $v2 = $ver === '2';
        $idRule = '/^[A-Za-z0-9._:-]{8,100}$/';
        if ($eid !== '' && !preg_match($idRule, $eid)) return self::reject(401, 'invalid_event_id', 'Invalid event id');
        if ($v2) {
            // Contract v2 exists for the recovery callback only. Its run identity is a SIGNED field (10th); the event-id header stays empty.
            if (!self::isRecoveryCallback($in)) return self::reject(401, 'invalid_contract_version', 'Contract v2 is only for the recovery callback');
            if ($eid !== '') return self::reject(401, 'invalid_event_id', 'A v2 recovery callback carries no event id');
            if ($rid === '') return self::reject(401, 'missing_run_id', 'A run id is required');
            if (!preg_match($idRule, $rid)) return self::reject(401, 'invalid_run_id', 'Invalid run id');
        } elseif ($eid === '') {
            // v1: every callback carries the event id of its run. The recovery callback (Report Stuck Failed) used to be the one exception; it now needs v2.
            return self::isRecoveryCallback($in)
                ? self::reject(401, 'missing_run_id', 'A recovery callback must name the run it recovers (callback contract v2)')
                : self::reject(401, 'invalid_event_id', 'An event id is required');
        }

        $why = AiTaskSignature::verifyCallback(AiTaskSignature::key(), $ts, $sig, AiTaskSignature::callbackFields($in, $eid, $v2 ? $rid : null), $now);
        if ($why !== '') return self::reject(401, $why, 'Invalid callback signature');

        // authenticated: now the body must hold only what the signature covers
        $shape = AiTaskSignature::callbackShapeProblem($in);
        if ($shape !== '') return self::reject(422, $shape, $shape === 'invalid_status' ? 'status must be running, completed, needs_approval or failed' : 'The callback holds fields that are not covered by the signature');

        // L2: the (signed) event id is the one of the run that started this execution; for a v2 recovery callback it is the (signed) run id. Only the CURRENT
        // run of a Command Center task may report on it: after a Retry a late callback of the earlier run is refused, and so is an id that belongs to another task.
        $bind = $v2 ? $rid : $eid;
        if ($bind !== '' && self::isStaleRun($in, $bind)) return ['respond' => [409, ['ok' => false, 'error' => 'This callback belongs to an earlier run of the task. Stop the run.', 'reason' => 'stale_run']], 'claim' => null];

        $token = hash('sha256', 'callback|' . $sig);
        $claimed = self::claim($token);
        if ($claimed === null) return ['respond' => [503, ['ok' => false, 'error' => 'Callback replay protection is not available (migration 039)', 'reason' => 'replay_store_unavailable']], 'claim' => null];
        if ($claimed === false) return ['respond' => [200, ['ok' => true, 'duplicate' => true]], 'claim' => null];
        return ['respond' => null, 'claim' => $token];
    }

    /** true = the task is a Command Center task and $eid is not an event id of its current run. Tasks that are not Command Center tasks are not bound. */
    public static function isStaleRun(array $in, string $eid): bool
    {
        $ext = is_scalar($in['external_id'] ?? null) ? trim((string)$in['external_id']) : '';
        $cmd = $ext !== '' ? AiTaskCommandService::byUuid($ext) : null;
        return $cmd !== null && !in_array($eid, AiTaskCommandService::currentEventIds($cmd), true);
    }

    /** The recovery callback (Report Stuck Failed): status failed and neither execution_id nor workflow_id. It has no event id of its own and names the run it recovers (contract v2). */
    public static function isRecoveryCallback(array $in): bool
    {
        $empty = static fn(string $k): bool => !array_key_exists($k, $in) || $in[$k] === '';
        return ($in['status'] ?? null) === 'failed' && $empty('execution_id') && $empty('workflow_id');
    }

    /**
     * Call after processing. Only a 2xx answer keeps the claim (that callback was processed, its exact repeat is a duplicate).
     * Every other answer (409 approval_pending / already_completed / cancelled, 422, 5xx …) changed nothing, so the claim is released:
     * the same signed request is answered again with the same meaningful refusal instead of "200 duplicate".
     */
    public static function finish(?string $claim, int $httpCode): void
    {
        if ($claim !== null && ($httpCode < 200 || $httpCode >= 300)) self::release($claim);
    }

    /** Atomic first-wins. true = claimed, false = duplicate (already seen in the last 10 minutes), null = store unavailable (fail closed). */
    public static function claim(string $token): ?bool
    {
        try {
            $pdo = db();
            $pdo->prepare('DELETE FROM n8n_callback_replays WHERE sig_hash=? AND seen_at < NOW() - INTERVAL ' . self::RETENTION_MINUTES . ' MINUTE')->execute([$token]);
            try {
                $pdo->prepare('INSERT INTO n8n_callback_replays (sig_hash, seen_at) VALUES (?, NOW())')->execute([$token]);
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) return false;
                throw $e;
            }
            if (random_int(1, 25) === 1) $pdo->exec('DELETE FROM n8n_callback_replays WHERE seen_at < NOW() - INTERVAL ' . self::RETENTION_MINUTES . ' MINUTE');
            return true;
        } catch (\Throwable $e) {
            log_error('n8n callback replay store unavailable: ' . get_class($e));   // class only: no SQL, no values
            return null;
        }
    }

    public static function release(string $token): void
    {
        try { db()->prepare('DELETE FROM n8n_callback_replays WHERE sig_hash=?')->execute([$token]); } catch (\Throwable) { /* it expires after 10 minutes anyway */ }
    }

    private static function reject(int $code, string $reason, string $error): array
    {
        if ($code === 401 && !rate_limit('n8n-cb-bad:' . client_ip(), 30, 60, $wait)) too_many_requests($wait);   // hammering with bad signatures
        log_error('n8n api/n8n/agent-task callback rejected: ' . $reason);
        return ['respond' => [$code, ['ok' => false, 'error' => $error, 'reason' => $reason]], 'claim' => null];
    }
}
