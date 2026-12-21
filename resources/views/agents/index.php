<?php
use App\Models\Permissions;
view('layout/header', compact('title', 'active'));
$myId = auth_user()['id'];
$roleBadge = ['super_admin' => 'warning', 'admin' => 'primary', 'manager' => 'primary', 'agent' => 'secondary'];
?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>Agents &amp; Teams</h1><div class="sub">Users, teams and permissions. You can manage roles below your own.</div></div>
    <div class="d-flex gap-2">
      <?php if ($assignable && can('users.manage')): ?><button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#agModal" data-mode="new"><i class="fa-solid fa-plus"></i> Add user</button><?php endif; ?>
      <?php if (can('teams.manage')): ?><button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#tmModal" data-mode="new"><i class="fa-solid fa-people-group"></i> New team</button><?php endif; ?>
    </div>
  </div>

  <ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link <?= $tab === 'agents' ? 'active' : '' ?>" href="<?= url('/agents') ?>">Users <span class="badge text-bg-secondary"><?= count($agents) ?></span></a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'teams' ? 'active' : '' ?>" href="<?= url('/agents?tab=teams') ?>">Teams <span class="badge text-bg-secondary"><?= count($teams) ?></span></a></li>
    <?php if (can('permissions.manage')): ?><li class="nav-item"><a class="nav-link <?= $tab === 'roles' ? 'active' : '' ?>" href="<?= url('/agents?tab=roles') ?>">Roles &amp; permissions</a></li><?php endif; ?>
    <?php if (can('users.manage')): ?><li class="nav-item"><a class="nav-link <?= $tab === 'passwords' ? 'active' : '' ?>" href="<?= url('/agents?tab=passwords') ?>"><i class="fa-solid fa-key"></i> Passwords</a></li><?php endif; ?>
  </ul>

<?php if ($tab === 'passwords' && can('users.manage')): ?>
  <?php if (empty($pwReady)): ?><div class="alert alert-warning small"><i class="fa-solid fa-triangle-exclamation"></i> Password reset is not available yet: database migration <b>038</b> has not been applied. The table below still shows each account's password status.</div><?php endif; ?>
  <div class="card"><div class="table-responsive">
  <table class="table table-hover align-middle mb-0" id="pwTable" data-url="<?= url('/agents/password-status') ?>" data-reset-url="<?= url('/agents/reset-password') ?>" data-csrf="<?= e(csrf_token()) ?>">
    <thead><tr><th>User</th><th>Account</th><th>Password last changed</th><th>First-login change</th><th>Reset required</th><th class="hide-xs">Last sign-in</th><th></th></tr></thead>
    <tbody id="pwBody">
    <?php foreach ($pwRows as $p): ?>
      <tr data-id="<?= (int)$p['id'] ?>">
        <td><div class="fw-semibold"><?= e($p['name']) ?></div><div class="small text-muted"><?= e($p['email']) ?> · <?= e(ucwords(str_replace('_', ' ', $p['role']))) ?></div></td>
        <td><span class="badge text-bg-<?= $p['status'] === 'active' ? 'success' : 'secondary' ?>"><?= $p['status'] === 'active' ? 'Active' : 'Deactivated' ?></span></td>
        <td class="small"><?= $p['password_changed_at'] ? e($p['changed_fmt']) : '<span class="text-muted">Never</span>' ?></td>
        <td><?= $p['first_login'] === 'pending' ? '<span class="badge text-bg-warning">Pending</span>' : '<span class="badge text-bg-success">Completed</span>' ?></td>
        <td><?php if ($p['reset_required']): ?><span class="badge text-bg-danger">Yes</span><div class="small text-muted">reset <?= e($p['reset_fmt']) ?><?= $p['reset_by'] ? ' by ' . e($p['reset_by']) : '' ?></div><?php else: ?><span class="text-muted small">No</span><?php endif; ?></td>
        <td class="small hide-xs"><?= $p['last_login_at'] ? e($p['login_fmt']) : '<span class="text-muted">Never</span>' ?></td>
        <td class="text-end"><?php if ($p['can_reset']): ?>
          <form method="post" action="<?= url('/agents/reset-password') ?>" class="d-inline" data-confirm-title="Reset password?" data-confirm-ok="Reset password" data-confirm="Reset the password for <?= e($p['name']) ?>? Their current password stops working immediately and any open session is signed out.">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-key"></i> Reset password</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; if (!$pwRows): ?><tr><td colspan="7"><?= empty_state('key', 'No accounts', 'There are no accounts you can manage.') ?></td></tr><?php endif; ?>
    </tbody>
  </table></div></div>
  <div class="form-text mt-2">A reset creates a random temporary password that is shown <b>once</b> and never stored in readable form. The user must choose their own password at the next sign-in. Status refreshes automatically.</div>
<?php endif; ?>

<?php if ($tab === 'agents'): ?>
  <div class="card"><div class="table-responsive">
  <table class="table table-hover align-middle mb-0">
    <thead><tr><th>User</th><th>Role</th><th>Numbers</th><th>Teams</th><th>Status</th><th class="hide-xs">Last sign-in</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($agents as $a):
        $a['channels'] = array_map('intval', array_filter(explode(',', (string)$a['channel_ids'])));
        $a['teams'] = array_map('intval', array_filter(explode(',', (string)$a['team_ids'])));
        $self = (int)$a['id'] === $myId;
        $protectedAccount = strcasecmp(trim((string)$a['email']), 'admin@maliksolution.com') === 0;
        $manage = can('users.manage') && in_array($a['role'], $assignable, true); ?>
      <tr class="<?= $a['status'] === 'active' ? '' : 'text-muted' ?>">
        <td><div class="d-flex align-items-center gap-2"><span class="avatar-sm" style="width:32px;height:32px"><?= e(strtoupper(mb_substr($a['name'], 0, 1))) ?><span class="presence-dot <?= e($a['live_presence']) ?>"></span></span>
          <div><div class="fw-semibold"><?= e($a['name']) ?><?= $self ? ' <span class="text-muted small">(you)</span>' : '' ?></div><div class="small text-muted"><?= e($a['email']) ?></div></div></div></td>
        <td><span class="badge text-bg-<?= $roleBadge[$a['role']] ?>"><?= e(role_label($a['role'])) ?></span></td>
        <td class="small"><?php if (in_array($a['role'], ['super_admin', 'admin'], true)) echo 'All'; else {
            $names = [];
            foreach ($channels as $c) if (in_array((int)$c['id'], $a['channels'], true)) $names[] = $c['name'];
            echo e($names ? implode(', ', $names) : '—'); } ?></td>
        <td class="small"><?php $tn = []; foreach ($teams as $t) if (in_array((int)$t['id'], $a['teams'], true)) $tn[] = $t['name']; echo e($tn ? implode(', ', $tn) : '—'); ?></td>
        <td><span class="badge text-bg-<?= $a['status'] === 'active' ? 'success' : 'secondary' ?>"><?= $a['status'] === 'active' ? 'Active' : 'Deactivated' ?></span>
            <?php if ($a['status'] === 'active'): ?><span class="small text-muted ms-1 text-capitalize"><?= e($a['live_presence']) ?></span><?php endif; ?></td>
        <td class="small text-muted hide-xs"><?= e($a['last_login_at'] ?: 'never') ?><?= $a['last_login_ip'] ? '<div>' . e($a['last_login_ip']) . '</div>' : '' ?></td>
        <td class="text-end text-nowrap">
          <?php if ($protectedAccount): ?>
          <span class="badge text-bg-light border text-muted">Protected account</span>
          <?php else: ?>
          <?php if ($manage || ($self && can('users.manage'))): ?>
          <button class="btn btn-sm btn-outline-primary" title="Edit" data-bs-toggle="modal" data-bs-target="#agModal" data-mode="edit" data-self="<?= $self ? 1 : 0 ?>"
            data-agent='<?= e(json_encode(array_diff_key($a, ['channel_ids' => 1, 'team_ids' => 1, 'last_login_at' => 1, 'last_login_ip' => 1, 'live_presence' => 1]))) ?>'><i class="fa-solid fa-pencil"></i></button>
          <?php endif; ?>
          <?php if ($manage && !$self): ?>
          <form class="d-inline" method="post" action="<?= url('/agents/toggle') ?>" data-confirm="<?= e($a['status'] === 'active' ? $a['name'] . ' will be signed out and can no longer log in.' : $a['name'] . ' will be able to sign in again.') ?>"
                data-confirm-title="<?= $a['status'] === 'active' ? 'Deactivate user?' : 'Activate user?' ?>" data-confirm-ok="<?= $a['status'] === 'active' ? 'Deactivate' : 'Activate' ?>">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <button class="btn btn-sm btn-outline-<?= $a['status'] === 'active' ? 'secondary' : 'success' ?>" title="<?= $a['status'] === 'active' ? 'Deactivate' : 'Activate' ?>"><i class="fa-solid fa-<?= $a['status'] === 'active' ? 'user-slash' : 'user-check' ?>"></i></button></form>
            <form class="d-inline" method="post" action="<?= url('/agents/delete') ?>" data-confirm="<?= e($a['name']) ?> will be deleted and their chats become unassigned." data-confirm-title="Delete user?" data-confirm-ok="Delete">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="fa-solid fa-trash"></i></button></form>
          <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>

<?php elseif ($tab === 'teams'): ?>
  <div class="card"><div class="table-responsive">
  <table class="table table-hover align-middle mb-0">
    <thead><tr><th>Team</th><th>Members</th><th>Open chats</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($teams as $t):
        $mids = array_map('intval', array_filter(explode(',', (string)$t['member_ids'])));
        $mn = []; foreach ($agents as $a) if (in_array((int)$a['id'], $mids, true)) $mn[] = $a['name']; ?>
      <tr>
        <td><div class="fw-semibold"><?= e($t['name']) ?></div><div class="small text-muted"><?= e($t['description']) ?></div></td>
        <td class="small"><?= e($mn ? implode(', ', $mn) : '—') ?></td>
        <td><?= (int)$t['open_chats'] ?></td>
        <td class="text-end text-nowrap">
          <?php if (can('teams.manage')): ?>
          <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#tmModal" data-mode="edit"
            data-team='<?= e(json_encode(['id' => $t['id'], 'name' => $t['name'], 'description' => $t['description'], 'members' => $mids])) ?>'><i class="fa-solid fa-pencil"></i></button>
          <form class="d-inline" method="post" action="<?= url('/teams/delete') ?>" data-confirm="Chats in this team stay open but lose the team label." data-confirm-title="Delete team?" data-confirm-ok="Delete">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-trash"></i></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; if (!$teams): ?>
      <tr><td colspan="4"><?= empty_state('fa-people-group', 'No teams yet', 'Group agents (e.g. Sales, Support) and route chats to a team from the inbox.') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div></div>

<?php else: /* roles & permissions */ ?>
  <form method="post" action="<?= url('/roles') ?>">
    <?= csrf_field() ?>
    <div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th style="min-width:340px">Permission</th>
        <?php foreach (Permissions::ROLES as $rk => $rl): ?><th class="text-center"><?= e($rl) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php $group = null; foreach (Permissions::ALL as $pk => [$plabel, $pgroup]):
          if ($group !== $pgroup): $group = $pgroup; ?>
          <tr class="table-light"><td colspan="5" class="small fw-semibold text-uppercase text-muted"><?= e($pgroup) ?></td></tr>
      <?php endif; $locked = in_array($pk, Permissions::LOCKED, true); ?>
        <tr><td><?= e($plabel) ?> <?= $locked ? '<i class="fa-solid fa-lock text-muted ms-1" title="Super Admin only"></i>' : '' ?><div class="small text-muted"><code><?= e($pk) ?></code></div></td>
          <?php foreach (Permissions::ROLES as $rk => $rl): $on = $matrix[$rk][$pk]; $fixed = $rk === 'super_admin' || $locked; ?>
            <td class="text-center">
              <input type="checkbox" class="form-check-input" <?= $on ? 'checked' : '' ?> <?= $fixed ? 'disabled' : 'name="perm[' . e($rk) . '][' . e($pk) . ']" value="1"' ?> aria-label="<?= e($rl . ': ' . $pk) ?>">
            </td>
          <?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody></table></div></div>
    <div class="d-flex gap-2 mt-3">
      <button class="btn btn-success"><i class="fa-solid fa-floppy-disk"></i> Save permissions</button>
      <button class="btn btn-outline-secondary" type="submit" formaction="<?= url('/roles/reset') ?>" formnovalidate>Restore defaults</button>
    </div>
    <div class="form-text mt-2">Changes apply on each user's next request. Super Admin always has every permission; locked permissions can never be delegated.</div>
  </form>
<?php endif; ?>
</div>

<div class="modal fade" id="agModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" method="post" id="agForm" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="id">
  <div class="modal-header"><h5 class="modal-title">User</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label">Name</label><input name="name" class="form-control" required></div>
    <div class="mb-3"><label class="form-label">Email</label><input name="email" type="email" class="form-control" required></div>
    <div class="mb-3" id="pwWrap"><label class="form-label">Password</label><input name="password" type="password" class="form-control" minlength="10" autocomplete="new-password">
      <div class="form-text" id="pwHelp"></div></div>
    <div class="row g-3 mb-3">
      <div class="col-6"><label class="form-label">Role</label><select name="role" class="form-select">
        <?php foreach (Permissions::ROLES as $rk => $rl): if (!in_array($rk, $assignable, true)) continue; ?><option value="<?= $rk ?>" <?= $rk === 'agent' ? 'selected' : '' ?>><?= e($rl) ?></option><?php endforeach; ?></select></div>
      <div class="col-6"><label class="form-label">Status</label><select name="status" class="form-select"><option value="active">Active</option><option value="disabled">Deactivated</option></select></div>
    </div>
    <div id="chWrap">
      <label class="form-label">Numbers this user can access</label>
      <?php foreach ($channels as $c): ?>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="channels[]" value="<?= (int)$c['id'] ?>" id="chk<?= (int)$c['id'] ?>">
          <label class="form-check-label" for="chk<?= (int)$c['id'] ?>"><?= e($c['name']) ?> <span class="text-muted small"><?= e($c['display_phone']) ?></span></label></div>
      <?php endforeach; if (!$channels): ?><div class="text-muted small">No numbers connected yet.</div><?php endif; ?>
    </div>
    <div class="form-text d-none" id="allNote">Admins and Super Admins can access every number.</div>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Save</button></div>
</form></div></div>

<div class="modal fade" id="tmModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" method="post" id="tmForm">
  <?= csrf_field() ?><input type="hidden" name="id">
  <div class="modal-header"><h5 class="modal-title">Team</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label">Team name</label><input name="name" class="form-control" required maxlength="100"></div>
    <div class="mb-3"><label class="form-label">Description</label><input name="description" class="form-control" maxlength="255"></div>
    <label class="form-label">Members</label>
    <?php foreach ($agents as $a): if ($a['status'] !== 'active') continue; ?>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="members[]" value="<?= (int)$a['id'] ?>" id="mem<?= (int)$a['id'] ?>">
        <label class="form-check-label" for="mem<?= (int)$a['id'] ?>"><?= e($a['name']) ?> <span class="text-muted small">· <?= e(role_label($a['role'])) ?></span></label></div>
    <?php endforeach; ?>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Save</button></div>
</form></div></div>

<script>
(() => {
  const f = document.getElementById('agForm');
  const syncRole = () => {
    const perNumber = ['manager', 'agent'].includes(f.role.value);
    document.getElementById('chWrap').classList.toggle('d-none', !perNumber);
    document.getElementById('allNote').classList.toggle('d-none', perNumber);
  };
  f.role.addEventListener('change', syncRole);
  document.getElementById('agModal').addEventListener('show.bs.modal', ev => {
    const b = ev.relatedTarget, edit = b.dataset.mode === 'edit', self = b.dataset.self === '1';
    f.reset(); f.action = '<?= url('/agents') ?>' + (edit ? '/update' : '');
    f.password.required = !edit;
    const agentEdit = edit && JSON.parse(b.dataset.agent).role === 'agent';   // agent passwords are only ever reset from the Passwords tab
    document.getElementById('pwWrap').classList.toggle('d-none', self || agentEdit);
    f.password.disabled = self || agentEdit;
    document.getElementById('pwHelp').textContent = edit ? 'Leave blank to keep the current password. A new one must be changed at next sign-in.'
      : 'Temporary password (min 10 characters, letters + numbers). The user must change it at first sign-in.';
    f.role.disabled = self; f.status.disabled = self;
    if (edit) {
      const a = JSON.parse(b.dataset.agent);
      for (const k of ['id','name','email','status']) f[k].value = a[k];
      if (![...f.role.options].some(o => o.value === a.role)) f.role.add(new Option(a.role.replace('_', ' '), a.role));
      f.role.value = a.role;
      f.querySelectorAll('[name="channels[]"]').forEach(c => c.checked = a.channels.includes(+c.value));
    }
    syncRole();
  });
  document.getElementById('tmModal').addEventListener('show.bs.modal', ev => {
    const tf = document.getElementById('tmForm'), b = ev.relatedTarget, edit = b.dataset.mode === 'edit';
    tf.reset(); tf.action = '<?= url('/teams') ?>' + (edit ? '/update' : '');
    if (edit) {
      const t = JSON.parse(b.dataset.team);
      tf.id.value = t.id; tf.name.value = t.name; tf.description.value = t.description ?? '';
      tf.querySelectorAll('[name="members[]"]').forEach(c => c.checked = t.members.includes(+c.value));
    }
  });
})();
</script>
<?php if ($tab === 'passwords' && can('users.manage')): ?>
<script>
// Live status: the existing polling transport (App.realtime) refreshes the table; flags and timestamps only, never a password.
(() => {
  const body = document.getElementById('pwBody'), tbl = document.getElementById('pwTable');
  if (!body || !window.App) return;
  const esc = App.esc, badge = (c, t) => '<span class="badge text-bg-' + c + '">' + t + '</span>';
  const row = p => '<tr data-id="' + p.id + '"><td><div class="fw-semibold">' + esc(p.name) + '</div><div class="small text-muted">' + esc(p.email) + ' · ' + esc(p.role.replace('_', ' ')) + '</div></td>'
    + '<td>' + badge(p.status === 'active' ? 'success' : 'secondary', p.status === 'active' ? 'Active' : 'Deactivated') + '</td>'
    + '<td class="small">' + (p.changed_fmt ? esc(p.changed_fmt) : '<span class="text-muted">Never</span>') + '</td>'
    + '<td>' + (p.first_login === 'pending' ? badge('warning', 'Pending') : badge('success', 'Completed')) + '</td>'
    + '<td>' + (p.reset_required ? badge('danger', 'Yes') + '<div class="small text-muted">reset ' + esc(p.reset_fmt || '') + (p.reset_by ? ' by ' + esc(p.reset_by) : '') + '</div>' : '<span class="text-muted small">No</span>') + '</td>'
    + '<td class="small hide-xs">' + (p.login_fmt ? esc(p.login_fmt) : '<span class="text-muted">Never</span>') + '</td>'
    + '<td class="text-end">' + (p.can_reset ? '<form method="post" action="' + esc(tbl.dataset.resetUrl) + '" class="d-inline" data-confirm-title="Reset password?" data-confirm-ok="Reset password" data-confirm="'
      + esc('Reset the password for ' + p.name + '? Their current password stops working immediately and any open session is signed out.') + '">'
      + '<input type="hidden" name="_csrf" value="' + esc(tbl.dataset.csrf) + '"><input type="hidden" name="id" value="' + p.id + '">'
      + '<button class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-key"></i> Reset password</button></form>' : '') + '</td></tr>';
  App.realtime.watch('password-status', {
    interval: 30000,
    fetch: () => App.api(tbl.dataset.url, { quiet: true }),
    onData: r => {
      if (!r || !r.ok || document.querySelector('.modal.show')) return;   // never rebuild while a confirmation dialog is open
      body.innerHTML = r.items.map(row).join('');
    },
  });
})();
</script>
<?php endif; ?>
<?php view('layout/footer'); ?>
