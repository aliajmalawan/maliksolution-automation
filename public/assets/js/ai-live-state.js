/* AI Employees: honest "is this page really updating?" logic. Pure functions, no DOM, so they can be unit-tested in node. */
(function (root) {
  'use strict';
  // state: 'live'   = a refresh succeeded recently
  //        'paused' = tab hidden / user is typing: nothing is being fetched on purpose
  //        'stale'  = refreshes are failing (offline, session expired, server error) for longer than allowed
  //        'wait'   = no refresh has succeeded yet
  function liveState({ now, lastOk, interval, hidden }) {
    if (hidden) return 'paused';
    if (lastOk == null) return 'wait';
    return (now - lastOk) > interval * 2.5 + 2000 ? 'stale' : 'live';
  }
  const pad = n => String(n).padStart(2, '0');
  const clock = ms => { const d = new Date(ms); return pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()); };
  function liveText(state, lastOk, interval) {
    const at = lastOk == null ? '' : clock(lastOk);
    const every = Math.round(interval / 1000);
    switch (state) {
      case 'live': return 'Live · updated ' + at + ' · refreshes every ' + every + ' s';
      case 'paused': return 'Paused (tab in background or a form is open) · last update ' + (at || 'none yet');
      case 'stale': return 'Not updating — last successful update ' + at + '. Check your connection or reload.';
      default: return 'Connecting…';
    }
  }
  // KPI/ops numbers from /ai-employees/stats, keyed by the data-kpi / data-ops-count attributes used in _live.php
  function kpiValues(s) {
    const a = s.agents || {}, t = s.tasks || {};
    return { total: a.total, active: a.active, available: a.available, busy: a.busy, running: t.running, completed: t.completed,
             failed: t.failed, approvals: t.pending_approvals, pending: t.pending };
  }
  const api = { liveState, liveText, kpiValues };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.AiLive = api;
})(typeof window !== 'undefined' ? window : globalThis);
