<?php view('layout/header', compact('title', 'active')); ?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>Dashboard</h1><div class="sub">Welcome back, <?= e(explode(' ', trim((string)(auth_user()['name'] ?? '')))[0]) ?> — here is what is happening in your inbox.</div></div>
    <a class="btn btn-success" href="<?= url('/inbox') ?>"><i class="fa-solid fa-comments me-2"></i>Open inbox</a>
  </div>
  <?php $cards = [
        ['Total conversations', $stats['total'], 'fa-comments', '/inbox?filter=all', 'navy', null],
        ['Open', $stats['open'], 'fa-folder-open', null, 'green', null],
        ['Pending', $stats['pending'], 'fa-hourglass-half', null, 'gold', null],
        ['Resolved', $stats['resolved'], 'fa-circle-check', '/inbox?filter=closed', 'green', null],
        ['Unassigned', $stats['unassigned'], 'fa-user-minus', '/inbox?filter=unassigned', 'gold', 'not resolved, nobody assigned'],
        ['Unread conversations', $stats['unread'], 'fa-envelope', '/inbox?filter=unread', 'gold', $stats['unread_messages'] . ' unread message' . ($stats['unread_messages'] === 1 ? '' : 's')],
        ['Failed to send (24h)', $stats['failed'], 'fa-triangle-exclamation', null, 'red', $stats['failed_total'] . ' failed in total'],
        ['Received today', $stats['in_today'], 'fa-inbox', null, 'green', null],
        ['Sent today', $stats['out_today'], 'fa-arrow-up-from-bracket', null, 'navy', null],
  ]; if ($pwPending !== null && $pwPending > 0) $cards[] = ['Must change password', $pwPending, 'fa-key', '/agents?tab=passwords', 'gold', 'accounts still on a temporary password']; ?>
  <div class="row g-3 mb-4">
    <?php foreach ($cards as [$label, $val, $icon, $href, $tone, $note]): ?>
      <div class="col-6 col-md-4 col-xl-2"><?= $href ? '<a class="stat-link" href="' . url($href) . '">' : '<div class="stat-link">' ?>
        <div class="card stat-card tone-<?= $tone ?> h-100"><div class="card-body">
          <span class="stat-ic"><i class="fa-solid <?= $icon ?>"></i></span>
          <div class="stat-num"><?= (int)$val ?></div>
          <div class="stat-label"><?= e($label) ?></div>
          <?php if ($note): ?><div class="text-muted small"><?= e((string)$note) ?></div><?php endif; ?>
        </div></div><?= $href ? '</a>' : '</div>' ?></div>
    <?php endforeach; ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="stat-link"><div class="card stat-card tone-navy h-100"><div class="card-body">
      <span class="stat-ic"><i class="fa-solid fa-stopwatch"></i></span>
      <?php if ($stats['frt_seconds'] !== null): ?>
        <div class="stat-num" style="font-size:1.5rem"><?= e(\App\Services\SupportDashboardService::duration($stats['frt_seconds'])) ?></div>
        <div class="stat-label">Avg first response</div>
        <div class="text-muted small">human replies · last <?= \App\Services\SupportDashboardService::RESPONSE_DAYS ?> days · <?= (int)$stats['frt_samples'] ?> chat<?= $stats['frt_samples'] === 1 ? '' : 's' ?></div>
      <?php else: ?>
        <div class="stat-num" style="font-size:1.5rem">—</div>
        <div class="stat-label">Avg first response</div>
        <div class="text-muted small">no answered chats in the last <?= \App\Services\SupportDashboardService::RESPONSE_DAYS ?> days</div>
      <?php endif; ?>
    </div></div></div></div>
  </div>
  <div class="row g-3">
    <div class="col-lg-7"><div class="card"><div class="card-header">By number</div>
      <div class="table-responsive"><table class="table mb-0 align-middle"><thead><tr><th>Number</th><th class="text-end">Open</th><th class="text-end">Pending</th><th class="text-end">Unread chats</th></tr></thead><tbody>
      <?php foreach ($perChannel as $c): ?>
        <tr><td><span class="dot" style="background:<?= e($c['color']) ?>"></span> <?= e($c['name']) ?> <span class="text-muted small"><?= e($c['display_phone']) ?></span></td>
            <td class="text-end"><?= (int)$c['open_count'] ?></td><td class="text-end"><?= (int)$c['pending_count'] ?></td><td class="text-end"><?= (int)$c['unread'] ?></td></tr>
      <?php endforeach; if (!$perChannel): ?><tr><td colspan="4"><?= empty_state('fa-mobile-screen', 'No numbers available', 'Connect a WhatsApp number or ask an admin to grant you access.') ?></td></tr><?php endif; ?>
      </tbody></table></div></div></div>
    <?php if ($perAgent): ?>
    <div class="col-lg-5"><div class="card"><div class="card-header">Conversations per agent</div>
      <div class="table-responsive"><table class="table mb-0 align-middle"><thead><tr><th>Agent</th><th class="text-end">Open</th><th class="text-end">Pending</th><th class="text-end">Resolved</th><th class="text-end">Unread</th></tr></thead><tbody>
      <?php foreach ($perAgent as $a): ?><tr><td><?= e($a['name']) ?></td><td class="text-end"><?= $a['open_c'] ?></td><td class="text-end"><?= $a['pending_c'] ?></td><td class="text-end"><?= $a['resolved_c'] ?></td><td class="text-end"><?= $a['unread_c'] ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div></div>
    <?php endif; ?>
  </div>
</div>
<?php view('layout/footer'); ?>
