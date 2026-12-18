/* Rules Assistant page: rule editor modal + test simulator (the simulator never sends or logs anything). */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const form = $('#ruleForm'); if (!form) return;
  const modal = () => bootstrap.Modal.getOrCreateInstance($('#ruleModal'));
  const toggleType = () => { const cond = ['welcome', 'away'].includes(form.rule_type.value); document.querySelectorAll('.phrase-fields').forEach(e => e.hidden = cond); };
  form.rule_type.addEventListener('change', toggleType);

  function fill(r) {
    $('#ruleTitle').textContent = r ? 'Edit rule' : 'New rule';
    form.id.value = r ? r.id : '';
    form.name.value = r ? (r.name || '') : '';
    form.rule_type.value = r ? r.rule_type : 'keyword';
    form.phrases.value = r ? [r.keyword].concat((r.phrases || '').split(/\r?\n/)).filter(x => x && !/^\(.*\)$/.test(x)).join('\n') : '';
    form.match_type.value = r ? r.match_type : 'word';
    form.channel_id.value = r && r.channel_id ? r.channel_id : '0';
    form.reply.value = r ? r.reply : '';
    form.priority.value = r ? r.priority : 100;
    form.hours_scope.value = r ? r.hours_scope : 'any';
    form.cooldown_minutes.value = r ? r.cooldown_minutes : 60;
    toggleType(); modal().show();
  }
  $('#ruleNew').addEventListener('click', () => fill(null));
  document.querySelectorAll('.rule-edit').forEach(b => b.addEventListener('click', () => fill(JSON.parse(b.closest('tr').dataset.rule))));

  const out = $('#simOut'), esc = s => App.esc(String(s ?? ''));
  $('#simForm').addEventListener('submit', async ev => {
    ev.preventDefault();
    const f = ev.target;
    try {
      const d = await App.api('/automation/rules/test', { method: 'POST', json: { text: f.text.value, channel_id: +f.channel_id.value, at: f.at.value, first_contact: f.first_contact.checked ? '1' : '0' } });
      let h = `<div class="mb-2">${d.open_now ? 'Inside' : 'Outside'} business hours at that moment (${esc(d.timezone)}).</div>`;
      (d.notes || []).forEach(n => h += `<div class="alert alert-warning py-1 px-2 mb-2">${esc(n)}</div>`);
      h += d.reply ? `<div class="alert alert-success py-2 mb-2"><strong>Rule “${esc(d.rule.name)}” would reply:</strong><div style="white-space:pre-wrap">${esc(d.reply)}</div></div>`
                   : `<div class="alert alert-secondary py-2 mb-2"><strong>No rule matches.</strong> ${esc(d.no_match_action)}</div>`;
      h += '<ul class="list-unstyled mb-0">' + d.trace.map(t => `<li>${t.result === 'winner' ? '✅' : t.result === 'match' ? '➖' : '▫️'} <strong>${esc(t.name)}</strong> <span class="text-muted">(priority ${t.priority}) — ${esc(t.why)}</span></li>`).join('') + '</ul>';
      out.innerHTML = h;
    } catch (e) { out.innerHTML = `<div class="alert alert-danger py-1 px-2">${esc(e.message)}</div>`; }
  });
})();
