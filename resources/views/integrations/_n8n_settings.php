<?php
/** "Edit settings" popup: one form per n8n value (Super Admin only). @var array $rows N8nService::settingRows() @var int $queuedTasks */
$badge = ['saved' => ['ok', 'Saved here'], 'env' => ['warn', 'From .env'], 'none' => ['off border text-muted', 'Not set']];
?>
<div class="modal fade" id="n8nSettingsModal" tabindex="-1" aria-labelledby="n8nSettingsTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header">
      <div><h5 class="modal-title" id="n8nSettingsTitle">n8n settings</h5><div class="small text-muted">Each value is saved on its own and takes effect immediately.</div></div>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>
    <div class="modal-body p-0">
      <ul class="list-group list-group-flush">
        <?php foreach ($rows as $key => $r): [$cls, $label] = $badge[$r['source']]; ?>
        <li class="list-group-item py-3">
          <form method="post" action="<?= url('/integrations/n8n/connection') ?>" autocomplete="off"><?= csrf_field() ?>
            <input type="hidden" name="field" value="<?= e($key) ?>">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              <label class="mb-0" for="n8n_<?= e($key) ?>"><code class="fw-semibold"><?= e($r['env']) ?></code></label>
              <span class="int-pill pill-<?= $cls ?>"><span class="dot"></span><?= e($label) ?></span>
            </div>
            <div class="d-flex gap-2">
              <input type="<?= $r['secret'] ? 'password' : 'url' ?>" class="form-control font-monospace" id="n8n_<?= e($key) ?>" name="value" autocomplete="new-password"
                     maxlength="<?= $r['secret'] ? 2000 : 300 ?>" value="<?= $r['secret'] ? '' : e($r['value']) ?>" placeholder="<?= $r['secret'] ? ($r['set'] ? '•••••••• (type a new value to change it)' : 'Type or paste the value') : 'https://…' ?>">
              <button type="submit" class="btn btn-primary">Save</button>
            </div>
            <div class="small text-muted mt-1"><?= e($r['help']) ?></div>
            <?php if ($key === 'secret'): ?>
              <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="n8nGen" name="generate" value="1"><label class="form-check-label small" for="n8nGen">Generate a new secret for me (then press Save)</label></div>
            <?php endif; ?>
            <?php if ($key === 'ai_tasks_url' && $queuedTasks > 0): ?>
              <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="n8nQueue" name="confirm_queue" value="1"><label class="form-check-label small" for="n8nQueue"><?= (int)$queuedTasks ?> waiting AI task(s) will be sent to this webhook within a minute. I want that.</label></div>
            <?php endif; ?>
            <?php if ($r['source'] === 'saved'): ?><button type="submit" name="reset" value="1" class="btn btn-link btn-sm text-danger p-0 mt-1" formnovalidate>Remove saved value (use .env)</button><?php endif; ?>
          </form>
        </li>
        <?php endforeach; ?>
        <?php $noraSet = \App\Services\AiTaskCommandService::noraWebhookConfigured(); ?>
        <li class="list-group-item py-3 bg-light">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <code class="fw-semibold">N8N_NORA_TASKS_WEBHOOK_URL</code>
            <span class="int-pill pill-<?= $noraSet ? 'warn' : 'off border text-muted' ?>"><span class="dot"></span><?= $noraSet ? 'From .env' : 'Not set' ?></span>
            <span class="small text-muted"><i class="fa-solid fa-lock"></i> read-only here</span>
          </div>
          <div class="small text-muted">Nora AI's own task webhook. It is configured in the server <code>.env</code> file only and cannot be entered or changed on this page; none of the fields above may use it.</div>
        </li>
      </ul>
    </div>
  </div></div>
</div>
