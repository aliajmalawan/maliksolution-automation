<?php
use App\Services\RulesAssistantService as R;
view('layout/header', compact('title', 'active'));
$dn = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$outcomeBadge = ['replied' => 'success', 'pending' => 'secondary', 'no_match' => 'light text-dark border', 'skipped_cooldown' => 'warning text-dark', 'failed' => 'danger'];
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Rules Assistant</h1>
    <div class="sub">Answers only the messages that match an <strong>enabled</strong> rule — greetings, keywords, FAQs, welcome, away and basic support instructions. Everything else is left for a human agent.
      Message templates are separate and unchanged. <a href="<?= url('/automation') ?>">Back to Automation settings</a></div></div></div>

  <?php $backTo = 'rules'; include __DIR__ . '/_assignment.php'; ?>

  <?php if (!$master): ?><div class="alert alert-warning">Automation is switched <strong>off</strong> (master switch in Automation settings): no rule will send anything.</div><?php endif; ?>
  <?php $nonRules = array_filter($channels, fn($c) => ($modes[$c['id']] ?? 'rules') !== 'rules'); if ($nonRules): ?>
    <div class="alert alert-info small">Rules only run on numbers set to <strong>Rules</strong> mode. Not in rules mode:
      <?= e(implode(', ', array_map(fn($c) => $c['name'] . ' (' . ($modes[$c['id']] ?? '') . ')', $nonRules))) ?>.</div>
  <?php endif; ?>

  <div class="row g-3 mb-3">
    <div class="col-lg-8"><div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">Rules
        <button type="button" class="btn btn-sm btn-success" id="ruleNew"><i class="fa-solid fa-plus"></i> Add rule</button></div>
      <div class="table-responsive"><table class="table align-middle mb-0" id="rulesTable">
        <thead><tr><th>Priority</th><th>Rule</th><th>Reply</th><th>Number</th><th>Active</th><th></th></tr></thead><tbody>
        <?php foreach ($all as $r): ?>
          <tr class="<?= $r['active'] ? '' : 'text-muted' ?>" data-rule='<?= e(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>'>
            <td><span class="badge text-bg-light border"><?= (int)$r['priority'] ?></span></td>
            <td><div class="fw-semibold"><?= e(R::label($r)) ?></div>
              <div class="small text-muted"><?= e(R::TYPES[$r['rule_type']] ?? $r['rule_type']) ?> ·
                <?php if (in_array($r['rule_type'], ['welcome', 'away'], true)): ?><?= e($r['rule_type'] === 'welcome' ? 'first message' : 'outside hours') ?>
                <?php else: ?><?= e(R::MATCH[$r['match_type']] ?? $r['match_type']) ?> <code><?= e(implode(' | ', R::phrases($r))) ?></code><?php endif; ?></div>
              <div class="small text-muted"><?= e(R::HOURS[$r['hours_scope']] ?? '') ?><?= (int)$r['cooldown_minutes'] ? ' · once per ' . (int)$r['cooldown_minutes'] . ' min per chat' : '' ?></div></td>
            <td class="small" style="max-width:300px;white-space:pre-wrap"><?= e(mb_strimwidth($r['reply'], 0, 180, '…')) ?></td>
            <td class="small"><?= e($r['channel_name'] ?: 'All numbers') ?></td>
            <td><form method="post" action="<?= url('/automation/rules/enable') ?>" data-no-loader><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" aria-label="Enabled" <?= $r['active'] ? 'checked' : '' ?> onchange="this.form.submit()"></div></form></td>
            <td class="text-end text-nowrap">
              <button type="button" class="btn btn-sm btn-outline-secondary rule-edit" aria-label="Edit rule"><i class="fa-solid fa-pen"></i></button>
              <form class="d-inline" method="post" action="<?= url('/automation/rules/remove') ?>" data-confirm="This rule will stop replying immediately. Its log entries are kept." data-confirm-title="Delete rule?" data-confirm-ok="Delete">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-danger" aria-label="Delete rule"><i class="fa-solid fa-trash"></i></button></form></td>
          </tr>
        <?php endforeach; if (!$all): ?>
          <tr><td colspan="6"><?= empty_state('fa-robot', 'No rules yet', 'Add a greeting, a keyword answer or an FAQ. Messages that match nothing are left for your agents.') ?></td></tr>
        <?php endif; ?>
        </tbody></table></div>
      <div class="card-footer small text-muted">Lower priority number = checked first. One rule answers a message; a rule for one number is checked before an “all numbers” rule of the same priority.
        The Welcome and Away switches in Automation settings still work; rules of type Welcome/Away are the configurable alternative.</div>
    </div></div>

    <div class="col-lg-4">
      <div class="card mb-3"><div class="card-header">Business hours &amp; timezone
        <span class="badge <?= $open ? 'text-bg-success' : 'text-bg-secondary' ?> ms-1"><?= $open ? 'open now' : 'closed now' ?></span></div>
        <form method="post" action="<?= url('/automation/rules/hours') ?>" class="card-body"><?= csrf_field() ?>
          <label class="form-label small mb-1" for="tz">Timezone</label>
          <select name="timezone" id="tz" class="form-select form-select-sm mb-2"><?php foreach ($timezones as $z): ?><option <?= $z === $cfg['timezone'] ? 'selected' : '' ?>><?= e($z) ?></option><?php endforeach; ?></select>
          <div class="row g-2 mb-2"><div class="col"><label class="form-label small mb-1" for="hs">Opens</label><input type="time" name="hours_start" id="hs" class="form-control form-control-sm" value="<?= e($cfg['start']) ?>" required></div>
            <div class="col"><label class="form-label small mb-1" for="he">Closes</label><input type="time" name="hours_end" id="he" class="form-control form-control-sm" value="<?= e($cfg['end']) ?>" required></div></div>
          <div class="d-flex flex-wrap gap-2 mb-2"><?php foreach ($dn as $d => $l): ?>
            <label class="form-check-label small"><input class="form-check-input" type="checkbox" name="days[]" value="<?= $d ?>" <?= in_array($d, $cfg['days'], true) ? 'checked' : '' ?>> <?= $l ?></label><?php endforeach; ?></div>
          <button class="btn btn-sm btn-success">Save hours</button>
          <div class="form-text">Closing earlier than opening means an overnight shift.</div></form></div>

      <div class="card"><div class="card-header">Test a message <span class="text-muted small">(nothing is sent or logged)</span></div>
        <form class="card-body" id="simForm">
          <textarea name="text" class="form-control mb-2" rows="2" maxlength="1000" placeholder="Customer message, e.g. hello / price kya hai?" required></textarea>
          <select name="channel_id" class="form-select form-select-sm mb-2"><option value="0">Any number</option><?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select>
          <label class="form-label small mb-1" for="simAt">Pretend it is (<?= e($cfg['timezone']) ?>) — optional</label>
          <input type="datetime-local" name="at" id="simAt" class="form-control form-control-sm mb-2">
          <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="first_contact" value="1" id="simFirst"><label class="form-check-label small" for="simFirst">It is the customer's first message</label></div>
          <button class="btn btn-sm btn-primary" type="submit">Run test</button>
          <div id="simOut" class="mt-3 small" aria-live="polite"></div></form></div>
    </div>
  </div>

  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">Which rule matched which message <span class="small text-muted">last 7 days:
      <?= (int)($stats['replied'] ?? 0) ?> replied · <?= (int)($stats['no_match'] ?? 0) ?> no match · <?= (int)($stats['skipped'] ?? 0) ?> held back · <?= (int)($stats['failed'] ?? 0) ?> failed</span></div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>When</th><th>Chat</th><th>Number</th><th>Rule</th><th>Matched</th><th>Outcome</th></tr></thead><tbody>
      <?php foreach ($log as $l): ?>
        <tr><td class="small"><?= e(fmt_datetime($l['created_at'])) ?></td>
          <td><a href="<?= url('/inbox?c=' . (int)$l['conversation_id']) ?>">#<?= (int)$l['conversation_id'] ?></a></td>
          <td class="small"><?= e($l['channel_name'] ?? '—') ?></td>
          <td class="small"><?= e($l['rule_name'] ?: ($l['rule_key'] === 'none' ? '—' : str_replace('builtin:', 'Built-in ', $l['rule_key']))) ?></td>
          <td class="small"><code><?= e($l['matched'] ?? '') ?></code></td>
          <td><span class="badge text-bg-<?= $outcomeBadge[$l['outcome']] ?? 'secondary' ?>"><?= e(str_replace('_', ' ', $l['outcome'])) ?></span> <span class="small text-muted"><?= e($l['detail'] ?? '') ?></span></td></tr>
      <?php endforeach; if (!$log): ?><tr><td colspan="6"><?= empty_state('fa-list-check', 'Nothing logged yet', 'Every decision (replied, no match, held back) appears here.') ?></td></tr><?php endif; ?>
      </tbody></table></div>
  </div>
</div>

<div class="modal fade" id="ruleModal" tabindex="-1"><div class="modal-dialog modal-lg"><form class="modal-content" method="post" action="<?= url('/automation/rules/save') ?>" id="ruleForm">
  <?= csrf_field() ?><input type="hidden" name="id" value="">
  <div class="modal-header"><h5 class="modal-title" id="ruleTitle">New rule</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-md-7"><label class="form-label">Name</label><input name="name" class="form-control" maxlength="120" placeholder="e.g. Fee question"></div>
    <div class="col-md-5"><label class="form-label">Type</label><select name="rule_type" class="form-select"><?php foreach (R::TYPES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-12 phrase-fields"><label class="form-label">Keywords / phrases <span class="text-muted small">(one per line — any of them matches)</span></label>
      <textarea name="phrases" class="form-control" rows="3" maxlength="1500" placeholder="hello&#10;salam&#10;assalam o alaikum"></textarea></div>
    <div class="col-md-6 phrase-fields"><label class="form-label">Match</label><select name="match_type" class="form-select"><?php foreach (R::MATCH as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
      <div class="form-text">“Whole word” will not match inside other words. “Anywhere” needs 4+ characters.</div></div>
    <div class="col-md-6"><label class="form-label">Applies to</label><select name="channel_id" class="form-select"><option value="0">All numbers</option><?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-12"><label class="form-label">Reply</label><textarea name="reply" class="form-control" rows="4" required maxlength="1000"></textarea></div>
    <div class="col-md-4"><label class="form-label">Priority</label><input type="number" name="priority" class="form-control" min="1" max="9999" value="100"><div class="form-text">Lower = checked first.</div></div>
    <div class="col-md-4"><label class="form-label">When</label><select name="hours_scope" class="form-select"><?php foreach (R::HOURS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-4"><label class="form-label">Repeat after (minutes)</label><input type="number" name="cooldown_minutes" class="form-control" min="0" max="10080" value="60"><div class="form-text">0 = may repeat every time.</div></div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-success">Save rule</button></div>
</form></div></div>
<script src="<?= asset('js/rules.js') ?>" defer></script>
<?php view('layout/footer'); ?>
