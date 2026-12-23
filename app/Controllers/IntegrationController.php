<?php
namespace App\Controllers;

use App\Models\{Channel, Setting, Template};
use App\Services\{AuditService, EncryptionService, EduPortalDashboardService, EduPortalImportService, EduPortalService, EduPortalWebhookService, LeadAutomationService, N8nService};

/** Integrations → EduPortal. Credentials are write-only: the API key is accepted, stored encrypted, and never sent back to the browser. */
class IntegrationController
{
    private const BACK = '/integrations/eduportal';

    /** Migrations 013–016 missing (code uploaded first): show what to do instead of an error page. */
    private function migrationsPending(): bool
    {
        return !(\App\Services\LeadImportService::ready() && EduPortalWebhookService::tablesReady() && LeadAutomationService::ready());
    }

    /** Endpoints that need the new tables answer clearly instead of failing. */
    private function needTables(bool $json = false): void
    {
        if (!$this->migrationsPending()) return;
        $m = 'Database migrations 013–016 have not been applied yet. Connecting and testing work; importing needs the migrations.';
        if ($json) json_out(['ok' => false, 'error' => $m], 409);
        $this->fail($m);
    }

    private function pending(): bool
    {
        if (!$this->migrationsPending()) return false;
        view('integrations/migrations_pending', ['title' => 'EduPortal integration', 'active' => 'integrations']);
        return true;
    }

    /** Integrations hub: every integration the inbox supports, connected ones first. Reads state only; never contacts a remote service. */
    public function index(): void
    {
        $pm = $this->migrationsPending();
        $items = [];

        // EduPortal (lead source)
        $epStatus = Setting::get('eduportal_status');
        $epOn = EduPortalService::configured();
        $epHost = (string)(parse_url(EduPortalService::baseUrl(), PHP_URL_HOST) ?: '');
        $items[] = [
            'key' => 'eduportal', 'name' => EduPortalService::name(), 'vendor' => 'EduPortal', 'category' => 'Lead source',
            'icon' => 'fa-graduation-cap', 'tone' => 'gold', 'href' => '/integrations/eduportal',
            'desc' => 'Pulls admission leads into Contacts, matched by WhatsApp number, with real-time webhooks and auto sync.',
            'connected' => $epOn,
            'state' => !$epOn ? 'off' : ($epStatus === 'connected' ? 'ok' : ($epStatus === 'error' ? 'bad' : 'warn')),
            'label' => !$epOn ? 'Not connected' : ($epStatus === 'connected' ? 'Connected' : ($epStatus === 'error' ? 'Connection problem' : 'Not verified')),
            'meta' => $epOn ? array_values(array_filter([
                $epHost !== '' ? ['fa-link', $epHost] : null,
                ['fa-users', ($pm ? 0 : EduPortalService::importedCount()) . ' leads imported'],
                ['fa-rotate', EduPortalService::autoSync() ? 'Auto sync every 5 min' : 'Auto sync off'],
                Setting::get('eduportal_last_sync_at') !== '' ? ['fa-clock', 'Last sync ' . fmt_datetime(Setting::get('eduportal_last_sync_at'))] : null,
            ])) : [],
        ];

        // n8n (AI automation)
        try { $n = N8nService::status(); } catch (\Throwable) { $n = ['state' => 'bad', 'headline' => 'Status unavailable', 'in_use' => false]; }
        $nOn = N8nService::configured();
        $nHost = (string)(parse_url(N8nService::url(), PHP_URL_HOST) ?: '');
        $items[] = [
            'key' => 'n8n', 'name' => 'n8n', 'vendor' => 'n8n.io', 'category' => 'AI automation',
            'icon' => 'fa-diagram-project', 'tone' => 'rose', 'href' => '/integrations/n8n',
            'desc' => 'Hands chats to your n8n AI workflows and posts their replies back into the inbox.',
            'connected' => $nOn,
            'state' => !$nOn ? 'off' : ($n['state'] === 'ok' ? 'ok' : ($n['state'] === 'bad' ? 'bad' : 'warn')),
            'label' => !$nOn ? 'Not connected' : ($n['state'] === 'ok' ? 'Active' : ($n['state'] === 'bad' ? 'Needs attention' : 'Connected')),
            'note' => $nOn ? (string)$n['headline'] : '',
            'meta' => $nOn && $nHost !== '' ? [['fa-link', $nHost]] : [],
        ];

        // WhatsApp Cloud API (Meta) — one entry for all numbers
        $chs = Channel::all(allowed_channel_ids());
        $active = array_values(array_filter($chs, fn($c) => $c['status'] === 'active'));
        $apiBad = array_filter($active, fn($c) => in_array($c['api_status'] ?? '', ['error', 'failed', 'invalid'], true));
        $items[] = [
            'key' => 'whatsapp', 'name' => 'WhatsApp Cloud API', 'vendor' => 'Meta', 'category' => 'Messaging channel',
            'icon' => 'fa-whatsapp', 'brand' => true, 'tone' => 'green', 'href' => can('channels.view') ? '/integrations/whatsapp' : null,
            'desc' => 'Sends and receives WhatsApp messages for every business number connected to the inbox.',
            'connected' => (bool)$active,
            'state' => !$active ? 'off' : ($apiBad ? 'warn' : 'ok'),
            'label' => !$active ? 'Not connected' : ($apiBad ? count($apiBad) . ' number(s) need attention' : 'Connected'),
            'meta' => $active ? array_map(fn($c) => ['fa-phone', $c['name'] . ($c['display_phone'] ? ' · ' . $c['display_phone'] : '')], array_slice($active, 0, 3))
                + (count($active) > 3 ? [3 => ['fa-ellipsis', '+' . (count($active) - 3) . ' more']] : []) : [],
        ];

        usort($items, fn($a, $b) => $b['connected'] <=> $a['connected']);
        view('integrations/index', ['title' => 'Integrations', 'active' => 'integrations', 'items' => $items]);
    }

    /** Integrations → n8n: health checklist, per-number AI mode and the n8n connection tools. Never contacts n8n on page load. */
    public function n8n(): void
    {
        try { $st = N8nService::status(); } catch (\Throwable) { $st = ['verdict' => 'unknown', 'state' => 'bad', 'headline' => 'Status unavailable', 'issues' => [], 'rows' => [], 'in_use' => false]; }
        view('integrations/n8n', [
            'title' => 'n8n integration', 'active' => 'integrations', 'st' => $st,
            'channels' => Channel::all(allowed_channel_ids()), 'modes' => N8nService::channelModes(),
            'counts' => N8nService::counts(), 'configured' => N8nService::configured(), 'hook' => N8nService::webhookSummary(),
            'settingRows' => (auth_user()['role'] ?? '') === 'super_admin' ? N8nService::settingRows() : [], 'queuedTasks' => self::queuedAiTasks(),
        ]);
    }

    /** AI tasks that would be sent on the next cron run once an AI-task webhook exists. */
    private static function queuedAiTasks(): int
    {
        try { return (int)db()->query("SELECT COUNT(*) FROM ai_task_requests WHERE status='queued' AND dispatch_status IN ('pending','retry','not_configured')")->fetchColumn(); }
        catch (\Throwable) { return 0; }
    }

    /** POST: save ONE n8n setting (or remove the saved value). Super Admin only. Secrets are write-only and stored encrypted. */
    public function saveN8nConnection(): void
    {
        $back = '/integrations/n8n';
        $fail = function (string $m) use ($back): never { flash('danger', $m); redirect($back); };
        if ((auth_user()['role'] ?? '') !== 'super_admin') $fail('Only a Super Admin can change the n8n settings.');

        $fields = ['webhook_url' => ['N8N_WEBHOOK_URL', ['n8n_base_url', 'n8n_webhook_path']], 'secret' => ['N8N_WEBHOOK_SECRET', ['n8n_secret_enc']],
                   'ai_tasks_url' => ['N8N_AI_TASKS_WEBHOOK_URL', ['n8n_ai_tasks_url']], 'api_url' => ['N8N_API_URL', ['n8n_api_url']], 'api_key' => ['N8N_API_KEY', ['n8n_api_key_enc']]];
        $field = is_string($_POST['field'] ?? null) ? $_POST['field'] : '';
        if (!isset($fields[$field])) $fail('Unknown setting.');
        [$name, $keys] = $fields[$field];

        $queueOk = function () use ($fail): void {
            $n = self::queuedAiTasks();
            if ($n > 0 && input('confirm_queue') !== '1') $fail("$n AI task(s) are waiting and would be sent to this webhook within a minute. Tick the confirmation box, or cancel them in the Command Center first.");
        };

        if (input('reset') === '1') {
            if ($field === 'ai_tasks_url' && trim((string)env('N8N_AI_TASKS_WEBHOOK_URL', '')) !== '') $queueOk();
            Setting::set(array_fill_keys($keys, ''));
            AuditService::log('n8n.connection', 'settings', null, "$name: saved value removed, .env is used");
            flash('success', "$name: the saved value was removed. The .env value is used again.");
            redirect($back);
        }

        $value = is_string($_POST['value'] ?? null) ? trim($_POST['value']) : '';
        $generated = $field === 'secret' && input('generate') === '1';
        if ($generated) $value = bin2hex(random_bytes(32));
        if ($value === '') $fail("Enter a value for $name.");

        $isUrl = in_array($field, ['webhook_url', 'ai_tasks_url', 'api_url'], true);
        if ($isUrl) {
            $p = parse_url($value);
            $schemes = env('APP_ENV') === 'testing' ? ['https', 'http'] : ['https'];
            if (!$p || empty($p['host']) || !in_array($p['scheme'] ?? '', $schemes, true) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
                || preg_match('/\s/', $value) || strlen($value) > 300) $fail("$name must be an https:// address without user name, password or query string.");
            if (str_contains($value, '/webhook-test')) $fail("$name: use the Production URL, not the test URL.");
            if (in_array($field, ['webhook_url', 'ai_tasks_url'], true) && \App\Services\AiTaskCommandService::isNoraEndpoint($value))
                $fail("$name: that is Nora AI's own webhook (N8N_NORA_TASKS_WEBHOOK_URL, set in the server .env only). Use a different workflow here.");
        } elseif (!preg_match($field === 'secret' ? '/^[\x21-\x7E]{16,255}$/' : '/^[\x21-\x7E]{16,2000}$/', $value)) {
            $fail("$name: at least 16 characters, without spaces.");
        }

        $note = '';
        if ($field === 'webhook_url') {
            if (!preg_match('~^(.*?)/webhook/([A-Za-z0-9][A-Za-z0-9_\-/]{0,99}?)/?$~', $value, $m)) $fail("$name must look like https://your-name.app.n8n.cloud/webhook/awan-inbox-csr-events");
            if (rtrim($value, '/') === rtrim(N8nService::aiTasksUrl(), '/')) $fail('That is the AI-task webhook. The message webhook must be a different workflow.');
            $save = ['n8n_base_url' => $m[1], 'n8n_webhook_path' => $m[2]];
        } elseif ($field === 'ai_tasks_url') {
            if (rtrim($value, '/') === rtrim(N8nService::url(), '/') || basename((string)parse_url($value, PHP_URL_PATH)) === N8nService::MASTER_PATH) $fail('That is the message (Master) webhook. AI tasks need a separate workflow.');
            $queueOk();
            $save = ['n8n_ai_tasks_url' => $value];
        } elseif ($field === 'api_url') {
            $save = ['n8n_api_url' => rtrim($value, '/')];
        } else {
            try { $save = [$keys[0] => EncryptionService::encrypt($value)]; }
            catch (\RuntimeException $e) { $fail($e->getMessage()); }
            if ($field === 'secret') $note = ' Now put the same value into the n8n Header Auth credential (use Show / Copy below), otherwise messages will be rejected.';
        }
        Setting::set($save);
        AuditService::log('n8n.connection', 'settings', null, "$name saved" . ($isUrl ? ' (' . parse_url($value, PHP_URL_HOST) . ')' : ($generated ? ' (generated)' : '')));
        flash('success', "$name saved." . $note);
        redirect($back);
    }

    /** Integrations → WhatsApp Cloud API: every number with its API / webhook health, the app-level webhook and the WABAs. */
    public function whatsapp(): void
    {
        $cfg = require __DIR__ . '/../../config/whatsapp.php';
        view('integrations/whatsapp', [
            'title' => 'WhatsApp Cloud API', 'active' => 'integrations',
            'channels' => Channel::all(allowed_channel_ids()), 'wabas' => Channel::wabaGroups(allowed_channel_ids()),
            'modes' => N8nService::channelModes(), 'n8nOk' => N8nService::configured(),
            'fallback' => \App\Services\OutboundService::fallbackMap(), 'cmdNumbers' => \App\Services\CommandService::admins(),
            'webhookUrl' => public_url('/webhooks/whatsapp.php'), 'verifyTokenSet' => (string)env('WEBHOOK_VERIFY_TOKEN', '') !== '',
            'isSuper' => (auth_user()['role'] ?? '') === 'super_admin',
            'appCfg' => ['graph' => (string)env('META_GRAPH_API_VERSION', 'v21.0'), 'secret' => $cfg['app_secret'] !== '', 'verify' => $cfg['verify_token'] !== '', 'appId' => $cfg['app_id'] !== '', 'appIdValue' => (string)$cfg['app_id'], 'appIdFromEnv' => Setting::get('meta_app_id') === '' && $cfg['app_id'] !== ''],
        ]);
    }

    /** POST: save the Meta App ID (public, not a secret). Empty clears it, so META_APP_ID in .env applies again. */
    public function saveMetaAppId(): void
    {
        $id = trim((string)input('app_id'));
        if ($id !== '' && !preg_match('/^\d{5,20}$/', $id)) {
            flash('danger', 'App ID must be digits only (Meta → App settings → Basic → App ID).');
            redirect('/integrations/whatsapp');
        }
        $old = Setting::get('meta_app_id');
        Setting::set(['meta_app_id' => $id]);
        AuditService::log('whatsapp.app_id', 'settings', null, $id === '' ? 'Cleared the Meta App ID' : "Meta App ID set to $id" . ($old !== '' ? " (was $old)" : ''));
        flash('success', $id === '' ? 'App ID cleared.' : 'App ID saved. Webhook checks now match this app.');
        redirect('/integrations/whatsapp');
    }

    /** POST: per number, the approved template used instead of free text once the 24-hour window is closed (0 = none). */
    public function saveFallbackTemplates(): void
    {
        $map = \App\Services\OutboundService::fallbackMap();
        $changes = [];
        foreach ((array)($_POST['tpl'] ?? []) as $ch => $tpl) {
            $ch = (int)$ch; $tpl = (int)$tpl;
            if ($ch <= 0 || !Channel::find($ch)) continue;
            if ($tpl === 0) { if (isset($map[$ch])) { unset($map[$ch]); $changes[] = "#$ch none"; } continue; }
            $ok = array_filter(\App\Services\OutboundService::candidates($ch), fn($t) => (int)$t['id'] === $tpl);
            if (!$ok) { flash('danger', 'That template cannot be used: it must be APPROVED and have at least one variable.'); redirect('/integrations/whatsapp'); }
            if (($map[$ch] ?? 0) !== $tpl) { $map[$ch] = $tpl; $changes[] = "#$ch " . reset($ok)['name']; }
        }
        Setting::set(['wa_fallback_templates' => $map ? json_encode($map) : '']);
        if ($changes) AuditService::log('whatsapp.fallback_template', 'settings', null, 'After-24-hours template: ' . implode(', ', $changes));
        flash('success', 'Saved. After 24 hours, messages from n8n, the inbox and phone commands now go out with the chosen template.');
        redirect('/integrations/whatsapp');
    }

    /** POST: personal numbers allowed to send #send / #help commands to the business numbers. */
    public function saveCommandNumbers(): void
    {
        $raw = preg_split('/[,;\r\n]+/', (string)input('numbers')) ?: [];
        $nums = [];
        foreach ($raw as $n) {
            $d = (string)preg_replace('/\D/', '', $n);
            if (trim($n) === '') continue;
            if (strlen($d) < 8 || strlen($d) > 15) { flash('danger', "“{$n}” is not a valid number. Use international format, e.g. 923001234567."); redirect('/integrations/whatsapp'); }
            $nums[$d] = true;
        }
        if (count($nums) > 10) { flash('danger', 'At most 10 command numbers.'); redirect('/integrations/whatsapp'); }
        Setting::set(['wa_command_numbers' => implode(',', array_keys($nums))]);
        AuditService::log('whatsapp.command_numbers', 'settings', null, $nums ? 'Command numbers: +' . implode(', +', array_keys($nums)) : 'Phone commands switched off');
        flash('success', $nums ? 'Saved. These numbers can now send #send commands.' : 'Phone commands are switched off.');
        redirect('/integrations/whatsapp');
    }

    public function eduportal(): void
    {
        $pm = $this->migrationsPending();   // limited mode: the connection form, Test Connection and Connect still work (they only use `settings`); import / webhook / dry run need the tables
        $logs = db()->query("SELECT created_at, method, endpoint, http_status, duration_ms, response_summary FROM api_logs WHERE endpoint LIKE 'eduportal%' ORDER BY id DESC LIMIT 12")->fetchAll();
        view('integrations/eduportal', [
            'title' => 'EduPortal integration', 'active' => 'integrations', 'logs' => $logs,
            'c' => [
                'name' => EduPortalService::name(), 'base_url' => Setting::get('eduportal_base_url'), 'has_key' => EduPortalService::hasKey(), 'key_hint' => EduPortalService::keyHint(),
                'auto' => EduPortalService::autoSync(), 'status' => Setting::get('eduportal_status'), 'status_msg' => Setting::get('eduportal_status_msg'),
                'checked_at' => Setting::get('eduportal_checked_at'), 'last_sync_at' => Setting::get('eduportal_last_sync_at'), 'last_sync_msg' => Setting::get('eduportal_last_sync_msg'),
                'last_webhook_at' => Setting::get('eduportal_last_webhook_at'), 'configured' => EduPortalService::configured(), 'imported' => $pm ? 0 : EduPortalService::importedCount(),
                'cursor' => Setting::get('eduportal_sync_cursor'),
            ],
            'sync' => $pm ? ['current' => null, 'history' => [], 'failures' => [], 'open_failures' => 0] : $this->syncState(), 'hook' => $this->hookState(), 'dry' => EduPortalImportService::dryLast(), 'pm' => $pm,
        ]);
    }

    // ---- Phase 9: dashboard + logs ----------------------------------------------------------------------------------------------
    public function dashboard(): void
    {
        if ($this->pending()) return;
        view('integrations/eduportal_dashboard', ['title' => 'EduPortal dashboard', 'active' => 'integrations', 'd' => EduPortalDashboardService::stats(),
            'recent' => EduPortalDashboardService::logs('', true, 1, 8)]);
    }

    public function logs(): void
    {
        if ($this->pending()) return;
        $kind = (string)input('kind'); if (!isset(EduPortalDashboardService::KINDS[$kind])) $kind = '';
        $errors = (string)input('result') === 'errors';
        $r = EduPortalDashboardService::logs($kind, $errors, max(1, (int)input('page')), 25);
        view('integrations/eduportal_logs', ['title' => 'EduPortal logs', 'active' => 'integrations', 'rows' => $r['rows'], 'total' => $r['total'], 'pages' => $r['pages'], 'page' => $r['page'],
            'f' => ['kind' => $kind, 'result' => $errors ? 'errors' : '']]);
    }

    // ---- Phase 8: AI agent automation for imported leads -----------------------------------------------------------------
    public function automation(): void
    {
        if ($this->pending()) return;
        $channels = array_values(array_filter(Channel::all(allowed_channel_ids()), fn($c) => $c['status'] === 'active'));
        $cid = LeadAutomationService::channelId();
        $templates = $cid ? Template::forChannel($cid) : [];
        $chan = $cid ? Channel::find($cid) : null;
        view('integrations/eduportal_ai', [
            'title' => 'EduPortal AI automation', 'active' => 'integrations',
            'channels' => $channels, 'templates' => $templates, 'steps' => LeadAutomationService::steps(),
            'reason' => LeadAutomationService::inactiveReason(), 'ready' => LeadAutomationService::ready(),
            'counts' => LeadAutomationService::counts(), 'history' => LeadAutomationService::history(30),
            'channelMode' => $chan ? N8nService::channelMode($cid) : null,
            's' => [
                'enabled' => Setting::get('lead_ai_enabled', '0') === '1', 'consent' => Setting::get('lead_ai_consent', '0') === '1', 'channel' => $cid,
                'max_age' => LeadAutomationService::maxAgeHours(), 'business_hours' => Setting::get('lead_ai_business_hours', '1') === '1', 'lang' => LeadAutomationService::defaultLang(),
                'agent' => Setting::get('lead_ai_agent_eduportal'), 'kkey' => Setting::get('lead_ai_knowledge_key_eduportal'), 'ktext' => Setting::get('lead_ai_knowledge_text_eduportal'),
                'forward' => Setting::get('lead_ai_forward_n8n', '0') === '1', 'optout' => Setting::get('lead_ai_optout_keywords'), 'handover' => Setting::get('lead_ai_handover_keywords'), 'since' => Setting::get('lead_ai_since'),
            ],
        ]);
    }

    public function automationSave(): void
    {
        $back = '/integrations/eduportal/automation';
        $err = function (string $m) use ($back): never { flash('danger', $m); redirect($back); };
        if (!LeadAutomationService::ready()) $err('Database migration 016 has not been applied yet.');
        $wasOn = Setting::get('lead_ai_enabled', '0') === '1';
        $oldCh = LeadAutomationService::channelId();
        $enable = (bool)input('enabled');
        $consent = (bool)input('consent');
        $chId = (int)input('channel_id');
        $maxAge = max(1, min(168, (int)input('max_age') ?: 24));
        $lang = (string)input('lang');
        if (!isset(LeadAutomationService::LANGS[$lang])) $lang = 'en';

        $steps = []; $last = -1.0;
        $rawSteps = $_POST['steps'] ?? [];
        foreach (is_array($rawSteps) ? $rawSteps : [] as $r) {
            if (!is_array($r) || trim((string)($r['delay'] ?? '')) === '' ) continue;
            $delay = (float)$r['delay'];
            if ($delay < 0 || $delay > 720) $err('Each delay must be between 0 and 720 hours.');
            if ($delay <= $last) $err('Delays must increase from one step to the next.');
            $vars = array_values(array_filter((array)($r['vars'] ?? []), fn($t) => is_string($t) && isset(LeadAutomationService::TOKENS[$t])));
            $variants = [];
            foreach (LeadAutomationService::LANGS as $k => $_) {
                $tid = (int)($r['variants'][$k] ?? 0);
                if ($tid < 1) continue;
                $t = Template::find($tid);
                if (!$t || (int)$t['channel_id'] !== $chId || $t['status'] !== 'APPROVED' || (int)$t['is_hidden'] === 1 || !Template::analyse($t['components_json'])['supported'])
                    $err('Template #' . $tid . ' is not an approved, sendable template for the chosen number.');
                if ((int)$t['param_count'] !== count($vars)) $err('Template “' . $t['name'] . '” expects ' . (int)$t['param_count'] . ' variable(s) but ' . count($vars) . ' selected.');
                $variants[$k] = $tid;
            }
            if (!$variants) continue;
            $steps[] = ['delay' => $delay, 'variants' => $variants, 'vars' => $vars];
            $last = $delay;
            if (count($steps) >= LeadAutomationService::MAX_STEPS) break;
        }
        $ch = $chId ? Channel::find($chId) : null;
        if ($enable) {
            if (!$consent) $err('Confirm that these customers opted in to WhatsApp messages before turning automation on.');
            if (!$ch || $ch['status'] !== 'active') $err('Choose an active WhatsApp number.');
            if (!$steps) $err('Add at least one follow-up step with an approved template.');
        }
        $clean = fn(string $k, int $max) => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)input($k))), 0, $max);
        $pairs = [
            'lead_ai_enabled' => $enable ? '1' : '0', 'lead_ai_consent' => $consent ? '1' : '0', 'lead_ai_channel_id' => $chId ? (string)$chId : '',
            'lead_ai_max_age_hours' => (string)$maxAge, 'lead_ai_business_hours' => input('business_hours') ? '1' : '0', 'lead_ai_default_lang' => $lang,
            'lead_ai_schedule' => json_encode($steps, JSON_UNESCAPED_UNICODE),
            'lead_ai_agent_eduportal' => preg_replace('/[^A-Za-z0-9_\-. ]/', '', $clean('agent', 60)),
            'lead_ai_knowledge_key_eduportal' => preg_replace('/[^A-Za-z0-9_\-.]/', '', $clean('kkey', 60)),
            'lead_ai_knowledge_text_eduportal' => $clean('ktext', 4000),
            'lead_ai_forward_n8n' => input('forward_n8n') ? '1' : '0', 'lead_ai_optout_keywords' => $clean('optout', 1000), 'lead_ai_handover_keywords' => $clean('handover', 1000),
        ];
        if ($enable && (!$wasOn || Setting::get('lead_ai_since', '') === '')) $pairs['lead_ai_since'] = date('Y-m-d H:i:s'); // never reaches back to leads imported before this moment
        Setting::set($pairs);
        $cancelled = 0;
        if (!$enable || $chId !== $oldCh) $cancelled = LeadAutomationService::cancelAll($enable ? 'channel_changed' : 'disabled');
        AuditService::log('integration.eduportal.automation', 'settings', null, 'Lead automation ' . ($enable ? 'enabled' : 'disabled') . ', ' . count($steps) . ' step(s)' . ($cancelled ? ", $cancelled scheduled message(s) cancelled" : ''));
        flash('success', 'Automation settings saved.' . ($cancelled ? " $cancelled scheduled follow-up(s) were cancelled." : ''));
        redirect($back);
    }

    /** A person takes a lead over: cancels the schedule, pauses the AI, assigns the chat to them. */
    public function handover(): void
    {
        $contactId = (int)input('contact_id');
        // Only a conversation the caller may see can be taken over: the newest one INSIDE their scope (their numbers; without view_all, their own / unassigned),
        // never another agent's chat on a number they cannot use.
        $st = db()->prepare('SELECT cv.id FROM conversations cv WHERE cv.contact_id=?' . conv_scope('cv') . ' ORDER BY COALESCE(cv.last_message_at, cv.created_at) DESC LIMIT 1'); $st->execute([$contactId]);
        $visible = (int)$st->fetchColumn();
        if ($visible < 1) abort(403);
        $conv = LeadAutomationService::handover($contactId, (int)auth_user()['id'], $visible);
        AuditService::log('lead.handover', 'contact', $contactId, 'Automation stopped, handed to a person');
        flash('success', 'Automation stopped. You now own this conversation.');
        redirect($conv ? '/inbox?c=' . $conv : '/contacts/view?id=' . $contactId);
    }
    /** Webhook receiver card data (never the secret). Tolerates migration 015 not being applied yet. */
    private function hookState(): array
    {
        $h = ['has_secret' => EduPortalWebhookService::hasSecret(), 'hint' => EduPortalWebhookService::secretHint(), 'url' => EduPortalWebhookService::receiverUrl(), 'last_at' => Setting::get('eduportal_last_webhook_at'),
              'counts' => ['pending' => 0, 'failed' => 0, 'processed' => 0, 'total' => 0], 'recent' => [], 'ready' => true];
        try { $h['counts'] = EduPortalWebhookService::counts(); $h['recent'] = EduPortalWebhookService::recent(8); } catch (\Throwable) { $h['ready'] = false; }
        return $h;
    }

    public function eduportalSave(): void
    {
        $name = trim((string)input('name'));
        if ($name === '' || mb_strlen($name) > 60) $this->fail('Integration name is required (max 60 characters).');
        try { $url = EduPortalService::validateBaseUrl((string)input('base_url')); } catch (\InvalidArgumentException $e) { $this->fail($e->getMessage()); }
        $key = trim((string)input('api_key'));
        if ($key !== '' && !EduPortalService::validKeyFormat($key)) $this->fail('That does not look like an EduPortal API key (it starts with ep_live_ and has two parts). Copy it again from EduPortal → Integrations · API.');
        if ($key === '' && !EduPortalService::hasKey()) $this->fail('Enter the API key.');
        $secret = trim((string)input('webhook_secret'));
        if ($secret !== '' && !EduPortalWebhookService::validSecret($secret)) $this->fail('The webhook signing secret must be 16–200 visible characters with no spaces. Copy it again from EduPortal → Webhooks.');

        $changed = $url !== EduPortalService::baseUrl() || $key !== '';
        if ($url !== EduPortalService::baseUrl() && $key === '' && EduPortalService::hasKey()) $this->fail('The Base URL changed — enter the API key again so it is only ever sent to the address you confirm.');
        // Connect = validate + verify against the real API FIRST. Nothing about the connection is stored, and nothing is marked connected, unless it works.
        $verify = $changed || Setting::get('eduportal_status') !== 'connected';
        $res = null;
        if ($verify) {
            $res = EduPortalService::test($url, $key !== '' ? $key : null);     // persists nothing
            if (!$res['ok'] && $changed) {
                AuditService::log('integration.eduportal.connect_failed', 'settings', null, 'EduPortal connection could not be verified; nothing was saved');
                $this->fail('Could not connect — nothing was saved. ' . $res['message']);
            }
        }
        $pairs = ['eduportal_name' => $name, 'eduportal_base_url' => $url, 'eduportal_auto_sync' => input('auto_sync') ? '1' : '0'];
        if ($res) {
            $pairs += ['eduportal_status' => $res['ok'] ? 'connected' : 'error', 'eduportal_status_msg' => mb_substr($res['message'], 0, 300), 'eduportal_checked_at' => date('Y-m-d H:i:s')];
            if ($res['ok'] && Setting::get('eduportal_connected_at') === '' || ($res['ok'] && $changed)) $pairs += ['eduportal_connected_at' => date('Y-m-d H:i:s'), 'eduportal_connected_by' => (string)(int)(auth_user()['id'] ?? 0)];
            if ($changed) $pairs['eduportal_sync_cursor'] = '';
        }
        Setting::set($pairs);
        if ($key !== '') EduPortalService::storeKey($key);
        if ($secret !== '') EduPortalWebhookService::storeSecret($secret);
        AuditService::log('integration.eduportal.save', 'settings', null, 'EduPortal configuration saved' . ($key !== '' ? ' (API key replaced)' : '') . ($secret !== '' ? ' (webhook secret replaced)' : ''));   // never the key itself
        if ($res && !$res['ok']) flash('warning', 'Settings saved, but EduPortal is not reachable right now: ' . $res['message']);
        else flash('success', $changed ? 'Connected to EduPortal. ' . ($res['message'] ?? '') : 'EduPortal configuration saved.');
        redirect(self::BACK);
    }

    public function eduportalTest(): void
    {
        $this->throttle();
        $url = trim((string)input('base_url')); $key = trim((string)input('api_key'));
        if ($key !== '' || ($url !== '' && $url !== EduPortalService::baseUrl())) {
            // the form has values that are not saved yet: test exactly those, persist nothing
            if ($key !== '' && !EduPortalService::validKeyFormat($key)) $this->fail('That does not look like an EduPortal API key.');
            try { $url = EduPortalService::validateBaseUrl($url !== '' ? $url : EduPortalService::baseUrl()); } catch (\InvalidArgumentException $e) { $this->fail($e->getMessage()); }
            $r = EduPortalService::test($url, $key !== '' ? $key : null);   // a null key = the saved one
            flash($r['ok'] ? 'success' : 'danger', ($r['ok'] ? 'Test passed (not saved yet): ' : 'Test failed: ') . $r['message']);
        } else {
            if (!EduPortalService::configured()) $this->fail('Save the Base URL and API key first.');
            $r = EduPortalService::test();
            flash($r['ok'] ? 'success' : 'danger', $r['ok'] ? $r['message'] : 'Connection failed: ' . $r['message']);
        }
        redirect(self::BACK);
    }

    public function eduportalSync(): void
    {
        $this->throttle(); $this->needTables();
        if (!EduPortalService::configured()) $this->fail('Connect EduPortal first (save the Base URL and API key).');
        $full = input('mode') === 'full';
        $r = EduPortalService::syncLeads($full, (int)(auth_user()['id'] ?? 0) ?: null);
        AuditService::log('integration.eduportal.sync', 'settings', null, ($full ? 'full: ' : 'incremental: ') . mb_substr($r['message'], 0, 300));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(self::BACK);
    }

    /** Fetch one lead by its EduPortal id (GET /leads/{id}) and import it through the same duplicate-safe path as the full sync. */
    public function eduportalLead(): void
    {
        $this->throttle(); $this->needTables();
        $id = (int)preg_replace('/\D/', '', (string)input('lead_id'));
        if ($id < 1) $this->fail('Enter the EduPortal lead ID (a number).');
        $r = EduPortalService::importLead($id);
        AuditService::log('integration.eduportal.lead', 'settings', null, "lead #$id: " . ($r['result'] ?? 'failed'));
        flash($r['ok'] ? 'success' : 'warning', $r['message']);
        redirect($r['contact_id'] && in_array($r['result'], ['created', 'linked', 'updated', 'unchanged'], true) ? '/contacts/view?id=' . (int)$r['contact_id'] : self::BACK);
    }

    /** Put failed webhook events back in the queue (after the cause was fixed). */
    public function webhookRetry(): void
    {
        $this->throttle(); $this->needTables();
        try { $n = EduPortalWebhookService::retryFailed(); } catch (\Throwable) { $this->fail('The webhook queue table is missing — run the pending migrations first.'); }
        AuditService::log('integration.eduportal.webhook', 'settings', null, "requeued $n failed webhook event(s)");
        flash('success', $n ? "$n failed event(s) are queued again; the background worker will process them within a minute." : 'There are no failed webhook events.');
        redirect(self::BACK);
    }

    public function eduportalDisconnect(): void
    {
        EduPortalService::disconnect();
        EduPortalWebhookService::clearSecret();
        AuditService::log('integration.eduportal.disconnect', 'settings', null, 'EduPortal disconnected (API key deleted)');
        flash('success', 'EduPortal disconnected. The saved API key was deleted; existing contacts were kept.');
        redirect(self::BACK);
    }

    // ---- initial synchronization (JSON; the page drives it step by step, so no request is long) -------------------------------------
    /** Everything the progress card needs: the import that can be continued (or the last one), history, and open failed records. */
    private function syncState(): array
    {
        $cur = EduPortalImportService::unfinished('initial');
        $hist = EduPortalImportService::history(10);
        $last = $cur ? EduPortalImportService::view($cur) : (array_values(array_filter($hist, fn($h) => $h['mode'] === 'initial' && $h['status'] !== 'cancelled'))[0] ?? null);
        return ['current' => $last, 'history' => $hist, 'failures' => EduPortalImportService::failures(20), 'open_failures' => EduPortalImportService::openFailureCount()];
    }

    public function importStatus(): void { $this->needTables(true); json_out(['ok' => true] + $this->syncState()); }

    /** Start (or continue) the initial import / a retry pass. restart=1 begins again from page 1. */
    /** Dry run: one time-boxed slice of a read-only walk through every EduPortal page. Writes nothing to contacts / leads / conversations and sends nothing. */
    public function dryRun(): void
    {
        $this->needTables(true);
        $this->jsonThrottle('dry', 240);
        if (!EduPortalService::configured()) json_out(['ok' => false, 'error' => 'Connect EduPortal first (save the Base URL and API key).'], 422);
        $restart = (bool)input('restart');
        $budget = 12.0;
        if (env('APP_ENV') === 'testing' && input('budget') !== null && input('budget') !== '') $budget = (float)max(0, min(60, (int)input('budget')));   // tests only
        $r = EduPortalImportService::dryRun($restart, $budget);
        if ($restart) AuditService::log('integration.eduportal.dryrun', 'settings', null, 'Dry run started (read-only, nothing imported)');
        if (!empty($r['done']) && $r['status'] === 'completed') AuditService::log('integration.eduportal.dryrun', 'settings', null, "Dry run finished: {$r['fetched']} leads checked, {$r['would_import']} would be imported");
        json_out(['ok' => true, 'run' => $r]);
    }

    public function importStart(): void
    {
        $this->needTables(true);
        $this->jsonThrottle('start', 20);
        if (!EduPortalService::configured()) json_out(['ok' => false, 'error' => 'Connect EduPortal first (save the Base URL and API key).'], 422);
        $mode = input('mode') === 'retry' ? 'retry' : 'initial';
        if ($mode === 'retry' && EduPortalImportService::openFailureCount() === 0) json_out(['ok' => false, 'error' => 'There are no failed records to retry.'], 422);
        $restart = (bool)input('restart');
        $run = EduPortalImportService::start((int)(auth_user()['id'] ?? 0) ?: null, $mode, $restart);
        AuditService::log('integration.eduportal.import', 'settings', null, ($mode === 'retry' ? 'retry failed records' : ($restart ? 'initial import restarted' : 'initial import started/resumed')) . " (run #{$run['id']})");
        json_out(['ok' => true, 'run' => EduPortalImportService::view($run)]);
    }

    /** Do one slice of work (about 15 s) on a run; the browser calls this until `done`. */
    public function importStep(): void
    {
        $this->needTables(true);
        $this->jsonThrottle('step', 240);
        $id = (int)input('run_id');
        if ($id < 1) json_out(['ok' => false, 'error' => 'Missing import run.'], 422);
        $budget = EduPortalImportService::STEP_BUDGET;
        if (env('APP_ENV') === 'testing' && input('budget') !== null && input('budget') !== '') $budget = max(0, min(60, (int)input('budget')));   // tests only
        $r = EduPortalImportService::step($id, $budget);
        if (empty($r['ok']) && isset($r['error'])) json_out($r, 422);
        if (!empty($r['done']) && $r['status'] === 'completed') AuditService::log('integration.eduportal.import', 'settings', null, "run #$id completed: {$r['fetched']} fetched, {$r['imported']} imported, {$r['updated']} updated, {$r['failed']} failed");
        json_out(['ok' => true, 'run' => $r] + $this->syncState());
    }

    private function jsonThrottle(string $bucket, int $max): void
    {
        $wait = 0;
        if (!rate_limit("edu-import-$bucket:" . (auth_user()['id'] ?? 0), $max, 60, $wait)) json_out(['ok' => false, 'error' => "Too many requests — wait $wait seconds."], 429);
    }

    private function throttle(): void
    {
        $wait = 0;
        if (!rate_limit('edu-act:' . (auth_user()['id'] ?? 0), 15, 60, $wait)) { flash('warning', "Please wait $wait seconds before trying again."); redirect(self::BACK); }
    }

    private function fail(string $msg): never { flash('danger', $msg); redirect(self::BACK); }
}
