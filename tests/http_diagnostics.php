<?php
/**
 * Test-only HTTP diagnostics. Used by tests/ai_task_commands.php (and covered by tests/http_diagnostics_test.php); never loaded by the application.
 *
 * When a request made by a test comes back with no response, a curl error, a 5xx, an empty body, or (for a request that expects JSON) a redirect or a
 * body that is not JSON, one line is written to STDERR:  "  DIAG {json}"  (and appended to the file named by TEST_HTTP_DIAG_FILE, if set).
 * It only observes: it never changes the response the test receives, so no assertion or expected result is affected.
 *
 * Logged: test case (current group + test-file line), HTTP status, content type, curl errno/error, duration, whether JSON decoding succeeded, body length
 * and the body (redacted, then cut to at most 2048 bytes). Never logged: request headers, cookies, cookie-jar contents, authorization or signature
 * headers, request bodies. Known secret values registered by the test are replaced, JSON fields with sensitive names are redacted, and long
 * key-like strings (hex/base64, CSRF tokens) are masked.
 */
final class HttpDiag
{
    public const MAX_BODY = 2048;
    public const MARK = '[redacted]';
    private const SENSITIVE_KEY = '/(pass(word)?|secret|token|api[_-]?key|app[_-]?key|hmac|signature|authori[sz]ation|cookie|csrf|session|credential|private)/i';

    /** @var string[] */
    private static array $secrets = [];

    /** Register literal values that must never appear in diagnostics (empty and very short values are ignored). */
    public static function addSecrets(iterable $values): void
    {
        foreach ($values as $v) if (is_string($v) && strlen(trim($v)) >= 6) self::$secrets[] = trim($v);
        self::$secrets = array_values(array_unique(self::$secrets));
        usort(self::$secrets, fn($a, $b) => strlen($b) <=> strlen($a));   // longest first, so a secret containing another is removed whole
    }

    public static function resetSecrets(): void { self::$secrets = []; }

    /**
     * Why this response deserves a diagnostic line, or null when it looks normal.
     * Expected negative answers (4xx with a JSON body) are NOT logged: the suite provokes many of them on purpose.
     */
    public static function reason(int $status, int $curlErrno, string $body, bool $expectJson, bool $jsonOk): ?string
    {
        if ($curlErrno !== 0) return 'curl_error';
        if ($status === 0) return 'no_response';
        if ($status >= 500) return 'server_error';
        if ($status >= 300 && $status < 400) return $expectJson ? 'redirect' : null;   // a JSON call answered by a redirect usually means a lost session
        if ($status === 204) return null;                                               // No Content: an empty body is the expected answer
        if (trim($body) === '') return 'empty_body';
        if ($expectJson && !$jsonOk) return 'non_json';
        return null;
    }

    /** Redacts a response body, then cuts it to MAX_BODY bytes on a UTF-8 boundary. */
    public static function redact(string $body): string
    {
        foreach (self::$secrets as $s) $body = str_replace($s, self::MARK, $body);
        $j = json_decode($body, true);
        if (is_array($j)) {
            $body = (string)json_encode(self::redactArray($j), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        } else {
            // text / HTML: CSRF fields, key=value pairs with sensitive names, Set-Cookie-like lines
            $body = (string)preg_replace('/(name="(?:_csrf|csrf-token)"\s+(?:value|content)=")[^"]*(")/i', '$1' . self::MARK . '$2', $body);
            $body = (string)preg_replace('/((?:pass(?:word)?|secret|token|api[_-]?key|hmac|signature|authori[sz]ation|cookie|csrf)["\']?\s*[:=]\s*["\']?)[^\s"\'&,;<]+/i', '$1' . self::MARK, $body);
        }
        // long key-like strings that slipped through (hex >= 40, base64/url-safe >= 40 without separators)
        $body = (string)preg_replace('/\b[A-Fa-f0-9]{40,}\b/', self::MARK, $body);
        $body = (string)preg_replace('/(?<![A-Za-z0-9+\/_=])[A-Za-z0-9+\/_]{40,}={0,2}(?![A-Za-z0-9+\/_=])/', self::MARK, $body);
        return self::cut($body, self::MAX_BODY);
    }

    private static function redactArray(array $a): array
    {
        foreach ($a as $k => $v) {
            if (is_string($k) && preg_match(self::SENSITIVE_KEY, $k)) $a[$k] = self::MARK;
            elseif (is_array($v)) $a[$k] = self::redactArray($v);
        }
        return $a;
    }

    /** At most $max bytes, never splitting a UTF-8 character. */
    public static function cut(string $s, int $max): string
    {
        if (strlen($s) <= $max) return $s;
        $s = substr($s, 0, $max);
        while ($s !== '' && !mb_check_encoding($s, 'UTF-8')) $s = substr($s, 0, -1);
        return $s;
    }

    /** The diagnostic record (array) for one response. */
    public static function record(string $case, string $reason, int $status, string $contentType, int $curlErrno, string $curlError, float $seconds, bool $jsonOk, string $body): array
    {
        return [
            'case' => $case, 'reason' => $reason, 'status' => $status, 'content_type' => self::cut($contentType, 100),
            'curl_errno' => $curlErrno, 'curl_error' => self::cut(self::redactText($curlError), 300), 'duration_ms' => (int)round($seconds * 1000),
            'json_ok' => $jsonOk, 'body_bytes' => strlen($body), 'body' => self::redact($body),
        ];
    }

    private static function redactText(string $s): string
    {
        foreach (self::$secrets as $x) $s = str_replace($x, self::MARK, $s);
        return $s;
    }

    public static function format(array $record): string
    {
        return '  DIAG ' . json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** "<group> @ <test file>:<line>": the outermost call site in the test script (the statement that made the request). */
    public static function caseId(string $group, string $testFile): string
    {
        $line = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) if (($f['file'] ?? '') === $testFile) $line = (int)($f['line'] ?? 0);
        return ($group !== '' ? $group : '(setup)') . ' @ ' . basename($testFile) . ':' . $line;
    }

    /** Called by the test's HTTP helpers after every request. Writes a line only when reason() says so. Returns the line (or null) for tests. */
    public static function observe(string $case, int $status, string $contentType, int $curlErrno, string $curlError, float $seconds, string $body, bool $expectJson, $out = null): ?string
    {
        $jsonOk = $body !== '' && json_decode($body) !== null && json_last_error() === JSON_ERROR_NONE;
        $reason = self::reason($status, $curlErrno, $body, $expectJson, $jsonOk);
        if ($reason === null) return null;
        $line = self::format(self::record($case, $reason, $status, $contentType, $curlErrno, $curlError, $seconds, $jsonOk, $body));
        fwrite($out ?? STDERR, $line . "\n");
        $file = (string)getenv('TEST_HTTP_DIAG_FILE');
        if ($file !== '') @file_put_contents($file, substr($line, 7) . "\n", FILE_APPEND | LOCK_EX);
        return $line;
    }
}
