<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Dedicated credential of the AI employee Nora (canonical slug nora-ai-master after migration 040, legacy alias nora-ai-csr; both resolve to the
 * same row and are recognised by AiTaskCallbackAuth::isNora()) on POST /api/n8n/agent-task (N8N_NORA_TASK_SECRET).
 *
 * The caller is identified by WHICH SECRET it sent in X-Awan-Signature, never by the agent name in the body:
 *   Nora secret    → may act for Nora only (either slug), on /api/n8n/agent-task only (every other endpoint checks N8nService::verify and answers 401)
 *   shared secret  → every other agent and endpoint exactly as before, but never Nora (neither slug)
 *
 * Fail closed: while the Nora secret is missing or unsafe nobody can act for Nora; there is no fallback to the shared secret.
 * This is independent of the callback HMAC (AiTaskCallbackAuth), which still runs afterwards. The secret is never logged, returned or sent anywhere:
 * n8n has its own copy in its credential store.
 *
 * The other direction (Inbox → Nora's n8n webhook) must not disclose a credential that opens the Inbox, because n8n keeps received headers in its execution
 * data. So a delivery carries neither the Nora secret nor the shared secret, only:
 *   X-Awan-Task-Signature   the existing HMAC (proves origin and content; the key itself is never sent)
 *   X-Awan-Delivery-Token   N8N_NORA_DELIVERY_TOKEN, the Header Auth value of that one webhook; no Inbox endpoint accepts it
 */
final class NoraTaskAuth
{
    public const MIN_LENGTH = 32;

    private static function secret(): string { return trim((string)env('N8N_NORA_TASK_SECRET', '')); }

    private static function deliveryToken(): string { return trim((string)env('N8N_NORA_DELIVERY_TOKEN', '')); }

    /** '' when the delivery token is usable, otherwise why not (never contains a value). It must not be any value that opens the Inbox or signs for it. */
    public static function deliveryProblem(): string
    {
        $t = self::deliveryToken();
        if ($t === '') return 'N8N_NORA_DELIVERY_TOKEN is not set.';
        if (strlen($t) < self::MIN_LENGTH) return 'N8N_NORA_DELIVERY_TOKEN must be at least ' . self::MIN_LENGTH . ' characters.';
        if (str_contains($t, "\r") || str_contains($t, "\n")) return 'N8N_NORA_DELIVERY_TOKEN must be a single line.';
        foreach (['N8N_NORA_TASK_SECRET' => self::secret(), 'N8N_WEBHOOK_SECRET' => trim(N8nService::secret()), 'N8N_AI_TASKS_HMAC_KEY' => AiTaskSignature::key()] as $name => $other)
            if ($other !== '' && hash_equals($other, $t)) return "N8N_NORA_DELIVERY_TOKEN must be different from $name.";
        return '';
    }

    /** The Header Auth header of a delivery to Nora's webhook. Call only after deliveryProblem() === ''. */
    public static function deliveryHeader(): string { return 'X-Awan-Delivery-Token: ' . self::deliveryToken(); }

    /** '' when usable, otherwise why not (never contains a value). */
    public static function problem(): string
    {
        $s = self::secret();
        if ($s === '') return 'N8N_NORA_TASK_SECRET is not set.';
        if (strlen($s) < self::MIN_LENGTH) return 'N8N_NORA_TASK_SECRET must be at least ' . self::MIN_LENGTH . ' characters.';
        if (str_contains($s, "\r") || str_contains($s, "\n")) return 'N8N_NORA_TASK_SECRET must be a single line.';
        if (hash_equals($s, trim(N8nService::secret()))) return 'N8N_NORA_TASK_SECRET must be different from N8N_WEBHOOK_SECRET.';
        if (hash_equals($s, AiTaskSignature::key())) return 'N8N_NORA_TASK_SECRET must be different from N8N_AI_TASKS_HMAC_KEY.';
        return '';
    }

    public static function verify(?string $signature): bool
    {
        return is_string($signature) && $signature !== '' && self::problem() === '' && hash_equals(self::secret(), $signature);
    }

    /**
     * Binds the credential to the agent. Call only after the request was authenticated by one of the two secrets.
     * @return ?array{0:int,1:array} null = allowed, otherwise the refusal (HTTP code, body)
     */
    public static function refusal(array $in, ?string $signature): ?array
    {
        $isNora = AiTaskCallbackAuth::isNora($in);
        if (self::verify($signature)) {
            if (!$isNora) return [403, ['ok' => false, 'error' => 'This credential can only be used for Nora AI.', 'reason' => 'agent_not_allowed_for_credential']];
            // free text is redacted when stored (redact_secrets); identifiers are stored as they are, so the secret must not be in one
            foreach (['external_id', 'kind'] as $k) if (is_scalar($in[$k] ?? null) && str_contains((string)$in[$k], self::secret()))
                return [422, ['ok' => false, 'error' => "$k must not contain a credential", 'reason' => 'credential_in_payload']];
            return null;
        }
        if (!$isNora) return null;   // shared secret, any other agent: unchanged
        if (self::problem() !== '') return [503, ['ok' => false, 'error' => 'Nora AI authentication is not configured on this server', 'reason' => 'nora_auth_not_configured']];
        return [401, ['ok' => false, 'error' => 'Nora AI requires its own credential', 'reason' => 'nora_auth_required']];
    }
}
