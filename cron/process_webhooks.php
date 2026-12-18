<?php
/**
 * Database-backed queue worker (no Redis needed) — processes stored WhatsApp webhook events and runs time-based automation.
 *
 *   php cron/process_webhooks.php                 normal run; schedule every minute (cPanel: * * * * * /usr/local/bin/php /home/USER/app/cron/process_webhooks.php)
 *   php cron/process_webhooks.php --retry         first put FAILED events back in line (after fixing a token/bug)
 *   php cron/process_webhooks.php --limit=500     max events per run (default 200)
 *
 * Safety: command line only; a lock file stops two runs from overlapping; every event is claimed atomically in the database
 * (so even parallel workers never process one event twice); temporary failures are retried with growing delays; permanent
 * failures are kept with their error message (Logs → Webhooks) and can be retried from there.
 * Exit code: 0 = ok, 1 = failed to run, 2 = another run still in progress.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';

$opts = $argv ?? [];
$limit = 200;
foreach ($opts as $a) if (preg_match('/^--limit=(\d{1,4})$/', $a, $m)) $limit = max(1, (int)$m[1]);

$dir = __DIR__ . '/../storage/logs';
if (!is_dir($dir)) @mkdir($dir, 0775, true);
$lock = @fopen($dir . '/process_webhooks.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "another run is still in progress — skipping\n"; exit(2); }

$started = microtime(true);
try {
    $svc = new App\Services\WebhookService();
    if (in_array('--retry', $opts, true)) echo 'requeued ' . $svc->retryFailed() . " failed event(s)\n";
    $done = $svc->processPending($limit);
    $c = App\Services\WebhookService::counts();
    echo "processed $done event(s); still waiting/retrying: {$c['pending']}; failed: {$c['failed']}\n";
    $n8n = App\Services\N8nService::dispatchDue(100);   // no-op unless N8N_WEBHOOK_URL / N8N_WEBHOOK_SECRET are set
    if ($n8n) echo "delivered $n8n n8n event(s)\n";
    try { $aic = App\Services\AiTaskCommandService::dispatchDue(20); if ($aic) echo "sent $aic AI task command(s) to n8n\n"; }   // Command Center queue; no-op until migration 027 + N8N_AI_TASKS_WEBHOOK_URL
    catch (Throwable $e) { log_error('ai task commands: ' . $e->getMessage()); }
    try { $edu = App\Services\EduPortalService::autoRun(); if ($edu) echo "synced $edu EduPortal lead(s)\n"; } catch (Throwable $e) { log_error('eduportal auto sync: ' . $e->getMessage()); } // no-op unless EduPortal Auto Sync is on
    try { $hooks = App\Services\EduPortalWebhookService::processPending(100); if ($hooks) echo "processed $hooks EduPortal webhook event(s)
"; }   // stored EduPortal webhook events (lead.created …); sends no messages
    catch (Throwable $e) { log_error('eduportal webhook queue: ' . $e->getMessage()); }   // e.g. migration 015 not applied yet: never break the Meta worker
    try { $leads = App\Services\LeadAutomationService::runDue(30); if ($leads) echo "sent $leads lead follow-up(s)\n"; }   // AI lead automation: approved-template follow-ups for NEW EduPortal leads (off unless enabled)
    catch (Throwable $e) { log_error('lead automation: ' . $e->getMessage()); }
    $flagged = App\Services\AutomationService::runScheduled();
    if ($flagged) echo "flagged $flagged conversation(s) for follow-up\n";
    @file_put_contents($dir . '/cron_last.txt', (string)time()); // shown on System Settings
    $code = 0;
} catch (Throwable $e) {
    log_error('process_webhooks worker failed: ' . $e->getMessage());
    fwrite(STDERR, 'worker error: ' . $e->getMessage() . "\n");
    $code = 1;
}
printf("done in %.2fs\n", microtime(true) - $started);
flock($lock, LOCK_UN); fclose($lock);
exit($code);
