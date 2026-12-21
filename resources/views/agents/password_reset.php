<?php
// One-time temporary password page. Rendered directly by AgentController::resetPassword (never via redirect, flash, session or JSON).
// Sent with Cache-Control: no-store; the password is not written to storage anywhere and is gone on reload.
view('layout/header', compact('title', 'active'));
$secure = is_https();
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Temporary password</h1><div class="sub">For <?= e($target['name']) ?> (<?= e($target['email']) ?>)</div></div></div>
  <div class="card" style="max-width:640px"><div class="card-body">
    <?php if (!$secure): ?><div class="alert alert-warning small">This page is not served over HTTPS. Do not use this on a shared or untrusted network.</div><?php endif; ?>
    <div class="alert alert-warning small mb-3"><i class="fa-solid fa-triangle-exclamation"></i> <b>Shown only once.</b> It is not stored in readable form and cannot be shown again. Reloading or leaving this page loses it — if that happens, reset the password again.</div>
    <label class="form-label">Temporary password</label>
    <div class="input-group mb-3">
      <input type="text" class="form-control font-monospace fs-5" id="tempPw" value="<?= e($temp) ?>" readonly autocomplete="off" spellcheck="false">
      <button type="button" class="btn btn-outline-primary" id="copyPw"><i class="fa-solid fa-copy"></i> Copy</button>
    </div>
    <ul class="small text-muted ps-3 mb-3">
      <li>Give it to <?= e($target['name']) ?> through a private channel (in person or a direct message), not in a group chat.</li>
      <li>Their previous password no longer works and any open session was signed out.</li>
      <li>They must choose their own new password at the next sign-in.</li>
    </ul>
    <a class="btn btn-primary" href="<?= url('/agents?tab=passwords') ?>" id="donePw">Done — back to Passwords</a>
    <div class="small text-muted mt-2" id="hideNote">This password hides itself after 60 seconds.</div>
  </div></div>
</div>
<script>
(() => {
  const i = document.getElementById('tempPw');
  document.getElementById('copyPw').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(i.value); App.toast('Copied', 'success', 2000); } catch (_) { i.select(); document.execCommand('copy'); }
  });
  setTimeout(() => { i.value = ''; i.placeholder = 'Hidden — reset again if you still need one'; document.getElementById('hideNote').textContent = 'Hidden.'; }, 60000);
})();
</script>
<?php view('layout/footer'); ?>
