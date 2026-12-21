<?php
view('layout/header', compact('title', 'active'));
$tabs = ['open' => 'All open', 'queued' => 'Waiting for an agent', 'mine' => 'Mine', 'closed' => 'Closed'];
$ago = fn($t) => $t ? fmt_datetime($t) : '—';
$mins = fn($t) => $t ? (int)round((strtotime((string)$t) - time()) / 60) : null;
$pref = $status['preferred'] ?? null;
$presenceBadge = fn($p) => ['online' => 'text-bg-success', 'away' => 'text-bg-warning'][$p] ?? 'text-bg-secondary';
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Human handover</h1>
    <div class="sub">Conversations the AI passed to the support team: why, a short summary, who is responsible and when. “Waiting” cases have no agent yet.
      The AI stays paused until someone gives the chat back.</div></div></div>
  <?php if ($ready && $phase1): ?>
  <div class="alert alert-light border small">
    <b>Preferred agent:</b>
    <?php if ($pref): ?><?= e($pref['name'] ?? 'unknown user') ?> <span class="badge <?= $presenceBadge($pref['presence']) ?>"><?= e($pref['presence']) ?></span>
      — handovers go to them only while they are online and allowed on the number; otherwise they wait in the queue and nobody else is assigned automatically.
    <?php else: ?><span class="text-muted">not chosen — the previous rule applies (the online agent with the fewest open chats, otherwise the queue).</span><?php endif; ?>
    &nbsp;·&nbsp; <b>Answer due:</b> urgent <?= (int)$status['sla_urgent'] ?> min, normal <?= (int)$status['sla_normal'] ?> min.
    <?php if ($status['mine']['count']): ?>&nbsp;·&nbsp; <b class="text-danger"><?= (int)$status['mine']['count'] ?> waiting for a person</b><?php if ($status['mine']['overdue']): ?>, <?= (int)$status['mine']['overdue'] ?> overdue<?php endif; ?><?php endif; ?>
    <div class="text-muted mt-1">Notifications in this phase are shown inside the Inbox only (badge and bell). They appear while the Inbox is open in a visible browser tab: an agent whose Inbox is closed is <b>not</b> reached, and nothing is sent by WhatsApp or e-mail.</div>
  </div>
  <?php if ($canConfigure && \App\Models\Setting::get('agent_see_unassigned', '0') !== '1'): ?>
  <div class="alert alert-warning small">Ordinary agents cannot see waiting handovers: the setting “agents see unassigned chats” is off, so a handover that waits in the queue is visible to managers and admins only, and an agent cannot take it. Turn that setting on, or assign the case by hand.</div>
  <?php endif; ?>
  <?php if ($canConfigure): ?>
  <div class="card mb-3"><div class="card-body">
    <form method="post" action="<?= url('/handover/settings') ?>" class="row g-3 align-items-end"><?= csrf_field() ?>
      <div class="col-md-5"><label class="form-label" for="hoPref">Preferred human CSR agent</label>
        <select class="form-select" id="hoPref" name="preferred_user_id"><option value="">— not chosen —</option>
          <?php foreach ($candidates as $u): ?><option value="<?= (int)$u['id'] ?>" <?= $pref && (int)$pref['id'] === $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?> (<?= e($u['role']) ?>, <?= e($u['presence']) ?>)</option><?php endforeach; ?></select></div>
      <div class="col-md-2"><label class="form-label" for="hoUrgent">Urgent: answer within (min)</label><input class="form-control" id="hoUrgent" name="sla_urgent" type="number" min="1" max="1440" value="<?= (int)$status['sla_urgent'] ?>"></div>
      <div class="col-md-2"><label class="form-label" for="hoNormal">Normal: answer within (min)</label><input class="form-control" id="hoNormal" name="sla_normal" type="number" min="1" max="1440" value="<?= (int)$status['sla_normal'] ?>"></div>
      <div class="col-md-3"><button class="btn btn-primary">Save handover settings</button></div>
    </form></div></div>
  <?php endif; ?>
  <?php endif; ?>
  <?php if (!$ready): ?><div class="alert alert-warning">The handover record needs migration 033_handover_events. Escalations still pause the AI as before.</div><?php endif; ?>
  <ul class="nav nav-pills mb-3"><?php foreach ($tabs as $k => $l): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= url('/handover?tab=' . $k) ?>"><?= e($l) ?><?php if (isset($counts[$k])): ?> <span class="badge text-bg-light border"><?= (int)$counts[$k] ?></span><?php endif; ?></a></li><?php endforeach; ?></ul>
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Customer</th><th>Why</th><?php if ($phase1): ?><th>Priority</th><?php endif; ?><th>Summary</th><th>Responsible</th><th>When</th><?php if ($phase1): ?><th>Notified</th><?php endif; ?><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): $open = $r['status'] === 'open'; ?>
      <tr>
        <td><a href="<?= url('/inbox?c=' . (int)$r['conversation_id']) ?>"><?= e($r['contact_name'] ?: '+' . $r['wa_id']) ?></a><div class="small text-muted"><?= e($r['channel_name'] ?? '') ?></div></td>
        <td class="small"><span class="badge text-bg-warning"><?= e($reasons[$r['reason_code']] ?? $r['reason_code']) ?></span><?php if ($r['reason_detail']): ?><div class="text-muted"><?= e($r['reason_detail']) ?></div><?php endif; ?></td>
        <?php if ($phase1): $m = $open && !(int)$r['acknowledged'] ? $mins($r['sla_due_at']) : null; ?>
        <td class="small"><span class="badge <?= ($r['priority'] ?? 'normal') === 'urgent' ? 'text-bg-danger' : 'text-bg-secondary' ?>"><?= e($r['priority'] ?? 'normal') ?></span>
          <?php if (!$open): ?><?php elseif ((int)$r['acknowledged']): ?><div class="text-muted">picked up</div>
          <?php elseif ($m !== null && $m < 0): ?><div class="text-danger fw-semibold">overdue by <?= abs($m) ?> min</div><?php elseif ($m !== null): ?><div class="text-muted">answer due in <?= $m ?> min</div><?php endif; ?></td>
        <?php endif; ?>
        <td class="small" style="max-width:340px;white-space:pre-wrap"><?= e($r['summary']) ?></td>
        <td class="small"><?php if ($r['responsible_name']): ?><?= e($r['responsible_name']) ?><div class="text-muted"><?= e(['assigned' => 'assigned automatically', 'kept' => 'already had the chat', 'queued' => ''][$r['assignment']] ?? '') ?><?= $r['claimed_name'] ? ' · taken by ' . e($r['claimed_name']) : '' ?></div>
          <?php else: ?><span class="badge text-bg-secondary">Waiting for an agent</span><?php endif; ?></td>
        <td class="small"><?= e($ago($r['handover_at'])) ?><?php if (!$open): ?><div class="text-muted">closed <?= e($ago($r['closed_at'])) ?><?= $r['closed_name'] ? ' by ' . e($r['closed_name']) : '' ?><?= $r['close_note'] ? ' — ' . e($r['close_note']) : '' ?></div><?php endif; ?></td>
        <?php if ($phase1): ?><td class="small"><?php $ns = $r['notify_status'] ?? null; ?>
          <?= e(['recorded' => 'In the Inbox, not yet seen', 'seen' => 'Seen in the Inbox', 'resolved' => 'Picked up'][$ns] ?? 'No notification record') ?>
          <div class="text-muted">Not sent outside the Inbox</div></td><?php endif; ?>
        <td class="text-end text-nowrap"><?php if ($open): ?>
          <?php if (!$r['assigned_agent_id'] || (int)$r['assigned_agent_id'] === $me): ?>
            <form class="d-inline" method="post" action="<?= url('/handover/claim') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-primary"><?= (int)$r['assigned_agent_id'] === $me ? 'Mark as mine' : 'Take it' ?></button></form><?php endif; ?>
          <?php if ((int)$r['assigned_agent_id'] === $me || $canResumeAny): ?>
            <form class="d-inline" method="post" action="<?= url('/handover/resume') ?>" data-confirm="The AI assistant will answer this customer again. Only do this when the matter is resolved." data-confirm-title="Give the chat back to the AI?" data-confirm-ok="Resume AI">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="confirm" value="1"><button class="btn btn-sm btn-outline-success">Resume AI</button></form><?php endif; ?>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="<?= $phase1 ? 8 : 6 ?>"><?= empty_state('fa-handshake-angle', 'Nothing here', 'When the AI cannot resolve a case it appears here with a summary.') ?></td></tr><?php endif; ?>
    </tbody></table></div></div>
</div>
<?php view('layout/footer'); ?>
