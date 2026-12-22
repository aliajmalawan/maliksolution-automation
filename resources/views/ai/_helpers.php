<?php
// Small view helpers for the AI Employees pages (loaded once).
if (!function_exists('ai_status_meta')) {
    /** status => [label, tone, icon] */
    function ai_status_meta(string $s): array
    {
        return [
            'queued' => ['Queued', 'off', 'fa-hourglass-start'], 'running' => ['Running', 'run', 'fa-spinner'], 'needs_approval' => ['Needs approval', 'warn', 'fa-user-check'],
            'completed' => ['Completed', 'ok', 'fa-circle-check'], 'failed' => ['Failed', 'bad', 'fa-circle-xmark'], 'cancelled' => ['Cancelled', 'off', 'fa-ban'],
        ][$s] ?? [ucfirst($s), 'off', 'fa-circle'];
    }
    /** agent state => [label, tone] */
    function ai_state_meta(string $s): array
    {
        return ['working' => ['Working', 'run'], 'approval' => ['Awaiting approval', 'warn'], 'queued' => ['Has work queued', 'warn'], 'idle' => ['Idle', 'off'], 'paused' => ['Paused', 'off'], 'error' => ['Last task failed', 'bad'], 'planned' => ['Planned', 'plan']][$s] ?? ['Idle', 'off'];
    }
    function ai_ago(?string $ts): string
    {
        if (!$ts) return 'never';
        $s = max(0, time() - strtotime($ts));
        if ($s < 45) return 'just now';
        if ($s < 3600) return floor($s / 60) . ' min ago';
        if ($s < 86400) return floor($s / 3600) . ' h ago';
        if ($s < 7 * 86400) return floor($s / 86400) . ' d ago';
        return fmt_date($ts);
    }
    function ai_dur(?int $ms): string
    {
        if ($ms === null) return '—';
        if ($ms < 1000) return $ms . ' ms';
        $s = (int)round($ms / 1000);
        if ($s < 60) return $s . ' s';
        if ($s < 3600) return floor($s / 60) . ' min ' . ($s % 60 ? $s % 60 . ' s' : '');
        return floor($s / 3600) . ' h ' . floor(($s % 3600) / 60) . ' min';
    }
    function ai_platform(string $p): string { return \App\Services\AiAgentService::PLATFORMS[$p] ?? ucfirst($p); }
    /** round coloured avatar with the agent's icon */
    function ai_avatar(array $a, string $size = ''): string
    {
        return '<span class="ai-ava ' . $size . '" style="--c:' . e($a['color'] ?? '#2563EB') . '"><i class="fa-solid ' . e($a['icon'] ?? 'fa-robot') . '"></i></span>';
    }
    /** Progress of an open task: a bar ONLY when the agent reported a real percentage; otherwise the execution state as a label (no bar). */
    function ai_progress(array $t, ?string $source, bool $meta = true): string
    {
        $pi = \App\Services\AiAgentService::progressInfo($t['status'], $t['progress'], $source);
        $since = $t['started_at'] ?? $t['created_at'];
        $live = $t['status'] === 'running';
        if ($pi['pct'] !== null) {
            $bar = '<div class="ai-bar ' . ($live ? 'is-live' : '') . '" role="progressbar" aria-valuenow="' . $pi['pct'] . '" aria-valuemin="0" aria-valuemax="100" aria-label="Progress"><span style="width:' . max(3, $pi['pct']) . '%"></span></div>';
            $m = '<span>' . $pi['pct'] . '%</span>';
        } else {
            $bar = '<div class="ai-exec-state ' . ($live ? 'is-run' : 'is-wait') . '" role="status"><i class="fa-solid ' . ($live ? 'fa-gear fa-spin' : 'fa-hourglass-half') . '"></i><span>' . e($pi['text']) . '</span></div>';
            $m = '';
        }
        return $bar . ($meta ? '<div class="ai-now-meta">' . $m . '<span title="' . e(fmt_datetime($since)) . '">' . ($t['status'] === 'queued' ? 'queued ' : 'started ') . e(ai_ago($since)) . '</span></div>' : '');
    }
    /** One activity row (dashboard panel, agent page). */
    /** @param bool $detail false = execution details hidden (no automation.manage): the event kind and task title replace the raw message */
    function ai_event_row(array $ev, bool $showAgent = true, bool $detail = true): string
    {
        [$kl, $kt, $ki] = \App\Services\AiAgentService::EVENT_KINDS[$ev['kind']] ?? ['Update', 'off', 'fa-circle-info'];
        $st = $ev['status'] ?? null;
        [$sl, $stn] = $st === 'escalated' ? ['Escalated', 'warn'] : ($st ? ai_status_meta($st) : [null, null]);
        $now = $ev['task_status'] ?? null;
        ob_start(); ?>
        <li class="ai-ev kind-<?= e($ev['kind']) ?>" data-kind="<?= e($ev['kind']) ?>"<?= $ev['task_id'] && $now ? ' data-task="' . (int)$ev['task_id'] . '" role="button" tabindex="0"' : '' ?>>
          <span class="ai-ev-ic tone-<?= $kt ?>" title="<?= e($kl) ?>"><i class="fa-solid <?= $ki ?>"></i></span>
          <div class="min-w-0 flex-grow-1">
            <div class="ai-ev-top">
              <?php if ($showAgent): ?><?= ai_avatar(['color' => $ev['color'], 'icon' => $ev['icon']], 'xs') ?><b><?= e($ev['agent_name']) ?></b><?php if (!empty($ev['to_name'])): ?> <i class="fa-solid fa-arrow-right-long"></i> <b><?= e($ev['to_name']) ?></b><?php endif; ?><?php endif; ?>
              <span class="ai-ev-kind tone-<?= $kt ?>"><?= e($kl) ?></span>
              <time datetime="<?= e(date('c', strtotime($ev['created_at']))) ?>" title="<?= e(fmt_datetime($ev['created_at'])) ?>"><?= e(date('H:i:s', strtotime($ev['created_at']))) ?> · <?= e(ai_ago($ev['created_at'])) ?></time>
            </div>
            <div class="ai-ev-msg"><?= $detail ? e($ev['message']) : e($kl . (!empty($ev['task_title']) ? ': ' . $ev['task_title'] : '')) ?></div>
            <?php if ($sl || $now): ?>
            <div class="ai-ev-foot">
              <?php if ($sl): ?><span class="ai-status tone-<?= $stn ?>" title="Execution status at this moment"><?= e($sl) ?></span><?php endif; ?>
              <?php if ($now && $now !== $st): [$nl, $nt] = ai_status_meta($now); ?><span class="ai-ev-now">task now: <span class="ai-status tone-<?= $nt ?>"><?= e($nl) ?></span></span><?php endif; ?>
              <?php if (!empty($ev['task_title'])): ?><span class="ai-ev-task text-truncate"><i class="fa-regular fa-file-lines"></i><?= e($ev['task_title']) ?></span><?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
        </li>
        <?php return (string)ob_get_clean();
    }
    /** responsibilities text → list of lines */
    function ai_resp(?string $r): array
    {
        return array_values(array_filter(array_map(fn($l) => trim($l, " \t-•*"), preg_split('/\r?\n/', (string)$r))));
    }
    /** Profile card of one AI employee (dashboard team grid and planned roles). */
    function ai_agent_card(array $a, bool $manage): string
    {
        [$stLbl, $stTone] = ai_state_meta($a['state']); [$cTone, $cLbl] = $a['connection']; $cur = $a['current']; $s = $a['stats'];
        $planned = $a['status'] === 'planned'; $href = url('/ai-employees/view?id=' . (int)$a['id']);
        $resp = ai_resp($a['responsibilities']); $show = array_slice($resp, 0, 3);
        ob_start(); ?>
        <article class="ai-agent state-<?= e($a['state']) ?>" style="--c:<?= e($a['color']) ?>" data-agent-card data-state="<?= e($a['state']) ?>" data-ops-state="<?= e($a['ops']['state']) ?>" data-ops-enabled="<?= !empty($a['ops']['enabled']) ? '1' : '0' ?>" data-ops-connected="<?= !empty($a['ops']['connected']) ? '1' : '0' ?>" data-dept="<?= e((string)$a['department']) ?>"
          data-search="<?= e(mb_strtolower($a['name'] . ' ' . $a['role'] . ' ' . $a['department'] . ' ' . $a['model'] . ' ' . $a['slug'] . ' ' . $a['responsibilities'])) ?>">
          <header class="ai-agent-head">
            <a href="<?= $href ?>" class="ai-ava-wrap" aria-label="Open <?= e($a['name']) ?>"><?= ai_avatar($a, 'lg') ?><span class="ai-dot tone-<?= $stTone ?>"></span></a>
            <div class="min-w-0 flex-grow-1">
              <div class="ai-dept"><?= e($a['department'] ?: 'General') ?></div>
              <h3><a href="<?= $href ?>"><?= e($a['name']) ?></a></h3>
              <p><?= e($a['role']) ?></p>
              <?php if (!empty($a['description'])): ?><p class="ai-desc" title="<?= e($a['description']) ?>"><?= e(mb_strimwidth((string)$a['description'], 0, 120, '…')) ?></p><?php endif; ?>
            </div>
            <span class="ai-state tone-<?= $stTone ?>"><?php if ($a['state'] === 'working'): ?><span class="ai-eq"><i></i><i></i><i></i></span><?php elseif ($planned): ?><i class="fa-regular fa-calendar"></i><?php endif; ?><?= $stLbl ?></span>
          </header>
          <dl class="ai-facts">
            <div><dt>AI model</dt><dd><?= $a['model'] ? e($a['model']) : '<span class="text-muted">Not set</span>' ?></dd></div>
            <div><dt>Platform</dt><dd><?= e(ai_platform($a['platform'])) ?></dd></div>
            <div><dt>Enabled</dt><dd><?= $a['ops']['enabled'] ? 'Yes' : 'No' ?></dd></div>
            <div title="<?= e($a['ops']['reason']) ?>"><dt>Status</dt><dd><span class="int-pill pill-<?= e($a['ops']['tone']) ?>" data-ops="<?= e($a['ops']['state']) ?>"><span class="dot"></span><?= e($a['ops']['label']) ?></span></dd></div>
            <div class="conn"><dt>Connection</dt><dd><span class="int-pill pill-<?= $cTone ?>"><span class="dot"></span><?= e($cLbl) ?></span></dd></div>
          </dl>
          <?php if ($show): ?>
          <ul class="ai-card-resp" aria-label="Responsibilities">
            <?php foreach ($show as $r): ?><li><?= e($r) ?></li><?php endforeach; ?>
            <?php if (count($resp) > 3): ?><li class="more"><a href="<?= $href ?>">+<?= count($resp) - 3 ?> more</a></li><?php endif; ?>
          </ul>
          <?php endif; ?>
          <div class="ai-now">
            <?php if ($planned): ?>
              <div class="ai-now-empty"><i class="fa-regular fa-calendar"></i> Planned role — not working yet</div>
            <?php elseif ($cur): ?>
              <div class="ai-now-label"><?= $cur['status'] === 'running' ? 'Current task' : 'Next up' ?></div>
              <button type="button" class="ai-now-title" data-task="<?= (int)$cur['id'] ?>"><?= e($cur['title']) ?></button>
              <?= ai_progress($cur, $a['source']) ?>
              <?php if ($s['queued'] + $s['running'] > 1): ?><div class="ai-now-more">+<?= $s['queued'] + $s['running'] - 1 ?> more open</div><?php endif; ?>
            <?php elseif ($a['waiting']): $w = $a['waiting']; ?>
              <div class="ai-now-label tone-warn">Waiting for your approval</div>
              <button type="button" class="ai-now-title" data-task="<?= (int)$w['id'] ?>"><?= e($w['title']) ?></button>
              <div class="ai-now-meta"><span>Ready <?= e(ai_ago($w['updated_at'] ?? $w['created_at'])) ?></span><button type="button" class="ai-review-btn" data-task="<?= (int)$w['id'] ?>"><?= $manage ? 'Review now' : 'View' ?> <i class="fa-solid fa-arrow-right"></i></button></div>
            <?php elseif ($a['last']): [, $lT, $lI] = ai_status_meta($a['last']['status']); ?>
              <div class="ai-now-label">Current task</div>
              <div class="ai-now-empty">None right now</div>
              <div class="ai-now-last"><i class="fa-solid <?= $lI ?> tone-<?= $lT ?>"></i><span class="text-truncate">Last: <?= e($a['last']['title']) ?></span></div>
            <?php else: ?>
              <div class="ai-now-label">Current task</div>
              <div class="ai-now-empty"><i class="fa-regular fa-moon"></i> No tasks yet<?= $a['source'] ? '' : ' — waiting for its first report from ' . e(ai_platform($a['platform'])) ?></div>
            <?php endif; ?>
          </div>
          <?php if ($a['ops']['reason'] !== ''): ?><p class="ai-ops-why"><?= e($a['ops']['reason']) ?><?= $a['ops']['basis'] === 'configuration' && $a['ops']['connected'] ? ' (from configuration, not a live check)' : '' ?></p><?php endif; ?>
          <dl class="ai-stats">
            <div><dt>Assigned</dt><dd><?= number_format($a['ops']['assigned']) ?></dd></div>
            <div><dt>Completed</dt><dd><?= number_format($s['ok_total']) ?></dd></div>
            <div><dt>Failed</dt><dd class="<?= $s['fail_total'] ? 'text-danger' : '' ?>"><?= number_format($s['fail_total']) ?></dd></div>
            <div><dt>Success · 7d</dt><dd><?= $s['rate'] === null ? '—' : $s['rate'] . '%' ?></dd></div>
            <div><dt>Avg. time</dt><dd><?= e(ai_dur($s['avg_ms'])) ?></dd></div>
          </dl>
          <footer class="ai-agent-foot">
            <span title="<?= e((string)$a['last_active']) ?>"><i class="fa-regular fa-clock"></i> Last active <?= e(ai_ago($a['last_active'])) ?></span>
            <?php if ($s['approval']): ?><span class="ai-badge-warn"><?= $s['approval'] ?> to approve</span><?php endif; ?>
            <?php if ($planned && !empty($a['dept_locked'])): ?>
              <span class="ms-auto ai-locked" title="Its department needs an integration that is not built yet"><i class="fa-solid fa-lock"></i> Needs integration</span>
            <?php elseif ($planned && $manage): ?>
              <form method="post" action="<?= url('/ai-employees/toggle') ?>" class="ms-auto m-0" data-confirm-title="Activate <?= e($a['name']) ?>?" data-confirm-ok="Activate" data-confirm="Only do this once its n8n workflow is ready. It will then count as an active agent and n8n can report its tasks."><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="ai-link ai-activate"><i class="fa-solid fa-power-off"></i> Activate</button></form>
            <?php else: ?>
              <a href="<?= $href ?>" class="ai-link">Open <i class="fa-solid fa-arrow-right"></i></a>
            <?php endif; ?>
          </footer>
        </article>
        <?php return (string)ob_get_clean();
    }
    function ai_task_card(array $t, bool $manage): string
    {
        [$lbl, $tone, $ic] = ai_status_meta($t['status']);
        ob_start(); ?>
        <article class="ai-task tone-<?= $tone ?>" data-task="<?= (int)$t['id'] ?>" tabindex="0" role="button" aria-label="Open task <?= e($t['title']) ?>">
          <div class="ai-task-top"><?= ai_avatar(['color' => $t['color'], 'icon' => $t['icon']], 'xs') ?><span class="ai-task-agent text-truncate"><?= e($t['agent_name']) ?></span><span class="ai-task-time"><?= e(ai_ago($t['updated_at'] ?? $t['created_at'])) ?></span></div>
          <div class="ai-task-title"><?= e($t['title']) ?></div>
          <?php if (!empty($t['parent_agent'])): ?><div class="ai-task-from"><i class="fa-solid fa-share"></i> from <?= e($t['parent_agent']) ?></div><?php endif; ?>
          <?php if (in_array($t['status'], ['running', 'queued'], true)): $pi = \App\Services\AiAgentService::progressInfo($t['status'], $t['progress'], $t['agent_source'] ?? null); ?>
            <?php if ($pi['pct'] !== null): ?><div class="ai-bar"><span style="width:<?= max(3, $pi['pct']) ?>%"></span></div><div class="ai-task-exec"><?= $pi['pct'] ?>%</div>
            <?php else: ?><div class="ai-task-exec"><i class="fa-solid <?= $t['status'] === 'running' ? 'fa-gear fa-spin' : 'fa-hourglass-half' ?>"></i> <?= e($pi['text']) ?></div><?php endif; ?>
          <?php endif; ?>
          <?php if ($manage && $t['status'] === 'needs_approval' && $t['output']): ?><div class="ai-task-out"><?= e(mb_strimwidth((string)$t['output'], 0, 150, '…')) ?></div><?php endif; ?>
          <?php if ($manage && in_array($t['status'], ['failed', 'cancelled'], true) && $t['error']): ?><div class="ai-task-err"><?= e(mb_strimwidth((string)$t['error'], 0, 110, '…')) ?></div><?php endif; ?>
          <div class="ai-task-foot">
            <?php if ($t['contact_name'] || $t['wa_id']): ?><span><i class="fa-brands fa-whatsapp"></i> <?= e($t['contact_name'] ?: '+' . $t['wa_id']) ?></span><?php elseif ($t['kind']): ?><span><i class="fa-solid fa-tag"></i> <?= e(str_replace('_', ' ', $t['kind'])) ?></span><?php else: ?><span></span><?php endif; ?>
            <?php if ($t['status'] === 'needs_approval' && $manage): ?><span class="ai-review">Review <i class="fa-solid fa-arrow-right"></i></span>
            <?php elseif ($t['duration_ms'] !== null && $t['status'] === 'completed'): ?><span><i class="fa-regular fa-clock"></i> <?= e(ai_dur((int)$t['duration_ms'])) ?></span><?php endif; ?>
          </div>
        </article>
        <?php return (string)ob_get_clean();
    }
}
