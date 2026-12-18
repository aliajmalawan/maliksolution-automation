<?php
/** Dashboard → AI Employees. @var array $agents @var bool $manage @var bool $n8nOk */
view('layout/header', ['title' => $title, 'active' => $active, 'styles' => ['css/command-center.css']]);
?>
<div class="page-pad int-page ep-page ai-page">
  <section class="ep-hero ai-hero">
    <div class="ep-hero-main">
      <span class="int-logo tone-gold lg"><i class="fa-solid fa-user-astronaut"></i></span>
      <div class="min-w-0">
        <div class="d-flex align-items-center flex-wrap gap-2"><h1>AI Employees</h1>
          <span class="int-pill pill-<?= $n8nOk ? 'ok' : 'warn' ?> on-dark"><span class="dot"></span><?= $n8nOk ? 'n8n configured' : 'n8n not configured' ?></span></div>
        <p>Your AI team at work: who is busy, on what, how it is going, and what is waiting for your approval. The numbers refresh by themselves while this tab is open.</p>
      </div>
    </div>
    <div class="ep-hero-actions">
      <?php if ($manage): ?><button type="button" class="btn btn-hero btn-hero-gold" data-bs-toggle="modal" data-bs-target="#aiAgentModal" data-mode="new"><i class="fa-solid fa-plus"></i> Hire AI employee</button><?php endif; ?>
      <a class="btn btn-hero" href="<?= url('/ai-employees/tasks') ?>"><i class="fa-solid fa-list-check"></i> All tasks</a>
      <?php if (can('credentials.manage')): ?><a class="btn btn-hero" href="<?= url('/integrations/n8n') ?>"><i class="fa-solid fa-diagram-project"></i> n8n</a><?php endif; ?>
    </div>
  </section>

  <div id="aiLive" data-refresh="15000">
    <?php view('ai/_live', compact('agents', 'board', 'events', 'daily', 'counts', 'summary', 'departments', 'manage')); ?>
  </div>
</div>
<?php view('ai/_shared', ['manage' => $manage]); ?>
<script src="<?= asset('js/command-center.js') ?>" defer></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js" defer></script>
<?php view('layout/footer'); ?>
