<?php
view('layout/header', compact('title', 'active'));
$tabs = ['open' => 'All open', 'queued' => 'Waiting for an agent', 'mine' => 'Mine', 'closed' => 'Closed'];
$ago = fn($t) => $t ? fmt_datetime($t) : '—';
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Human handover</h1>
    <div class="sub">Conversations the AI passed to the support team: why, a short summary, who is responsible and when. “Waiting” cases have no agent yet.
      The AI stays paused until someone gives the chat back.</div></div></div>
  <?php if (!$ready): ?><div class="alert alert-warning">The handover record needs migration 033_handover_events. Escalations still pause the AI as before.</div><?php endif; ?>
  <ul class="nav nav-pills mb-3"><?php foreach ($tabs as $k => $l): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= url('/handover?tab=' . $k) ?>"><?= e($l) ?><?php if (isset($counts[$k])): ?> <span class="badge text-bg-light border"><?= (int)$counts[$k] ?></span><?php endif; ?></a></li><?php endforeach; ?></ul>
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Customer</th><th>Why</th><th>Summary</th><th>Responsible</th><th>When</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): $open = $r['status'] === 'open'; ?>
      <tr>
        <td><a href="<?= url('/inbox?c=' . (int)$r['conversation_id']) ?>"><?= e($r['contact_name'] ?: '+' . $r['wa_id']) ?></a><div class="small text-muted"><?= e($r['channel_name'] ?? '') ?></div></td>
        <td class="small"><span class="badge text-bg-warning"><?= e($reasons[$r['reason_code']] ?? $r['reason_code']) ?></span><?php if ($r['reason_detail']): ?><div class="text-muted"><?= e($r['reason_detail']) ?></div><?php endif; ?></td>
        <td class="small" style="max-width:340px;white-space:pre-wrap"><?= e($r['summary']) ?></td>
        <td class="small"><?php if ($r['responsible_name']): ?><?= e($r['responsible_name']) ?><div class="text-muted"><?= e(['assigned' => 'assigned automatically', 'kept' => 'already had the chat', 'queued' => ''][$r['assignment']] ?? '') ?><?= $r['claimed_name'] ? ' · taken by ' . e($r['claimed_name']) : '' ?></div>
          <?php else: ?><span class="badge text-bg-secondary">Waiting for an agent</span><?php endif; ?></td>
        <td class="small"><?= e($ago($r['handover_at'])) ?><?php if (!$open): ?><div class="text-muted">closed <?= e($ago($r['closed_at'])) ?><?= $r['closed_name'] ? ' by ' . e($r['closed_name']) : '' ?><?= $r['close_note'] ? ' — ' . e($r['close_note']) : '' ?></div><?php endif; ?></td>
        <td class="text-end text-nowrap"><?php if ($open): ?>
          <?php if (!$r['assigned_agent_id'] || (int)$r['assigned_agent_id'] === $me): ?>
            <form class="d-inline" method="post" action="<?= url('/handover/claim') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-primary"><?= (int)$r['assigned_agent_id'] === $me ? 'Mark as mine' : 'Take it' ?></button></form><?php endif; ?>
          <?php if ((int)$r['assigned_agent_id'] === $me || $canResumeAny): ?>
            <form class="d-inline" method="post" action="<?= url('/handover/resume') ?>" data-confirm="The AI assistant will answer this customer again. Only do this when the matter is resolved." data-confirm-title="Give the chat back to the AI?" data-confirm-ok="Resume AI">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="confirm" value="1"><button class="btn btn-sm btn-outline-success">Resume AI</button></form><?php endif; ?>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="6"><?= empty_state('fa-handshake-angle', 'Nothing here', 'When the AI cannot resolve a case it appears here with a summary.') ?></td></tr><?php endif; ?>
    </tbody></table></div></div>
</div>
<?php view('layout/footer'); ?>
