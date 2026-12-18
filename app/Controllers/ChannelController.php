<?php
namespace App\Controllers;

use App\Models\Channel;
use App\Services\AuditService;

/**
 * WhatsApp channel (number) management.
 * Credentials are write-only: the access token is never sent back to the browser, only a masked hint.
 */
class ChannelController
{
    /** Where a form returns to: the page it was posted from, limited to a fixed list (never an arbitrary URL). */
    private function back(): string
    {
        $b = (string)($_POST['back'] ?? '');
        return in_array($b, ['/integrations/n8n', '/integrations/whatsapp'], true) ? $b : '/channels';
    }

    public function index(): void
    {
        $list = Channel::all(allowed_channel_ids());
        $cfg = require __DIR__ . '/../../config/whatsapp.php';
        view('channels/index', [
            'title' => 'WhatsApp Channels', 'active' => 'channels',
            'channels' => $list,
            'modes' => \App\Services\N8nService::channelModes(),   // channel id => off|ai|rules (empty until migration 012)
            'n8nReady' => \App\Services\N8nService::configured(),
            'wabas' => Channel::wabaGroups(allowed_channel_ids()),
            'webhookUrl' => public_url('/webhooks/whatsapp.php'),
            'verifyTokenSet' => (string)env('WEBHOOK_VERIFY_TOKEN', '') !== '',
            'isSuper' => (auth_user()['role'] ?? '') === 'super_admin',
            'appCfg' => [
                'graph' => (string)env('META_GRAPH_API_VERSION', 'v21.0'),
                'secret' => $cfg['app_secret'] !== '',
                'verify' => $cfg['verify_token'] !== '',
                'appId' => $cfg['app_id'] !== '',
            ],
        ]);
    }

    // ---- create / edit / delete ----------------------------------------------------
    public function store(): void
    {
        $d = $this->payload(true);
        if (!$d) redirect($this->back());
        try {
            $id = Channel::create($d);
            AuditService::log('channel.create', 'channel', $id, "{$d['name']} (phone_number_id {$d['phone_number_id']}, waba {$d['waba_id']})");
            flash('success', "Channel “{$d['name']}” connected and verified.");
        } catch (\Throwable $e) {
            flash('danger', $e instanceof \PDOException && $e->getCode() == 23000
                ? 'That Phone Number ID is already connected.' : 'Could not connect: ' . $e->getMessage());
        }
        redirect($this->back());
    }

    public function update(): void
    {
        $id = (int)input('id');
        $this->mine($id);
        $d = $this->payload(can('credentials.manage'));
        if (!$d) redirect($this->back());
        $d['status'] = input('status') === 'inactive' ? 'inactive' : 'active';
        try {
            Channel::update($id, $d);
            AuditService::log('channel.update', 'channel', $id, "{$d['name']}, {$d['status']}" . (($d['access_token'] ?? '') !== '' ? ', token replaced' : ''));
            flash('success', 'Channel updated.');
        } catch (\Throwable $e) {
            flash('danger', $e instanceof \PDOException && $e->getCode() == 23000
                ? 'That Phone Number ID is already used by another channel.' : 'Could not update: ' . $e->getMessage());
        }
        redirect($this->back());
    }

    public function delete(): void
    {
        $id = (int)input('id');
        $this->mine($id);
        if (Channel::countConversations($id) > 0) {
            flash('warning', 'This channel has conversations. Set it to inactive instead of deleting it.');
        } else {
            Channel::delete($id);
            AuditService::log('channel.delete', 'channel', $id);
            flash('success', 'Channel removed.');
        }
        redirect($this->back());
    }

    /**
     * Super Admin only: return the configured WEBHOOK_VERIFY_TOKEN (the very value public/webhooks/whatsapp.php compares against).
     * POST + CSRF (global middleware), rate-limited, never cached, audited WITHOUT the value. The token is not in the page HTML.
     */
    public function revealVerifyToken(): void
    {
        $u = auth_user();
        if (($u['role'] ?? '') !== 'super_admin') json_out(['ok' => false, 'error' => 'Only a Super Admin can reveal the verify token.'], 403);
        if (!rate_limit('vt-reveal:' . (int)($u['id'] ?? 0), 12, 60, $wait)) json_out(['ok' => false, 'error' => 'Too many requests, try again in a moment.'], 429);
        $t = (string)env('WEBHOOK_VERIFY_TOKEN', '');
        if ($t === '') json_out(['ok' => false, 'error' => 'Verify Token Not Configured'], 404);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0'); header('Pragma: no-cache');
        AuditService::log('webhook.verify_token_reveal', 'settings', null, 'Super Admin revealed or copied the Meta verify token');
        json_out(['ok' => true, 'token' => $t]);
    }

    /** JSON: the Meta App Secret (META_APP_SECRET), for a Super Admin only. Rate-limited, never cached, always audited. */
    public function revealAppSecret(): void
    {
        $u = auth_user();
        if (($u['role'] ?? '') !== 'super_admin') json_out(['ok' => false, 'error' => 'Only a Super Admin can reveal the App Secret.'], 403);
        if (!rate_limit('secret-reveal:' . (int)($u['id'] ?? 0), 12, 60, $wait)) json_out(['ok' => false, 'error' => 'Too many requests, try again in a moment.'], 429);
        $t = (string)env('META_APP_SECRET', '');
        if ($t === '') json_out(['ok' => false, 'error' => 'App Secret is not configured (META_APP_SECRET in .env).'], 404);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0'); header('Pragma: no-cache');
        AuditService::log('webhook.app_secret_reveal', 'settings', null, 'Super Admin revealed or copied the Meta App Secret');
        json_out(['ok' => true, 'token' => $t]);
    }

    /** JSON: one channel's Meta access token, decrypted on request for a Super Admin only. Rate-limited, never cached, always audited. */
    public function revealAccessToken(): void
    {
        $u = auth_user();
        if (($u['role'] ?? '') !== 'super_admin') json_out(['ok' => false, 'error' => 'Only a Super Admin can reveal an access token.'], 403);
        if (!rate_limit('token-reveal:' . (int)($u['id'] ?? 0), 12, 60, $wait)) json_out(['ok' => false, 'error' => 'Too many requests, try again in a moment.'], 429);
        $ch = $this->mine((int)input('id'));
        $t = (string)\App\Services\EncryptionService::decrypt((string)($ch['access_token'] ?? ''));
        if ($t === '') json_out(['ok' => false, 'error' => 'No access token is stored for this channel, or it cannot be decrypted (APP_KEY changed?).'], 404);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0'); header('Pragma: no-cache');
        AuditService::log('channel.token_reveal', 'channel', (int)$ch['id'], 'Super Admin revealed or copied the access token of ' . $ch['name']);
        json_out(['ok' => true, 'token' => $t]);
    }

    /** JSON: what the n8n workflows use (Phone Number IDs, credentials). Read-only. */
    public function n8nInspect(): void
    {
        $webhook = \App\Services\N8nService::webhookSummary();   // independent of the (optional) management API
        if ($why = \App\Services\N8nApiService::problem()) json_out(['ok' => false, 'configured' => false, 'webhook' => $webhook, 'error' => $why]);
        try { $wfs = \App\Services\N8nApiService::inspect(); }
        catch (\Throwable $e) { json_out(['ok' => false, 'configured' => true, 'webhook' => $webhook, 'error' => redact_secrets($e->getMessage())], 502); }
        $chs = array_map(fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['name'], 'phone_number_id' => (string)$c['phone_number_id']], Channel::all(allowed_channel_ids()));
        json_out(['ok' => true, 'configured' => true, 'webhook' => $webhook, 'workflows' => $wfs, 'channels' => $chs, 'read_only' => !\App\Services\N8nApiService::writesEnabled()]);
    }

    /** Push one channel's Phone Number ID (and optionally its access token) into the selected n8n workflows. */
    public function n8nSync(): void
    {
        $ch = $this->mine((int)input('channel_id'));
        $from = preg_replace('/\D/', '', (string)input('from'));
        $to = preg_replace('/\D/', '', (string)$ch['phone_number_id']);
        $ids = array_values(array_filter(array_map('strval', (array)($_POST['workflow_ids'] ?? []))));
        $pushToken = (string)input('push_token') === '1';
        if ($why = \App\Services\N8nApiService::problem()) { flash('danger', $why); redirect($this->back()); }
        if (!\App\Services\N8nApiService::writesEnabled()) { flash('warning', 'Read-only: this server never changes n8n workflows or credentials (N8N_WORKFLOW_WRITES is off). Nothing was changed.'); redirect($this->back()); }
        if (strlen($from) < 5 || $to === '') { flash('danger', 'Choose which Phone Number ID n8n currently uses.'); redirect($this->back()); }
        if (!$ids) { flash('warning', 'Select at least one workflow.'); redirect($this->back()); }

        $token = $pushToken ? (string)\App\Services\EncryptionService::decrypt($ch['access_token']) : '';
        $done = []; $creds = []; $bad = 0;
        foreach ($ids as $wid) {
            try {
                if ($from === $to) { // IDs already equal: only the credentials of that workflow may need a fresh token
                    foreach (\App\Services\N8nApiService::inspect() as $w) if ($w['id'] === $wid) foreach ($w['credentials'] as $c) $creds[$c['id']] = $c['name'];
                    $done[] = "workflow $wid: Phone Number ID already matches";
                    continue;
                }
                $r = \App\Services\N8nApiService::replacePhoneNumberId($wid, $from, $to);
                $done[] = "workflow $wid: {$r['nodes']} node(s) updated (backup {$r['backup']})";
                foreach ($r['credentials'] as $cid => $cn) $creds[$cid] = $cn;
            } catch (\Throwable $e) { $bad++; flash('danger', "Workflow $wid not changed: " . redact_secrets($e->getMessage())); }
        }
        if ($pushToken) {
            foreach ($creds as $cid => $cn) {
                try { \App\Services\N8nApiService::pushToken((string)$cid, $token); $done[] = 'credential “' . ($cn ?: $cid) . '”: token updated'; }
                catch (\Throwable $e) { $bad++; flash('danger', 'Credential ' . ($cn ?: $cid) . ' not updated: ' . redact_secrets($e->getMessage())); }
            }
        }
        AuditService::log('channel.n8n_sync', 'channel', (int)$ch['id'], 'n8n sync: ' . count($ids) . ' workflow(s), ' . ($pushToken ? 'token pushed' : 'ID only') . ($bad ? ", $bad error(s)" : ''));
        if ($done) flash($bad ? 'warning' : 'success', implode(' · ', $done));
        redirect($this->back());
    }

    /** Per-channel automation mode: off | ai (n8n answers) | rules (built-in welcome/away/keyword rules = legacy behaviour) | rules_ai (rules first, CSR Agent when no rule matches; needs migration 035). */
    public function setAutomation(): void
    {
        $id = (int)input('id');
        $this->mine($id);
        $mode = (string)input('mode');
        if (!in_array($mode, \App\Services\N8nService::MODES, true)) { flash('danger', 'Unknown automation mode.'); redirect($this->back()); }
        if ($mode === 'rules_ai' && !\App\Services\RulesAssistantService::csrFallbackReady()) { flash('danger', 'Rules first, CSR fallback needs database migration 035 (rules_ai). It has not been applied.'); redirect($this->back()); }
        try {
            \App\Services\N8nService::setChannelMode($id, $mode);
        } catch (\Throwable $e) {
            flash('danger', 'Automation mode needs database migration 012 (php database/migrate.php).'); redirect($this->back());
        }
        AuditService::log('channel.automation_mode', 'channel', $id, $mode);
        flash($mode === 'ai' && !\App\Services\N8nService::configured() ? 'warning' : 'success',
            $mode === 'ai' && !\App\Services\N8nService::configured() ? 'Mode set to AI, but N8N_WEBHOOK_URL / N8N_WEBHOOK_SECRET are not set on the server, so nothing is forwarded yet.' : 'Automation mode updated.');
        redirect($this->back());
    }

    public function makeDefault(): void
    {
        $id = (int)input('id');
        $this->mine($id);
        if (Channel::setDefault($id)) {
            AuditService::log('channel.default', 'channel', $id);
            flash('success', 'Default channel updated.');
        } else {
            flash('danger', 'Only an active channel can be the default.');
        }
        redirect($this->back());
    }

    // ---- connection tests (JSON) ----------------------------------------------------
    /** Test connection: verifies token + Phone Number ID, the WABA association, and the webhook subscription. */
    public function test(): void
    {
        $id = (int)input('id');
        $ch = $this->mine($id);
        $res = ['ok' => true, 'api' => null, 'webhook' => null];
        try {
            $svc = Channel::service($ch);
            $chk = $svc->testConnection();
            if ($chk['waba_match'] === false) {
                throw new \RuntimeException("This Phone Number ID is not listed under WABA {$ch['waba_id']}.");
            }
            $plain = \App\Services\EncryptionService::decrypt($ch['access_token']);
            Channel::recordApiCheck($id, $chk, null, $plain ? substr($plain, -4) : null);
            $res['api'] = 'Connected · ' . ($chk['phone']['display_phone_number'] ?? '') . ' · ' . ($chk['phone']['verified_name'] ?? 'name pending')
                . ($chk['phone']['quality_rating'] ?? null ? ' · quality ' . $chk['phone']['quality_rating'] : '')
                . ($chk['waba_name'] ? ' · WABA “' . $chk['waba_name'] . '”' : '');
            if ($chk['warning']) $res['warning'] = $chk['warning'];
            if ($ch['waba_id']) {
                try {
                    $sub = $svc->isSubscribed();
                    Channel::recordWebhookCheck($ch['waba_id'], $sub ? 'subscribed' : 'not_subscribed');
                    $res['webhook'] = $sub ? 'Webhook subscribed' : 'App is NOT subscribed to this WABA — use Subscribe';
                } catch (\Throwable $e) {
                    Channel::recordWebhookCheck($ch['waba_id'], 'error', $e->getMessage());
                    $res['webhook'] = 'Could not read subscription: ' . $e->getMessage();
                }
            } else {
                $res['webhook'] = 'No WABA ID set, so the webhook subscription cannot be checked';
            }
        } catch (\Throwable $e) {
            Channel::recordApiCheck($id, null, $e->getMessage());
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        AuditService::log('channel.test', 'channel', $id, $res['ok'] ? 'ok' : 'failed');
        json_out($res, 200);
    }

    /** Validate credentials typed into the form WITHOUT saving them. A blank token on an existing channel uses the stored one. */
    public function validateCredentials(): void
    {
        $pnid = preg_replace('/\D/', '', (string)input('phone_number_id'));
        $waba = preg_replace('/\D/', '', (string)input('waba_id')) ?: null;
        $token = trim((string)input('access_token'));
        $id = (int)input('id');
        if ($token === '' && $id) {
            $row = Channel::find($id);
            $token = $row ? (string)\App\Services\EncryptionService::decrypt($row['access_token']) : '';
        }
        if ($pnid === '' || $token === '') json_out(['ok' => false, 'error' => 'Phone Number ID and access token are required to validate.'], 422);

        $dup = db()->prepare('SELECT channel_name FROM whatsapp_channels WHERE phone_number_id=? AND id<>?');
        $dup->execute([$pnid, $id]);
        if ($name = $dup->fetchColumn()) json_out(['ok' => false, 'error' => "That Phone Number ID is already connected as “{$name}”."], 422);

        try {
            $chk = \App\Services\WhatsAppService::validate($pnid, $waba, $token);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 200);
        }
        $msg = 'Valid · ' . ($chk['phone']['display_phone_number'] ?? '') . ' · ' . ($chk['phone']['verified_name'] ?? 'name pending');
        if ($chk['waba_match'] === false) json_out(['ok' => false, 'error' => 'Credentials are valid, but this number is NOT part of that WABA.'], 200);
        if ($chk['waba_match'] === true) $msg .= ' · belongs to WABA' . ($chk['waba_name'] ? ' “' . $chk['waba_name'] . '”' : '');
        json_out(['ok' => true, 'message' => $msg, 'warning' => $chk['warning']]);
    }

    // ---- webhook subscription ---------------------------------------------------------
    /** Subscribe the app to ONE WABA (all numbers under it share the subscription). Never touches the app-level callback URL. */
    public function subscribe(): void
    {
        $waba = preg_replace('/\D/', '', (string)input('waba_id'));
        if ($waba === '' && ($id = (int)input('id'))) $waba = (string)($this->mine($id)['waba_id'] ?? '');
        if ($waba === '' || !$this->wabaVisible($waba)) { flash('danger', 'This channel has no WABA ID.'); redirect($this->back()); }
        flash(...$this->subscribeWaba($waba));
        redirect($this->back());
    }

    /** Subscribe every distinct WABA once, however many numbers share it. */
    public function subscribeAll(): void
    {
        $groups = Channel::wabaGroups(allowed_channel_ids());
        if (!$groups) { flash('warning', 'No channel has a WABA ID yet.'); redirect($this->back()); }
        $ok = 0; $bad = [];
        foreach ($groups as $g) {
            [$type, $msg] = $this->subscribeWaba($g['waba_id']);
            if ($type === 'success') $ok++; else $bad[] = $g['waba_id'] . ': ' . $msg;
        }
        flash($bad ? 'warning' : 'success', "$ok of " . count($groups) . ' WABA(s) subscribed.' . ($bad ? ' ' . implode(' | ', $bad) : ''));
        redirect($this->back());
    }

    /** @return array{0:string,1:string} flash type + message */
    private function subscribeWaba(string $waba): array
    {
        try {
            $svc = Channel::serviceForWaba($waba);
            $svc->subscribeWabaWebhook();
            $sub = $svc->isSubscribed();
            Channel::recordWebhookCheck($waba, $sub ? 'subscribed' : 'not_subscribed');
            AuditService::log('channel.subscribe', 'waba', null, "waba $waba");
            return $sub ? ['success', "App subscribed to WABA $waba."] : ['warning', "Meta accepted the request but the subscription is not visible yet for WABA $waba."];
        } catch (\Throwable $e) {
            Channel::recordWebhookCheck($waba, 'error', $e->getMessage());
            return ['danger', 'Subscription failed: ' . $e->getMessage()];
        }
    }

    // ---- helpers ---------------------------------------------------------------------------
    private function mine(int $id): array
    {
        $ch = Channel::find($id);
        $allowed = allowed_channel_ids();
        if (!$ch || ($allowed !== null && !in_array($id, $allowed, true))) {
            if (is_ajax()) json_out(['ok' => false, 'error' => 'Channel not found'], 404);
            abort(404);
        }
        return $ch;
    }

    private function wabaVisible(string $waba): bool
    {
        foreach (Channel::wabaGroups(allowed_channel_ids()) as $g) if ($g['waba_id'] === $waba) return true;
        return false;
    }

    /** @param bool $withCredentials include phone_number_id / waba / token (the caller must hold credentials.manage) */
    private function payload(bool $withCredentials): ?array
    {
        $d = [
            'name' => trim((string)input('name')),
            'business_name' => mb_substr(trim((string)input('business_name')), 0, 150),
            'description' => mb_substr(trim((string)input('description')), 0, 500),
            'color' => preg_match('/^#[0-9a-f]{6}$/i', (string)input('color')) ? input('color') : '#25D366',
        ];
        if ($d['name'] === '' || mb_strlen($d['name']) > 100) {
            flash('danger', 'Channel name is required (max 100 characters).');
            return null;
        }
        if ($withCredentials) {
            $d += [
                'phone_number_id' => preg_replace('/\D/', '', (string)input('phone_number_id')),
                'waba_id' => preg_replace('/\D/', '', (string)input('waba_id')),
                'meta_business_id' => preg_replace('/\D/', '', (string)input('meta_business_id')),
                'access_token' => trim((string)input('access_token')),
            ];
            if ($d['phone_number_id'] === '') { flash('danger', 'Phone Number ID is required.'); return null; }
            if (!input('id') && $d['access_token'] === '') { flash('danger', 'Access token is required.'); return null; }
        }
        return $d;
    }
}
