<?php
namespace App\Services;

/**
 * Talks to the n8n Public API (N8N_API_URL + N8N_API_KEY) so the Channels page can show which WhatsApp Phone Number IDs and
 * credentials the n8n workflows use, and push a channel's Phone Number ID / access token into n8n.
 *
 * Hard facts about n8n this class respects:
 *  - credential SECRETS are never returned by n8n, so the token can only be pushed, never shown;
 *  - saving a workflow that is ACTIVE and contains an enabled WhatsApp Trigger makes n8n register its own URL with Meta, which would take the
 *    Meta callback away from this inbox. Such workflows are refused (no override);
 *  - every workflow is backed up to storage/n8n-backups before it is changed, and nothing is sent to n8n except what is needed.
 *
 * WORKFLOW PROTECTION (read-only by default):
 *  - writes are OFF unless the server's .env says N8N_WORKFLOW_WRITES=true (server access = explicit approval). Reading stays available;
 *  - even with writes on, these are NEVER saved: any ACTIVE workflow (the live Master workflow included) and every workflow named in
 *    N8N_PROTECTED_WORKFLOWS (default: the Master AI Automation, “Awan Solutions - WhatsApp Automation” (A) and
 *    “Unified Inbox CSR Integration” (B)); a credential used by any of them is never updated either;
 *  - this class never activates, deactivates, renames or creates a workflow: the PUT body carries only name/nodes/connections/settings,
 *    and the name is always the workflow's own.
 */
final class N8nApiService
{
    public static function base(): string
    {
        $u = rtrim(N8nService::apiUrl(), '/');
        if ($u === '') return '';
        $https = str_starts_with($u, 'https://');
        if (!$https && !(env('APP_ENV') === 'testing' && str_starts_with($u, 'http://'))) return '';
        return preg_replace('#/api/v1$#', '', $u) . '/api/v1';
    }
    private static function key(): string { return N8nService::apiKey(); }

    public const DEFAULT_PROTECTED = ['Master AI Automation', 'Awan Solutions - WhatsApp Automation', 'Unified Inbox CSR Integration'];

    /** Workflow writes need an explicit server-side opt-in. */
    public static function writesEnabled(): bool
    {
        return filter_var((string)env('N8N_WORKFLOW_WRITES', 'false'), FILTER_VALIDATE_BOOLEAN);
    }

    /** Names / ids that are never written (case-insensitive; a protected name also matches longer names that contain it). */
    public static function protectedList(): array
    {
        $extra = array_filter(array_map('trim', preg_split('/[,;\n]+/', (string)env('N8N_PROTECTED_WORKFLOWS', ''))));
        return array_values(array_unique(array_merge(self::DEFAULT_PROTECTED, $extra)));
    }

    /** Why this workflow may never be saved by the app, or null. */
    public static function protection(array $wf): ?string
    {
        if (!empty($wf['active'])) return 'Active workflow: this app never re-saves an active workflow (the live Master workflow included).';
        $name = mb_strtolower(trim((string)($wf['name'] ?? ''))); $id = (string)($wf['id'] ?? '');
        foreach (self::protectedList() as $p) {
            $pl = mb_strtolower($p);
            if ($pl !== '' && ($id === $p || $name === $pl || str_contains($name, $pl))) return "Protected workflow (“{$p}”): this app never edits, re-saves or re-activates it.";
        }
        return null;
    }

    private static function assertWritable(string $what): void
    {
        if (!self::writesEnabled()) throw new \RuntimeException("Read-only: this app does not $what. n8n workflows are only read here (set N8N_WORKFLOW_WRITES=true on the server to allow updates to unprotected, inactive workflows).");
    }
    public static function configured(): bool { return self::base() !== '' && strlen(self::key()) >= 16; }
    public static function problem(): ?string
    {
        if (N8nService::apiUrl() === '') return 'The n8n management API is not configured. It is optional and separate from the webhook: set N8N_API_URL (your n8n base address, for example https://your-name.app.n8n.cloud — not the webhook URL) and N8N_API_KEY. It is only needed for “Update n8n” below.';
        if (self::base() === '') return 'N8N_API_URL must be an https:// address.';
        if (strlen(self::key()) < 16) return 'N8N_API_KEY is not set (n8n → Settings → n8n API → Create an API key). The management API is optional and separate from the webhook.';
        return null;
    }

    /** @return array{0:int,1:mixed,2:?string} status, decoded JSON, transport error */
    private static function call(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init(self::base() . $path);
        $h = ['X-N8N-API-KEY: ' . self::key(), 'Accept: application/json'];
        if ($body !== null) $h[] = 'Content-Type: application/json';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $h,
            CURLOPT_PROTOCOLS => env('APP_ENV') === 'testing' ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : null;
        curl_close($ch);
        return [$code, $resp === false ? null : json_decode((string)$resp, true), $err];
    }
    private static function fail(int $code, $json, ?string $err, string $what): \RuntimeException
    {
        $msg = $err ?: (is_array($json) ? (string)($json['message'] ?? $json['error'] ?? '') : '');
        $hint = match (true) { $code === 401 || $code === 403 => ' (check N8N_API_KEY and its scopes)', $code === 404 => ' (not found / not supported by this n8n version)', default => '' };
        return new \RuntimeException("$what failed (HTTP $code" . ($err ? ", $err" : '') . ")" . ($msg && !$err ? ": " . mb_substr($msg, 0, 200) : '') . $hint);
    }

    private static function isWa(array $n): bool { return str_starts_with((string)($n['type'] ?? ''), 'n8n-nodes-base.whatsApp'); }

    /** What a workflow's WhatsApp nodes use. */
    private static function summarize(array $wf): ?array
    {
        $nodes = []; $pn = []; $creds = []; $trigger = false;
        foreach ((array)($wf['nodes'] ?? []) as $n) {
            if (!is_array($n)) continue;
            $cred = $n['credentials']['whatsAppApi'] ?? null;
            if (is_array($cred) && !empty($cred['id'])) $creds[(string)$cred['id']] = (string)($cred['name'] ?? $cred['id']);
            if (($n['type'] ?? '') === 'n8n-nodes-base.whatsAppTrigger' && empty($n['disabled'])) $trigger = true;
            if (!self::isWa($n)) continue;
            $id = $n['parameters']['phoneNumberId'] ?? null;
            if (!is_string($id) || $id === '') continue;
            $dynamic = str_starts_with($id, '=');
            $nodes[] = ['name' => (string)($n['name'] ?? ''), 'phone_number_id' => $dynamic ? null : preg_replace('/\D/', '', $id), 'dynamic' => $dynamic, 'disabled' => !empty($n['disabled'])];
            if (!$dynamic) $pn[preg_replace('/\D/', '', $id)] = true;
        }
        if (!$nodes && !$creds) return null;
        $active = !empty($wf['active']);
        return [
            'id' => (string)$wf['id'], 'name' => (string)($wf['name'] ?? ''), 'active' => $active, 'trigger_enabled' => $trigger,
            'nodes' => $nodes, 'phone_number_ids' => array_map('strval', array_keys($pn)),
            'credentials' => array_map(fn($k, $v) => ['id' => (string)$k, 'name' => $v], array_keys($creds), $creds),
            'blocked' => $active && $trigger ? 'Active workflow with an enabled WhatsApp Trigger: saving it would move the Meta callback to n8n. Disable the trigger in n8n first (the Master workflow ships that way).'
                : (self::protection($wf) ?? (self::writesEnabled() ? null : 'Read-only: workflow updates are switched off on this server.')),
            'protected' => self::protection($wf) !== null,
        ];
    }

    /** Read-only. @return list<array> */
    public static function inspect(): array
    {
        $out = []; $cursor = null; $pages = 0;
        do {
            [$code, $json, $err] = self::call('GET', '/workflows?limit=100' . ($cursor ? '&cursor=' . rawurlencode($cursor) : ''));
            if ($code !== 200 || !is_array($json)) throw self::fail($code, $json, $err, 'Listing n8n workflows');
            foreach ((array)($json['data'] ?? []) as $wf) { $s = is_array($wf) ? self::summarize($wf) : null; if ($s) $out[] = $s; }
            $cursor = $json['nextCursor'] ?? null;
        } while ($cursor && ++$pages < 10);
        return $out;
    }

    /**
     * Replace Phone Number ID $from by $to in one workflow, after backing it up. Returns a human-readable report line.
     * @throws \RuntimeException when refused or when n8n rejects the change (then n8n is unchanged)
     */
    public static function replacePhoneNumberId(string $workflowId, string $from, string $to): array
    {
        self::assertWritable('change n8n workflows');
        [$code, $wf, $err] = self::call('GET', '/workflows/' . rawurlencode($workflowId));
        if ($code !== 200 || !is_array($wf)) throw self::fail($code, $wf, $err, 'Reading the workflow');
        if ($why = self::protection($wf)) throw new \RuntimeException($why);
        $sum = self::summarize($wf);
        if (!$sum) throw new \RuntimeException('This workflow has no WhatsApp nodes.');
        if ($sum['blocked']) throw new \RuntimeException($sum['blocked']);

        $orig = $wf; // untouched copy for the backup (arrays are copied by value)
        $changed = 0; $creds = [];
        foreach ($wf['nodes'] as &$n) {
            if (!self::isWa($n)) continue;
            $id = $n['parameters']['phoneNumberId'] ?? null;
            if (is_string($id) && !str_starts_with($id, '=') && preg_replace('/\D/', '', $id) === $from) {
                $n['parameters']['phoneNumberId'] = $to; $changed++;
                $c = $n['credentials']['whatsAppApi'] ?? null; if (is_array($c) && !empty($c['id'])) $creds[(string)$c['id']] = (string)($c['name'] ?? '');
            }
        }
        unset($n);
        if ($changed === 0) throw new \RuntimeException("No node in this workflow uses the Phone Number ID $from.");

        $dir = __DIR__ . '/../../storage/n8n-backups';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $file = $dir . '/workflow-' . preg_replace('/[^A-Za-z0-9_-]/', '', $workflowId) . '-' . date('Ymd-His') . '.json';
        if (@file_put_contents($file, json_encode($orig, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
            throw new \RuntimeException('Could not write the backup into storage/n8n-backups, so nothing was changed.');
        }

        // re-check right before saving: the workflow may have been activated in n8n in the meantime
        [$c2, $now] = self::call('GET', '/workflows/' . rawurlencode($workflowId));
        if ($c2 !== 200 || !is_array($now) || ($why = self::protection($now))) throw new \RuntimeException($why ?? 'Could not re-check the workflow before saving, so nothing was changed.');
        if (json_encode($now['nodes'] ?? null) !== json_encode($orig['nodes'] ?? null)) throw new \RuntimeException('The workflow was changed in n8n a moment ago, so nothing was saved. Reload and try again.');
        $put = ['name' => $now['name'], 'nodes' => $wf['nodes'], 'connections' => $wf['connections'], 'settings' => (object)($wf['settings'] ?? [])];
        [$code, $json, $err] = self::call('PUT', '/workflows/' . rawurlencode($workflowId), $put);
        if ($code !== 200) throw self::fail($code, $json, $err, 'Saving the workflow');
        return ['nodes' => $changed, 'credentials' => $creds, 'backup' => basename($file)];
    }

    /** Push an access token into an n8n WhatsApp API credential (n8n cannot show it back). */
    public static function pushToken(string $credentialId, string $token): void
    {
        self::assertWritable('change n8n credentials');
        $users = [];
        foreach (self::inspect() as $w) foreach ($w['credentials'] as $c) if ($c['id'] === $credentialId && $w['protected']) $users[] = $w['name'];
        if ($users) throw new \RuntimeException('Not changed: this credential is used by protected / active workflow(s) “' . implode('”, “', array_unique($users)) . '”. Update the token in n8n by hand if needed.');
        [$code, $json, $err] = self::call('PATCH', '/credentials/' . rawurlencode($credentialId), ['data' => ['accessToken' => $token], 'isPartialData' => true]);
        if ($code < 200 || $code >= 300) {
            $e = self::fail($code, $json, $err, 'Updating the credential');
            throw new \RuntimeException(str_replace($token, '[token]', $e->getMessage()) . ($code === 404 || $code === 405 ? ' — update the token in n8n by hand (Credentials → WhatsApp account).' : ''));
        }
    }
}
