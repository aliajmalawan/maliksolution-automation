<?php
namespace App\Models;

/** Key/value settings stored in the `settings` table (cached per request). */
class Setting
{
    private static ?array $cache = null;

    /** Selectable formats (PHP date() syntax, shown with an example) */
    public const DATE_FORMATS = ['d M Y' => '03 Dec 2026', 'd/m/Y' => '03/12/2026', 'm/d/Y' => '12/03/2026', 'Y-m-d' => '2026-12-03', 'd-m-Y' => '03-12-2026'];
    public const TIME_FORMATS = ['H:i' => '24-hour (14:30)', 'h:i A' => '12-hour (2:30 PM)'];
    /** WhatsApp Cloud API maximum per media kind, in MB: the upload limits can be lowered but never raised past these. */
    public const UPLOAD_MAX_MB = ['image' => 5, 'sticker' => 1, 'audio' => 16, 'video' => 16, 'document' => 100];

    public const DEFAULTS = [
        // n8n connection saved from Integrations → n8n (Super Admin). Empty = use .env. The secret is stored ONLY encrypted.
        'n8n_base_url' => '', 'n8n_webhook_path' => '', 'n8n_secret_enc' => '',
        'n8n_ai_tasks_url' => '', 'n8n_api_url' => '', 'n8n_api_key_enc' => '',
        'company_name' => 'Malik Solution',
        'company_logo' => '',          // file name in storage/branding (managed by BrandingService)
        'timezone' => 'Asia/Karachi',
        'date_format' => 'd M Y',
        'time_format' => 'H:i',
        'refresh_interval' => '3',     // seconds between inbox refreshes (open chat; list/badges refresh a little slower)
        'upload_limit_image' => '5', 'upload_limit_sticker' => '1', 'upload_limit_audio' => '16', 'upload_limit_video' => '16', 'upload_limit_document' => '100', // MB
        'notify_sound' => '1',         // allow a sound when a new message arrives (each user can mute it for themselves)
        'notify_desktop' => '0',       // allow browser desktop alerts (each user opts in)
        'notify_title_count' => '1',   // show the unread count in the browser tab title
        'support_email' => '',
        // Human handover (Handover screen, needs automation.manage). preferred user id: empty = not chosen (the previous auto-assign rule applies).
        'handover_preferred_user_id' => '', 'handover_sla_urgent_minutes' => '5', 'handover_sla_normal_minutes' => '30',
        'auto_close_days' => '0',      // 0 = never auto-close inactive conversations
        'log_retention_days' => '90',
        // automation
        'auto_welcome_enabled' => '0',
        'auto_welcome_text' => 'Hello! Thanks for contacting Malik Solution. An agent will be with you shortly.',
        'auto_away_enabled' => '0',
        'auto_away_text' => 'Thanks for your message. We are currently closed and will reply when we are back.',
        'hours_start' => '09:00',
        'hours_end' => '18:00',
        'hours_days' => '1,2,3,4,5',   // ISO weekdays, 1 = Monday
        'ai_auto_reply_enabled' => '1', // AI (n8n) master switch: off = the AI answers no chat at all (per-chat takeovers are kept and apply again when it is switched back on)
        'automation_enabled' => '1',   // master switch: off = no automatic replies, assignment or follow-up marking at all
        'auto_followup_hours' => '0',  // 0 = off; otherwise flag chats whose customer has waited this long without a human reply
        'auto_assign_enabled' => '0',  // round-robin to online agents
        'agent_see_unassigned' => '0', // agents may also see unassigned chats on their numbers
        // WhatsApp: Meta App ID set from Integrations → WhatsApp (overrides META_APP_ID in .env when filled). Not a secret.
        'meta_app_id' => '',
        // WhatsApp 24-hour rule: {channel_id: template_id} sent instead of free text when the window is closed; admin numbers allowed to send #commands
        'wa_fallback_templates' => '', 'wa_command_numbers' => '',
        // EduPortal integration (Integrations → EduPortal). The API key is stored ONLY encrypted (EncryptionService) and is never rendered or logged.
        'eduportal_name' => 'EduPortal', 'eduportal_base_url' => '', 'eduportal_key_enc' => '', 'eduportal_key_hint' => '',
        'eduportal_auto_sync' => '0', 'eduportal_status' => 'disconnected', 'eduportal_status_msg' => '', 'eduportal_checked_at' => '',
        'eduportal_last_sync_at' => '', 'eduportal_last_sync_msg' => '', 'eduportal_sync_cursor' => '', 'eduportal_dryrun' => '', 'eduportal_connected_at' => '', 'eduportal_connected_by' => '', 'eduportal_last_webhook_at' => '',
        // AI lead automation (Integrations → EduPortal → AI lead automation). Everything is OFF until an admin confirms consent and switches it on.
        'lead_ai_enabled' => '0', 'lead_ai_since' => '', 'lead_ai_consent' => '0', 'lead_ai_channel_id' => '', 'lead_ai_max_age_hours' => '24', 'lead_ai_business_hours' => '1',
        'lead_ai_default_lang' => 'en', 'lead_ai_schedule' => '[]', 'lead_ai_agent_eduportal' => '', 'lead_ai_knowledge_key_eduportal' => '', 'lead_ai_knowledge_text_eduportal' => '',
        'lead_ai_optout_keywords' => 'stop,stop all,unsubscribe,opt out,optout,cancel,band karo,mat bhejo,message band karo,روکیں,بند کریں',
        'lead_ai_handover_keywords' => 'human,agent,representative,real person,talk to someone,call me,insaan,baat karni hai,بات کرنی ہے,انسان',
        'lead_ai_scan_msg_id' => '', 'lead_ai_forward_n8n' => '0',
        'eduportal_webhook_secret_enc' => '', 'eduportal_webhook_secret_hint' => '',   // webhook signing secret: encrypted, write-only
    ];

    private static function load(): array
    {
        if (self::$cache === null) {
            self::$cache = self::DEFAULTS;
            try {
                foreach (db()->query('SELECT skey,svalue FROM settings') as $r) self::$cache[$r['skey']] = (string)$r['svalue'];
            } catch (\Throwable $e) { /* table missing before migration */ }
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): string
    {
        return self::load()[$key] ?? $default ?? '';
    }

    public static function all(): array { return self::load(); }

    public static function set(array $pairs): void
    {
        $st = db()->prepare('INSERT INTO settings (skey,svalue) VALUES (?,?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)');
        foreach ($pairs as $k => $v) {
            if (!array_key_exists($k, self::DEFAULTS)) continue; // ignore unknown keys
            $st->execute([$k, (string)$v]);
        }
        self::$cache = null;
    }
}
