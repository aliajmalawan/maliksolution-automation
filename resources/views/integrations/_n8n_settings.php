<?php
/** n8n settings, one row per value (Super Admin only). @var array $rows N8nService::settingRows() @var int $queuedTasks */
$badge = ['saved' => ['ok', 'Saved here'], 'env' => ['warn', 'From .env'], 'none' => ['off border text-muted', 'Not set']];
?>
<div class="card ep-card mb-3" id="n8n-settings">
  <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-sliders"></i></span><div><div class="ep-ch-t">n8n settings</div><div class="ep-ch-s">Edit each value here. It is saved in the database; without a saved value the server's .env is used.</div></div></div>
  <ul class="list-group list-group-flush">
    <?php foreach ($rows as $key => $r): [$cls, $label] = $badge[$r['source']]; ?>
    <li class="list-group-item py-3">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <code class="fw-semibold"><?= e($r['env']) ?></code>
        <span class="int-pill pill-<?= $cls ?>"><span class="dot"></span><?= e($label) ?></span>
      </div>
      <div class="small text-break mt-1"><?php if (!$r['set']): ?><span class="text-muted">—</span><?php elseif ($r['secret']): ?><span class="text-muted">•••••••• (hidden)</span><?php else: ?><?= e($r['value']) ?><?php endif; ?></div>
      <div class="small text-muted"><?= e($r['help']) ?></div>
      <details class="mt-2">
        <summary class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-pen"></i> Edit</summary>
        <form method="post" action="<?= url('/integrations/n8n/connection') ?>" class="mt-2" autocomplete="off"
              data-confirm="<?= e($r['env']) ?> will change and takes effect immediately on the live connection."><?= csrf_field() ?>
          <input type="hidden" name="field" value="<?= e($key) ?>">
          <input type="<?= $r['secret'] ? 'password' : 'url' ?>" class="form-control font-monospace" name="value" autocomplete="new-password" aria-label="<?= e($r['env']) ?>"
                 maxlength="<?= $r['secret'] ? 2000 : 300 ?>" value="<?= $r['secret'] ? '' : e($r['value']) ?>" placeholder="<?= $r['secret'] ? 'Type or paste the new value' : 'https://…' ?>">
          <?php if ($key === 'secret'): ?>
            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="n8nGen" name="generate" value="1"><label class="form-check-label small" for="n8nGen">Generate a new secret for me</label></div>
          <?php endif; ?>
          <?php if ($key === 'ai_tasks_url' && $queuedTasks > 0): ?>
            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="n8nQueue" name="confirm_queue" value="1"><label class="form-check-label small" for="n8nQueue"><?= (int)$queuedTasks ?> waiting AI task(s) will be sent to this webhook within a minute. I want that.</label></div>
          <?php endif; ?>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <button type="submit" class="btn btn-sm btn-primary">Save</button>
            <?php if ($r['source'] === 'saved'): ?><button type="submit" name="reset" value="1" class="btn btn-sm btn-outline-danger" formnovalidate>Remove saved value (use .env)</button><?php endif; ?>
          </div>
        </form>
      </details>
    </li>
    <?php endforeach; ?>
  </ul>
</div>
