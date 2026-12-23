<?php
namespace App\Controllers;

use App\Services\{AiAgentService, ApiLogService, N8nActionService, N8nService};

/**
 * Machine endpoints for n8n:
 *   POST /api/n8n/reply   — send an AI reply into a conversation (N8nService::processReply)
 *   POST /api/n8n/action  — run an owner/admin action on the inbox, e.g. create a template (N8nActionService::run)
 *   POST /api/n8n/agent-task — an AI employee reports a task, progress, log line or hand-off (AiAgentService::handleApi)
 * Authenticated by the shared X-Awan-Signature Header Auth credential, not by a browser session or CSRF token.
 */
class N8nController
{
    private const MAX_BODY = 65536;

    public function reply(): void
    {
        $in = $this->authenticatedJson('api/n8n/reply');
        [$code, $body] = N8nService::processReply($in);
        ApiLogService::record('in', 'POST', 'api/n8n/reply', $code, null, $code >= 400 ? (string)($body['error'] ?? '') : null);
        json_out($body, $code);
    }

    public function action(): void
    {
        $in = $this->authenticatedJson('api/n8n/action');
        $action = is_string($in['action'] ?? null) ? trim($in['action']) : '';
        if (!preg_match('/^[a-z_]{2,40}$/', $action)) json_out(['ok' => false, 'error' => 'Invalid or missing field: action', 'actions' => array_keys(N8nActionService::ACTIONS)], 422);
        $params = $in['params'] ?? [];
        if (is_string($params)) $params = json_decode($params, true); // AI tools sometimes send params as a JSON string
        if (!is_array($params)) json_out(['ok' => false, 'error' => 'params must be a JSON object'], 422);

        [$code, $body] = N8nActionService::run($action, $params);
        ApiLogService::record('in', 'POST', 'api/n8n/action ' . $action, $code, null, $code >= 400 ? (string)($body['error'] ?? '') : null);
        json_out($body, $code);
    }

    public function agentTask(): void
    {
        $in = $this->authenticatedJson('api/n8n/agent-task', true);
        $deny = \App\Services\NoraTaskAuth::refusal($in, $_SERVER['HTTP_X_AWAN_SIGNATURE'] ?? null);   // Nora has her own secret (N8N_NORA_TASK_SECRET); the shared one never acts for her
        if ($deny !== null) {
            log_error('n8n api/n8n/agent-task rejected: ' . $deny[1]['reason']);
            ApiLogService::record('in', 'POST', 'api/n8n/agent-task', $deny[0], null, (string)$deny[1]['error']);
            json_out($deny[1], $deny[0]);
        }
        $cb = \App\Services\AiTaskCallbackAuth::gate($in, $_SERVER);   // extra HMAC layer for nora-ai-csr task callbacks only (N8N_AI_TASKS_CALLBACK_HMAC, default off)
        if ($cb['respond'] !== null) {
            [$rc, $rb] = $cb['respond'];
            ApiLogService::record('in', 'POST', 'api/n8n/agent-task', $rc, null, $rc >= 400 ? (string)($rb['error'] ?? '') : null);
            json_out($rb, $rc);
        }
        try { [$code, $body] = AiAgentService::handleApi($in); }
        catch (\Throwable $e) { \App\Services\AiTaskCallbackAuth::finish($cb['claim'], 500); throw $e; }
        \App\Services\AiTaskCallbackAuth::finish($cb['claim'], $code);
        ApiLogService::record('in', 'POST', 'api/n8n/agent-task', $code, null, $code >= 400 ? (string)($body['error'] ?? '') : null);
        json_out($body, $code);
    }

    /** Shared guard: configured secret, size limit, X-Awan-Signature, JSON object body. */
    private function authenticatedJson(string $endpoint, bool $allowNora = false): array
    {
        if (strlen(N8nService::secret()) < 16) {
            json_out(['ok' => false, 'error' => 'n8n integration is not configured on this server'], 503);
        }

        $raw = (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) json_out(['ok' => false, 'error' => 'Payload too large'], 413);

        $sig = $_SERVER['HTTP_X_AWAN_SIGNATURE'] ?? null;
        if (!N8nService::verify($sig) && !($allowNora && \App\Services\NoraTaskAuth::verify($sig))) {
            if (!rate_limit('n8n-bad:' . client_ip(), 30, 60, $wait)) too_many_requests($wait); // hammering with bad signatures
            log_error("n8n $endpoint rejected: invalid or missing X-Awan-Signature");
            ApiLogService::record('in', 'POST', $endpoint, 401, null, 'Rejected: invalid or missing X-Awan-Signature');
            json_out(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        $in = json_decode($raw, true);
        if (!is_array($in)) json_out(['ok' => false, 'error' => 'Body must be a JSON object'], 400);
        return $in;
    }
}
