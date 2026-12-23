<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Optional HMAC check for n8n → Inbox callbacks of the AI employee "nora-ai-csr" (POST /api/n8n/agent-task, action task).
 * The shared-secret check (X-Awan-Signature) in N8nController stays and always runs first; this is an additional layer.
 *
 * N8N_AI_TASKS_CALLBACK_HMAC:  off (default, also when unset) → nothing changes
 *                              optional → a callback WITHOUT X-Awan-Callback-Signature is accepted as before; one WITH it must be valid
 *                              required → every Nora task callback must carry a valid signature
 *                              anything else → treated as required (a typo must never weaken a security setting)
 * Applies ONLY to agent nora-ai-csr with action "task" (the default action). Hira, other agents, heartbeat, health, log, get and every other
 * endpoint are never touched.
 *
 * Contract: see AiTaskSignature (callback section). A verified signature is remembered for 10 minutes (table n8n_callback_replays, migration 039);
 * the same signature again is answered 200 {ok:true, duplicate:true} and NOT processed again. The claim is atomic (PRIMARY KEY) and is released
 * when processing itself failed with a 5xx/exception, so a genuine retry of the same bytes is not lost. Keys, signatures and output are never logged.
 */
final class AiTaskCallbackAuth
{
    public const AGENT_SLUG = 'nora-ai-csr';
    public const RETENTION_MINUTES = 10;

    public static function mode(): string
    {
        $m = strtolower(trim((string)env('N8N_AI_TASKS_CALLBACK_HMAC', '')));
        if ($m === '') return 'off';
        return in_array($m, ['off', 'optional', 'required'], true) ? $m : 'required';
    }

    /** agent nora-ai-csr (slug compared the way the database resolves it) and action task (missing / non-string action = task, as in AiAgentService::handleApi). */
    public static function applies(array $in): bool
    {
        if ((is_string($in['action'] ?? null) ? $in['action'] : 'task') !== 'task') return false;
        return self::isNora($in);
    }

    /** Does this request act for nora-ai-csr? Any action; the slug is compared the way the database resolves it, so a spelling variant cannot dodge the check. */
    public static function isNora(array $in): bool
    {
        if (!is_string($in['agent'] ?? null)) return false;
        $slug = trim($in['agent']);
        if (strtolower($slug) === self::AGENT_SLUG) return true;
        if ($slug === '' || !AiAgentService::ready()) return false;
        $a = AiAgentService::findBySlug($slug);
        return $a !== null && strtolower((string)$a['slug']) === self::AGENT_SLUG;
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

        if (AiTaskSignature::keyProblem() !== '') return ['respond' => [503, ['ok' => false, 'error' => 'Callback signature check is not configured on this server', 'reason' => 'hmac_not_configured']], 'claim' => null];
        if ($eid !== '' && !preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $eid)) return self::reject(401, 'invalid_event_id', 'Invalid event id');
        // Contract: ONLY the recovery callback (Report Stuck Failed: status failed, no execution_id, no workflow_id) may come without an event id.
        if ($eid === '' && !self::isRecoveryCallback($in)) return self::reject(401, 'invalid_event_id', 'An event id is required');

        $why = AiTaskSignature::verifyCallback(AiTaskSignature::key(), $ts, $sig, AiTaskSignature::callbackFields($in, $eid), $now);
        if ($why !== '') return self::reject(401, $why, 'Invalid callback signature');

        // authenticated: now the body must hold only what the signature covers
        $shape = AiTaskSignature::callbackShapeProblem($in);
        if ($shape !== '') return self::reject(422, $shape, $shape === 'invalid_status' ? 'status must be running, completed, needs_approval or failed' : 'The callback holds fields that are not covered by the signature');

        $token = hash('sha256', 'callback|' . $sig);
        $claimed = self::claim($token);
        if ($claimed === null) return ['respond' => [503, ['ok' => false, 'error' => 'Callback replay protection is not available (migration 039)', 'reason' => 'replay_store_unavailable']], 'claim' => null];
        if ($claimed === false) return ['respond' => [200, ['ok' => true, 'duplicate' => true]], 'claim' => null];
        return ['respond' => null, 'claim' => $token];
    }

    /** The one callback without an event id: status failed and neither execution_id nor workflow_id (the stuck-task recovery path has no run of its own). */
    public static function isRecoveryCallback(array $in): bool
    {
        $empty = static fn(string $k): bool => !array_key_exists($k, $in) || $in[$k] === '';
        return ($in['status'] ?? null) === 'failed' && $empty('execution_id') && $empty('workflow_id');
    }

    /** Call after processing: a 5xx means the work did not happen, so the claim is released and the same request may be retried. */
    public static function finish(?string $claim, int $httpCode): void
    {
        if ($claim !== null && $httpCode >= 500) self::release($claim);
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
