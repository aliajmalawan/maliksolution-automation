<?php
/** @var array $st @var array $channels @var array $modes @var array $counts @var bool $configured @var array $hook */
view('layout/header', compact('title', 'active'));
$pill = !$configured ? 'off' : ($st['state'] === 'ok' ? 'ok' : ($st['state'] === 'bad' ? 'bad' : 'warn'));
$pillLabel = !$configured ? 'Not connected' : ($st['state'] === 'ok' ? 'Active' : ($st['state'] === 'bad' ? 'Needs attention' : 'Connected'));
$aiCount = count(array_filter($modes, fn($m) => $m === 'ai'));
$manage = can('channels.manage');
$rowIcon = ['ok' => ['ok', 'fa-circle-check'], 'warn' => ['warn', 'fa-circle-exclamation'], 'bad' => ['bad', 'fa-circle-xmark']];
$modeLabel = ['ai' => ['AI (n8n)', 'ok'], 'rules' => ['Rules (built-in)', 'warn'], 'off' => ['Off', 'off']];
?>
<div class="page-pad int-page ep-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/integrations') ?>"><i class="fa-solid fa-arrow-left"></i> Integrations</a><span>/</span><span aria-current="page">n8n</span></nav>

  <section class="ep-hero">
    <div class="ep-hero-main">
      <span class="int-logo tone-rose lg"><i class="fa-solid fa-diagram-project"></i></span>
      <div class="min-w-0">
        <div class="d-flex align-items-center flex-wrap gap-2">
          <h1>n8n</h1>
          <span class="int-pill pill-<?= $pill ?> on-dark"><span class="dot"></span><?= e($pillLabel) ?></span>
        </div>
        <p><?= e($st['headline']) ?>. Customer messages on numbers in AI mode go to your n8n workflow, and its replies are sent back through the inbox.</p>
        <div class="ep-hero-meta">
          <?php if ($hook['host'] !== ''): ?><span><i class="fa-solid fa-link"></i><?= e($hook['host']) ?></span><?php endif; ?>
          <span><i class="fa-solid fa-route"></i><?= $hook['url_ok'] ? ($hook['production'] ? 'Production URL' : 'Test URL') : 'URL not set' ?></span>
          <span><i class="fa-solid fa-key"></i>Header Auth <?= $hook['secret_ok'] ? 'set' : 'missing' ?></span>
        </div>
      </div>
    </div>
    <div class="ep-hero-actions">
      <?php if ($hook['host'] !== ''): ?><a class="btn btn-hero" href="https://<?= e($hook['host']) ?>" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-arrow-up-right-from-square"></i> Open n8n</a><?php endif; ?>
      <?php if (can('automation.manage')): ?><a class="btn btn-hero" href="<?= url('/automation') ?>"><i class="fa-solid fa-robot"></i> Automation settings</a><?php endif; ?>
      <?php if (can('logs.view')): ?><a class="btn btn-hero" href="<?= url('/logs/api?endpoint=api/n8n') ?>"><i class="fa-solid fa-list"></i> Logs</a><?php endif; ?>
    </div>
  </section>

  <div class="ep-kpis">
    <div class="ep-kpi"><span class="ic <?= $aiCount ? 'green' : 'gold' ?>"><i class="fa-solid fa-robot"></i></span><div><b><?= $aiCount ?></b><span>Numbers in AI mode</span></div></div>
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-hourglass-half"></i></span><div><b><?= (int)$counts['pending'] ?></b><span>Events waiting</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $counts['failed'] ? 'red' : 'green' ?>"><i class="fa-solid fa-<?= $counts['failed'] ? 'circle-exclamation' : 'shield-halved' ?>"></i></span><div><b><?= (int)$counts['failed'] ?></b><span>Failed events</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $configured ? 'green' : 'red' ?>"><i class="fa-solid fa-plug<?= $configured ? '-circle-check' : '-circle-xmark' ?>"></i></span><div><b class="sm"><?= $configured ? 'Configured' : 'Incomplete' ?></b><span>Server configuration</span></div></div>
  </div>

  <div class="row g-3 ep-grid">
    <div class="col-12 col-xl-8 order-2 order-xl-1">
      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-heart-pulse"></i></span><div><div class="ep-ch-t">Health check</div><div class="ep-ch-s">Built from what really happened. n8n is not contacted to build it.</div></div></div>
        <ul class="hc-list">
          <?php foreach ($st['rows'] as [$label, $state, $detail]): [$cls, $ic] = $rowIcon[$state] ?? $rowIcon['warn']; ?>
            <li class="hc-<?= $cls ?>"><i class="fa-solid <?= $ic ?>"></i><div class="min-w-0"><b><?= e($label) ?></b><span><?= e($detail) ?></span></div></li>
          <?php endforeach; if (!$st['rows']): ?>
            <li class="hc-warn"><i class="fa-solid fa-circle-exclamation"></i><div><b>No status yet</b><span>The status could not be read.</span></div></li>
          <?php endif; ?>
        </ul>
        <?php if ($st['issues']): ?>
          <div class="hc-fix">
            <div class="hc-fix-t"><i class="fa-solid fa-screwdriver-wrench"></i> What to fix</div>
            <ol><?php foreach ($st['issues'] as $i): ?><li><?= e($i) ?></li><?php endforeach; ?></ol>
          </div>
        <?php endif; ?>
      </div>

      <?php if ((auth_user()['role'] ?? '') === 'super_admin'): $src = $conn['sources']; ?>
        <form method="post" action="<?= url('/integrations/n8n/connection') ?>" class="card ep-card mt-3 mb-0" autocomplete="off"><?= csrf_field() ?>
          <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-sliders"></i></span><div><div class="ep-ch-t">Connection setup</div><div class="ep-ch-s">Saved in the database. Empty URL = the server's .env setting is used.</div></div></div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-7"><label class="form-label small fw-semibold" for="n8nBase">n8n URL</label>
                <input type="url" class="form-control" id="n8nBase" name="base_url" maxlength="300" value="<?= e($conn['base']) ?>" placeholder="https://your-name.app.n8n.cloud"></div>
              <div class="col-md-5"><label class="form-label small fw-semibold" for="n8nPath">Workflow path</label>
                <input type="text" class="form-control font-monospace" id="n8nPath" name="webhook_path" maxlength="100" value="<?= e($conn['path']) ?>" placeholder="<?= e($hook['expected_path']) ?>"></div>
              <div class="col-12"><label class="form-label small fw-semibold" for="n8nNewSecret">New secret (N8N_WEBHOOK_SECRET)</label>
                <input type="password" class="form-control font-monospace" id="n8nNewSecret" name="secret" maxlength="255" autocomplete="new-password" placeholder="Leave empty to keep the current secret">
                <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="n8nGen" name="generate" value="1"><label class="form-check-label small" for="n8nGen">Generate a new secret for me</label></div>
                <div class="form-text">After changing the secret, put the same value into the n8n Header Auth credential (header <code>X-Awan-Signature</code>).</div></div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
              <button type="submit" class="btn btn-primary">Save connection</button>
              <?php if ($src['url'] === 'saved' || $src['secret'] === 'saved'): ?><button type="submit" name="reset" value="1" class="btn btn-outline-secondary" formnovalidate>Use .env settings again</button><?php endif; ?>
              <span class="small text-muted ms-auto">In use — URL: <b><?= $src['url'] === 'saved' ? 'saved here' : '.env' ?></b> · secret: <b><?= $src['secret'] === 'saved' ? 'saved here' : '.env' ?></b></span>
            </div>
          </div>
        </form>
      <?php endif; ?>

      <div class="mt-3 ep-n8n">
        <?php view('integrations/_n8n_connection', ['channels' => $channels, 'back' => '/integrations/n8n']); ?>
      </div>
    </div>

    <div class="col-12 col-xl-4 order-1 order-xl-2">
     <div class="ep-side">
      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-robot"></i></span><div><div class="ep-ch-t">Who answers each number</div><div class="ep-ch-s">Pick AI (n8n) for numbers the AI should answer</div></div></div>
        <div class="card-body p-0">
          <?php if (!$channels): ?>
            <div class="p-3 small text-muted">No WhatsApp number is connected yet.</div>
          <?php elseif (!$modes): ?>
            <div class="p-3 small text-muted">AI mode needs database migration 012. Run <code>php database/migrate.php</code> on the server after a backup.</div>
          <?php else: foreach ($channels as $c): $m = $modes[$c['id']] ?? 'rules'; [$ml, $mc] = $modeLabel[$m] ?? [$m, 'off']; ?>
            <div class="mode-row">
              <div class="min-w-0">
                <div class="fw-semibold text-truncate"><span class="dot" style="background:<?= e($c['color']) ?>"></span> <?= e($c['name']) ?></div>
                <div class="small text-muted text-truncate"><?= e($c['display_phone'] ?: $c['phone_number_id']) ?><?= $c['status'] !== 'active' ? ' · inactive' : '' ?></div>
              </div>
              <?php if ($manage): ?>
                <form method="post" action="<?= url('/channels/automation') ?>" class="mode-form"><?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/n8n">
                  <select name="mode" class="form-select form-select-sm" aria-label="Automation mode for <?= e($c['name']) ?>" onchange="this.form.requestSubmit()">
                    <?php foreach (['ai' => 'AI (n8n)', 'rules' => 'Rules (built-in)', 'off' => 'Off'] + (\App\Services\RulesAssistantService::csrFallbackReady() || $m === 'rules_ai' ? ['rules_ai' => 'Rules → CSR Agent'] : []) as $k => $l): ?><option value="<?= $k ?>"<?= $m === $k ? ' selected' : '' ?><?= $k === 'rules_ai' ? ' title="Rules first, CSR fallback when no rule matches."' : '' ?>><?= $l ?></option><?php endforeach; ?>
                  </select>
                  <noscript><button class="btn btn-sm btn-outline-secondary">Set</button></noscript>
                </form>
              <?php else: ?>
                <span class="int-pill pill-<?= $mc ?>"><span class="dot"></span><?= e($ml) ?></span>
              <?php endif; ?>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
      <p class="ep-hint mt-3 mb-0"><i class="fa-solid fa-circle-info"></i> The webhook URL and Header Auth secret can be saved here by a Super Admin; otherwise <code>.env</code> is used. The secret is stored encrypted and is never in the page source.</p>
     </div>
    </div>
  </div>
</div>
<?php view('layout/footer'); ?>
