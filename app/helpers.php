<?php
function env(string $key, $default = null) {
    static $vars = null;
    if ($vars === null) {
        $vars = [];
        $f = __DIR__ . '/../.env';
        if (is_file($f)) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                if ($l[0] === '#' || !str_contains($l, '=')) continue;
                [$k, $v] = explode('=', $l, 2);
                $vars[trim($k)] = trim($v, " \t\"'");
            }
        }
    }
    // Canonical names (META_*, WEBHOOK_VERIFY_TOKEN) with the older WHATSAPP_* names accepted as fallbacks, so existing installs keep working.
    static $alias = ['META_APP_SECRET' => 'WHATSAPP_APP_SECRET', 'META_APP_ID' => 'WHATSAPP_APP_ID', 'META_GRAPH_API_VERSION' => 'WHATSAPP_GRAPH_VERSION', 'WEBHOOK_VERIFY_TOKEN' => 'WHATSAPP_VERIFY_TOKEN'];
    foreach (array_filter([$key, $alias[$key] ?? null, array_search($key, $alias, true) ?: null]) as $k) {
        $real = getenv($k);
        if ($real !== false && $real !== '') return $real;
        if (isset($vars[$k]) && $vars[$k] !== '') return $vars[$k];
    }
    return $default;
}

date_default_timezone_set(env('APP_TIMEZONE', 'Asia/Karachi'));

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/** Asset URL with a version (file modification time) so browsers fetch fresh JS/CSS after every deployment. */
function asset(string $p): string {
    $p = ltrim($p, '/');
    $v = '';
    foreach (array_filter([defined('APP_ROOT') ? APP_ROOT . '/public' : null, $_SERVER['DOCUMENT_ROOT'] ?? null, dirname(__DIR__) . '/public']) as $root) {
        $f = rtrim((string)$root, '/\\') . '/assets/' . $p;
        if (is_file($f)) { $v = '?v=' . filemtime($f); break; }
    }
    return rtrim(env('APP_URL', ''), '/') . '/assets/' . $p . $v;
}

function redirect(string $to): never { header('Location: ' . rtrim(env('APP_URL', ''), '/') . $to); exit; }

function view(string $name, array $data = []): void {
    extract($data);
    require __DIR__ . '/../resources/views/' . $name . '.php';
}

function url(string $path = ''): string { return rtrim(env('APP_URL', ''), '/') . '/' . ltrim($path, '/'); }

// ---- request scheme / host behind a reverse proxy (Cloudflare Tunnel, load balancers) ----------------
/**
 * Is $ip inside any of the CIDR blocks / addresses in $list? Handles IPv4, IPv6 and IPv4-mapped IPv6 (::ffff:a.b.c.d).
 */
function ip_in_ranges(string $ip, array $list): bool {
    $norm = function (string $x): ?string {
        $b = @inet_pton($x);
        if ($b === false) return null;
        if (strlen($b) === 16 && str_starts_with($b, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) $b = substr($b, 12); // ::ffff:1.2.3.4 -> 1.2.3.4
        return $b;
    };
    $addr = $norm($ip);
    if ($addr === null) return false;
    foreach ($list as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        $n = $norm($net);
        if ($n === null || strlen($n) !== strlen($addr)) continue;
        $bits = $bits === null ? strlen($n) * 8 : max(0, min((int)$bits, strlen($n) * 8));
        $full = intdiv($bits, 8); $rest = $bits % 8;
        if ($full && substr($addr, 0, $full) !== substr($n, 0, $full)) continue;
        if ($rest) {
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($addr[$full]) & $mask) !== (ord($n[$full]) & $mask)) continue;
        }
        return true;
    }
    return false;
}

/**
 * Forwarded-protocol headers are only believed when the TCP peer is a proxy we trust; anyone else could simply send
 * "X-Forwarded-Proto: https" or a fake "CF-Visitor". Trusted peers: loopback (cloudflared / a local reverse proxy connect from
 * 127.0.0.1 or ::1), Cloudflare's published edge ranges (https://www.cloudflare.com/ips/, for a proxied production domain),
 * plus anything listed in TRUSTED_PROXIES (comma separated IPs/CIDRs, e.g. your load balancer).
 */
function is_trusted_proxy(?array $server = null): bool {
    $server ??= $_SERVER;
    $peer = (string)($server['REMOTE_ADDR'] ?? '');
    if ($peer === '') return false;
    static $cloudflare = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
        '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
    $extra = array_filter(array_map('trim', explode(',', (string)env('TRUSTED_PROXIES', ''))));
    return ip_in_ranges($peer, array_merge(['127.0.0.0/8', '::1'], $cloudflare, $extra));
}

/**
 * The scheme the VISITOR used ("http" / "https"), or null when no trustworthy forwarded information is present.
 * Cloudflare's CF-Visitor header ({"scheme":"https"}) wins over X-Forwarded-Proto; both are validated strictly
 * and only read when the connection comes from a trusted proxy. Contradicting headers are not believed.
 */
function forwarded_scheme(?array $server = null): ?string {
    $server ??= $_SERVER;
    if (!is_trusted_proxy($server)) return null;
    $cf = null; $xfp = null;
    $raw = (string)($server['HTTP_CF_VISITOR'] ?? '');
    if ($raw !== '' && strlen($raw) <= 200) {
        $j = json_decode($raw, true);
        $sch = is_array($j) && is_string($j['scheme'] ?? null) ? strtolower($j['scheme']) : null;
        if ($sch === 'http' || $sch === 'https') $cf = $sch;
    }
    $raw = (string)($server['HTTP_X_FORWARDED_PROTO'] ?? '');
    if ($raw !== '' && strlen($raw) <= 100) {
        $first = strtolower(trim(explode(',', $raw)[0])); // leftmost = what the client used; later hops are proxies
        if ($first === 'http' || $first === 'https') $xfp = $first;
    }
    if ($cf !== null && $xfp !== null && $cf !== $xfp) return null; // contradictory: believe neither
    return $cf ?? $xfp;
}

/** True when the visitor reached us over HTTPS: directly, or through a trusted proxy that says so. */
function is_https(?array $server = null): bool {
    $server ??= $_SERVER;
    $h = strtolower((string)($server['HTTPS'] ?? ''));
    if ($h !== '' && $h !== 'off' && $h !== '0') return true;           // Apache/IIS terminating TLS itself
    if ((string)($server['SERVER_PORT'] ?? '') === '443') return true;
    return forwarded_scheme($server) === 'https';
}

/** Public host (name[:port]) of this request; forwarded host only from a trusted proxy; strictly validated. */
function request_host(?array $server = null): ?string {
    $server ??= $_SERVER;
    $cands = [];
    if (is_trusted_proxy($server)) $cands[] = (string)($server['HTTP_X_FORWARDED_HOST'] ?? '');
    $cands[] = (string)($server['HTTP_HOST'] ?? '');
    foreach ($cands as $c) {
        $c = strtolower(trim(explode(',', $c)[0]));
        if ($c !== '' && strlen($c) <= 255 && preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)*(?::\d{1,5})?$|^\[[0-9a-f:]+\](?::\d{1,5})?$/', $c)) return $c;
    }
    return null;
}

/**
 * Absolute URL for something that OUTSIDE services (Meta) must call, e.g. the webhook. Behind a trusted proxy it is built from the
 * address the visitor actually used (so a Cloudflare tunnel yields https://<tunnel-host>/…); otherwise it falls back to APP_URL.
 * Nothing is hard-coded: a future production domain works the same way.
 */
function public_url(string $path = '', ?array $server = null): string {
    $server ??= $_SERVER;
    $scheme = forwarded_scheme($server);
    $host = $scheme !== null ? request_host($server) : null;
    if ($scheme !== null && $host !== null) {
        $dir = rtrim(str_replace('\\', '/', dirname((string)($server['SCRIPT_NAME'] ?? '/index.php'))), '/');
        return $scheme . '://' . $host . $dir . '/' . ltrim($path, '/');
    }
    return url($path);
}

// ---- session / auth helpers ------------------------------------------------
function auth_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    return ['id' => (int)$_SESSION['user_id'], 'name' => $_SESSION['name'] ?? '', 'role' => $_SESSION['role'] ?? 'agent'];
}
/** Does the signed-in user's role hold this permission? (see App\Models\Permissions) */
function can(string $permission): bool {
    $u = auth_user();
    return $u !== null && \App\Models\Permissions::can($u['role'], $permission);
}
/** True if the user holds at least one of the permissions in a "a|b|c" list (null/'' = always). */
function can_any(?string $list): bool {
    if ($list === null || $list === '') return true;
    foreach (explode('|', $list) as $p) if (can($p)) return true;
    return false;
}
function role_label(string $role): string { return \App\Models\Permissions::ROLES[$role] ?? ucfirst($role); }
/** Super Admins and Admins operate across every WhatsApp number. */
function has_all_channels(): bool { return in_array(auth_user()['role'] ?? '', ['super_admin', 'admin'], true); }

/** Channel IDs the current user may access (null = all numbers; managers and agents only get their grants). */
function allowed_channel_ids(): ?array {
    if (has_all_channels()) return null;
    $st = db()->prepare('SELECT ac.channel_id FROM agent_channels ac JOIN whatsapp_channels c ON c.id=ac.channel_id WHERE ac.user_id=? AND c.is_active=1');
    $st->execute([auth_user()['id']]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * SQL fragment (starts with " AND ") limiting a query on `conversations <alias>` to what the current user may see:
 * permitted numbers, and — without conversations.view_all — only chats assigned to them
 * (plus unassigned ones when the "agents can pick up unassigned chats" setting is on).
 */
function conv_scope(string $alias = 'cv'): string {
    $sql = '';
    $allowed = allowed_channel_ids();
    if ($allowed !== null) $sql .= $allowed ? " AND $alias.channel_id IN (" . implode(',', array_map('intval', $allowed)) . ')' : ' AND 0';
    if (!can('conversations.view_all')) {
        $me = (int)auth_user()['id'];
        $sql .= " AND ($alias.assigned_agent_id = $me" . (\App\Models\Setting::get('agent_see_unassigned') === '1' ? " OR $alias.assigned_agent_id IS NULL" : '') . ')';
    }
    return $sql;
}

/** null when acceptable, otherwise a human-readable reason. */
function password_problem(string $pw, string $email = ''): ?string {
    if (strlen($pw) < 10) return 'Password must be at least 10 characters.';
    if (strlen($pw) > 200) return 'Password is too long.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) return 'Password must contain both letters and numbers.';
    if ($email !== '' && stripos($pw, strstr($email, '@', true) ?: $email) !== false) return 'Password must not contain your email name.';
    if (in_array(strtolower($pw), ['password123', 'password1234', '1234567890', 'qwerty12345', 'admin12345', 'welcome1234', 'letmein1234'], true)) return 'That password is too common.';
    return null;
}

/** Consistent empty-state block. $action is trusted HTML (a button/link) or ''. */
function empty_state(string $icon, string $title, string $text = '', string $action = ''): string {
    return '<div class="empty-state"><div class="ic"><i class="fa-solid ' . e($icon) . '"></i></div><h3>' . e($title) . '</h3>'
        . ($text !== '' ? '<p class="mb-2 small">' . e($text) . '</p>' : '') . $action . '</div>';
}

/** The channel picked in the top bar (0 = all numbers). */
function active_channel_id(): int { return (int)($_SESSION['active_channel'] ?? 0); }

/** Channel IDs to scope dashboards/reports/inbox to: access list narrowed by the top-bar selector (null = unrestricted). */
function scope_channel_ids(): ?array {
    $allowed = allowed_channel_ids();
    $c = active_channel_id();
    if (!$c || ($allowed !== null && !in_array($c, $allowed, true))) return $allowed;
    return [$c];
}

// ---- CSRF ------------------------------------------------------------------
function csrf_token(): string {
    return $_SESSION['_csrf'] ??= bin2hex(random_bytes(32));
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function csrf_valid(): bool {
    $t = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($t) && $t !== '' && hash_equals(csrf_token(), $t);
}

// ---- flash / json / input --------------------------------------------------
function flash(string $type, string $msg): void { $_SESSION['_flash'][] = [$type, $msg]; }
function flashes(): array { $f = $_SESSION['_flash'] ?? []; unset($_SESSION['_flash']); return $f; }

function json_out(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
/** Request value from the form body, a JSON body, or the query string (in that order). */
function input(string $key, $default = null) {
    static $json = null;
    if ($json === null) {
        $json = [];
        if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) $json = json_decode(file_get_contents('php://input'), true) ?: [];
    }
    return $_POST[$key] ?? $json[$key] ?? $_GET[$key] ?? $default;
}
function is_ajax(): bool { return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'; }

/** Stop with a friendly error page (or JSON for AJAX callers). */
function abort(int $code, ?string $detail = null): never {
    $map = [
        403 => ['Access denied', 'You do not have permission to view this page.'],
        404 => ['Page not found', 'The page you are looking for does not exist or has moved.'],
        500 => ['Something went wrong', 'An unexpected error occurred and has been logged. Please try again.'],
    ];
    [$heading, $text] = $map[$code] ?? $map[500];
    http_response_code($code);
    if (is_ajax() || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) json_out(['ok' => false, 'error' => $detail ? redact_secrets($detail) : $heading], $code);
    try {
        view('errors/page', compact('code', 'heading', 'text', 'detail'));
    } catch (Throwable $e) {           // e.g. the database itself is down
        echo e($heading) . ($detail ? ': ' . e($detail) : '');
    }
    exit;
}

function log_error(string $msg): void {
    @file_put_contents(__DIR__ . '/../storage/logs/app-' . date('Y-m-d') . '.log', '[' . date('c') . '] ' . redact_secrets($msg) . "\n", FILE_APPEND | LOCK_EX);
}

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $c = require __DIR__ . '/../config/database.php';
        $pdo = new PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // Keep MySQL's clock in step with PHP's so NOW() and date() agree.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

/**
 * Run $fn inside a database transaction (InnoDB). Commits when it returns, rolls back when it throws.
 * Nested calls join the outer transaction, so helpers can be composed safely.
 */
function db_transaction(callable $fn) {
    $pdo = db();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ============================ security helpers ============================================================
/** Remove anything that looks like a credential from text that is about to be logged or shown. */
function redact_secrets(string $s): string {
    static $busy = false;   // reading the saved n8n secret may itself log (database down): never recurse
    if (!$busy) {
        $busy = true;
        try {
            if (class_exists(\App\Services\N8nService::class)) foreach ([\App\Services\N8nService::secret(), \App\Services\N8nService::apiKey()] as $v) if (strlen($v) >= 6) $s = str_replace($v, '[redacted]', $s);
        }
        catch (\Throwable) {}
        $busy = false;
    }
    foreach (['APP_KEY', 'META_APP_SECRET', 'WEBHOOK_VERIFY_TOKEN', 'DB_PASS', 'N8N_WEBHOOK_SECRET', 'N8N_NORA_TASK_SECRET', 'N8N_NORA_DELIVERY_TOKEN', 'N8N_AI_TASKS_HMAC_KEY', 'N8N_API_KEY', 'ANTHROPIC_API_KEY', 'CLAUDE_API_KEY', 'OPENAI_API_KEY'] as $k) {
        $v = (string)env($k, '');
        if (strlen($v) >= 6) $s = str_replace($v, '[redacted]', $s);
    }
    $s = preg_replace('/(access_token|refresh_token|client_secret|app_secret|verify_token|password|authorization|api[_-]?key|x-api-key|x-n8n-api-key|x-awan-signature|secret|token)(["\']?\s*[=:]\s*["\']?)(Bearer\s+)?[^\s"\'&,}]+/i', '$1$2[redacted]', $s) ?? $s;
    $s = preg_replace('/\bsk-ant-[A-Za-z0-9_\-]{16,}/', '[redacted]', $s) ?? $s;                       // Claude / Anthropic API keys
    $s = preg_replace('/\bsk-(?:proj-|svcacct-)?[A-Za-z0-9_\-]{20,}/', '[redacted]', $s) ?? $s;        // OpenAI-style keys
    $s = preg_replace('/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}/', '[redacted]', $s) ?? $s; // JWTs (n8n API keys, OAuth tokens)
    $s = preg_replace('/Bearer\s+[A-Za-z0-9._\-~+\/]+=*/i', 'Bearer [redacted]', $s) ?? $s;
    $s = preg_replace('/\bep_[a-z]+_[A-Za-z0-9]{6,16}_[A-Za-z0-9]{16,}\b/', '[redacted]', $s) ?? $s; // EduPortal API keys
    return preg_replace('/\bEA[A-Za-z0-9]{40,}\b/', '[redacted]', $s) ?? $s; // Meta access tokens
}

/** The real visitor IP: CF-Connecting-IP / X-Forwarded-For only from a trusted proxy (see is_trusted_proxy), else the TCP peer. */
function client_ip(?array $server = null): string {
    $server ??= $_SERVER;
    $peer = (string)($server['REMOTE_ADDR'] ?? '0.0.0.0');
    if (is_trusted_proxy($server)) {
        foreach ([(string)($server['HTTP_CF_CONNECTING_IP'] ?? ''), trim(explode(',', (string)($server['HTTP_X_FORWARDED_FOR'] ?? ''))[0])] as $c) {
            if ($c !== '' && filter_var($c, FILTER_VALIDATE_IP)) return $c;
        }
    }
    return $peer;
}

/**
 * Fixed-window rate limiter backed by the database (works on shared hosting). Returns true when the call is ALLOWED.
 * Fails open if the table is unavailable, so a limiter problem never takes the inbox down.
 */
function rate_limit(string $bucket, int $max, int $windowSeconds = 60, ?int &$retryAfter = null): bool {
    $retryAfter = 0;
    try {
        $now = time(); $start = $now - ($now % $windowSeconds);
        $b = mb_substr($bucket, 0, 120);
        $pdo = db();
        $pdo->prepare('INSERT INTO rate_limits (bucket,window_start,hits) VALUES (?,?,1) ON DUPLICATE KEY UPDATE hits=hits+1')->execute([$b, $start]);
        $st = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket=? AND window_start=?'); $st->execute([$b, $start]);
        if (random_int(1, 200) === 1) $pdo->prepare('DELETE FROM rate_limits WHERE window_start < ?')->execute([$now - 7200]);
        if ((int)$st->fetchColumn() > $max) { $retryAfter = $start + $windowSeconds - $now; return false; }
    } catch (\Throwable $e) { log_error('rate limiter unavailable: ' . $e->getMessage()); }
    return true;
}

/** Answer 429 and stop. */
function too_many_requests(int $retryAfter): never {
    http_response_code(429); header('Retry-After: ' . max(1, $retryAfter));
    if (is_ajax() || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api')) {
        header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => 'Too many requests. Please slow down and retry in a moment.']);
    } else echo 'Too many requests. Please retry shortly.';
    exit;
}

/**
 * HTTPS requirement. Enforced when FORCE_HTTPS=true, or automatically when APP_URL is https:// (production);
 * FORCE_HTTPS=false switches it off (local development over http). Plain-HTTP GET/HEAD are redirected, anything else is refused.
 * Behind a proxy/tunnel, https is recognised through trusted forwarded headers only (is_https).
 */
function https_required(): bool {
    $f = strtolower((string)env('FORCE_HTTPS', ''));
    if ($f !== '') return in_array($f, ['1', 'true', 'yes', 'on'], true);
    return str_starts_with(strtolower((string)env('APP_URL', '')), 'https://');
}

function enforce_https(): void {
    if (PHP_SAPI === 'cli' || !https_required() || is_https()) return;
    $host = request_host();
    if ($host === null) { $u = parse_url((string)env('APP_URL', '')); $host = $u['host'] ?? null; }
    if ($host !== null && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301); exit;
    }
    http_response_code(403); echo 'HTTPS is required.'; exit;
}

function send_security_headers(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(self), geolocation=(), payment=()');
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'");
    if (https_required() && is_https()) header('Strict-Transport-Security: max-age=31536000');
    header_remove('X-Powered-By');
}

// ============================ regional settings ===========================================================
/** Apply the timezone chosen in System Settings (PHP and the MySQL session, so NOW() and date() keep agreeing). */
function apply_timezone(): void {
    try { $tz = \App\Models\Setting::get('timezone'); } catch (\Throwable $e) { return; }
    if ($tz === '' || $tz === date_default_timezone_get() || !in_array($tz, timezone_identifiers_list(), true)) return;
    date_default_timezone_set($tz);
    try { db()->exec("SET time_zone = '" . date('P') . "'"); } catch (\Throwable $e) { /* database not reachable yet */ }
}
function setting_date_format(): string { $f = \App\Models\Setting::get('date_format'); return isset(\App\Models\Setting::DATE_FORMATS[$f]) ? $f : 'd M Y'; }
function setting_time_format(): string { $f = \App\Models\Setting::get('time_format'); return isset(\App\Models\Setting::TIME_FORMATS[$f]) ? $f : 'H:i'; }
function fmt_ts($ts): int { return is_numeric($ts) ? (int)$ts : (int)strtotime((string)$ts); }
function fmt_date($ts): string { return date(setting_date_format(), fmt_ts($ts)); }
function fmt_time($ts): string { return date(setting_time_format(), fmt_ts($ts)); }
function fmt_datetime($ts): string { return fmt_date($ts) . ' ' . fmt_time($ts); }
/** "12 MB" / "512K" style php.ini values to bytes */
function ini_bytes(string $key): int {
    $v = trim((string)ini_get($key)); if ($v === '' || $v === '-1') return PHP_INT_MAX;
    $n = (int)$v; return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}

/** Mask personal details in text that is logged or shown in diagnostics: e-mail addresses and phone-number-like digit runs (keeps the last 2 digits). */
function mask_pii(string $s): string {
    $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $s) ?? $s;
    return preg_replace_callback('/\+?\d[\d\s().\-]{6,}\d/', function ($m) {
        $d = preg_replace('/\D/', '', $m[0]);
        return strlen($d) >= 8 ? '[phone …' . substr($d, -2) . ']' : $m[0];
    }, $s) ?? $s;
}
