<?php
/** One AI employee. @var array $a @var array $tasks @var int $total @var int $page @var int $per @var string $status @var array $events @var array $daily @var bool $manage @var string $apiUrl */
require_once __DIR__ . '/_helpers.php';
view('layout/header', compact('title', 'active'));
[$stLbl, $stTone] = ai_state_meta($a['state']); [$cTone, $cLbl] = $a['connection']; $s = $a['stats'];
$resp = array_values(array_filter(array_map('trim', explode("\n", (string)$a['responsibilities']))));
$pages = max(1, (int)ceil($total / $per));
$example = json_encode(['agent' => $a['slug'], 'external_id' => '{{ $execution.id }}', 'execution_id' => '{{ $execution.id }}', 'workflow_id' => '{{ $workflow.id }}', 'title' => 'Plan next week\'s posts', 'kind' => 'content', 'status' => 'needs_approval', 'progress' => 90,
    'input' => 'Topic: admissions open', 'output' => "Mon: …\nWed: …\nFri: …"], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$agentJson = ['id' => (int)$a['id'], 'name' => $a['name'], 'role' => $a['role'], 'department' => $a['department'], 'description' => $a['description'], 'responsibilities' => $a['responsibilities'], 'icon' => $a['icon'], 'color' => $a['color'],
    'platform' => $a['platform'], 'model' => $a['model'], 'workflow_url' => $a['workflow_url'], 'has_callback' => !empty($a['callback_enc']), 'status' => $a['status'], 'source' => $a['source']];
?>
<div class="page-pad int-page ep-page ai-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-arrow-left"></i> AI Employees</a><span>/</span><span aria-current="page"><?= e($a['name']) ?></span></nav>

  <section class="ep-hero ai-hero ai-profile" style="--c:<?= e($a['color']) ?>">
    <div class="ep-hero-main">
      <span class="ai-ava-wrap"><?= ai_avatar($a, 'xl') ?><span class="ai-dot tone-<?= $stTone ?>"></span></span>
      <div class="min-w-0">
        <div class="ai-dept on-dark"><?= e($a['department'] ?: 'General') ?></div>
        <div class="d-flex align-items-center flex-wrap gap-2"><h1><?= e($a['name']) ?></h1><span class="ai-state on-dark tone-<?= $stTone ?>"><?php if ($a['state'] === 'working'): ?><span class="ai-eq"><i></i><i></i><i></i></span><?php endif; ?><?= $stLbl ?></span></div>
        <p class="mb-2"><?= e($a['role']) ?><?= $a['description'] ? ' — ' . e($a['description']) : '' ?></p>
        <div class="ep-hero-meta">
          <span><i class="fa-solid fa-diagram-project"></i><?= e(ai_platform($a['platform'])) ?></span>
          <?php if ($a['model']): ?><span><i class="fa-solid fa-microchip"></i><?= e($a['model']) ?></span><?php endif; ?>
          <span><i class="fa-solid fa-plug"></i><?= e($cLbl) ?></span>
          <span title="<?= e($a['ops']['reason']) ?>"><i class="fa-solid fa-signal"></i><?= $a['ops']['enabled'] ? 'Enabled' : 'Not enabled' ?> · <?= e($a['ops']['label']) ?></span>
          <span><i class="fa-solid fa-list-check"></i><?= (int)$a['ops']['assigned'] ?> assigned · <?= (int)$a['ops']['completed'] ?> completed · <?= (int)$a['ops']['failed'] ?> failed</span>
          <span><i class="fa-regular fa-clock"></i>Last active <?= e(ai_ago($a['last_active'])) ?></span>
        </div>
      </div>
    </div>
    <div class="ep-hero-actions">
      <?php if ($a['workflow_url']): ?><a class="btn btn-hero" href="<?= e($a['workflow_url']) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square"></i> Open workflow</a><?php endif; ?>
      <?php if ($manage): ?>
        <button type="button" class="btn btn-hero" data-bs-toggle="modal" data-bs-target="#aiAgentModal" data-mode="edit" data-agent='<?= e(json_encode($agentJson)) ?>'><i class="fa-solid fa-pen"></i> Edit</button>
        <?php $tg = ['active' => ['Pause', 'fa-pause', ''], 'paused' => ['Resume', 'fa-play', 'btn-hero-gold'], 'planned' => ['Activate', 'fa-power-off', 'btn-hero-gold']][$a['status']] ?? ['Pause', 'fa-pause', '']; ?>
        <?php if ($a['status'] === 'planned' && $a['dept_locked']): ?>
        <span class="btn btn-hero disabled" aria-disabled="true" title="The <?= e($a['department']) ?> department needs its integrations first"><i class="fa-solid fa-lock"></i> Needs integration</span>
        <?php else: ?>
        <form method="post" action="<?= url('/ai-employees/toggle') ?>" class="m-0"<?= $a['status'] === 'planned' ? ' data-confirm-title="Activate ' . e($a['name']) . '?" data-confirm-ok="Activate" data-confirm="Only do this once its n8n workflow is ready. It will then count as an active agent and n8n can report its tasks."' : '' ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="back" value="view">
          <button class="btn btn-hero <?= $tg[2] ?>"><i class="fa-solid <?= $tg[1] ?>"></i> <?= $tg[0] ?></button></form>
        <?php endif; ?>
        <?php if (($a['source'] ?? '') === 'n8n_reply' && can('automation.manage')): ?><a class="btn btn-hero" href="<?= url('/ai-employees/csr') ?>"><i class="fa-solid fa-book-open"></i> Knowledge</a><?php endif; ?>
        <?php if (!$a['source']): ?>
        <form method="post" action="<?= url('/ai-employees/delete') ?>" class="m-0" data-confirm="<?= e($a['name']) ?> and its whole task history are removed." data-confirm-title="Remove AI employee?" data-confirm-ok="Remove"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <button class="btn btn-hero" aria-label="Remove"><i class="fa-regular fa-trash-can"></i></button></form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>

  <?php if (($a['source'] ?? '') === 'rules' && \App\Services\RulesAssistantService::agent()): $ready = \App\Services\RulesAssistantService::readiness(); $chList = \App\Services\RulesAssistantService::channels(); $agent = \App\Services\RulesAssistantService::agent(); $backTo = 'view'; include dirname(__DIR__) . '/automation/_assignment.php'; endif; ?>
  <?php if (empty($a['source']) && ($a['platform'] ?? '') !== 'builtin'): $hh = \App\Services\AiAgentService::latestHealth((int)$a['id']); $hreq = \App\Services\AiAgentService::healthRequired($a); ?>
  <section class="ai-board-card mb-3" aria-labelledby="hRep"><h2 id="hRep">Health report</h2>
    <?php if (!$hh): ?><p class="small mb-2"><strong>No health report received yet.</strong> <?= $hreq ? 'This agent is shown as Connected only after n8n sends a verified, passing report.' : 'Optional for this agent.' ?></p>
    <?php else: $hc = json_decode((string)$hh['checks'], true) ?: []; ?>
      <p class="small mb-2"><span class="badge <?= (int)$hh['ok'] ? 'text-bg-success' : 'text-bg-danger' ?>"><?= (int)$hh['ok'] ? 'Passing' : 'Failing' ?></span>
        last report <?= e(fmt_datetime($hh['reported_at'])) ?><?= $hh['version'] ? ' · workflow ' . e($hh['version']) : '' ?><?= $hh['execution_id'] ? ' · execution ' . e($hh['execution_id']) : '' ?></p>
      <ul class="list-unstyled small mb-2"><?php foreach ($hc as $ck => $okv): $lbl = \App\Services\AiAgentService::HEALTH_CHECKS[$ck] ?? \App\Services\AiAgentService::HEALTH_SERVER_CHECKS[$ck] ?? $ck; ?>
        <li><?= $okv ? '✅' : '❌' ?> <?= e($lbl) ?><?= isset(\App\Services\AiAgentService::HEALTH_SERVER_CHECKS[$ck]) ? ' <span class="text-muted">(checked by the server)</span>' : '' ?></li><?php endforeach; ?></ul>
      <?php if ($hh['detail']): ?><p class="small text-muted mb-2"><?= e($hh['detail']) ?></p><?php endif; ?>
    <?php endif; ?>
    <details class="small"><summary>What n8n must send (every 15–60 minutes, valid for 6 hours)</summary>
      <pre class="mb-0"><?= e(json_encode(['agent' => $a['slug'], 'action' => 'health', 'agent_id' => (int)$a['id'], 'execution_id' => '{{ $execution.id }}', 'version' => 'v1',
        'checks' => ['workflow_active' => true, 'whatsapp_mapped' => true, 'takeover_respected' => true, 'duplicate_guard' => true, 'callback_ok' => true]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
      <div class="text-muted">Send it to the same URL and with the same header as task reports. Only an explicit <code>true</code> counts. The server also checks the agent id, that the agent is on, and that a number is set to AI mode.</div></details>
  </section>
  <?php endif; ?>

  <div class="ep-kpis ai-kpis">
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-list-check"></i></span><div><b><?= $s['today'] ?></b><span>Tasks today</span></div></div>
    <div class="ep-kpi"><span class="ic green"><i class="fa-solid fa-circle-check"></i></span><div><b><?= number_format($s['ok_total']) ?></b><span>Completed tasks</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $s['fail_total'] ? 'red' : 'navy' ?>"><i class="fa-solid fa-triangle-exclamation"></i></span><div><b><?= number_format($s['fail_total']) ?></b><span>Failed tasks</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $s['rate'] === null || $s['rate'] >= 90 ? 'green' : 'gold' ?>"><i class="fa-solid fa-chart-line"></i></span><div><b><?= $s['rate'] === null ? '—' : $s['rate'] . '%' ?></b><span>Success rate · 7 days</span></div></div>
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-stopwatch"></i></span><div><b><?= e(ai_dur($s['avg_ms'])) ?></b><span>Average task time</span></div></div>
    <div class="ep-kpi"><span class="ic navy"><i class="fa-regular fa-clock"></i></span><div><b class="sm"><?= e(ai_ago($a['last_active'])) ?></b><span>Last active</span></div></div>
  </div>

  <div class="row g-3">
    <div class="col-12 col-xl-8 order-2 order-xl-1">
      <?php if ($a['current']): $cur = $a['current']; ?>
      <div class="ai-now-card mb-3" data-task="<?= (int)$cur['id'] ?>" role="button" tabindex="0">
        <div class="ai-now-label"><?= $cur['status'] === 'running' ? 'Working on now' : 'Next up' ?></div>
        <div class="ai-now-title-lg"><?= e($cur['title']) ?></div>
        <?= ai_progress($cur, $a['source']) ?>
      </div>
      <?php endif; ?>

      <div class="card ep-card mb-3">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-clock-rotate-left"></i></span><div><div class="ep-ch-t">Execution history</div><div class="ep-ch-s"><?= $total ?> task<?= $total === 1 ? '' : 's' ?><?= $status ? ' · ' . e(ai_status_meta($status)[0]) : '' ?></div></div></div>
        <form class="ai-hist-search" method="get" action="<?= url('/ai-employees/view') ?>" role="search"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
          <div class="ai-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="Search this employee's tasks…" aria-label="Search task history" maxlength="100"></div>
          <?php if ($q !== ''): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/view?' . http_build_query(array_filter(['id' => $a['id'], 'status' => $status]))) ?>">Clear</a><?php endif; ?>
          <a class="btn btn-sm btn-light" href="<?= url('/ai-employees/tasks?agent=' . (int)$a['id']) ?>">All filters <i class="fa-solid fa-arrow-right"></i></a></form>
        <div class="ai-tabs" role="tablist">
          <?php foreach (['' => 'All', 'running' => 'Running', 'needs_approval' => 'Approval', 'queued' => 'Queued', 'completed' => 'Completed', 'failed' => 'Failed', 'cancelled' => 'Cancelled'] as $k => $l): ?>
            <a href="<?= url('/ai-employees/view?' . http_build_query(array_filter(['id' => $a['id'], 'status' => $k, 'q' => $q]))) ?>" class="<?= $status === $k ? 'active' : '' ?>" role="tab" aria-selected="<?= $status === $k ? 'true' : 'false' ?>"><?= $l ?></a>
          <?php endforeach; ?>
        </div>
        <div class="table-responsive"><table class="table align-middle ai-hist mb-0">
          <thead><tr><th>Task</th><th>Status</th><th class="d-none d-md-table-cell">Customer</th><th class="text-end d-none d-sm-table-cell">Duration</th><th class="text-end">When</th></tr></thead><tbody>
          <?php foreach ($tasks as $t): [$lbl, $tone, $ic] = ai_status_meta($t['status']); ?>
            <tr data-task="<?= (int)$t['id'] ?>" role="button" tabindex="0">
              <td class="ai-hist-title"><div class="text-truncate fw-semibold"><?= e($t['title']) ?></div><?php if ($manage && $t['error'] && in_array($t['status'], ['failed', 'cancelled'], true)): ?><div class="small text-danger text-truncate"><?= e($t['error']) ?></div><?php elseif ($manage && $t['output']): ?><div class="small text-muted text-truncate"><?= e(mb_strimwidth((string)$t['output'], 0, 120, '…')) ?></div><?php endif; ?></td>
              <td><span class="ai-status tone-<?= $tone ?>"><i class="fa-solid <?= $ic ?>"></i> <?= $lbl ?></span></td>
              <td class="d-none d-md-table-cell small"><?= ($t['contact_name'] || $t['wa_id']) ? e($t['contact_name'] ?: '+' . $t['wa_id']) : '<span class="text-muted">—</span>' ?></td>
              <td class="text-end d-none d-sm-table-cell small"><?= e(ai_dur($t['duration_ms'] !== null ? (int)$t['duration_ms'] : null)) ?></td>
              <td class="text-end small text-nowrap" title="<?= e(fmt_datetime($t['created_at'])) ?>"><?= e(ai_ago($t['updated_at'] ?? $t['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$tasks): ?><tr><td colspan="5"><?= $q !== '' || $status
              ? empty_state('fa-magnifying-glass', 'No tasks match', 'Nothing in this employee’s history matches ' . ($q !== '' ? '“' . $q . '”' : 'this status') . '.', '<a class="btn btn-sm btn-outline-secondary" href="' . url('/ai-employees/view?id=' . (int)$a['id']) . '">Show all tasks</a>')
              : ($a['status'] === 'planned' ? empty_state('fa-calendar', 'Planned role — no tasks yet', 'Tasks appear once this employee is activated and its workflow reports work.')
              : empty_state('fa-list-check', 'No tasks here yet', $a['source'] ? 'Tasks appear automatically as soon as this automation runs.' : 'Send the first task from n8n (see "Connect from n8n").')) ?></td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if ($pages > 1): ?>
        <div class="ep-foot d-flex justify-content-between align-items-center"><span class="small text-muted">Page <?= $page ?> of <?= $pages ?></span>
          <div class="d-flex gap-2">
            <?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/view?' . http_build_query(array_filter(['id' => $a['id'], 'status' => $status, 'q' => $q, 'page' => $page - 1]))) ?>"><i class="fa-solid fa-chevron-left"></i> Newer</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/view?' . http_build_query(array_filter(['id' => $a['id'], 'status' => $status, 'q' => $q, 'page' => $page + 1]))) ?>">Older <i class="fa-solid fa-chevron-right"></i></a><?php endif; ?>
          </div></div>
        <?php endif; ?>
      </div>

      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-chart-column"></i></span><div><div class="ep-ch-t">Performance</div><div class="ep-ch-s">Finished tasks per day, last 7 days</div></div></div>
        <div class="card-body"><?php if (array_sum(array_column($daily, 'ok')) + array_sum(array_column($daily, 'fail')) > 0): ?><div class="ai-chart-wrap"><canvas id="aiChart" data-days='<?= e(json_encode(array_map(fn($d) => date('D j', strtotime($d)), array_keys($daily)))) ?>' data-ok='<?= e(json_encode(array_column(array_values($daily), 'ok'))) ?>' data-fail='<?= e(json_encode(array_column(array_values($daily), 'fail'))) ?>'></canvas></div><?php else: ?><?= empty_state('fa-chart-column', 'No finished tasks in the last 7 days', 'The chart fills in as AI employees complete or fail tasks.') ?><?php endif; ?></div>
      </div>
    </div>

    <div class="col-12 col-xl-4 order-1 order-xl-2">
      <div class="ep-side">
        <div class="card ep-card mb-3">
          <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-briefcase"></i></span><div><div class="ep-ch-t">Responsibilities</div><div class="ep-ch-s">What this employee is trusted with</div></div></div>
          <?php if ($resp): ?><ul class="ai-resp"><?php foreach ($resp as $r): ?><li><i class="fa-solid fa-check"></i><span><?= e($r) ?></span></li><?php endforeach; ?></ul>
          <?php else: ?><div class="card-body small text-muted">No responsibilities written yet.<?= $manage ? ' Use Edit to add them.' : '' ?></div><?php endif; ?>
        </div>

        <?php if (!$a['source'] && $manage): ?>
        <div class="card ep-card mb-3">
          <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-plug"></i></span><div><div class="ep-ch-t">Connect from n8n</div><div class="ep-ch-s">HTTP Request node → POST</div></div></div>
          <div class="card-body">
            <?php if ($a['status'] === 'planned'): ?><div class="alert alert-warning small py-2 mb-3"><i class="fa-regular fa-calendar me-1"></i> Planned role: reports are refused until you <b>Activate</b> it.</div><?php endif; ?>
            <div class="wa-field mb-2"><label>Agent ID</label><div class="wa-val wa-val-box"><code><?= e($a['slug']) ?></code><button type="button" class="wa-icon-btn" data-copy="<?= e($a['slug']) ?>" data-what="Agent ID" aria-label="Copy agent ID"><i class="fa-regular fa-copy"></i></button></div></div>
            <div class="wa-field mb-2"><label>URL</label><div class="wa-val wa-val-box"><code class="wa-url"><?= e($apiUrl) ?></code><button type="button" class="wa-icon-btn" data-copy="<?= e($apiUrl) ?>" data-what="URL" aria-label="Copy URL"><i class="fa-regular fa-copy"></i></button></div></div>
            <div class="wa-field mb-2"><label>Header</label><div class="wa-val wa-val-box"><code>X-Awan-Signature: &lt;N8N_WEBHOOK_SECRET&gt;</code></div><div class="form-text">Use the same n8n credential as the reply node — the secret itself is never shown here.</div></div>
            <div class="wa-field mb-2"><label>Approval callback</label><div class="wa-val wa-val-box"><span><?= !empty($a['callback_enc']) ? '<i class="fa-solid fa-lock me-1 text-success"></i>Saved (encrypted)' . (\App\Services\AiAgentService::callbacksEnabled() ? '' : ' · <span class="text-muted">not called: read-only mode</span>') : '<span class="text-muted">Not set — n8n reads decisions with "action": "get"</span>' ?></span></div></div>
            <div class="wa-field"><label>JSON body (example)</label><pre class="ai-code"><?= e($example) ?></pre></div>
            <p class="small text-muted mb-0 mt-2">Send it again with the same <code>external_id</code> to update progress or finish (<code>status</code>: queued, running, needs_approval, completed, failed). Hand work to another employee with <code>"parent": {"agent": "…", "external_id": "…"}</code>. Read an approval with <code>"action": "get"</code>. Send <code>progress</code> (0–100) only if your workflow really knows it — otherwise the dashboard shows the execution state. Log to the activity with <code>"action": "log", "message": "…"</code> and <code>"event": "response" | "escalated" | "error"</code>.</p>
          </div>
        </div>
        <?php elseif ($a['source']): ?>
        <div class="card ep-card mb-3"><div class="card-body small text-muted"><i class="fa-solid fa-circle-info me-1"></i> Built-in employee: its tasks are recorded automatically from the inbox. Settings live under
          <?= $a['source'] === 'n8n_reply' ? '<a href="' . url('/integrations/whatsapp') . '">Integrations → WhatsApp</a> (Auto-reply per number) and <a href="' . url('/integrations/n8n') . '">n8n</a>' : ($a['source'] === 'rules' ? '<a href="' . url('/automation') . '">Automation Settings</a>' : '<a href="' . url('/integrations/eduportal') . '">Integrations → EduPortal</a>') ?>.</div></div>
        <?php endif; ?>

        <div class="card ep-card">
          <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-wave-square"></i></span><div><div class="ep-ch-t">Recent activity</div><div class="ep-ch-s">Events with time and execution status</div></div></div>
          <ol class="ai-evs compact">
            <?php foreach ($events as $ev) echo ai_event_row($ev, (int)$ev['agent_id'] !== (int)$a['id'] || !empty($ev['to_name']), $manage); ?>
            <?php if (!$events): ?><li class="ai-ev-empty"><i class="fa-regular fa-moon"></i> No activity yet.</li><?php endif; ?>
          </ol>
        </div>
      </div>
    </div>
  </div>
</div>
<?php view('ai/_shared', ['manage' => $manage]); ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js" defer></script>
<?php view('layout/footer'); ?>
