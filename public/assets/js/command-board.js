/* Task Board / task detail: Cancel, Retry, Send (drafts) and Assign (pending tasks) through the Command Center endpoints. */
(function () {
  'use strict';
  const root = document.querySelector('[data-board-agents]');
  if (!root) return;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const msg = (text, bad) => { const el = document.querySelector('[data-board-msg]'); if (el) { el.textContent = text; el.classList.toggle('is-error', !!bad); } };
  try {
    const agents = JSON.parse(root.dataset.boardAgents || '[]');
    document.querySelectorAll('[data-board-assign]').forEach(sel => { sel.insertAdjacentHTML('beforeend', agents.map(a => '<option value="' + a.id + '">' + esc(a.name) + ' · ' + esc(a.department) + '</option>').join('')); });
  } catch (_) { /* no employees to offer */ }
  document.addEventListener('click', async e => {
    const d = e.target.closest('[data-board-decide]');
    if (d && window.App) {
      e.preventDefault();
      const decision = d.dataset.boardDecide, note = (document.querySelector('[data-board-note]')?.value || '').trim();
      if (decision !== 'approve' && note.length < 3) { msg(decision === 'reject' ? 'Write a short reason for rejecting.' : 'Say what should be changed.', true); return; }
      if (decision === 'reject' && !(await App.confirm({ title: 'Reject this task?', text: 'It will be cancelled and n8n will stop it.', ok: 'Reject' }))) return;
      document.querySelectorAll('[data-board-decide]').forEach(x => { x.disabled = true; });
      try { await App.api('/ai-employees/command/decide', { method: 'POST', json: { id: Number(d.dataset.id), decision, note } }); location.reload(); }
      catch (err) { msg(err.message || 'The decision failed.', true); document.querySelectorAll('[data-board-decide]').forEach(x => { x.disabled = false; }); }
      return;
    }
    const b = e.target.closest('[data-board-act]');
    if (!b || !window.App) return;
    e.preventDefault();
    const name = b.dataset.boardAct, id = Number(b.dataset.id), json = { id };
    if (name === 'assign') { json.agent_id = Number(document.querySelector('[data-board-assign]')?.value || 0); if (!json.agent_id) { msg('Choose an AI employee first.', true); return; } }
    if (name === 'cancel' && !(await App.confirm({ title: 'Cancel this task?', text: 'It will stop and n8n will not be able to continue it.', ok: 'Cancel task' }))) return;
    b.disabled = true;
    try { await App.api('/ai-employees/command/' + name, { method: 'POST', json }); location.reload(); }
    catch (err) { msg(err.message || 'The action failed.', true); b.disabled = false; }
  });
})();
