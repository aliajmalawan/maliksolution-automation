<?php
/** AI Employees → one Command Center task. @var array $t @var array $pool */
require_once __DIR__ . '/_helpers.php';
view('layout/header', ['title' => $title, 'active' => $active, 'styles' => ['css/command-center.css']]);
$d = $t['detail'];
[$lbl, $tone, $ic] = $t['pending_assignment'] ? ['Pending assignment', 'pending', 'fa-user-clock'] : [
    'draft' => ['Draft', 'draft', 'fa-file-pen'], 'queued' => ['Queued', 'queued', 'fa-hourglass-half'], 'running' => ['Running', 'running', 'fa-spinner'], 'awaiting_approval' => ['Awaiting approval', 'approval', 'fa-user-clock'],
    'completed' => ['Completed', 'done', 'fa-circle-check'], 'failed' => ['Failed', 'failed', 'fa-triangle-exclamation'], 'cancelled' => ['Cancelled', 'cancelled', 'fa-ban']][$t['status']];
$dt = fn($v) => $v ? fmt_datetime($v) : '—';
$agentJson = json_encode(array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'department' => $a['department']], $pool));
$dispatch = ['pending' => 'Waiting to be sent', 'sending' => 'Sending', 'sent' => 'Delivered to n8n', 'retry' => 'Retrying', 'failed' => 'Delivery failed', 'not_configured' => 'n8n not connected', 'unrouted' => 'Not sent: pending assignment', 'skipped' => 'Not sent: draft'][$d['dispatch_status']] ?? $d['dispatch_status'];
?>
<div class="page-pad int-page ep-page ai-page ai-board" data-board-agents="<?= e($agentJson) ?>">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-arrow-left"></i> AI Employees</a><span>/</span><a href="<?= url('/ai-employees/command-tasks') ?>">Task Board</a><span>/</span><span aria-current="page">Task #<?= (int)$t['id'] ?></span></nav>

  <div class="ai-page-head">
    <div><h1 class="ai-h1">Task #<?= (int)$t['id'] ?></h1><p class="text-muted mb-0"><code><?= e($t['uuid']) ?></code></p></div>
    <div class="d-flex align-items-center gap-2 flex-wrap"><b class="ai-command-status tone-<?= $tone ?>"><i class="fa-solid <?= $ic ?><?= $tone === 'running' ? ' fa-spin' : '' ?>" aria-hidden="true"></i> <?= e($lbl) ?></b>
      <?php if ($t['can']['submit']): ?><button type="button" class="btn btn-sm btn-primary" data-board-act="submit" data-id="<?= (int)$t['id'] ?>">Send</button><?php endif; ?>
      <?php if ($t['can']['retry']): ?><button type="button" class="btn btn-sm btn-outline-primary" data-board-act="retry" data-id="<?= (int)$t['id'] ?>"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry</button><?php endif; ?>
      <?php if ($t['can']['cancel']): ?><button type="button" class="btn btn-sm btn-outline-danger" data-board-act="cancel" data-id="<?= (int)$t['id'] ?>">Cancel task</button><?php endif; ?></div>
  </div>
  <div class="ai-board-msg" data-board-msg role="status" aria-live="polite"></div>

  <?php if ($t['can']['decide']): ?>
  <section class="ai-board-card tone-approval" aria-labelledby="apprTitle"><h2 id="apprTitle">Your approval is needed</h2>
    <p class="mb-2">The AI employee finished its part and is waiting for a person. The task stays pending until you decide; n8n cannot continue it on its own.</p>
    <?php $paused = !empty($t['can']['decide_paused']); $off = $paused ? ' disabled aria-disabled="true" title="' . e(($t['agent']['name'] ?? 'The AI employee') . ' is paused') . '"' : ''; ?>
    <?php if ($paused): ?><div class="alert alert-warning py-2 mb-2" role="status" data-decide-paused><i class="fa-solid fa-circle-pause" aria-hidden="true"></i>
      <b><?= e($t['agent']['name'] ?? 'This AI employee') ?> is paused.</b> Approve, reject and request changes are not possible while it is paused — nothing would be saved or sent. Resume the AI employee first, then decide.</div><?php endif; ?>
    <label for="apprNote" class="small fw-semibold">Note <span class="text-muted">(required to reject or request changes)</span></label>
    <textarea id="apprNote" class="form-control mb-2" rows="2" maxlength="500" data-board-note placeholder="Reason or what should change…"<?= $paused ? ' disabled' : '' ?>></textarea>
    <div class="d-flex gap-2 flex-wrap">
      <?php if ($paused): ?><button type="button" class="btn btn-success" disabled aria-disabled="true" data-board-decide-off="approve"><i class="fa-solid fa-check" aria-hidden="true"></i> Approve</button>
      <?php elseif ($t['can']['approve']): ?><button type="button" class="btn btn-success" data-board-decide="approve" data-id="<?= (int)$t['id'] ?>"><i class="fa-solid fa-check" aria-hidden="true"></i> Approve</button>
      <?php else: ?><span class="small text-muted align-self-center" data-self-approval-note><i class="fa-solid fa-lock" aria-hidden="true"></i> You submitted this task: another administrator must approve it.</span><?php endif; ?>
      <button type="button" class="btn btn-outline-primary" data-board-decide="changes" data-id="<?= (int)$t['id'] ?>"<?= $off ?>><i class="fa-solid fa-pen" aria-hidden="true"></i> Request changes</button>
      <button type="button" class="btn btn-outline-danger" data-board-decide="reject" data-id="<?= (int)$t['id'] ?>"<?= $off ?>><i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject</button></div></section>
  <?php endif; ?>

  <?php if ($t['can']['assign']): ?>
  <div class="ai-board-card tone-pending"><b>Pending assignment.</b> <?= e($t['info']) ?>
    <div class="mt-2 d-flex gap-2 flex-wrap"><select class="form-select form-select-sm" style="max-width:280px" data-board-assign aria-label="Assign to an AI employee"><option value="">Assign to…</option></select>
      <button type="button" class="btn btn-sm btn-primary" data-board-act="assign" data-id="<?= (int)$t['id'] ?>">Assign</button></div></div>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-lg-7">
      <section class="ai-board-card"><h2>Description</h2>
        <p class="ai-board-text"><?= nl2br(e($t['instruction'] !== '' ? $t['instruction'] : 'Voice instruction (no typed text).')) ?></p>
        <?php if ($d['audio']): ?><p class="small text-muted mb-0"><i class="fa-solid fa-microphone-lines"></i> Voice recording stored (<?= e($d['audio']['mime']) ?>, <?= number_format($d['audio']['size'] / 1024, 0) ?> KB). Transcription is done by n8n.</p><?php endif; ?></section>

      <section class="ai-board-card"><h2>Execution result</h2>
        <?php if ($t['status'] === 'completed' && $t['result']): ?><pre class="ai-board-pre"><?= e($t['result']) ?></pre>
          <?php if ($t['refs']): ?><p class="small text-muted mt-2 mb-0">Verified by: <?php foreach ($t['refs'] as $r): ?><code><?= e($r['system']) ?>: <?= e($r['ref']) ?></code> <?php endforeach; ?></p><?php endif; ?>
        <?php elseif ($t['status'] === 'completed'): ?><p class="mb-0 text-muted">No result stored.</p>
        <?php else: ?><p class="mb-0 text-muted">No verified result yet. A task shows Completed only when n8n returns a result together with its execution id.</p>
          <?php if ($t['output']): ?><p class="small mt-2 mb-1">Partial output reported so far:</p><pre class="ai-board-pre"><?= e($t['output']) ?></pre><?php endif; ?><?php endif; ?></section>

      <?php if ($t['error'] || $d['dispatch_error']): ?>
      <section class="ai-board-card tone-failed"><h2>Error details</h2>
        <?php if ($t['error']): ?><p class="mb-1"><?= e($t['error']) ?></p><?php endif; ?>
        <?php if ($d['dispatch_error'] && $d['dispatch_error'] !== $t['error']): ?><p class="small mb-0">Delivery: <?= e($d['dispatch_error']) ?><?= $d['dispatch_http'] ? ' (HTTP ' . (int)$d['dispatch_http'] . ')' : '' ?></p><?php endif; ?></section>
      <?php endif; ?>

      <section class="ai-board-card"><h2>Approval history</h2>
        <?php if ($t['approvals']): ?>
        <ol class="ai-board-history">
          <?php foreach ($t['approvals'] as $ap): $al = ['approved' => 'Approved', 'rejected' => 'Rejected', 'changes' => 'Changes requested'][$ap['decision']] ?? $ap['decision']; ?>
          <li><time><?= e(fmt_datetime($ap['decided_at'])) ?> · run <?= (int)$ap['run'] ?></time><span><b><?= e($al) ?></b> by <?= e($ap['decided_by_name'] ?: 'unknown') ?><?= $ap['note'] ? ' — “' . e($ap['note']) . '”' : '' ?>
            <small class="text-muted d-block">n8n notified: <?= e(['pending' => 'not yet', 'sending' => 'sending', 'sent' => 'yes' . ($ap['notified_at'] ? ' (' . fmt_datetime($ap['notified_at']) . ')' : ''), 'retry' => 'retrying', 'failed' => 'failed', 'not_configured' => 'waiting for the n8n connection'][$ap['notify_status']] ?? $ap['notify_status']) ?><?= $ap['notify_error'] ? ' · ' . e($ap['notify_error']) : '' ?></small></span></li>
          <?php endforeach; ?>
        </ol>
        <?php else: ?><p class="mb-0 text-muted"><?= $t['can']['decide'] ? 'No decision yet.' : 'This task has not needed an approval.' ?></p><?php endif; ?></section>

      <section class="ai-board-card"><h2>Execution history</h2>
        <ol class="ai-board-history">
          <?php foreach ($t['history'] as $h): ?><li><time><?= e(fmt_datetime($h['at'])) ?></time><span><?= e($h['text']) ?></span></li><?php endforeach; ?>
        </ol>
        <p class="small text-muted mb-0">Per-attempt delivery detail is not stored: only the attempt count and the last delivery error are kept.</p></section>
    </div>

    <div class="col-lg-5">
      <section class="ai-board-card"><h2>Details</h2>
        <dl class="ai-board-dl">
          <dt>Task ID</dt><dd>#<?= (int)$t['id'] ?> · <code><?= e($t['uuid']) ?></code></dd>
          <dt>AI employee</dt><dd><?= $t['agent'] ? e($t['agent']['name']) : '<span class="text-muted">' . ($t['pending_assignment'] ? 'Not assigned yet' : 'Chosen by the orchestrator in n8n') . '</span>' ?></dd>
          <dt>Department</dt><dd><?= e($t['department'] ?: '—') ?></dd>
          <dt>Routing</dt><dd><?= e($d['routing_method'] ?: '—') ?><?= $d['routing_reason'] ? ' — ' . e($d['routing_reason']) : '' ?></dd>
          <dt>Submitted by</dt><dd><?= e($t['submitted_by'] ?: '—') ?></dd>
          <dt>Submitted</dt><dd><?= e($dt($t['submitted_at'] ?: $t['created_at'])) ?></dd>
          <dt>Status</dt><dd><?= e($lbl) ?><?= $t['run'] > 1 ? ' · run ' . (int)$t['run'] . ' (' . (int)$t['retries'] . ' retr' . ((int)$t['retries'] === 1 ? 'y' : 'ies') . ')' : '' ?></dd>
          <dt>Started</dt><dd><?= e($dt($t['started_at'])) ?></dd>
          <dt>Completed</dt><dd><?= e($dt($t['finished_at'])) ?></dd>
          <dt>Duration</dt><dd><?= e(ai_dur($t['duration_ms'])) ?></dd>
          <dt>Delivery to n8n</dt><dd><?= e($dispatch) ?> · <?= (int)$d['dispatch_attempts'] ?> attempt<?= $d['dispatch_attempts'] === 1 ? '' : 's' ?><?= $d['dispatched_at'] ? ' · accepted ' . e($dt($d['dispatched_at'])) : '' ?></dd>
          <?php if ($d['cancelled_by']): ?><dt>Cancelled by</dt><dd><?= e($d['cancelled_by']) ?></dd><?php endif; ?>
          <?php if ($t['task_id']): ?><dt>Agent task</dt><dd><a href="<?= url('/ai-employees/tasks?q=' . urlencode($t['uuid'])) ?>">Open in all tasks</a></dd><?php endif; ?>
        </dl></section>
    </div>
  </div>
</div>
<script src="<?= asset('js/command-board.js') ?>" defer></script>
<?php view('layout/footer'); ?>
