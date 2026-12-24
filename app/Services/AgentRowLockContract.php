<?php
namespace App\Services;

/**
 * Deployment check for the agent-row lock contract (spec rev 6, D1-C "Fail-closed rule" and D1-P item 6).
 *
 * The production runner of migration 040 must refuse unless the files that implement the contract are deployed byte-identically.
 * This class only compares files: it reads nothing from the database, writes nothing and calls nothing else, so it can run before anything is locked.
 * The expected blob IDs are those of the reviewed commit (`git rev-parse <commit>:<path>`); they are embedded in the runner, not here.
 */
final class AgentRowLockContract
{
    public const VERSION = 'arl-v1';

    /** Every file the contract depends on (paths relative to the application root). */
    public const FILES = [
        'app/Services/AgentRowLock.php',
        'app/Services/AgentRowLockBusy.php',
        'app/Services/AgentPausedException.php',
        'app/Services/AiTaskCommandService.php',
        'app/Services/AiAgentService.php',
    ];

    /** Git blob ID (SHA-1 of "blob <size>\0<bytes>"), the same value `git hash-object <file>` prints for the raw bytes. null = no such file. */
    public static function blob(string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) return null;
        $bytes = (string)file_get_contents($file);
        return sha1('blob ' . strlen($bytes) . "\0" . $bytes);
    }

    /**
     * @param array<string,string> $expected path => expected blob ID, for every path in FILES
     * @return string[] problems; an empty list means the contract is deployed exactly as reviewed
     */
    public static function verify(string $root, array $expected): array
    {
        $problems = [];
        foreach (self::FILES as $path) {
            $want = strtolower(trim((string)($expected[$path] ?? '')));
            if (!preg_match('/^[0-9a-f]{40}$/', $want)) { $problems[] = "no expected blob for $path"; continue; }
            $have = self::blob(rtrim($root, '/\\') . '/' . $path);
            if ($have === null) $problems[] = "missing: $path";
            elseif (!hash_equals($want, $have)) $problems[] = "modified: $path";
        }
        foreach (array_keys($expected) as $path) if (!in_array($path, self::FILES, true)) $problems[] = "unexpected entry: $path";
        return $problems;
    }
}
