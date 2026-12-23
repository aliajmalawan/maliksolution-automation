<?php
declare(strict_types=1);

namespace App\Services;

/**
 * HMAC-SHA256 signature of the Command Center → n8n AI-task webhook (ai.task.created / ai.task.decision).
 *
 * This is NOT a signature of the raw JSON body: it covers a fixed list of fields, in a fixed order, joined with "\n", exactly as the n8n node
 * "Nora · Task · Validate Event" builds `sign_input` and "Compute HMAC" (Crypto node, SHA256, HEX) / "Verify HMAC" check it:
 *
 *   v1 \n timestamp \n event_id \n event_type \n external_id \n agent.slug \n routing.method \n decision \n report_url \n (instruction | note)
 *
 * The free text is last so a field can never shift into its neighbour. Missing values are empty strings. The key is N8N_AI_TASKS_HMAC_KEY,
 * a dedicated secret that must never equal N8N_WEBHOOK_SECRET. Transport headers:  X-Awan-Task-Signature: v1=<64 hex>  and  X-Awan-Timestamp.
 */
final class AiTaskSignature
{
    public const VERSION = 'v1';
    public const MAX_SKEW = 300;          // seconds, same window as the n8n "Verify HMAC" node
    public const MIN_KEY_LENGTH = 32;

    /** The dedicated key, from the environment only (never stored in the database or shown in the UI). */
    public static function key(): string
    {
        return trim((string)env('N8N_AI_TASKS_HMAC_KEY', ''));
    }

    /** @return string '' when usable, otherwise why not (no secret is ever part of the message) */
    public static function keyProblem(?string $key = null): string
    {
        $key ??= self::key();
        if ($key === '') return 'N8N_AI_TASKS_HMAC_KEY is not set — tasks stay queued until the dedicated HMAC key is configured.';
        if (strlen($key) < self::MIN_KEY_LENGTH) return 'N8N_AI_TASKS_HMAC_KEY must be at least ' . self::MIN_KEY_LENGTH . ' characters.';
        $shared = N8nService::secret();
        if ($shared !== '' && hash_equals($shared, $key)) return 'N8N_AI_TASKS_HMAC_KEY must be different from N8N_WEBHOOK_SECRET.';
        return '';
    }

    /**
     * The exact text that is signed.
     * @param array{event_id:string,event_type:string,external_id:string,agent_slug:?string,routing_method:?string,decision:?string,report_url:string,text:?string} $f
     *        text = task.instruction for ai.task.created, note for ai.task.decision.
     */
    public static function signingString(string $timestamp, array $f): string
    {
        return implode("\n", [
            self::VERSION, $timestamp, (string)$f['event_id'], (string)$f['event_type'], (string)$f['external_id'],
            (string)($f['agent_slug'] ?? ''), (string)($f['routing_method'] ?? ''), (string)($f['decision'] ?? ''), (string)$f['report_url'], (string)($f['text'] ?? ''),
        ]);
    }

    /** "v1=" + 64 lowercase hex characters. */
    public static function sign(string $key, string $timestamp, array $f): string
    {
        return self::VERSION . '=' . hash_hmac('sha256', self::signingString($timestamp, $f), $key);
    }

    /** Header lines for one delivery attempt. $f must describe exactly the body that is sent. */
    public static function headers(string $key, array $f, ?int $now = null): array
    {
        $ts = (string)($now ?? time());
        return ['X-Awan-Timestamp: ' . $ts, 'X-Awan-Task-Signature: ' . self::sign($key, $ts, $f)];
    }

    /** Fields to sign, read from the JSON body that is about to be sent. Decision events carry no report url: n8n uses the fixed Inbox callback. */
    public static function fieldsFromBody(array $body, string $eventId, string $reportUrl): array
    {
        $created = ($body['event_type'] ?? '') === 'ai.task.created';
        return [
            'event_id' => $eventId, 'event_type' => (string)($body['event_type'] ?? ''), 'external_id' => (string)($body['task']['external_id'] ?? ''),
            'agent_slug' => (string)($body['agent']['slug'] ?? ''), 'routing_method' => (string)($body['routing']['method'] ?? ''), 'decision' => (string)($body['decision'] ?? ''),
            'report_url' => $reportUrl, 'text' => $created ? (string)($body['task']['instruction'] ?? '') : (string)($body['note'] ?? ''),
        ];
    }

    /**
     * Receiver-side check (what the n8n "Verify HMAC" node does). Fails closed. Used by the tests and available to any PHP receiver.
     * @return string '' when valid, otherwise the reason
     */
    public static function verify(string $key, string $timestamp, string $signature, array $f, ?int $now = null): string
    {
        if ($key === '') return 'signature check is not configured';
        if (!preg_match('/^[0-9]{10}$/', $timestamp) || abs(($now ?? time()) - (int)$timestamp) > self::MAX_SKEW) return 'missing or expired timestamp';
        if (!preg_match('/^v1=[0-9a-f]{64}$/', $signature)) return 'missing or malformed signature';
        return hash_equals(self::sign($key, $timestamp, $f), $signature) ? '' : 'invalid signature';
    }
    // ------------------------------------------------------------------ n8n → Inbox callbacks (POST /api/n8n/agent-task, agent nora-ai-csr)
    /**
     * Callback signing text (9 fields, "\n"-joined; same key, own direction tag so an Inbox→n8n signature can never be replayed as a callback):
     *   v1-callback \n timestamp \n event_id \n agent \n external_id \n status \n execution_id \n workflow_id \n text
     * text = output (completed / needs_approval) | error (failed) | '' (running). Missing values are ''. Headers: X-Awan-Timestamp,
     * X-Awan-Event-Id (the inbound task's event id; the recovery callback sends none and is contract v2, see CALLBACK_VERSION_2 below), X-Awan-Callback-Signature = v1=<64 hex>.
     */
    public const CALLBACK_VERSION = 'v1-callback';
    /** Allowed body keys per status (anything else is unsigned and refused). */
    public const CALLBACK_KEYS = [
        'running'        => ['agent', 'external_id', 'status'],
        'completed'      => ['agent', 'external_id', 'status', 'output', 'execution_id', 'workflow_id'],
        'needs_approval' => ['agent', 'external_id', 'status', 'output', 'execution_id', 'workflow_id'],
        'failed'         => ['agent', 'external_id', 'status', 'error', 'execution_id', 'workflow_id'],
    ];

    /**
     * Contract v2 (recovery callback only; Report Stuck Failed). Same 9 fields plus a 10th, the run identity, under its own direction tag so a v1
     * signature can never be read as v2 and the other way round:
     *   v2-callback \n timestamp \n '' \n agent \n external_id \n status \n '' \n '' \n error \n run_event_id
     * run_event_id = the event id of the run being recovered (the id the Inbox sent with that run's ai.task.created / ai.task.decision event; n8n keeps
     * it in its task registry). Headers: X-Awan-Callback-Version: 2, X-Awan-Run-Event-Id, X-Awan-Callback-Signature = v2=<64 hex>. The event-id header stays empty.
     */
    public const CALLBACK_VERSION_2 = 'v2-callback';

    /** Values that are signed, taken from the callback body. Non-string values become '' here (the shape check refuses them separately). $runEventId !== null = contract v2. */
    public static function callbackFields(array $in, string $eventId, ?string $runEventId = null): array
    {
        $s = static fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
        $status = $s('status');
        return ($runEventId !== null ? ['run_event_id' => $runEventId] : []) + [
            'event_id' => $eventId, 'agent' => $s('agent'), 'external_id' => $s('external_id'), 'status' => $status,
            'execution_id' => $s('execution_id'), 'workflow_id' => $s('workflow_id'),
            'text' => $status === 'failed' ? $s('error') : (in_array($status, ['completed', 'needs_approval'], true) ? $s('output') : ''),
        ];
    }

    public static function callbackSigningString(string $timestamp, array $f): string
    {
        $v2 = isset($f['run_event_id']);
        $parts = [$v2 ? self::CALLBACK_VERSION_2 : self::CALLBACK_VERSION, $timestamp, (string)$f['event_id'], (string)$f['agent'], (string)$f['external_id'], (string)$f['status'],
            (string)($f['execution_id'] ?? ''), (string)($f['workflow_id'] ?? ''), (string)($f['text'] ?? '')];
        if ($v2) $parts[] = (string)$f['run_event_id'];
        return implode("\n", $parts);
    }

    public static function signCallback(string $key, string $timestamp, array $f): string
    {
        return (isset($f['run_event_id']) ? 'v2' : self::VERSION) . '=' . hash_hmac('sha256', self::callbackSigningString($timestamp, $f), $key);
    }

    /** @return string '' when valid, otherwise the reason (expired_timestamp / missing_timestamp / malformed_signature / invalid_signature / not_configured) */
    public static function verifyCallback(string $key, string $timestamp, string $signature, array $f, ?int $now = null): string
    {
        if ($key === '') return 'not_configured';
        if (!preg_match('/^[0-9]{10}$/', $timestamp)) return 'missing_timestamp';
        if (abs(($now ?? time()) - (int)$timestamp) > self::MAX_SKEW) return 'expired_timestamp';
        if (!preg_match(isset($f['run_event_id']) ? '/^v2=[0-9a-f]{64}$/' : '/^v1=[0-9a-f]{64}$/', $signature)) return 'malformed_signature';
        return hash_equals(self::signCallback($key, $timestamp, $f), $signature) ? '' : 'invalid_signature';
    }

    /** '' when the body only holds signed keys of string type for its status; otherwise invalid_status / unsigned_field / invalid_field. */
    public static function callbackShapeProblem(array $in): string
    {
        $status = $in['status'] ?? null;
        if (!is_string($status) || !isset(self::CALLBACK_KEYS[$status])) return 'invalid_status';
        foreach ($in as $k => $v) {
            if (!in_array($k, self::CALLBACK_KEYS[$status], true)) return 'unsigned_field';
            if (!is_string($v)) return 'invalid_field';
        }
        return '';
    }
}
