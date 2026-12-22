<?php
/** Live part of AI Employees (re-rendered every few seconds). @var array $agents @var array $board @var array $events @var array $daily @var array $counts @var array $summary @var bool $manage */
require_once __DIR__ . '/_helpers.php';
$cols = [
    'running' => ['Running', 'fa-bolt', 'run', $counts['running']],
    'needs_approval' => ['Needs approval', 'fa-user-check', 'warn', $counts['approval']],
    'queued' => ['Queued', 'fa-hourglass-half', 'off', $counts['queued']],
    'completed' => ['Completed', 'fa-circle-check', 'ok', null],
    'failed' => ['Failed / cancelled', 'fa-triangle-exclamation', 'bad', null],
];
?>
<?php $S = $summary; $n = fn(int $v) => number_format($v); ?>
<?php view('ai/_command_center', ['manage' => $manage, 'agents' => $agents, 'departments' => $departments]); ?>

<?php $O = \App\Services\AiAgentService::opsSummary($agents); $now = time(); ?>
<div class="ai-live-bar" data-live-status data-server-time="<?= $now ?>" role="status" aria-live="off"><span class="ai-live-dot" aria-hidden="true"></span><span data-live-text>Data as of <?= e(date('H:i:s', $now)) ?> · refreshing…</span></div>
<div class="ep-kpis ai-kpis" aria-label="AI Employees overview">
  <div class="ep-kpi ai-kpi" data-kpi="total"><span class="ic navy"><i class="fa-solid fa-robot"></i></span><div><b><?= $n($S['agents']) ?></b><span>Total AI agents</span><em><?= $S['planned'] ?> planned · <?= $S['paused'] ?> paused</em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="active"><span class="ic green"><i class="fa-solid fa-user-check"></i></span><div><b><?= $n($S['active']) ?></b><span>Active agents</span><em>switched on · <?= $S['working_agents'] ?> working now</em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="available"><span class="ic green"><i class="fa-solid fa-circle-check"></i></span><div><b><?= $n($O['available']) ?></b><span>Available agents</span><em>free to take work</em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="busy"><span class="ic <?= $O['busy'] ? 'blue' : 'navy' ?>"><i class="fa-solid fa-gears"></i></span><div><b><?= $n($O['busy']) ?></b><span>Busy agents</span><em>running or awaiting approval</em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="running"><span class="ic <?= $S['running'] ? 'blue' : 'navy' ?>"><i class="fa-solid fa-bolt"></i></span><div><b><?= $n($S['running']) ?></b><span>Running tasks</span><em><?= $S['running'] ? 'In progress now' : 'Nothing running' ?></em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="completed"><span class="ic green"><i class="fa-solid fa-circle-check"></i></span><div><b><?= $n($S['completed']) ?></b><span>Completed tasks</span><em><?= $n($S['completed_today']) ?> today<?= $S['rate7'] !== null ? ' · ' . $S['rate7'] . '% success (7 d)' : '' ?></em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="failed"><span class="ic <?= $S['failed'] ? 'red' : 'navy' ?>"><i class="fa-solid fa-triangle-exclamation"></i></span><div><b<?= $S['failed'] ? ' class="text-danger"' : '' ?>><?= $n($S['failed']) ?></b><span>Failed tasks</span><em><?= $n($S['failed_today']) ?> today<?= $S['cmd_failed'] ? ' · ' . $n($S['cmd_failed']) . ' not delivered' : '' ?></em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="approvals"><span class="ic <?= $S['approval'] ? 'gold' : 'navy' ?>"><i class="fa-solid fa-user-clock"></i></span><div><b><?= $n($S['approval']) ?></b><span>Pending approvals</span><em><?= $S['approval'] ? 'waiting for a person' : 'none waiting' ?></em></div></div>
  <div class="ep-kpi ai-kpi" data-kpi="pending"><span class="ic navy"><i class="fa-solid fa-hourglass-half"></i></span><div><b><?= $n($S['pending']) ?></b><span>Pending tasks</span><em><?= $n($S['queued']) ?> queued · <?= $n($S['approval']) ?> to approve<?= $S['pending_assignment'] ? ' · ' . $n($S['pending_assignment']) . ' unassigned' : '' ?></em></div></div>
</div>
<div class="ai-ops-strip" role="group" aria-label="Agent availability" id="aiOpsStrip">
  <span class="ai-ops-title">Agent availability</span>
  <?php foreach ([['enabled', 'Enabled', 'switched on'], ['connected', 'Connected', 'link confirmed'], ['available', 'Available', 'free to take work'], ['busy', 'Busy', 'running / awaiting approval'], ['offline', 'Offline', 'no link'], ['error', 'Error', 'misconfigured or last task failed'], ['disabled', 'Disabled', 'planned or paused']] as [$k, $l, $h]): ?>
    <button type="button" class="ai-ops-chip ops-<?= $k ?><?= $O[$k] ? '' : ' is-zero' ?>" data-ops-count="<?= $k ?>" data-ops-filter="<?= $k ?>" aria-pressed="false" title="<?= e($h) ?> — click to show only these agents"><b><?= (int)$O[$k] ?></b> <?= e($l) ?></button>
  <?php endforeach; ?>
  <small class="ai-ops-note">“Connected” needs proof: a report from the agent within 24 h, or (built-in agents) a configured integration. Switched on is not the same as connected. Click a status to list only those agents; click it again to show everyone.</small>
</div>

<!-- departments -->
<div class="int-section-title"><span>Departments</span><small><?= count($departments) ?></small></div>
<div class="ai-depts">
  <?php foreach ($departments as $dp): [$dl, $dt, $di] = ['active' => ['Active', 'ok', 'fa-circle-check'], 'planned' => ['Planned', 'plan', 'fa-calendar'], 'locked' => ['Planned', 'plan', 'fa-lock']][$dp['state']]; ?>
  <a class="ai-dept-card state-<?= e($dp['state']) ?>" href="<?= url('/ai-employees/department?slug=' . urlencode($dp['slug'])) ?>" style="--c:<?= e($dp['color']) ?>">
    <span class="ai-dept-ic"><i class="fa-solid <?= e($dp['icon']) ?>"></i></span>
    <span class="min-w-0 flex-grow-1">
      <b><?= e($dp['name']) ?></b>
      <span class="ai-dept-meta"><span class="ai-state tone-<?= $dt ?>"<?= $dp['locked'] ? ' title="Needs integrations that are not built yet"' : '' ?>><i class="fa-solid <?= $di ?>"></i><?= $dl ?></span><small><?= (int)$dp['agents'] ?> agent<?= (int)$dp['agents'] === 1 ? '' : 's' ?> · <?= (int)$dp['active'] ?> active</small></span>
    </span>
  </a>
  <?php endforeach; ?>
</div>

<!-- the team -->
<?php $team = array_values(array_filter($agents, fn($x) => $x['status'] !== 'planned')); $planned = array_values(array_filter($agents, fn($x) => $x['status'] === 'planned'));
$stateCount = array_count_values(array_column($agents, 'state'));
$chips = ['' => ['All', count($agents)], 'working' => ['Working', $stateCount['working'] ?? 0], 'approval' => ['Needs approval', $stateCount['approval'] ?? 0], 'queued' => ['Queued', $stateCount['queued'] ?? 0],
    'idle' => ['Idle', $stateCount['idle'] ?? 0], 'error' => ['Last task failed', $stateCount['error'] ?? 0], 'paused' => ['Paused', $stateCount['paused'] ?? 0], 'planned' => ['Planned', $stateCount['planned'] ?? 0]]; ?>
<div class="ai-agent-filter" role="search" aria-label="Find AI employees">
  <div class="ai-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" class="form-control" id="aiAgentQ" placeholder="Search AI employees by name, role, department or model…" aria-label="Search AI employees"></div>
  <select class="form-select" id="aiAgentDept" aria-label="Department"><option value="">All departments</option><?php foreach ($departments as $dp): ?><option value="<?= e($dp['name']) ?>"><?= e($dp['name']) ?></option><?php endforeach; ?></select>
  <div class="ai-ev-filters ai-state-chips" role="toolbar" aria-label="Status">
    <?php foreach ($chips as $k => [$l, $n]): if ($k !== '' && !$n) continue; ?><button type="button" class="ai-ev-chip<?= $k === '' ? ' active' : '' ?>" data-agent-state="<?= e($k) ?>" aria-pressed="<?= $k === '' ? 'true' : 'false' ?>"><?= e($l) ?><b><?= (int)$n ?></b></button><?php endforeach; ?>
  </div>
</div>
<div class="ai-agent-none card ep-card" hidden><div class="card-body"><?= empty_state('fa-magnifying-glass', 'No AI employee matches', 'Try another name, department or status.', '<button type="button" class="btn btn-sm btn-primary" data-agent-clear>Show everyone</button>') ?></div></div>
<div class="int-section-title" data-agent-section><span>Your AI team</span><small><?= count($team) ?></small></div>
<div class="ai-team" data-agent-section>
  <?php foreach ($team as $a) echo ai_agent_card($a, $manage); ?>
  <?php if ($manage): ?>
  <button type="button" class="ai-agent ai-agent-add" data-bs-toggle="modal" data-bs-target="#aiAgentModal" data-mode="new">
    <span class="ai-add-ic"><i class="fa-solid fa-plus"></i></span>
    <b>Hire an AI employee</b>
    <small>Content planner, social media manager, researcher… any n8n workflow can report its work here.</small>
  </button>
  <?php endif; ?>
</div>

<?php if ($planned): ?>
<details class="ai-planned" open data-agent-section>
  <summary class="int-section-title mt-4"><span>Planned AI employees</span><small><?= count($planned) ?></small><em>Not active or connected yet — activate one when its workflow is ready</em><i class="fa-solid fa-chevron-down"></i></summary>
  <div class="ai-team ai-team-planned">
    <?php foreach ($planned as $a) echo ai_agent_card($a, $manage); ?>
  </div>
</details>
<?php endif; ?>

<!-- task board -->
<div class="int-section-title mt-4"><span>Task board</span><a class="ai-section-link" href="<?= url('/ai-employees/tasks') ?>">Search all tasks <i class="fa-solid fa-arrow-right"></i></a></div>
<div class="ai-board">
  <?php foreach ($cols as $k => [$lbl, $ic, $tone, $n]): $items = $board[$k]; ?>
  <section class="ai-col tone-<?= $tone ?>" aria-label="<?= e($lbl) ?>">
    <header><i class="fa-solid <?= $ic ?>"></i><span><?= $lbl ?></span><b><?= $n ?? count($items) ?></b></header>
    <div class="ai-col-body">
      <?php foreach ($items as $t) echo ai_task_card($t, $manage); ?>
      <?php if (!$items): ?><div class="ai-col-empty"><?= ['running' => 'Nobody is working right now', 'needs_approval' => 'Nothing waiting for you', 'queued' => 'Queue is empty', 'completed' => 'No finished tasks yet', 'failed' => 'No failures 🎉'][$k] ?></div><?php endif; ?>
    </div>
  </section>
  <?php endforeach; ?>
</div>

<?php
$groups = ['all' => ['All', null], 'received' => ['Received', ['received']], 'started' => ['Started', ['started']], 'response' => ['Responses', ['response']],
    'completed' => ['Completed', ['completed']], 'escalated' => ['Escalations', ['escalated']], 'error' => ['Errors', ['error']]];
$kindCount = array_count_values(array_column($events, 'kind'));
?>
<!-- activity -->
<div class="int-section-title mt-4"><span>Agent activity</span></div>
<div class="card ep-card ai-activity">
  <div class="card-header ep-ch">
    <span class="ep-ch-ic"><i class="fa-solid fa-wave-square"></i></span>
    <div class="min-w-0"><div class="ep-ch-t">What your AI team is doing</div><div class="ep-ch-s">Real events from n8n and the inbox — newest first, with time and execution status</div></div>
  </div>
  <div class="ai-ev-filters" role="toolbar" aria-label="Filter activity">
    <?php foreach ($groups as $g => [$gl, $kinds]): $n = $kinds === null ? count($events) : array_sum(array_map(fn($k) => $kindCount[$k] ?? 0, $kinds)); ?>
      <button type="button" class="ai-ev-chip<?= $g === 'all' ? ' active' : '' ?>" data-filter="<?= $g ?>" aria-pressed="<?= $g === 'all' ? 'true' : 'false' ?>"><?= $gl ?><b><?= $n ?></b></button>
    <?php endforeach; ?>
  </div>
  <ol class="ai-evs">
    <?php foreach ($events as $ev) echo ai_event_row($ev, true, $manage); ?>
    <li class="ai-ev-empty"<?= $events ? ' hidden' : '' ?>><i class="fa-regular fa-moon"></i> <span data-all="Activity appears here as soon as an AI employee receives its first task." data-none="No events of this type in the latest <?= count($events) ?>."><?= $events ? '' : 'Activity appears here as soon as an AI employee receives its first task.' ?></span></li>
  </ol>
</div>

<!-- performance -->
<div class="card ep-card mt-3">
  <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-chart-column"></i></span><div><div class="ep-ch-t">Team performance</div><div class="ep-ch-s">Finished tasks per day, last 7 days</div></div></div>
  <div class="card-body">
    <div class="row g-4 align-items-center">
      <div class="col-12 col-xl-6"><?php if (array_sum(array_column($daily, 'ok')) + array_sum(array_column($daily, 'fail')) > 0): ?><div class="ai-chart-wrap"><canvas id="aiChart" data-days='<?= e(json_encode(array_map(fn($d) => date('D j', strtotime($d)), array_keys($daily)))) ?>' data-ok='<?= e(json_encode(array_column(array_values($daily), 'ok'))) ?>' data-fail='<?= e(json_encode(array_column(array_values($daily), 'fail'))) ?>' aria-label="Completed and failed tasks per day"></canvas></div><?php else: ?><?= empty_state('fa-chart-column', 'No finished tasks in the last 7 days', 'The chart fills in as AI employees complete or fail tasks.') ?><?php endif; ?></div>
      <div class="col-12 col-xl-6"><div class="table-responsive"><table class="table ai-perf mb-0">
          <thead><tr><th>AI employee</th><th class="text-end">Done · 7d</th><th class="text-end">Failed · 7d</th><th>Success</th><th class="text-end">Avg. time</th></tr></thead><tbody>
          <?php foreach ($agents as $a): if ($a['status'] === 'planned') continue; $s = $a['stats']; ?>
            <tr><td><a href="<?= url('/ai-employees/view?id=' . (int)$a['id']) ?>" class="d-flex align-items-center gap-2 text-decoration-none"><?= ai_avatar($a, 'xs') ?><span class="text-truncate fw-semibold" style="color:var(--navy)"><?= e($a['name']) ?></span></a></td>
              <td class="text-end"><?= $s['ok7'] ?></td><td class="text-end <?= $s['fail7'] ? 'text-danger' : '' ?>"><?= $s['fail7'] ?></td>
              <td><?php if ($s['rate'] !== null): ?><div class="ai-rate"><div class="ai-bar slim"><span style="width:<?= $s['rate'] ?>%;background:<?= $s['rate'] >= 90 ? '#16A34A' : ($s['rate'] >= 70 ? '#E7A410' : '#DC2626') ?>"></span></div><b><?= $s['rate'] ?>%</b></div><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
              <td class="text-end"><?= e(ai_dur($s['avg_ms'])) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
  </div>
</div>
