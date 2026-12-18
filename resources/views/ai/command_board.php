<?php
/** AI Employees → Task Board (Command Center tasks). @var array $f @var string $tab @var array $counts @var int $total @var int $page @var int $per @var array $tasks @var array $agents @var array $departments @var array $pool */
use App\Services\AiTaskCommandService as CMD;
require_once __DIR__ . '/_helpers.php';
view('layout/header', ['title' => $title, 'active' => $active, 'styles' => ['css/command-center.css']]);
$pages = max(1, (int)ceil($total / $per));
$qs = fn(array $over = []) => http_build_query(array_filter(array_merge([
    'status' => $tab === 'all' ? '' : $tab, 'q' => $f['q'] ?? '', 'agent' => $f['agent_id'] ?? '', 'department' => $f['department'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? '',
], $over), fn($v) => $v !== '' && $v !== null));
$filtered = (bool)array_diff_key($f, ['status' => 1]);
$meta = fn(array $c) => $c['pending_assignment'] ? ['Pending assignment', 'pending', 'fa-user-clock'] : [
    'draft' => ['Draft', 'draft', 'fa-file-pen'], 'queued' => ['Queued', 'queued', 'fa-hourglass-half'], 'running' => ['Running', 'running', 'fa-spinner'], 'awaiting_approval' => ['Awaiting approval', 'approval', 'fa-user-clock'],
    'completed' => ['Completed', 'done', 'fa-circle-check'], 'failed' => ['Failed', 'failed', 'fa-triangle-exclamation'], 'cancelled' => ['Cancelled', 'cancelled', 'fa-ban']][$c['status']];
$agentJson = json_encode(array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'department' => $a['department']], $pool));
$dt = fn($v) => $v ? fmt_datetime($v) : '—';
?>
<div class="page-pad int-page ep-page ai-page ai-board" data-board-agents="<?= e($agentJson) ?>">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-arrow-left"></i> AI Employees</a><span>/</span><span aria-current="page">Task Board</span></nav>
  <div class="ai-page-head"><div><h1 class="ai-h1">Task Board</h1><p class="text-muted mb-0">Every instruction given from the Command Center: where it is, who has it, what it produced and what went wrong.</p></div>
    <a class="btn btn-outline-secondary" href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-plus"></i> New task</a></div>

  <nav class="ai-board-tabs" aria-label="Task status">
    <?php foreach (CMD::TABS as $k => $label): ?>
      <a href="<?= url('/ai-employees/command-tasks?' . $qs(['status' => $k === 'all' ? '' : $k, 'page' => ''])) ?>" class="<?= $tab === $k ? 'is-active' : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($label) ?> <b><?= (int)$counts[$k] ?></b></a>
    <?php endforeach; ?>
  </nav>

  <form class="ai-filterbar" method="get" action="<?= url('/ai-employees/command-tasks') ?>" role="search" aria-label="Filter tasks">
    <input type="hidden" name="status" value="<?= e($tab === 'all' ? '' : $tab) ?>">
    <div class="ai-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" name="q" value="<?= e($f['q'] ?? '') ?>" class="form-control" placeholder="Search description, task ID or submitter…" aria-label="Search tasks"></div>
    <select name="agent" class="form-select" aria-label="AI employee"><option value="">All AI employees</option><?php foreach ($agents as $a): ?><option value="<?= (int)$a['id'] ?>"<?= (int)($f['agent_id'] ?? 0) === (int)$a['id'] ? ' selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select>
    <select name="department" class="form-select" aria-label="Department"><option value="">All departments</option><?php foreach ($departments as $d): ?><option value="<?= e($d['name']) ?>"<?= ($f['department'] ?? '') === $d['name'] ? ' selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select>
    <div class="ai-dates"><input type="date" name="from" value="<?= e($f['from'] ?? '') ?>" class="form-control" aria-label="Submitted from"><span>–</span><input type="date" name="to" value="<?= e($f['to'] ?? '') ?>" class="form-control" aria-label="Submitted to"></div>
    <div class="ai-filter-actions"><button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button><?php if ($filtered): ?><a class="btn btn-outline-secondary" href="<?= url('/ai-employees/command-tasks' . ($tab === 'all' ? '' : '?status=' . $tab)) ?>">Clear</a><?php endif; ?></div>
  </form>

  <div class="card ep-card">
    <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-table-list"></i></span>
      <div class="flex-grow-1"><div class="ep-ch-t"><?= number_format($total) ?> task<?= $total === 1 ? '' : 's' ?> · <?= e(CMD::TABS[$tab]) ?></div><div class="ep-ch-s">Newest first · open a task for its full detail and execution history</div></div></div>
    <?php if ($tasks): ?>
    <div class="table-responsive">
      <table class="table ai-tasktable ai-boardtable mb-0">
        <thead><tr><th>Task ID</th><th>Description</th><th>AI employee</th><th>Department</th><th>Submitted by</th><th>Submitted</th><th>Status</th><th>Started</th><th>Completed</th><th>Result / error</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($tasks as $c): [$lbl, $tone, $ic] = $meta($c); $href = url('/ai-employees/command-tasks/view?id=' . (int)$c['id']); ?>
          <tr>
            <td data-label="Task ID"><a href="<?= $href ?>" class="ai-board-id" title="<?= e($c['uuid']) ?>">#<?= (int)$c['id'] ?> <small><?= e(substr($c['uuid'], 0, 8)) ?></small></a></td>
            <td data-label="Description" class="ai-tt-title"><div class="text-truncate" style="max-width:280px"><?= e($c['instruction'] !== '' ? $c['instruction'] : 'Voice instruction') ?></div><small class="text-muted"><?= e(['text' => 'Text', 'voice' => 'Voice', 'mixed' => 'Text + voice'][$c['input_type']]) ?></small></td>
            <td data-label="AI employee"><?= $c['agent'] ? e($c['agent']['name']) : '<span class="text-muted">' . ($c['pending_assignment'] ? 'Not assigned' : 'Orchestrator') . '</span>' ?></td>
            <td data-label="Department"><?= $c['department'] ? e($c['department']) : '<span class="text-muted">—</span>' ?></td>
            <td data-label="Submitted by"><?= e($c['submitted_by'] ?: '—') ?></td>
            <td data-label="Submitted" class="text-nowrap"><?= e($dt($c['submitted_at'] ?: $c['created_at'])) ?></td>
            <td data-label="Status"><b class="ai-command-status tone-<?= $tone ?>"><i class="fa-solid <?= $ic ?><?= $tone === 'running' ? ' fa-spin' : '' ?>" aria-hidden="true"></i> <?= e($lbl) ?></b></td>
            <td data-label="Started" class="text-nowrap"><?= e($dt($c['started_at'])) ?></td>
            <td data-label="Completed" class="text-nowrap"><?= e($dt($c['finished_at'])) ?></td>
            <td data-label="Result / error" class="ai-board-res"><?php if ($c['status'] === 'completed' && $c['result']): ?><div class="text-truncate" style="max-width:240px"><?= e(mb_strimwidth($c['result'], 0, 140, '…')) ?></div>
              <?php elseif ($c['error']): ?><div class="text-truncate text-danger" style="max-width:240px"><?= e($c['error']) ?></div>
              <?php elseif ($c['info']): ?><small class="text-muted"><?= e(mb_strimwidth($c['info'], 0, 90, '…')) ?></small><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
            <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?= $href ?>">Details</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="ai-pager" aria-label="Pages"><span class="small text-muted">Page <?= $page ?> of <?= $pages ?></span>
      <div class="d-flex gap-2">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/command-tasks?' . $qs(['page' => $page - 1])) ?>"><i class="fa-solid fa-chevron-left"></i> Newer</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/command-tasks?' . $qs(['page' => $page + 1])) ?>">Older <i class="fa-solid fa-chevron-right"></i></a><?php endif; ?>
      </div></nav>
    <?php endif; ?>
    <?php elseif ($counts['all'] === 0): ?>
      <div class="card-body"><?= empty_state('fa-paper-plane', 'No tasks yet', 'Give your AI team an instruction from the Command Center. It will appear here with its status, owner, result and history.', '<a class="btn btn-sm btn-navy" href="' . url('/ai-employees') . '">Open the Command Center</a>') ?></div>
    <?php else: ?>
      <div class="card-body"><?= empty_state('fa-magnifying-glass', 'No tasks in ' . CMD::TABS[$tab], 'Try another tab, a shorter search or a wider date range.', '<a class="btn btn-sm btn-navy" href="' . url('/ai-employees/command-tasks') . '">Show all tasks</a>') ?></div>
    <?php endif; ?>
  </div>
</div>
<script src="<?= asset('js/command-board.js') ?>" defer></script>
<?php view('layout/footer'); ?>
