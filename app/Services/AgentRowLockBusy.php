<?php
namespace App\Services;

/** A deadlock or lock-wait timeout under the agent-row lock (AgentRowLock): rolled back, nothing written, the caller fails closed. */
final class AgentRowLockBusy extends \RuntimeException {}
