<?php
/** AI Employees → CSR Agent. @var bool $ready @var array $items @var array $summary @var ?array $edit @var int $me */
view('layout/header', ['title' => $title, 'active' => $active, 'styles' => ['css/command-center.css']]);
$cats = \App\Services\CsrAgentService::CATEGORIES; $langs = ['any' => 'Any language', 'en' => 'English', 'ur' => 'Urdu (script)', 'roman' => 'Roman Urdu'];
$S = $summary;
?>
<div class="page-pad int-page ep-page ai-page">
  <div class="int-section-title"><span>CSR Agent</span><a class="ai-section-link" href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-arrow-left"></i> AI Employees</a></div>
  <?php if (!$ready): ?>
    <div class="card ep-card"><div class="card-body"><?= empty_state('fa-database', 'Setup needed', 'Run migration 030_csr_agent to create the knowledge base and the interaction log.') ?></div></div>
  <?php else: ?>
  <p class="text-muted">The CSR Agent answers customers through your n8n workflow and Claude. It may only quote what is written and <b>approved</b> here. If nothing matches, it must say it does not have the information and hand the chat to a person.</p>

  <section class="ai-board-card" aria-labelledby="csrStats"><h2 id="csrStats">Last 7 days</h2>
    <?php if (!$S['total']): ?><p class="mb-0 text-muted">No classified answers yet. They appear here once the n8n workflow records them (action <code>csr_record</code>); until then this page cannot show how the assistant is doing.</p>
    <?php else: ?>
      <p class="mb-1"><b><?= (int)$S['total'] ?></b> answers recorded · escalation rate <b><?= (int)$S['escalation_rate'] ?>%</b></p>
      <p class="mb-1 small">Outcome: <?php foreach ($S['by_outcome'] as $k => $n): ?><span class="ai-ops-chip"><b><?= (int)$n ?></b> <?= e($k) ?></span> <?php endforeach; ?></p>
      <p class="mb-1 small">Type: <?php foreach ($S['by_category'] as $k => $n): ?><span class="ai-ops-chip"><b><?= (int)$n ?></b> <?= e($k) ?></span> <?php endforeach; ?></p>
      <p class="mb-1 small">Language: <?php foreach ($S['by_lang'] as $k => $n): ?><span class="ai-ops-chip"><b><?= (int)$n ?></b> <?= e($k) ?></span> <?php endforeach; ?></p>
      <?php if ($S['gaps']): ?><p class="mb-0 small"><b>Questions it could not answer</b> (add approved knowledge for these): <?php foreach ($S['gaps'] as $g): ?><span class="ai-ops-chip"><?= e($g['topic']) ?> <b><?= (int)$g['n'] ?></b></span> <?php endforeach; ?></p><?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="ai-board-card" aria-labelledby="csrCov"><h2 id="csrCov">What the assistant can answer about</h2>
    <p class="small text-muted mb-2">A subject counts as covered only when it has an <strong>approved</strong> entry. Anything else is answered with “I don't have that information” and handed to a person.</p>
    <div class="table-responsive"><table class="table table-sm align-middle mb-2"><thead><tr><th>Subject</th><th>Approved</th><th>Drafts</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($coverage as $k => $c): ?><tr><td><?= e($c['label']) ?></td><td><?= (int)$c['approved'] ?></td><td><?= (int)$c['draft'] ?></td>
      <td class="small"><?php if ($c['approved'] > 0): ?><span class="badge text-bg-success">Covered</span><?php elseif ($c['draft'] > 0): ?><span class="badge text-bg-warning">Waiting for approval</span><?php else: ?><span class="badge text-bg-secondary">Not covered</span> <span class="text-muted">The owner must provide: <?= e($c['needs']) ?></span><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <form method="post" action="<?= url('/ai-employees/csr/starter') ?>" class="m-0"><?= csrf_field() ?>
      <button class="btn btn-sm btn-outline-primary" type="submit"<?= $topicReady ? '' : ' disabled' ?>>Add starter drafts</button>
      <span class="small text-muted">Short, verified answers taken from this system's own documentation (inbox, WhatsApp 24-hour rule, EduPortal sync, sign-in). They are drafts only. Nothing about prices, billing, company details or contact numbers is included: those must come from you.</span></form>
  </section>

  <section class="ai-board-card" aria-labelledby="csrForm"><h2 id="csrForm"><?= $edit ? 'Edit entry' : 'Add knowledge' ?></h2>
    <form method="post" action="<?= url('/ai-employees/csr/knowledge') ?>" class="row g-2">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="col-md-8"><label class="small fw-semibold" for="kTitle">Title</label><input id="kTitle" name="title" class="form-control" maxlength="160" required value="<?= e($edit['title'] ?? '') ?>" placeholder="e.g. Office hours"></div>
      <div class="col-md-2"><label class="small fw-semibold" for="kCat">Category</label><select id="kCat" name="category" class="form-select"><?php foreach ($cats as $c): ?><option value="<?= e($c) ?>"<?= ($edit['category'] ?? 'general') === $c ? ' selected' : '' ?>><?= e(ucfirst($c)) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-2"><label class="small fw-semibold" for="kLang">Written in</label><select id="kLang" name="lang" class="form-select"><?php foreach ($langs as $k => $l): ?><option value="<?= e($k) ?>"<?= ($edit['lang'] ?? 'any') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="small fw-semibold" for="kTopic">Subject</label><select id="kTopic" name="topic" class="form-select"><option value="">— none —</option><?php foreach (\App\Services\CsrStarterKnowledge::TOPICS as $tk => $tv): ?><option value="<?= e($tk) ?>"<?= ($edit['topic'] ?? '') === $tk ? ' selected' : '' ?>><?= e($tv[0]) ?></option><?php endforeach; ?></select></div>
      <div class="col-12"><label class="small fw-semibold" for="kBody">Approved answer <span class="text-muted">(exactly what the assistant may say; max 4000)</span></label><textarea id="kBody" name="body" rows="5" class="form-control" maxlength="4000" required><?= e($edit['body'] ?? '') ?></textarea></div>
      <div class="col-md-8"><label class="small fw-semibold" for="kKw">Search words <span class="text-muted">(how customers ask: English, Roman Urdu and Urdu, separated by spaces or commas)</span></label><input id="kKw" name="keywords" class="form-control" maxlength="600" value="<?= e($edit['keywords'] ?? '') ?>" placeholder="timing hours open waqt khulta کھلتا"></div>
      <div class="col-md-4"><label class="small fw-semibold" for="kSrc">Source <span class="text-muted">(document it comes from)</span></label><input id="kSrc" name="source_ref" class="form-control" maxlength="200" value="<?= e($edit['source_ref'] ?? '') ?>"></div>
      <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit">Save as draft</button><?php if ($edit): ?><a class="btn btn-outline-secondary" href="<?= url('/ai-employees/csr') ?>">Cancel</a><?php endif; ?></div>
      <div class="col-12 small text-muted">Never put passwords, keys, tokens or private customer data here: entries are quoted to customers. A different administrator must approve each draft; changing an approved entry makes it a draft again.</div>
    </form>
  </section>

  <section class="ai-board-card" aria-labelledby="csrList"><h2 id="csrList">Knowledge (<?= count($items) ?>)</h2>
    <?php if (!$items): ?><p class="mb-0 text-muted">Nothing yet. Until at least one entry is approved the assistant has no company information to quote and will hand such questions to a person.</p><?php endif; ?>
    <?php foreach ($items as $k): ?>
      <div class="border rounded p-2 mb-2" data-kn="<?= (int)$k['id'] ?>">
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <b><?= e($k['title']) ?></b>
          <span class="ai-ops-chip ops-<?= $k['status'] === 'approved' ? 'available' : ($k['status'] === 'draft' ? 'busy' : 'disabled') ?>"><?= e(ucfirst($k['status'])) ?> · v<?= (int)$k['version'] ?></span>
          <span class="small text-muted"><?= e($k['category']) ?> · <?= e($langs[$k['lang']] ?? $k['lang']) ?></span>
          <span class="ms-auto d-flex gap-1">
            <?php if ($k['status'] !== 'archived'): ?><a class="btn btn-sm btn-outline-primary" href="<?= url('/ai-employees/csr?edit=' . (int)$k['id']) ?>">Edit</a><?php endif; ?>
            <?php if ($k['status'] === 'draft'): ?>
              <?php if ((int)$k['updated_by'] === $me): ?><span class="small text-muted align-self-center" data-self-approval-note><i class="fa-solid fa-lock" aria-hidden="true"></i> You wrote this: another administrator approves it</span>
              <?php else: ?><form method="post" action="<?= url('/ai-employees/csr/approve') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn btn-sm btn-success" type="submit">Approve</button></form><?php endif; ?>
            <?php endif; ?>
            <?php if ($k['status'] !== 'archived'): ?><form method="post" action="<?= url('/ai-employees/csr/archive') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit">Archive</button></form><?php endif; ?>
          </span>
        </div>
        <div class="small mt-1" style="white-space:pre-wrap"><?= e(mb_substr($k['body'], 0, 400)) ?><?= mb_strlen($k['body']) > 400 ? '…' : '' ?></div>
        <div class="small text-muted mt-1">Written by <?= e($k['updated_by_name'] ?: 'unknown') ?><?= $k['status'] === 'approved' ? ' · approved by ' . e($k['approved_by_name'] ?: 'unknown') . ' on ' . e(fmt_datetime($k['approved_at'])) : '' ?><?= $k['source_ref'] ? ' · source: ' . e($k['source_ref']) : '' ?></div>
      </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>
</div>
<?php view('layout/footer'); ?>
