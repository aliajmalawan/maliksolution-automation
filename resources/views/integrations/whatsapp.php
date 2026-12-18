<?php
/** @var array $channels @var array $wabas @var array $modes @var string $webhookUrl @var bool $verifyTokenSet @var bool $isSuper @var bool $n8nOk @var array $fallback @var array $cmdNumbers @var array $appCfg (secret, verify, appId, appIdValue, graph) */
use App\Models\Channel;

view('layout/header', compact('title', 'active'));
$manage = can('channels.manage');
$creds = can('credentials.manage');
$apiBadge = ['connected' => ['ok', 'API connected'], 'error' => ['bad', 'API error'], 'unknown' => ['off', 'API not tested']];
$whBadge = ['subscribed' => ['ok', 'Webhook subscribed'], 'not_subscribed' => ['warn', 'Webhook not subscribed'], 'error' => ['bad', 'Webhook error'], 'unknown' => ['off', 'Webhook not checked']];
$active = array_values(array_filter($channels, fn($c) => $c['status'] === 'active'));
$apiOk = count(array_filter($active, fn($c) => $c['api_status'] === 'connected'));
$whOk = count(array_filter($active, fn($c) => $c['webhook_status'] === 'subscribed'));
$bad = count(array_filter($active, fn($c) => $c['api_status'] === 'error' || in_array($c['webhook_status'], ['error', 'not_subscribed'], true)));
$pill = !$active ? 'off' : ($bad ? 'warn' : 'ok');
$pillLabel = !$active ? 'Not connected' : ($bad ? $bad . ' number(s) need attention' : 'Connected');
$appOk = $appCfg['secret'] && $appCfg['verify'];
$modeOpts = [
    'rules' => ['fa-list-check', 'Built-in rules', 'Greetings, keywords and away messages from Automation Settings answer automatically.'],
    'ai'    => ['fa-wand-magic-sparkles', 'AI (n8n)', 'Messages are forwarded to your n8n AI workflow, which replies for you.'],
    'off'   => ['fa-power-off', 'Off', 'No automatic replies. Only agents answer.'],
];
if (\App\Services\RulesAssistantService::csrFallbackReady()) $modeOpts['rules_ai'] = ['fa-code-branch', 'Rules → CSR', 'Rules first, CSR fallback when no rule matches.'];
$copyBtn = fn(string $v, string $what) => '<button type="button" class="wa-icon-btn" data-copy="' . e($v) . '" data-what="' . e($what) . '" title="Copy ' . e($what) . '" aria-label="Copy ' . e($what) . '"><i class="fa-regular fa-copy"></i></button>';
?>
<div class="page-pad int-page ep-page wa-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/integrations') ?>"><i class="fa-solid fa-arrow-left"></i> Integrations</a><span>/</span><span aria-current="page">WhatsApp Cloud API</span></nav>

  <section class="ep-hero">
    <div class="ep-hero-main">
      <span class="int-logo tone-green lg"><i class="fa-brands fa-whatsapp"></i></span>
      <div class="min-w-0">
        <div class="d-flex align-items-center flex-wrap gap-2">
          <h1>WhatsApp Cloud API</h1>
          <span class="int-pill pill-<?= $pill ?> on-dark"><span class="dot"></span><?= e($pillLabel) ?></span>
        </div>
        <p>Meta's official API sends and receives messages for every business number connected to the inbox. One webhook URL serves all numbers.</p>
        <div class="ep-hero-meta">
          <span><i class="fa-solid fa-code-branch"></i>Graph API <?= e($appCfg['graph']) ?></span>
          <span><i class="fa-solid fa-signature"></i>App Secret <?= $appCfg['secret'] ? 'set' : 'missing' ?></span>
          <span><i class="fa-solid fa-key"></i>Verify token <?= $appCfg['verify'] ? 'set' : 'missing' ?></span>
        </div>
      </div>
    </div>
    <div class="ep-hero-actions">
      <?php if ($manage && $wabas): ?>
      <form method="post" action="<?= url('/channels/subscribe-all') ?>" class="m-0"><?= csrf_field() ?><input type="hidden" name="back" value="/integrations/whatsapp">
        <button class="btn btn-hero"><i class="fa-solid fa-tower-broadcast"></i> Subscribe all WABAs</button></form>
      <?php endif; ?>
      <?php if ($creds): ?><button type="button" class="btn btn-hero btn-hero-gold" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="new"><i class="fa-solid fa-plus"></i> Add number</button><?php endif; ?>
    </div>
  </section>

  <div class="ep-kpis">
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-mobile-screen"></i></span><div><b><?= count($active) ?></b><span>Active numbers</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $active && $apiOk === count($active) ? 'green' : 'gold' ?>"><i class="fa-solid fa-plug-circle-check"></i></span><div><b><?= $apiOk ?>/<?= count($active) ?></b><span>API connected</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $active && $whOk === count($active) ? 'green' : 'gold' ?>"><i class="fa-solid fa-satellite-dish"></i></span><div><b><?= $whOk ?>/<?= count($active) ?></b><span>Webhook subscribed</span></div></div>
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-building"></i></span><div><b><?= count($wabas) ?></b><span>Business accounts</span></div></div>
  </div>

  <!-- numbers: one wide card per number -->
  <div class="int-section-title"><span>Connected numbers</span><small><?= count($channels) ?></small></div>
  <?php if (!$channels): ?>
    <div class="int-empty mb-4"><i class="fa-solid fa-mobile-screen"></i><div><b>No number connected yet</b><span>Add your first WhatsApp Business number to start receiving chats.</span></div><?php if ($creds): ?><button type="button" class="btn btn-primary ms-auto" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="new"><i class="fa-solid fa-plus"></i> Add number</button><?php endif; ?></div>
  <?php endif; ?>
  <div class="wa-list">
    <?php foreach ($channels as $c):
        [$ac, $al] = $apiBadge[$c['api_status']] ?? $apiBadge['unknown'];
        [$wc, $wl] = $whBadge[$c['webhook_status']] ?? $whBadge['unknown'];
        $mode = $modes[$c['id']] ?? null;
        $health = $c['status'] !== 'active' ? 'off' : (($c['api_status'] === 'error' || $c['webhook_status'] === 'error') ? 'bad' : (($c['api_status'] === 'connected' && $c['webhook_status'] === 'subscribed') ? 'ok' : 'warn')); ?>
    <article class="wa-card state-<?= $health ?>" data-id="<?= (int)$c['id'] ?>">
      <header class="wa-card-head">
        <span class="wa-avatar" style="--c:<?= e($c['color'] ?: '#25D366') ?>"><i class="fa-brands fa-whatsapp"></i></span>
        <div class="min-w-0 flex-grow-1">
          <div class="wa-title">
            <span class="text-truncate"><?= e($c['name']) ?></span>
            <?php if ($c['is_default']): ?><span class="badge text-bg-warning"><i class="fa-solid fa-star"></i> Default</span><?php endif; ?>
            <?php if ($c['status'] !== 'active'): ?><span class="badge text-bg-secondary">Inactive</span><?php endif; ?>
          </div>
          <div class="wa-phone"><i class="fa-solid fa-phone"></i> <?= e($c['display_phone'] ?: '—') ?><?php if ($c['verified_name']): ?><span class="wa-verified"><i class="fa-solid fa-circle-check"></i> <?= e($c['verified_name']) ?></span><?php endif; ?></div>
        </div>
        <?php if ($manage): ?>
        <div class="wa-head-actions">
          <button type="button" class="btn btn-sm btn-primary js-test"><i class="fa-solid fa-plug-circle-check"></i> Test connection</button>
          <?php if ($c['waba_id']): ?>
          <form method="post" action="<?= url('/channels/subscribe') ?>" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
            <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form>
          <?php endif; ?>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="edit" data-channel='<?= e(json_encode($c)) ?>'><i class="fa-solid fa-pen"></i> Edit</button>
          <?php if ((!$c['is_default'] && $c['status'] === 'active') || $creds): ?>
          <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary wa-more" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions for <?= e($c['name']) ?>"><i class="fa-solid fa-ellipsis-vertical"></i></button>
            <div class="dropdown-menu dropdown-menu-end wa-menu">
              <?php if (!$c['is_default'] && $c['status'] === 'active'): ?>
              <form method="post" action="<?= url('/channels/default') ?>" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
                <button class="dropdown-item"><i class="fa-regular fa-star"></i> Make default</button></form>
              <?php endif; if ($creds): ?>
              <form method="post" action="<?= url('/channels/delete') ?>" class="m-0" data-confirm="The number is disconnected from the inbox. Numbers that already have chats must be set to Inactive (Edit → Status) instead." data-confirm-title="Remove <?= e($c['name']) ?>?" data-confirm-ok="Remove"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
                <button class="dropdown-item text-danger"><i class="fa-regular fa-trash-can"></i> Remove number</button></form>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </header>

      <div class="wa-pills">
        <span class="int-pill pill-<?= $ac ?>"><span class="dot"></span><?= $al ?></span>
        <span class="int-pill pill-<?= $wc ?>"><span class="dot"></span><?= $wl ?></span>
        <?php if ($mode): ?><span class="int-pill pill-<?= $mode === 'ai' ? 'ok' : 'off' ?>"><i class="fa-solid fa-robot"></i><?= $mode === 'ai' ? 'AI (n8n)' : ($mode === 'rules' ? 'Rules' : 'Automation off') ?></span><?php endif; ?>
        <?php if ($c['quality_rating']): ?><span class="int-pill pill-<?= strtoupper((string)$c['quality_rating']) === 'GREEN' ? 'ok' : (strtoupper((string)$c['quality_rating']) === 'RED' ? 'bad' : 'warn') ?>"><i class="fa-solid fa-gauge-high"></i>Quality <?= e($c['quality_rating']) ?></span><?php endif; ?>
      </div>

      <div class="wa-fields">
        <div class="wa-field">
          <label>Phone Number ID</label>
          <div class="wa-val"><code><?= e($c['phone_number_id']) ?></code><?= $copyBtn((string)$c['phone_number_id'], 'Phone Number ID') ?></div>
        </div>
        <div class="wa-field">
          <label>WABA ID</label>
          <div class="wa-val"><?php if ($c['waba_id']): ?><code><?= e($c['waba_id']) ?></code><?= $copyBtn((string)$c['waba_id'], 'WABA ID') ?><?php else: ?><span class="text-muted">—</span><?php endif; ?></div>
        </div>
        <div class="wa-field wa-field-token">
          <label>Access token <i class="fa-solid fa-lock" title="Stored encrypted"></i></label>
          <div class="wa-val">
            <code class="wa-token" data-mask="<?= e(Channel::maskToken($c['token_hint'])) ?>"><?= e(Channel::maskToken($c['token_hint'])) ?></code>
            <?php if ($isSuper && $c['token_hint']): ?>
              <button type="button" class="wa-icon-btn js-tok-show" title="Show token" aria-label="Show access token"><i class="fa-regular fa-eye"></i></button>
              <button type="button" class="wa-icon-btn js-tok-copy" title="Copy token" aria-label="Copy access token"><i class="fa-regular fa-copy"></i></button>
            <?php endif; ?>
          </div>
        </div>
        <div class="wa-field">
          <label>Last message received</label>
          <div class="wa-val"><?= $c['last_webhook_at'] ? e(fmt_datetime($c['last_webhook_at'])) : '<span class="text-muted">None yet</span>' ?></div>
        </div>
      </div>
      <?php if ($mode !== null): ?>
      <div class="wa-auto">
        <div class="wa-auto-label"><i class="fa-solid fa-robot"></i><div><b>Auto-reply</b><small>Who answers new customer messages on this number</small></div></div>
        <?php if ($manage): ?>
        <form method="post" action="<?= url('/channels/automation') ?>" class="wa-seg m-0" role="radiogroup" aria-label="Auto-reply for <?= e($c['name']) ?>"><?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
          <?php foreach ($modeOpts as $k => [$ic, $lbl, $tip]): ?>
          <label class="wa-seg-opt seg-<?= $k ?>" title="<?= e($tip) ?>"><input type="radio" name="mode" value="<?= $k ?>"<?= $mode === $k ? ' checked' : '' ?>><span><i class="fa-solid <?= $ic ?>"></i> <?= $lbl ?></span></label>
          <?php endforeach; ?>
        </form>
        <?php else: ?>
        <span class="int-pill pill-<?= $mode === 'off' ? 'off' : 'ok' ?>"><i class="fa-solid <?= $modeOpts[$mode][0] ?? 'fa-robot' ?>"></i><?= $modeOpts[$mode][1] ?? e($mode) ?></span>
        <?php endif; ?>
        <div class="wa-auto-note"><?= e($modeOpts[$mode][2] ?? '') ?><?php if ($mode === 'ai' && !$n8nOk): ?> <span class="text-danger"><i class="fa-solid fa-triangle-exclamation"></i> n8n is not configured on the server, so nothing is forwarded yet. <a href="<?= url('/integrations/n8n') ?>">Open n8n</a></span><?php elseif ($mode === 'ai'): ?> <a href="<?= url('/integrations/n8n') ?>">n8n settings</a><?php elseif ($mode === 'rules' && can('automation.manage')): ?> <a href="<?= url('/automation') ?>">Edit rules</a><?php endif; ?></div>
      </div>
      <?php endif; ?>
      <?php if ($c['api_error'] || $c['webhook_error']): ?><div class="wa-err"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($c['api_error'] ?: $c['webhook_error']) ?></div><?php endif; ?>
    </article>
    <?php endforeach; ?>
    <?php if ($creds && $channels): ?>
    <button type="button" class="wa-add" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="new">
      <span class="wa-add-ic"><i class="fa-solid fa-plus"></i></span>
      <span><b>Add another number</b><small>Connect one more WhatsApp Business number. Every number shares the same webhook.</small></span>
    </button>
    <?php endif; ?>
  </div>
  <?php if ($isSuper && $channels): ?>
    <p class="wa-note"><i class="fa-solid fa-shield-halved"></i> Tokens are fetched only when you press Show or Copy, hide again after 60 seconds, and every reveal is written to the Audit Log.</p>
  <?php endif; ?>

  <!-- 24-hour rule + phone commands -->
  <?php if ($creds && $channels): ?>
  <div class="int-section-title mt-4"><span>24-hour rule &amp; phone commands</span></div>
  <div class="row g-3">
    <div class="col-12 col-xl-7">
      <form method="post" action="<?= url('/integrations/whatsapp/fallback') ?>" class="card ep-card h-100 m-0"><?= csrf_field() ?>
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-clock-rotate-left"></i></span><div><div class="ep-ch-t">After 24 hours</div><div class="ep-ch-s">Template used when the customer has not written for 24 hours</div></div>
          <?php $fbOn = count(array_filter($channels, fn($c) => isset($fallback[$c['id']]))); ?><span class="badge text-bg-<?= $fbOn ? 'success' : 'warning' ?>"><?= $fbOn ? 'On' : 'Not set' ?></span></div>
        <div class="card-body">
          <div class="wa-rule"><i class="fa-solid fa-circle-info"></i><div>WhatsApp only allows an <b>approved template</b> once 24 hours have passed since the customer's last message. Pick one here and every message from <b>n8n AI</b>, the <b>Inbox</b> and <b>phone commands</b> is sent inside it automatically: your text goes into the template's <b>last variable</b>, the customer's name into any variable before it.</div></div>
          <?php foreach ($channels as $c): $cands = \App\Services\OutboundService::candidates((int)$c['id']); $cur = $fallback[$c['id']] ?? 0; ?>
          <div class="wa-fb">
            <div class="wa-fb-name"><span class="wa-dot" style="--c:<?= e($c['color'] ?: '#25D366') ?>"></span><div class="min-w-0"><b class="text-truncate d-block"><?= e($c['name']) ?></b><small><?= e($c['display_phone'] ?: '') ?></small></div></div>
            <?php if ($cands): ?>
            <select name="tpl[<?= (int)$c['id'] ?>]" class="form-select js-fb" aria-label="After-24-hours template for <?= e($c['name']) ?>">
              <option value="0">None (block messages after 24 hours)</option>
              <?php foreach ($cands as $t): ?><option value="<?= (int)$t['id'] ?>" data-body="<?= e($t['body']) ?>" data-n="<?= (int)$t['param_count'] ?>"<?= $cur === (int)$t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?> · <?= e($t['language']) ?> · <?= (int)$t['param_count'] ?> var</option><?php endforeach; ?>
            </select>
            <div class="wa-fb-preview js-fb-preview"></div>
            <?php else: ?>
            <div class="wa-fb-empty"><i class="fa-solid fa-triangle-exclamation"></i> No approved template with a variable for this number yet. <a href="<?= url('/templates') ?>">Create one</a>, e.g. <code>Assalam o Alaikum {{1}}, {{2}}</code>, then press Sync.</div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="ep-foot d-flex justify-content-end"><button class="btn btn-primary"><i class="fa-solid fa-check"></i> Save templates</button></div>
      </form>
    </div>
    <div class="col-12 col-xl-5">
      <form method="post" action="<?= url('/integrations/whatsapp/commands') ?>" class="card ep-card h-100 m-0"><?= csrf_field() ?>
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-terminal"></i></span><div><div class="ep-ch-t">Commands from your phone</div><div class="ep-ch-s">Send messages to customers from your own WhatsApp</div></div>
          <span class="badge text-bg-<?= $cmdNumbers ? 'success' : 'secondary' ?>"><?= $cmdNumbers ? 'On' : 'Off' ?></span></div>
        <div class="card-body">
          <label class="form-label fw-semibold small" for="cmdNums">Your WhatsApp number(s)</label>
          <input id="cmdNums" name="numbers" class="form-control font-monospace" value="<?= e(implode(', ', $cmdNumbers)) ?>" placeholder="923001234567, 923331234567" autocomplete="off">
          <div class="form-text mb-3">Only these numbers can give commands. International format, comma separated. Leave empty to switch commands off.</div>
          <div class="wa-cmd">
            <div class="wa-cmd-t">From that phone, send this to your business number<?= count($channels) === 1 ? ' <b>' . e($channels[0]['display_phone'] ?? '') . '</b>' : '' ?>:</div>
            <div class="wa-cmd-line"><code>#send 923001234567 Your message</code><?= $copyBtn('#send 923001234567 ', 'command') ?></div>
            <div class="wa-cmd-line"><code>#help</code></div>
            <ul class="wa-cmd-list">
              <li><i class="fa-solid fa-check"></i>The customer receives it from that business number and it shows in the Inbox.</li>
              <li><i class="fa-solid fa-check"></i>After 24 hours it goes inside your "After 24 hours" template.</li>
              <li><i class="fa-solid fa-check"></i>You get a ✓ or ✗ reply on WhatsApp. Commands never reach the AI.</li>
            </ul>
          </div>
        </div>
        <div class="ep-foot d-flex justify-content-end"><button class="btn btn-primary"><i class="fa-solid fa-check"></i> Save numbers</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <!-- setup -->
  <div class="int-section-title mt-4"><span>Webhook &amp; credentials</span></div>
  <div class="row g-3">
    <div class="col-12 col-xl-7">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-satellite-dish"></i></span><div><div class="ep-ch-t">Webhook &amp; app credentials</div><div class="ep-ch-s">Values to paste in Meta for Developers</div></div>
          <span class="badge text-bg-<?= $appOk ? 'success' : 'danger' ?>"><?= $appOk ? 'Ready' : 'Incomplete' ?></span></div>
        <div class="wa-creds">
          <?php
          $secretRow = function (string $icon, string $label, string $hint, bool $set, string $endpoint, string $what, string $missing) use ($isSuper) { ?>
          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid <?= $icon ?>"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b><?= e($label) ?></b><span class="int-pill pill-<?= $set ? 'ok' : 'bad' ?>"><span class="dot"></span><?= $set ? 'Set' : 'Missing' ?></span></div>
              <?php if (!$set): ?>
                <div class="wa-val wa-val-box text-danger"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= $missing ?></span></div>
              <?php elseif ($isSuper): ?>
                <div class="wa-val wa-val-box js-secret" data-endpoint="<?= e($endpoint) ?>" data-what="<?= e($what) ?>"><code class="wa-token" data-mask="••••••••••••••••••••">••••••••••••••••••••</code>
                  <button type="button" class="wa-icon-btn js-tok-show" title="Show <?= e($what) ?>" aria-label="Show <?= e($what) ?>"><i class="fa-regular fa-eye"></i></button>
                  <button type="button" class="wa-icon-btn js-tok-copy" title="Copy <?= e($what) ?>" aria-label="Copy <?= e($what) ?>"><i class="fa-regular fa-copy"></i></button></div>
              <?php else: ?>
                <div class="wa-val wa-val-box"><i class="fa-solid fa-lock text-muted"></i> <span>Configured. Only a Super Admin can view or copy it.</span></div>
              <?php endif; ?>
              <div class="wa-cred-hint"><?= $hint ?></div>
            </div>
          </div>
          <?php }; ?>

          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid fa-link"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b>Callback URL</b><span class="int-pill pill-ok"><span class="dot"></span>Public</span></div>
              <div class="wa-val wa-val-box"><code class="wa-url"><?= e($webhookUrl) ?></code><?= $copyBtn($webhookUrl, 'Callback URL') ?></div>
              <div class="wa-cred-hint">Meta → WhatsApp → Configuration → <b>Callback URL</b>. One URL serves every number.</div>
            </div>
          </div>
          <?php
          $secretRow('fa-key', 'Verify token', 'Paste in Meta\'s <b>Verify token</b> field next to the Callback URL. Do not add it to the URL.', $verifyTokenSet, '/channels/verify-token', 'verify token', 'Not configured. Add <code>WEBHOOK_VERIFY_TOKEN</code> to <code>.env</code>.');
          $secretRow('fa-signature', 'App Secret', 'Meta → App settings → Basic → <b>App secret</b>. Used to check that every webhook really comes from Meta.', (bool)$appCfg['secret'], '/channels/app-secret', 'App Secret', 'Not configured. Webhooks are rejected until <code>META_APP_SECRET</code> is set in <code>.env</code>.');
          ?>
          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid fa-id-badge"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b>App ID</b><span class="int-pill pill-<?= $appCfg['appId'] ? 'ok' : 'warn' ?>"><span class="dot"></span><?= $appCfg['appId'] ? 'Set' : 'Optional' ?></span></div>
              <?php if ($creds): ?>
              <form method="post" action="<?= url('/integrations/whatsapp/app-id') ?>" class="wa-appid m-0" id="waAppId"><?= csrf_field() ?>
                <div class="wa-val wa-val-box wa-appid-view<?= $appCfg['appId'] ? '' : ' d-none' ?>"><code><?= e($appCfg['appIdValue']) ?></code><?= $appCfg['appId'] ? $copyBtn($appCfg['appIdValue'], 'App ID') : '' ?>
                  <button type="button" class="wa-icon-btn js-appid-edit" title="Change App ID" aria-label="Change App ID"><i class="fa-solid fa-pen"></i></button></div>
                <div class="wa-appid-edit<?= $appCfg['appId'] ? ' d-none' : '' ?>">
                  <input name="app_id" class="form-control font-monospace" inputmode="numeric" pattern="\d{5,20}" maxlength="20" placeholder="e.g. 1234567890123456" value="<?= e($appCfg['appIdValue']) ?>" aria-label="Meta App ID">
                  <button class="btn btn-primary"><i class="fa-solid fa-check"></i> Save</button>
                  <?php if ($appCfg['appId']): ?><button type="button" class="btn btn-light js-appid-cancel">Cancel</button><?php endif; ?>
                </div>
              </form>
              <?php else: ?>
              <div class="wa-val wa-val-box"><?php if ($appCfg['appId']): ?><code><?= e($appCfg['appIdValue']) ?></code><?= $copyBtn($appCfg['appIdValue'], 'App ID') ?><?php else: ?><span class="text-muted">Not set.</span><?php endif; ?></div>
              <?php endif; ?>
              <div class="wa-cred-hint">Meta → App settings → Basic → <b>App ID</b>. Lets the webhook check confirm that <i>this</i> app is subscribed.<?= !empty($appCfg['appIdFromEnv']) ? ' Currently read from <code>.env</code>; saving here overrides it.' : '' ?></div>
            </div>
          </div>
          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid fa-code-branch"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b>Graph API version</b></div>
              <div class="wa-val wa-val-box"><code><?= e($appCfg['graph']) ?></code></div>
            </div>
          </div>
        </div>
        <?php if ($isSuper): ?><div class="wa-cred-foot"><i class="fa-solid fa-shield-halved"></i><span> Secrets are fetched only when you press Show or Copy, hide again after 60 seconds, and every reveal is written to the Audit Log.</span></div><?php endif; ?>
      </div>
    </div>

    <div class="col-12 col-xl-5">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-list-check"></i></span><div><div class="ep-ch-t">Connect in Meta</div><div class="ep-ch-s">One-time setup, about 3 minutes</div></div></div>
        <ol class="wa-steps">
          <li><b>Open your Meta app</b><span>Meta for Developers → your app → WhatsApp → <b>Configuration</b>.</span></li>
          <li><b>Add the webhook</b><span>Paste the <b>Callback URL</b> and the <b>Verify token</b>, then press <b>Verify and save</b>.</span></li>
          <li><b>Subscribe to messages</b><span>Under <b>Webhook fields</b>, turn on <code>messages</code>.</span></li>
          <li><b>Subscribe the accounts</b><span>Press <b>Subscribe all WABAs</b> at the top of this page, then <b>Test connection</b> on each number.</span></li>
        </ol>
        <div class="ep-foot d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-primary" target="_blank" rel="noopener" href="https://developers.facebook.com/apps/<?= $appCfg['appId'] ? e(rawurlencode($appCfg['appIdValue'])) . '/' : '' ?>"><i class="fa-solid fa-arrow-up-right-from-square"></i> Open Meta for Developers</a>
          <a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/api?endpoint=webhooks/whatsapp') ?>"><i class="fa-solid fa-list"></i> Webhook logs</a>
        </div>
      </div>
    </div>

    <?php if ($wabas): ?>
    <div class="col-12">
      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-building"></i></span><div><div class="ep-ch-t">WhatsApp Business Accounts</div><div class="ep-ch-s">The webhook subscription belongs to the account, not the number</div></div></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
          <thead><tr><th>WABA ID</th><th>Numbers</th><th>Webhook</th><th class="text-end"></th></tr></thead><tbody>
          <?php foreach ($wabas as $w): [$bc, $bl] = $whBadge[$w['webhook_status']] ?? $whBadge['unknown']; ?>
            <tr>
              <td class="text-nowrap"><code><?= e($w['waba_id']) ?></code> <?= $copyBtn((string)$w['waba_id'], 'WABA ID') ?></td>
              <td class="small"><?= e(implode(', ', $w['channels'])) ?></td>
              <td><span class="int-pill pill-<?= $bc ?>"><span class="dot"></span><?= str_replace('Webhook ', '', $bl) ?></span>
                <?php if ($w['webhook_error']): ?><div class="small text-danger mt-1"><?= e($w['webhook_error']) ?></div><?php endif; ?></td>
              <td class="text-end"><?php if ($manage): ?>
                <form method="post" action="<?= url('/channels/subscribe') ?>" class="d-inline m-0"><?= csrf_field() ?><input type="hidden" name="waba_id" value="<?= e($w['waba_id']) ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
                  <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php if ($manage): ?>
<div class="modal fade wa-modal" id="chModal" tabindex="-1" aria-labelledby="chTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><form class="modal-content" method="post" id="chForm" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="id"><input type="hidden" name="back" value="/integrations/whatsapp">
  <div class="modal-header">
    <span class="int-logo tone-green"><i class="fa-brands fa-whatsapp"></i></span>
    <div class="min-w-0"><h5 class="modal-title" id="chTitle">Add number</h5><div class="wa-modal-sub" id="chSub">Connect a WhatsApp Business number from Meta</div></div>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
  </div>
  <div class="modal-body">
    <div class="wa-form-sec"><span>1</span><div><b>Details</b><small>How the number appears in the inbox</small></div></div>
    <div class="row g-3 mb-4">
      <div class="col-md-6"><label class="form-label" for="chName">Number name</label><input id="chName" name="name" class="form-control" required maxlength="100" placeholder="e.g. Sales, Admissions"></div>
      <div class="col-md-6"><label class="form-label" for="chBiz">Business name</label><input id="chBiz" name="business_name" class="form-control" maxlength="150" placeholder="Display business name"></div>
      <div class="col-12"><label class="form-label" for="chDesc">Description <span class="text-muted fw-normal">(optional)</span></label><input id="chDesc" name="description" class="form-control" maxlength="500" placeholder="What is this number used for?"></div>
      <div class="col-6 col-md-3"><label class="form-label" for="chColor">Colour</label><input id="chColor" name="color" type="color" class="form-control form-control-color w-100" value="#25D366"></div>
      <div class="col-6 col-md-5 d-none" id="statusWrap"><label class="form-label" for="chStatus">Status</label>
        <select id="chStatus" name="status" class="form-select"><option value="active">Active</option><option value="inactive">Inactive (stops sending, keeps history)</option></select></div>
    </div>
    <?php if ($creds): ?>
    <div class="wa-form-sec"><span>2</span><div><b>Meta credentials</b><small>Meta Business Manager → WhatsApp → API Setup</small></div></div>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="chPid">Phone Number ID</label><input id="chPid" name="phone_number_id" class="form-control font-monospace" required inputmode="numeric" placeholder="15 to 17 digits"></div>
      <div class="col-md-6"><label class="form-label" for="chWaba">WhatsApp Business Account ID (WABA)</label><input id="chWaba" name="waba_id" class="form-control font-monospace" inputmode="numeric">
        <div class="form-text">Needed for templates and the webhook subscription.</div></div>
      <div class="col-md-6"><label class="form-label" for="chMbid">Meta Business ID <span class="text-muted fw-normal">(optional)</span></label><input id="chMbid" name="meta_business_id" class="form-control font-monospace" inputmode="numeric"></div>
      <div class="col-md-6"><label class="form-label" for="chTok">Access token</label>
        <div class="input-group"><input id="chTok" name="access_token" type="password" class="form-control font-monospace" autocomplete="new-password">
          <button type="button" class="btn btn-outline-secondary" id="chTokEye" aria-label="Show typed token"><i class="fa-regular fa-eye"></i></button></div>
        <div class="form-text" id="tokHelp">Permanent system-user token. Stored encrypted.</div></div>
      <div class="col-12"><div class="wa-validate"><button type="button" class="btn btn-sm btn-outline-primary" id="btnValidate"><i class="fa-solid fa-shield-halved"></i> Validate with Meta</button>
        <span class="small" id="valResult">Checks the typed values without saving.</span></div></div>
    </div>
    <?php else: ?>
    <div class="alert alert-light border small mb-0"><i class="fa-solid fa-lock me-1"></i> Meta credentials can only be changed by users with the credentials permission.</div>
    <?php endif; ?>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
    <button class="btn btn-success" id="chSave"><i class="fa-solid fa-check"></i> <span>Save &amp; verify</span></button>
  </div>
</form></div></div>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  if (!window.App) return;
  const ok = (b) => { const h = b.innerHTML; b.innerHTML = '<i class="fa-solid fa-check"></i>'; b.classList.add('done'); setTimeout(() => { b.innerHTML = h; b.classList.remove('done'); }, 1400); };
  const copy = async (b, text, what) => { try { await navigator.clipboard.writeText(text); ok(b); App.toast(what + ' copied', 'success', 1600); } catch (_) { App.toast('Copy failed', 'danger'); } };

  // plain values
  document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', () => copy(b, b.dataset.copy, b.dataset.what)));

  // secrets: fetched on demand, shown for 60 s, never kept in a variable after that
  function secret(box, fetchIt, what) {
    const code = box.querySelector('.wa-token'), show = box.querySelector('.js-tok-show'), cp = box.querySelector('.js-tok-copy');
    if (!code || !show) return;
    let timer = null;
    const hide = () => { code.textContent = code.dataset.mask; code.classList.remove('is-shown'); show.innerHTML = '<i class="fa-regular fa-eye"></i>'; show.title = 'Show ' + what; clearTimeout(timer); };
    show.addEventListener('click', async () => {
      if (code.classList.contains('is-shown')) { hide(); return; }
      show.disabled = true;
      try { code.textContent = await fetchIt(); code.classList.add('is-shown'); show.innerHTML = '<i class="fa-regular fa-eye-slash"></i>'; show.title = 'Hide ' + what; timer = setTimeout(hide, 60000); }
      catch (e) { App.toast(e.message, 'danger'); } finally { show.disabled = false; }
    });
    cp && cp.addEventListener('click', async () => {
      try { await copy(cp, code.classList.contains('is-shown') ? code.textContent : await fetchIt(), what); } catch (e) { App.toast(e.message, 'danger'); }
    });
    window.addEventListener('pagehide', hide);
  }
  document.querySelectorAll('.wa-card').forEach(card => {
    const box = card.querySelector('.wa-field-token .wa-val');
    if (box) secret(box, async () => (await App.api('/channels/access-token', { method: 'POST', json: { id: card.dataset.id } })).token, 'access token');
  });
  document.querySelectorAll('.js-secret').forEach(box => secret(box, async () => (await App.api(box.dataset.endpoint, { method: 'POST' })).token, box.dataset.what));

  // add / edit number (same form and endpoints as the Channels page; "back" keeps you here)
  const chModal = document.getElementById('chModal'), chForm = document.getElementById('chForm');
  if (chModal) {
    chModal.addEventListener('show.bs.modal', ev => {
      const b = ev.relatedTarget, edit = !!b && b.dataset.mode === 'edit';
      chForm.reset();
      chForm.action = '<?= url('/channels') ?>' + (edit ? '/update' : '');
      document.getElementById('chTitle').textContent = edit ? 'Edit number' : 'Add number';
      document.getElementById('chSub').textContent = edit ? 'Change details, status or credentials' : 'Connect a WhatsApp Business number from Meta';
      document.querySelector('#chSave span').textContent = edit ? 'Save changes' : 'Save & verify';
      document.getElementById('statusWrap').classList.toggle('d-none', !edit);
      const vr = document.getElementById('valResult'); if (vr) { vr.className = 'small'; vr.textContent = 'Checks the typed values without saving.'; }
      if (chForm.access_token) {
        chForm.access_token.required = !edit; chForm.access_token.type = 'password';
        document.getElementById('tokHelp').textContent = edit ? 'The stored token stays hidden. Leave blank to keep it, or paste a new one to replace it.' : 'Permanent system-user token. Stored encrypted.';
      }
      if (edit) { const c = JSON.parse(b.dataset.channel); for (const k of ['id','name','business_name','description','phone_number_id','waba_id','meta_business_id','color','status']) if (chForm[k]) chForm[k].value = c[k] ?? ''; }
      else chForm.id.value = '';
    });
    chModal.addEventListener('shown.bs.modal', () => chForm.name.focus());
    chForm.addEventListener('submit', () => { const s = document.getElementById('chSave'); s.disabled = true; s.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving and checking with Meta'; });
    document.getElementById('chTokEye')?.addEventListener('click', e => { const t = chForm.access_token; t.type = t.type === 'password' ? 'text' : 'password'; e.currentTarget.innerHTML = t.type === 'password' ? '<i class="fa-regular fa-eye"></i>' : '<i class="fa-regular fa-eye-slash"></i>'; });
    document.getElementById('btnValidate')?.addEventListener('click', async () => {
      const out = document.getElementById('valResult');
      out.className = 'small text-muted'; out.textContent = 'Checking with Meta…';
      try {
        const r = await App.api('/channels/validate', { method: 'POST', json: Object.fromEntries(['id','phone_number_id','waba_id','access_token'].map(k => [k, chForm[k].value])) });
        out.className = 'small text-success'; out.textContent = '✓ ' + r.message + (r.warning ? ' (' + r.warning + ')' : '');
      } catch (e) { out.className = 'small text-danger'; out.textContent = '✗ ' + e.message; }
    });
  }

  // auto-reply: saves as soon as an option is picked
  document.querySelectorAll('.wa-seg').forEach(f => f.addEventListener('change', () => { f.classList.add('is-saving'); f.querySelectorAll('input').forEach(i => i.closest('label').classList.add('disabled')); f.submit(); }));

  // after-24h template preview: shows where the message and the name go
  document.querySelectorAll('.js-fb').forEach(sel => {
    const box = sel.parentElement.querySelector('.js-fb-preview');
    const draw = () => {
      const o = sel.selectedOptions[0], b = o && o.dataset.body, n = o ? +o.dataset.n : 0;
      box.textContent = b ? b.replace(/\{\{(\d+)\}\}/g, (m, k) => +k === n ? '‹your message›' : '‹customer name›') : '';
      box.classList.toggle('d-none', !b);
    };
    sel.addEventListener('change', draw); draw();
  });

  // App ID: inline edit
  const aid = document.getElementById('waAppId');
  if (aid) {
    const view = aid.querySelector('.wa-appid-view'), ed = aid.querySelector('.wa-appid-edit'), inp = aid.querySelector('input[name=app_id]');
    aid.querySelector('.js-appid-edit')?.addEventListener('click', () => { view.classList.add('d-none'); ed.classList.remove('d-none'); inp.focus(); inp.select(); });
    aid.querySelector('.js-appid-cancel')?.addEventListener('click', () => { ed.classList.add('d-none'); view.classList.remove('d-none'); inp.value = inp.defaultValue; });
  }

  // test connection
  document.querySelectorAll('.js-test').forEach(btn => btn.addEventListener('click', async () => {
    const id = btn.closest('[data-id]').dataset.id;
    btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Testing';
    try {
      const r = await App.api('/channels/test', { method: 'POST', json: { id } });
      App.toast(r.api, 'success', 8000);
      if (r.webhook) App.toast(r.webhook, /NOT|Could not|No WABA/.test(r.webhook) ? 'warning' : 'success', 8000);
      if (r.warning) App.toast(r.warning, 'warning', 8000);
    } catch (e) { App.toast('Connection failed: ' + e.message, 'danger', 9000); }
    setTimeout(() => location.reload(), 1200);
  }));
});
</script>
<?php view('layout/footer'); ?>
