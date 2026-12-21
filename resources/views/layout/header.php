<?php
/** @var string $title  @var string $active  @var bool $fullHeight */
use App\Models\{Channel, Setting};

$u = auth_user();
$brand = Setting::get('company_name', 'Malik Solution');
$logo = \App\Services\BrandingService::url();
$appCfg = ['refresh' => max(2, min(60, (int)Setting::get('refresh_interval'))), 'tz' => date_default_timezone_get(), 'dateFormat' => setting_date_format(), 'timeFormat' => setting_time_format(),
    'notifySound' => Setting::get('notify_sound') === '1', 'notifyDesktop' => Setting::get('notify_desktop') === '1', 'titleCount' => Setting::get('notify_title_count') === '1'];
$topChannels = Channel::all(allowed_channel_ids());
$me = db()->prepare('SELECT presence FROM users WHERE id=?');
$me->execute([$u['id']]);
$presence = (string)($me->fetchColumn() ?: 'offline');

// [key, href, icon, label, permission needed (null = everyone)] — the server re-checks every route
$sections = [
    'Workspace' => [
        ['dashboard', '/',          'fa-gauge-high',     'Dashboard',            null],
        ['inbox',     '/inbox',     'fa-comments',       'Live Inbox',           null],
        ['ai',        '/ai-employees','fa-user-astronaut','AI Employees',        'reports.view|automation.manage'],
    ],
    'Manage' => [
        ['channels',  '/channels',  'fa-mobile-screen',  'Channels',   'channels.view'],
        ['contacts',  '/contacts',  'fa-address-book',   'Contacts',             null],
        ['agents',    '/agents',    'fa-user-group',     'Agents & Teams',       'users.manage|teams.manage|permissions.manage'],
        ['templates', '/templates', 'fa-file-lines',     'Message Templates',    null],
        ['handover', '/handover', 'fa-handshake-angle', 'Human handover', 'conversations.reply|conversations.assign|agents.monitor'],
    ],
    'Insights' => [
        ['reports',   '/reports',   'fa-chart-column',   'Reports & Analytics',  'reports.view'],
    ],
    'Configuration' => [
        ['automation','/automation','fa-robot',          'Automation Settings',  'automation.manage'],
        ['integrations','/integrations','fa-diagram-project','Integrations','credentials.manage'],
        ['apilogs',   '/logs/api',  'fa-plug',           'API Logs',             'logs.view'],
        ['auditlogs', '/logs/audit','fa-clipboard-list', 'Audit Logs',           'logs.view'],
        ['system',    '/system',    'fa-gear',           'System Settings',      'system.manage'],
    ],
];
$initials = strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($u['name'])), 0, 2))));
$styles = $styles ?? [];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="app-url" content="<?= e(rtrim(env('APP_URL', ''), '/')) ?>">
<meta name="app-config" content="<?= e(json_encode($appCfg)) ?>">
<meta name="theme-color" content="#001C3E">
<title><?= e($title ?? $brand) ?> · <?= e($brand) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
<link href="<?= asset('css/app.css') ?>" rel="stylesheet">
<?php foreach ($styles as $style): ?><link href="<?= asset($style) ?>" rel="stylesheet"><?php endforeach; ?>
</head>
<body class="app-body">
<a class="skip-link" href="#main">Skip to content</a>
<div id="topLoader"></div>
<div id="toastBox" aria-live="polite"></div>

<aside class="app-sidebar" id="sidebar">
  <a class="brand" href="<?= url('/') ?>"><span class="brand-mark<?= $logo ? ' has-logo' : '' ?>"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><i class="fa-solid fa-cloud"></i><?php endif; ?></span><span><?= e($brand) ?><small>Unified Inbox</small></span></a>
  <nav class="nav flex-column pb-2">
    <?php foreach ($sections as $label => $items):
        $visible = array_filter($items, fn($i) => can_any($i[4]));
        if (!$visible) continue; ?>
      <div class="side-label"><?= e($label) ?></div>
      <?php foreach ($visible as [$key, $href, $icon, $text]): ?>
        <a class="nav-link <?= ($active ?? '') === $key ? 'active' : '' ?>" href="<?= url($href) ?>"<?= ($active ?? '') === $key ? ' aria-current="page"' : '' ?>>
          <i class="fa-solid <?= $icon ?>"></i><span><?= e($text) ?></span>
          <?php if ($key === 'inbox'): ?><span class="badge rounded-pill ms-auto d-none" id="nav-unread" style="background:var(--gold);color:var(--navy)">0</span><?php endif; ?>
          <?php if ($key === 'handover'): ?><span class="badge rounded-pill ms-auto d-none text-bg-danger" id="nav-handover" title="Handovers waiting for a person">0</span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <div class="side-label">Account</div>
    <form method="post" action="<?= url('/logout') ?>" class="m-0"><?= csrf_field() ?>
      <button class="nav-link" type="submit"><i class="fa-solid fa-right-from-bracket"></i><span>Logout</span></button>
    </form>
  </nav>
</aside>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<div class="app-shell">
  <header class="topbar">
    <button class="tb-icon d-lg-none" id="menuBtn" aria-label="Menu"><i class="fa-solid fa-bars"></i></button>

    <div class="tb-search" id="tbSearch">
      <i class="fa-solid fa-magnifying-glass"></i>
      <input type="search" class="form-control" id="globalSearch" placeholder="Search chats, contacts, messages…" autocomplete="off" aria-label="Global search">
      <div class="search-pop" id="searchPop"></div>
    </div>
    <button class="tb-icon d-sm-none ms-auto" id="searchToggle" aria-label="Search"><i class="fa-solid fa-magnifying-glass"></i></button>

    <div class="ms-auto d-flex align-items-center gap-2">
      <?php if ($topChannels): ?>
      <select class="form-select form-select-sm" id="activeChannel" style="width:auto;max-width:210px" title="Active WhatsApp channel" aria-label="Active WhatsApp channel">
        <option value="0">All channels</option>
        <?php foreach ($topChannels as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= active_channel_id() === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['display_phone'] ? ' · ' . e($c['display_phone']) : '' ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>

      <div class="dropdown">
        <button class="tb-icon" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-label="Notifications" id="bellBtn">
          <i class="fa-regular fa-bell"></i><span class="dotbadge d-none" id="bellCount">0</span>
        </button>
        <div class="dropdown-menu dropdown-menu-end notif-pop">
          <div class="px-3 py-2 fw-semibold border-bottom d-flex justify-content-between"><span>Notifications</span><a href="<?= url('/inbox?filter=unread') ?>" class="small">View all</a></div>
          <div id="notifPrefs" class="px-3 py-2 border-bottom small d-none"></div>
          <div id="bellList"><div class="empty-state py-4"><div class="small">Loading…</div></div></div>
        </div>
      </div>

      <div class="dropdown hide-xs">
        <button class="btn btn-sm btn-light border d-flex align-items-center gap-2" data-bs-toggle="dropdown" id="presenceBtn" aria-label="Online status">
          <span class="presence-dot <?= e($presence) ?>" id="presenceDot"></span><span id="presenceLabel" class="text-capitalize"><?= e($presence) ?></span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><h6 class="dropdown-header">Your status</h6></li>
          <?php foreach (['online' => 'Online — receive new chats', 'away' => 'Away', 'offline' => 'Offline'] as $k => $l): ?>
            <li><button class="dropdown-item d-flex align-items-center gap-2" data-presence="<?= $k ?>"><span class="presence-dot <?= $k ?>"></span><?= e($l) ?></button></li>
          <?php endforeach; ?>
        </ul>
      </div>

      <div class="dropdown">
        <button class="me-btn" data-bs-toggle="dropdown" aria-label="Profile">
          <span class="avatar-sm"><?= e($initials) ?><span class="presence-dot <?= e($presence) ?>" id="avatarDot"></span></span>
          <span class="text-start lh-sm d-none d-md-block"><span class="d-block fw-semibold small"><?= e($u['name']) ?></span><span class="d-block text-muted" style="font-size:.72rem"><?= e(role_label($u['role'])) ?></span></span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><span class="dropdown-item-text small text-muted"><?= e($u['name']) ?> · <?= e(role_label($u['role'])) ?></span></li>
          <li><a class="dropdown-item" href="<?= url('/settings') ?>"><i class="fa-regular fa-user me-2"></i>My profile</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><form method="post" action="<?= url('/logout') ?>" class="m-0"><?= csrf_field() ?><button class="dropdown-item text-danger"><i class="fa-solid fa-right-from-bracket me-2"></i>Logout</button></form></li>
        </ul>
      </div>
    </div>
  </header>
  <script>window.__flash = <?= json_encode(flashes(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<main id="main" class="app-main <?= !empty($fullHeight) ? 'app-main-full' : '' ?>">
