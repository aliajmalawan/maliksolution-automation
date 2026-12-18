<?php
use App\Models\Channel;

view('layout/header', compact('title', 'active'));
$creds = can('credentials.manage');
$manage = can('channels.manage');
$apiBadge = ['connected' => ['success', 'Connected'], 'error' => ['danger', 'Error'], 'unknown' => ['secondary', 'Not tested']];
$whBadge = ['subscribed' => ['success', 'Subscribed'], 'not_subscribed' => ['warning', 'Not subscribed'], 'error' => ['danger', 'Error'], 'unknown' => ['secondary', 'Not checked']];
$ago = fn(?string $t) => $t ? fmt_datetime(($t)) : null;
?>
<div class="page-pad">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h1 class="h4 mb-0">WhatsApp Channels</h1>
      <div class="text-muted small">Each channel is one WhatsApp number with its own Phone Number ID. Several channels can share a WABA, and you can connect several WABAs.</div></div>
    <div class="d-flex gap-2">
      <?php if ($manage && $wabas): ?>
      <form method="post" action="<?= url('/channels/subscribe-all') ?>" class="m-0"><?= csrf_field() ?>
        <button class="btn btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe all WABAs</button></form>
      <?php endif; ?>
      <?php if ($creds): ?>
      <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="new"><i class="fa-solid fa-plus"></i> Add channel</button>
      <?php endif; ?>
    </div>
  </div>

  <div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="card h-100"><div class="card-body small">
      <strong>App-level webhook (set once in Meta → WhatsApp → Configuration)</strong>
      <div class="mt-2 mb-1 text-muted">Callback URL <span class="text-muted">(public HTTPS)</span></div>
      <div class="input-group input-group-sm mb-3">
        <input type="text" class="form-control font-monospace" id="whCbUrl" value="<?= e($webhookUrl) ?>" readonly aria-label="Callback URL" onclick="this.select()">
        <button type="button" class="btn btn-outline-secondary" id="whCbCopy" title="Copy callback URL"><i class="fa-regular fa-copy"></i> Copy</button>
      </div>
      <div class="mb-1 text-muted">Verify Token <span class="text-muted">(server setting <code>WEBHOOK_VERIFY_TOKEN</code>)</span></div>
      <?php if (!$verifyTokenSet): ?>
        <div class="input-group input-group-sm mb-2"><input type="text" class="form-control text-danger fw-semibold" value="Verify Token Not Configured" readonly aria-label="Verify token status"></div>
        <div class="text-muted">Add <code>WEBHOOK_VERIFY_TOKEN</code> to the server environment, then enter the same value in Meta.</div>
      <?php elseif ($isSuper): ?>
        <div class="input-group input-group-sm mb-2" id="whVt" data-url="<?= url('/channels/verify-token') ?>">
          <input type="password" class="form-control font-monospace" id="whVtInput" value="" placeholder="••••••••••••••••" readonly autocomplete="off" aria-label="Verify token">
          <button type="button" class="btn btn-outline-secondary" id="whVtToggle" title="Show / hide"><i class="fa-regular fa-eye"></i> <span>Show</span></button>
          <button type="button" class="btn btn-outline-secondary" id="whVtCopy" title="Copy verify token"><i class="fa-regular fa-copy"></i> Copy</button>
        </div>
        <div class="text-muted">Shown only to Super Admins, fetched on request and never part of the page source. Paste it in Meta’s “Verify token” field — do not add it to the URL.</div>
      <?php else: ?>
        <div class="input-group input-group-sm mb-2"><input type="password" class="form-control" value="••••••••••••••••" readonly aria-label="Verify token (hidden)"></div>
        <div class="text-muted">Configured. Only a Super Admin can view or copy it.</div>
      <?php endif; ?>
      <div class="mt-2"><span class="text-muted">One URL serves every number: incoming messages are routed to a channel by <code>metadata.phone_number_id</code>. Adding a channel never changes this URL.</span></div>
    </div></div></div>
    <div class="col-lg-5"><div class="card h-100"><div class="card-body small">
      <strong>Global Meta app settings <span class="text-muted fw-normal">(.env)</span></strong>
      <ul class="list-unstyled mb-0 mt-1">
        <li><i class="fa-solid fa-<?= $appCfg['secret'] ? 'circle-check text-success' : 'triangle-exclamation text-danger' ?>"></i> App Secret (webhook signature) — <?= $appCfg['secret'] ? 'configured' : '<strong>missing: webhooks are rejected until WHATSAPP_APP_SECRET is set</strong>' ?></li>
        <li><i class="fa-solid fa-<?= $appCfg['verify'] ? 'circle-check text-success' : 'triangle-exclamation text-danger' ?>"></i> Verify token — <?= $appCfg['verify'] ? 'configured' : 'missing' ?></li>
        <li><i class="fa-solid fa-circle-info text-muted"></i> Graph API version — <code><?= e($appCfg['graph']) ?></code></li>
        <li><i class="fa-solid fa-<?= $appCfg['appId'] ? 'circle-check text-success' : 'circle-info text-muted' ?>"></i> App ID <?= $appCfg['appId'] ? '— subscription checks match our app' : '(optional WHATSAPP_APP_ID) — without it, “subscribed” means any app is subscribed' ?></li>
      </ul>
    </div></div></div>
  </div>

  <?php view('integrations/_n8n_connection', ['channels' => $channels]); ?>

  <?php if ($wabas): ?>
  <div class="card mb-3"><div class="card-header">WhatsApp Business Accounts <span class="text-muted fw-normal small">— the webhook subscription belongs to the WABA, not the number</span></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>WABA ID</th><th>Channels</th><th>Webhook subscription</th><th class="text-end"></th></tr></thead><tbody>
      <?php foreach ($wabas as $w): [$bc, $bl] = $whBadge[$w['webhook_status']] ?? $whBadge['unknown']; ?>
        <tr>
          <td><code><?= e($w['waba_id']) ?></code></td>
          <td><?= e(implode(', ', $w['channels'])) ?> <span class="text-muted small">(<?= count($w['channels']) ?>)</span></td>
          <td><span class="badge text-bg-<?= $bc ?>"><?= $bl ?></span>
            <?php if ($w['webhook_checked_at']): ?><span class="text-muted small ms-1"><?= e($ago($w['webhook_checked_at'])) ?></span><?php endif; ?>
            <?php if ($w['webhook_error']): ?><div class="small text-danger"><?= e($w['webhook_error']) ?></div><?php endif; ?></td>
          <td class="text-end"><?php if ($manage): ?>
            <form method="post" action="<?= url('/channels/subscribe') ?>" class="d-inline m-0"><?= csrf_field() ?><input type="hidden" name="waba_id" value="<?= e($w['waba_id']) ?>">
              <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div></div>
  <?php endif; ?>

  <div class="card"><div class="table-responsive">
  <table class="table align-middle mb-0">
    <thead><tr><th>Channel</th><th>Number</th><th>IDs</th><th>API</th><th>Webhook</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php foreach ($channels as $c):
        [$ac, $al] = $apiBadge[$c['api_status']] ?? $apiBadge['unknown'];
        [$wc, $wl] = $whBadge[$c['webhook_status']] ?? $whBadge['unknown']; ?>
      <tr data-id="<?= (int)$c['id'] ?>">
        <td>
          <span class="dot" style="background:<?= e($c['color']) ?>"></span> <strong><?= e($c['name']) ?></strong>
          <?php if ($c['is_default']): ?><span class="badge text-bg-warning ms-1" title="Preselected when starting new chats"><i class="fa-solid fa-star"></i> Default</span><?php endif; ?>
          <?php if ($c['business_name']): ?><div class="small text-muted"><?= e($c['business_name']) ?></div><?php endif; ?>
          <?php if ($c['description']): ?><div class="small text-muted"><?= e($c['description']) ?></div><?php endif; ?>
        </td>
        <td><?= e($c['display_phone'] ?: '—') ?>
          <?php if ($c['verified_name']): ?><div class="small text-muted"><?= e($c['verified_name']) ?><?= $c['quality_rating'] ? ' · ' . e($c['quality_rating']) : '' ?></div><?php endif; ?></td>
        <td class="small">
          <div>Phone ID <code><?= e($c['phone_number_id']) ?></code></div>
          <div>WABA <code><?= e($c['waba_id'] ?: '—') ?></code></div>
          <?php if ($c['meta_business_id']): ?><div>Business <code><?= e($c['meta_business_id']) ?></code></div><?php endif; ?>
          <div title="The token is stored encrypted and can never be displayed">Token <code><?= e(Channel::maskToken($c['token_hint'])) ?></code></div>
        </td>
        <td><span class="badge text-bg-<?= $ac ?>"><?= $al ?></span>
          <?php if ($c['api_checked_at']): ?><div class="small text-muted"><?= e($ago($c['api_checked_at'])) ?></div><?php endif; ?>
          <?php if ($c['api_error']): ?><div class="small text-danger" style="max-width:220px"><?= e($c['api_error']) ?></div><?php endif; ?></td>
        <td><span class="badge text-bg-<?= $wc ?>"><?= $wl ?></span>
          <div class="small text-muted"><?= $c['last_webhook_at'] ? 'Last message ' . e($ago($c['last_webhook_at'])) : 'No message received yet' ?></div>
          <?php if ($c['webhook_error']): ?><div class="small text-danger" style="max-width:220px"><?= e($c['webhook_error']) ?></div><?php endif; ?></td>
        <td><span class="badge text-bg-<?= $c['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e($c['status']) ?></span>
          <?php if (isset($modes[$c['id']]) && $manage): ?>
          <form class="d-flex gap-1 mt-1" method="post" action="<?= url('/channels/automation') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <select name="mode" class="form-select form-select-sm" style="width:auto" title="Who answers new customer messages on this number" aria-label="Automation mode">
              <?php foreach (['rules' => 'Rules (built-in)', 'ai' => 'AI (n8n)', 'off' => 'Off'] + (\App\Services\RulesAssistantService::csrFallbackReady() || $modes[$c['id']] === 'rules_ai' ? ['rules_ai' => 'Rules → CSR Agent'] : []) as $k => $label): ?><option value="<?= $k ?>"<?= $modes[$c['id']] === $k ? ' selected' : '' ?><?= $k === 'rules_ai' ? ' title="Rules first, CSR fallback when no rule matches."' : '' ?>><?= $label ?></option><?php endforeach; ?>
            </select><button class="btn btn-sm btn-outline-secondary">Set</button></form>
          <?php endif; ?></td>
        <td class="text-end text-nowrap">
          <?php if ($manage): ?>
          <button class="btn btn-sm btn-outline-success js-test" title="Test connection"><i class="fa-solid fa-plug-circle-check"></i> Test</button>
          <?php if ($c['waba_id']): ?>
          <form class="d-inline" method="post" action="<?= url('/channels/subscribe') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary" title="Subscribe the app to this channel's WABA"><i class="fa-solid fa-tower-broadcast"></i></button></form>
          <?php endif; ?>
          <?php if (!$c['is_default'] && $c['status'] === 'active'): ?>
          <form class="d-inline" method="post" action="<?= url('/channels/default') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-sm btn-outline-warning" title="Make default"><i class="fa-regular fa-star"></i></button></form>
          <?php endif; ?>
          <button class="btn btn-sm btn-outline-primary" title="Edit" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="edit"
            data-channel='<?= e(json_encode($c)) ?>'><i class="fa-solid fa-pencil"></i></button>
          <?php endif; if ($creds): ?>
          <form class="d-inline" method="post" action="<?= url('/channels/delete') ?>" data-confirm="The channel is disconnected from the inbox. Channels with chats must be set to inactive instead." data-confirm-title="Remove channel?" data-confirm-ok="Remove"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="fa-solid fa-trash"></i></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; if (!$channels): ?>
      <tr><td colspan="7"><?= empty_state('fa-mobile-screen', 'No channels connected yet', 'Add your first WhatsApp Business number to start receiving chats.') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div></div>
</div>

<div class="modal fade" id="chModal" tabindex="-1"><div class="modal-dialog modal-lg"><form class="modal-content" method="post" id="chForm" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="id">
  <div class="modal-header"><h5 class="modal-title" id="chTitle">Add channel</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label">Channel name</label><input name="name" class="form-control" required maxlength="100" placeholder="e.g. Sales, Support"></div>
      <div class="col-md-6"><label class="form-label">Business name</label><input name="business_name" class="form-control" maxlength="150" placeholder="Legal / display business name"></div>
      <div class="col-12"><label class="form-label">Description</label><input name="description" class="form-control" maxlength="500" placeholder="What is this number used for?"></div>
      <?php if ($creds): ?>
      <div class="col-12"><hr class="my-1"><div class="small text-muted">Credentials come from Meta Business Manager → WhatsApp → API Setup.</div></div>
      <div class="col-md-6"><label class="form-label">Phone Number ID</label><input name="phone_number_id" class="form-control" required inputmode="numeric"></div>
      <div class="col-md-6"><label class="form-label">WhatsApp Business Account ID (WABA)</label><input name="waba_id" class="form-control" inputmode="numeric">
        <div class="form-text">Needed for templates and webhook subscription.</div></div>
      <div class="col-md-6"><label class="form-label">Meta Business ID <span class="text-muted">(optional)</span></label><input name="meta_business_id" class="form-control" inputmode="numeric"></div>
      <div class="col-md-6"><label class="form-label">Access token</label>
        <input name="access_token" type="password" class="form-control" autocomplete="new-password">
        <div class="form-text" id="tokHelp">Permanent system-user token. Stored encrypted; never shown again.</div></div>
      <div class="col-12"><button type="button" class="btn btn-sm btn-outline-secondary" id="btnValidate"><i class="fa-solid fa-shield-halved"></i> Validate credentials</button>
        <span class="small ms-2" id="valResult"></span></div>
      <?php else: ?>
      <div class="col-12"><div class="alert alert-light border small mb-0">API credentials can only be changed by users with the “credentials” permission.</div></div>
      <?php endif; ?>
      <div class="col-md-3"><label class="form-label">Colour</label><input name="color" type="color" class="form-control form-control-color" value="#25D366"></div>
      <div class="col-md-5 d-none" id="statusWrap"><label class="form-label">Status</label>
        <select name="status" class="form-select"><option value="active">Active</option><option value="inactive">Inactive (stops sending, keeps history)</option></select></div>
    </div>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Save &amp; verify</button></div>
</form></div></div>

<script>
(function () {
  const flash = (btn, ok) => { const h = btn.innerHTML; btn.innerHTML = ok ? '<i class="fa-solid fa-check"></i> Copied' : '<i class="fa-solid fa-xmark"></i> Failed'; setTimeout(() => btn.innerHTML = h, 1400); };
  const copy = async (text) => { try { await navigator.clipboard.writeText(text); return true; } catch (e) { return false; } };
  const cb = document.getElementById('whCbCopy');
  if (cb) cb.addEventListener('click', async () => flash(cb, await copy(document.getElementById('whCbUrl').value)));
  const box = document.getElementById('whVt');
  if (!box) return;
  const input = document.getElementById('whVtInput'), tog = document.getElementById('whVtToggle'), cp = document.getElementById('whVtCopy');
  const csrf = <?= json_encode(csrf_token()) ?>;
  // The token only ever exists in the input while it is visible and in the clipboard call; it is never stored in a variable outside these handlers.
  const fetchToken = () => fetch(box.dataset.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
    .then(r => r.json().then(j => { if (!j.ok) throw new Error(j.error || 'Not allowed'); return j.token; }));
  const hide = () => { input.value = ''; input.type = 'password'; tog.querySelector('span').textContent = 'Show'; tog.querySelector('i').className = 'fa-regular fa-eye'; };
  tog.addEventListener('click', async () => {
    if (input.value) { hide(); return; }
    tog.disabled = true;
    try { input.value = await fetchToken(); input.type = 'text'; tog.querySelector('span').textContent = 'Hide'; tog.querySelector('i').className = 'fa-regular fa-eye-slash'; setTimeout(hide, 60000); }
    catch (e) { alert(e.message); } finally { tog.disabled = false; }
  });
  cp.addEventListener('click', async () => {
    try { const ok = await copy(input.value || await fetchToken()); flash(cp, ok); } catch (e) { alert(e.message); }
  });
  window.addEventListener('pagehide', hide);
})();
</script>

<script>
const chModal = document.getElementById('chModal'), chForm = document.getElementById('chForm');
chModal.addEventListener('show.bs.modal', ev => {
  const b = ev.relatedTarget, edit = b.dataset.mode === 'edit';
  chForm.reset();
  chForm.action = '<?= url('/channels') ?>' + (edit ? '/update' : '');
  document.getElementById('chTitle').textContent = edit ? 'Edit channel' : 'Add channel';
  document.getElementById('statusWrap').classList.toggle('d-none', !edit);
  const vr = document.getElementById('valResult'); if (vr) vr.textContent = '';
  if (chForm.access_token) {
    chForm.access_token.required = !edit;
    document.getElementById('tokHelp').textContent = edit ? 'Stored token is hidden. Leave blank to keep it, or paste a new one to replace it.' : 'Permanent system-user token. Stored encrypted; never shown again.';
  }
  if (edit) { const c = JSON.parse(b.dataset.channel); for (const k of ['id','name','business_name','description','phone_number_id','waba_id','meta_business_id','color','status']) if (chForm[k]) chForm[k].value = c[k] ?? ''; }
});

// Validate the typed credentials without saving
document.getElementById('btnValidate')?.addEventListener('click', async () => {
  const out = document.getElementById('valResult');
  out.className = 'small ms-2 text-muted'; out.textContent = 'Checking with Meta…';
  try {
    const r = await App.api('/channels/validate', { method: 'POST', json: Object.fromEntries(['id','phone_number_id','waba_id','access_token'].map(k => [k, chForm[k].value])) });
    out.className = 'small ms-2 text-success'; out.textContent = '✓ ' + r.message + (r.warning ? ' (' + r.warning + ')' : '');
  } catch (e) { out.className = 'small ms-2 text-danger'; out.textContent = '✗ ' + e.message; }
});

// Test connection (uses the stored, encrypted token server-side)
document.querySelectorAll('.js-test').forEach(btn => btn.addEventListener('click', async () => {
  const id = btn.closest('tr').dataset.id, html = btn.innerHTML;
  btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Testing';
  try {
    const r = await App.api('/channels/test', { method: 'POST', json: { id } });
    App.toast(r.api, 'success', 8000);
    if (r.webhook) App.toast(r.webhook, /NOT|Could not|No WABA/.test(r.webhook) ? 'warning' : 'success', 8000);
    if (r.warning) App.toast(r.warning, 'warning', 8000);
  } catch (e) { App.toast('Connection failed: ' + e.message, 'danger', 9000); }
  setTimeout(() => location.reload(), 1200);
}));
</script>
<?php view('layout/footer'); ?>
