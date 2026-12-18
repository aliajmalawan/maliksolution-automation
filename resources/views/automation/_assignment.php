<?php
/** Shared panel: Rules Assistant number assignment + real readiness. Needs $ready, $chList, $agent, $backTo. Never prints tokens. */
$stateTone = ['not_configured' => 'secondary', 'configured' => 'warning text-dark', 'enabled' => 'info text-dark', 'connected' => 'primary', 'available' => 'success', 'error' => 'danger'];
$stateName = ['not_configured' => 'Not configured', 'configured' => 'Configured', 'enabled' => 'Enabled', 'connected' => 'Connected', 'available' => 'Available', 'error' => 'Error'];
$canAssign = can('automation.manage') && can('channels.manage');
$allowedIds = allowed_channel_ids();
?>
<section class="card mb-3" id="rulesAssignment" aria-labelledby="raH">
  <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <span id="raH">WhatsApp numbers &amp; activation</span>
    <span class="badge text-bg-<?= $stateTone[$ready['state']] ?>"><?= e($stateName[$ready['state']]) ?></span>
  </div>
  <div class="card-body">
    <p class="small mb-2"><strong><?= e($ready['label']) ?></strong>. Choosing a number alone never shows “Connected”: every check below is read from the live configuration.</p>
    <ul class="list-unstyled small mb-3">
      <?php foreach ($ready['checks'] as $c): ?>
        <li><?= $c['ok'] === null ? '<span class="text-muted">○</span>' : ($c['ok'] ? '<span class="text-success">✔</span>' : '<span class="text-danger">✘</span>') ?>
          <?= e($c['label']) ?><?= $c['detail'] !== '' ? ' <span class="text-muted">— ' . e($c['detail']) . '</span>' : '' ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($agent && can('automation.manage')): ?>
      <form method="post" action="<?= url('/ai-employees/toggle') ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$agent['id'] ?>"><input type="hidden" name="back" value="<?= e($backTo) ?>">
        <button class="btn btn-sm <?= $agent['status'] === 'active' ? 'btn-outline-secondary' : 'btn-success' ?>"><?= $agent['status'] === 'active' ? 'Pause Rules Assistant' : 'Enable Rules Assistant' ?></button></form>
    <?php endif; ?>
    <hr>
    <form method="post" action="<?= url('/automation/rules/channels') ?>"><?= csrf_field() ?>
      <div class="fw-semibold mb-2">Numbers answered by the Rules Assistant</div>
      <?php if (!$chList): ?><div class="text-muted small">No WhatsApp numbers exist yet. Add one under Channels first.</div><?php endif; ?>
      <?php foreach ($chList as $c): $mine = $allowedIds === null || in_array((int)$c['id'], $allowedIds, true); $inactive = !(int)$c['is_active']; ?>
        <div class="form-check mb-1">
          <input class="form-check-input" type="checkbox" name="channels[]" id="rc<?= (int)$c['id'] ?>" value="<?= (int)$c['id'] ?>" <?= $c['assigned'] ? 'checked' : '' ?> <?= (!$canAssign || !$mine || ($inactive && !$c['assigned'])) ? 'disabled' : '' ?>>
          <label class="form-check-label" for="rc<?= (int)$c['id'] ?>"><?= e($c['channel_name']) ?> <span class="text-muted">· <?= e($c['masked_phone']) ?> · ID <?= (int)$c['id'] ?> · Phone Number ID <?= e($c['masked_pnid']) ?></span>
            <span class="badge text-bg-light border"><?= $inactive ? 'inactive' : 'active' ?></span>
            <span class="badge text-bg-light border">mode: <?= e($c['automation_mode'] === 'rules_ai' ? 'rules → CSR Agent' : $c['automation_mode']) ?></span></label>
        </div>
      <?php endforeach; ?>
      <?php if ($canAssign && $chList): ?>
        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="csr_fallback" id="rcFb" value="1" <?= array_filter($chList, fn($c) => $c['csr_fallback']) ? 'checked' : '' ?>><label class="form-check-label small" for="rcFb">If no rule matches, hand the message to the CSR Agent (rules first, then AI; never both on the same message).</label></div>
        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="confirm_move" id="rcMove" value="1"><label class="form-check-label small" for="rcMove">I understand that a number is either AI or Rules: assigning a number that the AI (CSR Agent) answers now stops the AI on it.</label></div>
        <button class="btn btn-sm btn-success mt-2">Save numbers</button>
      <?php elseif (!$canAssign): ?><div class="small text-muted mt-2">Only an administrator with channel management can change the numbers.</div><?php endif; ?>
    </form>
  </div>
</section>
