<?php
namespace App\Services;

/**
 * Strict pause (PR #2, Option B): a decision on a task whose AI employee is not active (paused, planned) is refused.
 * Thrown before any write: no approval row, no task/command status change, no event, no audit, no notice. Answered with HTTP 409, reason "agent_paused".
 */
final class AgentPausedException extends \RuntimeException
{
    public const REASON = 'agent_paused';

    public function __construct(public readonly string $agentName = '', public readonly string $agentStatus = 'paused')
    {
        $who = $agentName !== '' ? $agentName : 'This AI employee';
        parent::__construct("$who is $agentStatus. Approval decisions are refused while the AI employee is not active — nothing was saved or sent. Resume the AI employee first, then decide again.");
    }

    /** @param ?array $agent an ai_agents row (locked or not); null = no such employee (handled by the caller) */
    public static function assertActive(?array $agent): void
    {
        if ($agent && (string)($agent['status'] ?? '') !== 'active') throw new self((string)($agent['name'] ?? ''), (string)($agent['status'] ?? 'paused'));
    }
}
