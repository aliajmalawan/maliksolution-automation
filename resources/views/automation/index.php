<?php
view('layout/header', compact('title', 'active'));
$dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$activeDays = array_map('intval', explode(',', $s['hours_days']));
$matchLabels = ['contains' => 'contains', 'exact' => 'is exactly', 'starts_with' => 'starts with'];
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Automation Settings</h1>
    <div class="sub">Automatic replies are real WhatsApp messages and appear in the chat tagged “Automatic reply”.
      Right now you are <strong><?= $openNow ? 'inside' : 'outside' ?></strong> business hours.</div></div></div>

  <div class="alert alert-light border d-flex justify-content-between align-items-center"><span><i class="fa-solid fa-list-check"></i> <strong>Rules Assistant</strong> — priorities, several phrases per rule, business hours &amp; timezone, a test simulator and a match log.</span><a class="btn btn-sm btn-outline-success" href="<?= url('/automation/rules') ?>">Open Rules Assistant</a></div>

  <div class="card mb-3 ai-switch <?= $aiOn ? 'is-on' : 'is-off' ?>"><div class="card-body d-flex flex-wrap align-items-center gap-3">
    <span class="ai-switch-ic"><i class="fa-solid fa-robot"></i></span>
    <div style="flex:1 1 380px;min-width:0">
      <div class="fw-semibold fs-6">AI auto-reply (n8n)
        <span class="badge <?= $aiOn ? 'text-bg-success' : 'text-bg-danger' ?> ms-1"><?= $aiOn ? 'ON for all chats' : 'OFF for all chats' ?></span></div>
      <div class="text-muted small">
        <?php if ($aiOn): ?>The AI answers customer messages on every number set to “AI (n8n)”, including chats assigned to an agent. Chats where a human clicked <em>Take over</em> stay paused.
        <?php else: ?>The AI is stopped everywhere: no customer message is sent to n8n and no AI reply is accepted. Switch it on to let the AI answer all chats again.<?php endif; ?>
        <?php if (!$aiReady): ?><br><span class="text-warning"><i class="fa-solid fa-triangle-exclamation"></i> n8n is not configured on this server (N8N_WEBHOOK_URL / N8N_WEBHOOK_SECRET), so the AI cannot answer yet.</span><?php endif; ?>
        Keyword, welcome and away rules below are not affected.</div>
    </div>
    <form method="post" action="<?= url('/automation/ai') ?>" class="m-0"
          data-confirm="<?= e($aiOn ? 'The AI will stop answering ALL chats until you switch it back on.' : 'The AI will start answering customers in all eligible chats again.') ?>"
          data-confirm-title="<?= $aiOn ? 'Turn AI auto-reply OFF?' : 'Turn AI auto-reply ON?' ?>" data-confirm-ok="<?= $aiOn ? 'Turn off' : 'Turn on' ?>">
      <?= csrf_field() ?><input type="hidden" name="enabled" value="<?= $aiOn ? '0' : '1' ?>">
      <button class="btn <?= $aiOn ? 'btn-outline-danger' : 'btn-success' ?>"><i class="fa-solid fa-power-off me-1"></i><?= $aiOn ? 'Turn AI off for all chats' : 'Turn AI on for all chats' ?></button>
    </form>
  </div></div>

  <form method="post" action="<?= url('/automation') ?>" class="mb-4">
    <?= csrf_field() ?>
    <div class="row g-3">
      <div class="col-12"><div class="card"><div class="card-body d-flex flex-wrap gap-4 align-items-center">
        <div class="form-check form-switch mb-0">
          <input class="form-check-input" type="checkbox" role="switch" name="automation_enabled" id="amaster" value="1" <?= ($s['automation_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="amaster">Automation enabled</label>
          <div class="text-muted small">Master switch. Off = no automatic replies, auto-assignment or follow-up flags, whatever is set below.</div></div>
        <div style="min-width:260px"><label class="form-label fw-semibold mb-0" for="afu"><i class="fa-solid fa-flag text-warning"></i> Flag for follow-up after (hours)</label>
          <input type="number" min="0" max="720" name="auto_followup_hours" id="afu" class="form-control form-control-sm" style="width:110px" value="<?= (int)($s['auto_followup_hours'] ?? 0) ?>">
          <div class="text-muted small">Customer waiting this long without a human reply → chat appears under “Follow-up”. 0 = off. Needs the queue worker (cron) running.</div></div>
      </div></div></div>
      <div class="col-lg-6"><div class="card h-100"><div class="card-header">Business hours</div><div class="card-body">
        <div class="fs-5 fw-semibold"><?= e($s['hours_start']) ?> – <?= e($s['hours_end']) ?></div>
        <div class="text-muted"><?php $dn = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']; echo e(implode(', ', array_map(fn($d) => $dn[(int)$d] ?? '', array_filter(explode(',', $s['hours_days']))))) ?: 'No working days'; ?> · <?= e(date_default_timezone_get()) ?></div>
        <div class="form-text mt-2">The away message is sent outside these hours.
          <?php if (can('system.manage')): ?><a href="<?= url('/system#hours') ?>">Change business hours in System Settings</a><?php else: ?>Business hours are managed in System Settings.<?php endif; ?></div>
      </div></div></div>

      <div class="col-lg-6"><div class="card h-100"><div class="card-header">Routing</div><div class="card-body">
        <div class="form-check form-switch mb-2">
          <input class="form-check-input" type="checkbox" role="switch" name="auto_assign_enabled" id="aa" value="1" <?= $s['auto_assign_enabled'] === '1' ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="aa">Auto-assign new chats</label></div>
        <div class="text-muted small">Unassigned chats go to the <strong>online</strong> agent (with access to that number) who has the fewest open chats.
          Agents set their status from the top bar; a closed browser tab counts as offline after 90 seconds.</div>
        <div class="form-check form-switch mt-3 mb-1">
          <input class="form-check-input" type="checkbox" role="switch" name="agent_see_unassigned" id="asu" value="1" <?= ($s['agent_see_unassigned'] ?? '0') === '1' ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="asu">Agents can also see unassigned chats</label></div>
        <div class="text-muted small">Off: agents only see chats assigned to them (on the numbers they have access to).</div>
      </div></div></div>

      <div class="col-lg-6"><div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center">Welcome message
        <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" name="auto_welcome_enabled" value="1" aria-label="Enable welcome message" <?= $s['auto_welcome_enabled'] === '1' ? 'checked' : '' ?>></div></div>
        <div class="card-body"><textarea name="auto_welcome_text" rows="4" maxlength="1000" class="form-control"><?= e($s['auto_welcome_text']) ?></textarea>
        <div class="form-text">Sent once, to a customer's very first message, during business hours.</div></div></div></div>

      <div class="col-lg-6"><div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center">Away message
        <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" name="auto_away_enabled" value="1" aria-label="Enable away message" <?= $s['auto_away_enabled'] === '1' ? 'checked' : '' ?>></div></div>
        <div class="card-body"><textarea name="auto_away_text" rows="4" maxlength="1000" class="form-control"><?= e($s['auto_away_text']) ?></textarea>
        <div class="form-text">Sent outside business hours, at most once every 12 hours per customer.</div></div></div></div>
    </div>
    <div class="mt-3"><button class="btn btn-success"><i class="fa-solid fa-floppy-disk"></i> Save automation settings</button></div>
  </form>

  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">Keyword auto-replies
      <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#ruleModal"><i class="fa-solid fa-plus"></i> Add rule</button></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>When a message…</th><th>Reply</th><th>Number</th><th>Active</th><th></th></tr></thead><tbody>
      <?php foreach ($rules as $r): ?>
        <tr class="<?= $r['active'] ? '' : 'text-muted' ?>">
          <td><?= e($matchLabels[$r['match_type']]) ?> <code><?= e($r['keyword']) ?></code></td>
          <td class="small" style="max-width:380px;white-space:pre-wrap"><?= e(mb_strimwidth($r['reply'], 0, 220, '…')) ?></td>
          <td class="small"><?= e($r['channel_name'] ?: 'All numbers') ?></td>
          <td><form method="post" action="<?= url('/automation/rules/toggle') ?>" data-no-loader><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" aria-label="Active" <?= $r['active'] ? 'checked' : '' ?> onchange="this.form.submit()"></div></form></td>
          <td class="text-end"><form class="d-inline" method="post" action="<?= url('/automation/rules/delete') ?>" data-confirm="This rule will stop replying immediately." data-confirm-title="Delete rule?" data-confirm-ok="Delete">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-trash"></i></button></form></td>
        </tr>
      <?php endforeach; if (!$rules): ?>
        <tr><td colspan="5"><?= empty_state('fa-robot', 'No keyword rules yet', 'Answer common questions automatically — e.g. “hours”, “price”, “address”.') ?></td></tr>
      <?php endif; ?>
      </tbody></table></div>
  </div>
</div>

<div class="modal fade" id="ruleModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" method="post" action="<?= url('/automation/rules') ?>">
  <?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title">New keyword rule</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="row g-3 mb-3">
      <div class="col-5"><label class="form-label">Message</label><select name="match_type" class="form-select"><?php foreach ($matchLabels as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-7"><label class="form-label">Keyword</label><input name="keyword" class="form-control" required maxlength="190" placeholder="e.g. price"></div>
    </div>
    <div class="mb-3"><label class="form-label">Reply</label><textarea name="reply" class="form-control" rows="4" required maxlength="1000"></textarea></div>
    <div><label class="form-label">Applies to</label><select name="channel_id" class="form-select"><option value="0">All numbers</option>
      <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Add rule</button></div>
</form></div></div>
<?php view('layout/footer'); ?>
