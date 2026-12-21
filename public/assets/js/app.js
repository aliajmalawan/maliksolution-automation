/* Malik Solution — shared UI runtime: API client, toasts, confirm dialogs, loaders, realtime, top bar. */
window.App = (() => {
  const meta = n => document.querySelector(`meta[name="${n}"]`)?.content || '';
  const csrf = () => meta('csrf-token');
  const base = () => meta('app-url');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---------- regional settings (System Settings): refresh interval, time zone, date/time formats ----------
  const cfg = Object.assign({ refresh: 3, tz: undefined, dateFormat: 'd M Y', timeFormat: 'H:i', notifySound: false, notifyDesktop: false, titleCount: true },
    (() => { try { return JSON.parse(meta('app-config')); } catch { return {}; } })());
  /** polling interval in ms: the configured refresh seconds times a factor (lists and badges refresh a little slower than the open chat) */
  const refresh = (mult = 1) => Math.max(2000, Math.round(cfg.refresh * 1000 * mult));
  const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  /** wall-clock parts of an instant in the company time zone */
  const parts = v => {
    const d = v instanceof Date ? v : new Date(v);
    let p = {};
    try {
      new Intl.DateTimeFormat('en-GB', { timeZone: cfg.tz, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', hourCycle: 'h23', weekday: 'long' })
        .formatToParts(d).forEach(x => { p[x.type] = x.value; });
    } catch { return { y: d.getFullYear(), mo: d.getMonth() + 1, d: d.getDate(), h: d.getHours(), mi: d.getMinutes(), wd: d.getDay() }; }
    return { y: +p.year, mo: +p.month, d: +p.day, h: +p.hour % 24, mi: +p.minute, wd: DAYS.indexOf(p.weekday) };
  };
  /** PHP date() subset: d j m n M F Y y H G h g i A D l */
  const phpDate = (v, f) => {
    const t = parts(v), z = n => String(n).padStart(2, '0'), h12 = t.h % 12 || 12;
    const map = { d: z(t.d), j: t.d, m: z(t.mo), n: t.mo, M: MONTHS[t.mo - 1].slice(0, 3), F: MONTHS[t.mo - 1], Y: t.y, y: String(t.y).slice(-2), H: z(t.h), G: t.h, h: z(h12), g: h12,
      i: z(t.mi), A: t.h < 12 ? 'AM' : 'PM', D: DAYS[t.wd].slice(0, 3), l: DAYS[t.wd] };
    return f.replace(/[a-zA-Z]/g, c => (c in map ? map[c] : c));
  };
  const fmt = {
    date: v => phpDate(v, cfg.dateFormat), time: v => phpDate(v, cfg.timeFormat), dateTime: v => phpDate(v, cfg.dateFormat + ' ' + cfg.timeFormat),
    weekday: v => phpDate(v, 'D'), key: v => phpDate(v, 'Y-m-d'),
    isToday: v => phpDate(v, 'Y-m-d') === phpDate(new Date(), 'Y-m-d'), isYesterday: v => phpDate(v, 'Y-m-d') === phpDate(new Date(Date.now() - 864e5), 'Y-m-d'),
  };
  // ---------- top progress bar ----------
  const loader = (() => {
    let n = 0, el = null, t = null;
    const bar = () => el ||= document.getElementById('topLoader');
    return {
      start() { if (!bar()) return; if (n++ === 0) { clearTimeout(t); bar().className = ''; void bar().offsetWidth; bar().classList.add('on'); } },
      stop() { if (!bar()) return; if (--n <= 0) { n = 0; bar().classList.remove('on'); bar().classList.add('done'); t = setTimeout(() => { bar().className = ''; }, 500); } },
    };
  })();

  // ---------- toasts ----------
  const ICONS = { success: 'fa-circle-check text-success', danger: 'fa-circle-xmark text-danger', error: 'fa-circle-xmark text-danger', warning: 'fa-triangle-exclamation text-warning', info: 'fa-circle-info text-primary' };
  function toast(msg, type = 'info', ms = 5000) {
    const box = document.getElementById('toastBox'); if (!box) return alert(msg);
    const el = document.createElement('div');
    el.className = `app-toast ${type}`; el.setAttribute('role', 'status');
    el.innerHTML = `<i class="fa-solid ${ICONS[type] || ICONS.info} mt-1"></i><div class="small flex-grow-1">${esc(msg)}</div><button class="x" aria-label="Dismiss">&times;</button>`;
    const kill = () => { el.style.opacity = 0; el.style.transition = 'opacity .2s'; setTimeout(() => el.remove(), 200); };
    el.querySelector('.x').onclick = kill; box.appendChild(el);
    while (box.children.length > 4) box.firstChild.remove();
    if (ms) setTimeout(kill, ms);
  }

  // ---------- confirm dialog ----------
  let cm = null;
  function confirmDialog({ title = 'Are you sure?', text = '', ok = 'Confirm', danger = true } = {}) {
    return new Promise(resolve => {
      const m = document.getElementById('confirmModal'); if (!m) return resolve(window.confirm(text || title));
      cm ||= new bootstrap.Modal(m);
      m.querySelector('#confirmTitle').textContent = title;
      m.querySelector('#confirmText').textContent = text;
      const yes = m.querySelector('#confirmYes'); yes.textContent = ok; yes.className = 'btn ' + (danger ? 'btn-danger' : 'btn-success');
      let answered = false;
      const done = v => { if (answered) return; answered = true; yes.onclick = null; m.removeEventListener('hidden.bs.modal', onHide); resolve(v); };
      const onHide = () => done(false);
      m.addEventListener('hidden.bs.modal', onHide);
      yes.onclick = () => { done(true); cm.hide(); };
      cm.show();
    });
  }

  // ---------- API ----------
  async function api(path, opts = {}) {
    const o = { method: 'GET', headers: {}, ...opts };
    o.headers['X-Requested-With'] = 'XMLHttpRequest';
    o.headers['Accept'] = 'application/json';
    if (o.method !== 'GET') o.headers['X-CSRF-Token'] = csrf();
    if (o.json) { o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(o.json); }
    const quiet = o.quiet; // background polling: no progress bar
    if (!quiet) loader.start();
    try {
      let res;
      try { res = await fetch(base() + path, o); }
      catch (_) { throw new Error('Network problem — check your connection.'); }
      let data = null; try { data = await res.json(); } catch (_) {}
      if (res.status === 401) { location.href = base() + '/login'; throw new Error('Signed out'); }
      if (!res.ok || (data && data.ok === false)) {
        const err = new Error((data && data.error) || `Request failed (${res.status})`); err.data = data; throw err;
      }
      return data;
    } finally { if (!quiet) loader.stop(); }
  }

  // ---------- live updates ----------
  /**
   * UI code only calls realtime.watch(topic, {fetch, onData, interval}).
   * Default transport = AJAX polling (pauses while the tab is hidden). For WebSockets later call
   * realtime.useTransport({ subscribe(topic, push) {...; return unsubscribe} }): the transport calls push()
   * when the server signals a change, and the same fetch/onData run — no feature code changes.
   * Server counterpart: App\Services\RealtimePublisher.
   */
  const realtime = (() => {
    let transport = null; const watchers = new Set();
    const run = async w => { if (w.busy) return; w.busy = true; try { const d = await w.fetch(); if (d !== undefined && !w.stopped) w.onData(d); } catch (_) {} finally { w.busy = false; } };
    function arm(w) {
      if (transport) { w.unsub = transport.subscribe(w.topic, () => run(w)); run(w); return; }
      w.timer = setInterval(() => { if (!document.hidden) run(w); }, w.interval); run(w);
    }
    const disarm = w => { clearInterval(w.timer); if (w.unsub) w.unsub(); w.timer = w.unsub = null; };
    return {
      watch(topic, { fetch, onData, interval = 5000 }) {
        const w = { topic, fetch, onData, interval, busy: false, stopped: false };
        watchers.add(w); arm(w);
        return () => { w.stopped = true; disarm(w); watchers.delete(w); };
      },
      poke(topic) { watchers.forEach(w => { if (w.topic === topic) run(w); }); },
      useTransport(t) { transport = t; watchers.forEach(w => { disarm(w); arm(w); }); },
    };
  })();

  return { api, esc, csrf, base, toast, confirm: confirmDialog, loader, realtime, cfg, refresh, fmt };
})();

/* ---------- page wiring ---------- */
document.addEventListener('DOMContentLoaded', () => {
  const $ = id => document.getElementById(id);

  // server flash messages → toasts
  (window.__flash || []).forEach(([t, m]) => App.toast(m, t, 7000));

  // sidebar (mobile)
  const closeSide = () => document.body.classList.remove('sidebar-open');
  $('menuBtn')?.addEventListener('click', () => document.body.classList.toggle('sidebar-open'));
  $('sidebarBackdrop')?.addEventListener('click', closeSide);
  document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSide));

  // forms: confirm dialogs + loading state on submit buttons
  document.addEventListener('submit', async e => {
    const f = e.target; if (!(f instanceof HTMLFormElement) || f.dataset.noLoader !== undefined) return;
    if (f.dataset.confirm && !f.dataset.confirmed) {
      e.preventDefault();
      const ok = await App.confirm({ title: f.dataset.confirmTitle || 'Are you sure?', text: f.dataset.confirm, ok: f.dataset.confirmOk || 'Confirm' });
      if (ok) { f.dataset.confirmed = '1'; f.requestSubmit(e.submitter || undefined); }
      return;
    }
    if (e.defaultPrevented) return;
    const b = e.submitter || f.querySelector('button:not([type]),button[type=submit]');
    if (b) { setTimeout(() => { b.classList.add('btn-loading'); b.disabled = true; }, 0); }
    App.loader.start();
  });
  window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); }); // clear stuck spinners on back/forward

  // errors never fail silently
  window.addEventListener('unhandledrejection', e => { if (e.reason?.message && e.reason.message !== 'Signed out') App.toast(e.reason.message, 'danger'); });

  // active channel selector
  $('activeChannel')?.addEventListener('change', async e => {
    try { await App.api('/api/active-channel', { method: 'POST', json: { channel_id: +e.target.value } }); location.reload(); }
    catch (err) { App.toast(err.message, 'danger'); }
  });

  // global search
  const inp = $('globalSearch'), pop = $('searchPop');
  if (inp) {
    let t, seq = 0;
    const hide = () => pop.classList.remove('show');
    const render = items => {
      pop.innerHTML = items.length ? items.map(i => `<a class="search-item" href="${App.esc(i.url)}"><span class="ic"><i class="fa-solid ${App.esc(i.icon)}"></i></span>
          <span class="min-w-0"><span class="t d-block">${App.esc(i.title)}</span><span class="s d-block">${App.esc(i.type)} · ${App.esc(i.sub)}</span></span></a>`).join('')
        : '<div class="empty-state py-4"><div class="small">No results</div></div>';
      pop.classList.add('show');
    };
    inp.addEventListener('input', () => {
      clearTimeout(t); const q = inp.value.trim(); if (q.length < 2) return hide();
      t = setTimeout(async () => {
        const my = ++seq;
        try { const r = await App.api('/api/search?q=' + encodeURIComponent(q), { quiet: true }); if (my === seq) render(r.items); } catch (_) {}
      }, 250);
    });
    inp.addEventListener('keydown', e => { if (e.key === 'Escape') { hide(); inp.blur(); } if (e.key === 'Enter') pop.querySelector('a')?.click(); });
    document.addEventListener('click', e => { if (!e.target.closest('#tbSearch')) hide(); });
    $('searchToggle')?.addEventListener('click', () => { $('tbSearch').classList.toggle('open'); inp.focus(); });
  }

  // notifications (bell) + sidebar unread badge + tab title
  // personal notification preferences (the company switches in System Settings decide what is offered at all)
  const pref = (k, d) => { try { return localStorage.getItem('awan.' + k) ?? d; } catch { return d; } };
  const setPref = (k, v) => { try { localStorage.setItem('awan.' + k, v); } catch { /* private mode */ } };
  const beep = () => {
    try {
      const Ctx = window.AudioContext || window.webkitAudioContext; if (!Ctx) return;
      const c = new Ctx(), o = c.createOscillator(), g = c.createGain();
      o.type = 'sine'; o.frequency.value = 880; g.gain.setValueAtTime(0.0001, c.currentTime); g.gain.exponentialRampToValueAtTime(0.15, c.currentTime + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + 0.35);
      o.connect(g); g.connect(c.destination); o.start(); o.stop(c.currentTime + 0.4); o.onended = () => c.close();
    } catch { /* browsers may block audio until the user has interacted with the page */ }
  };
  const notifyNew = item => {
    if (App.cfg.notifySound && pref('sound', '1') !== '0') beep();
    if (App.cfg.notifyDesktop && pref('desktop', '0') === '1' && 'Notification' in window && Notification.permission === 'granted' && document.hidden) {
      const n = new Notification(item.title, { body: item.body || 'New message', tag: 'awan-inbox' });
      n.onclick = () => { window.focus(); location.href = item.url; n.close(); };
    }
  };
  const prefs = $('notifPrefs');
  if (prefs && (App.cfg.notifySound || App.cfg.notifyDesktop)) {
    prefs.classList.remove('d-none');
    prefs.innerHTML = (App.cfg.notifySound ? `<label class="form-check form-check-inline mb-0"><input class="form-check-input" type="checkbox" id="prefSound" ${pref('sound', '1') !== '0' ? 'checked' : ''}> Sound</label>` : '')
      + (App.cfg.notifyDesktop && 'Notification' in window ? `<label class="form-check form-check-inline mb-0"><input class="form-check-input" type="checkbox" id="prefDesktop" ${pref('desktop', '0') === '1' && Notification.permission === 'granted' ? 'checked' : ''}> Desktop alerts</label>` : '');
    $('prefSound')?.addEventListener('change', e => setPref('sound', e.target.checked ? '1' : '0'));
    $('prefDesktop')?.addEventListener('change', async e => {
      if (!e.target.checked) return setPref('desktop', '0');
      const r = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
      if (r === 'granted') setPref('desktop', '1'); else { e.target.checked = false; setPref('desktop', '0'); App.toast('Your browser blocked notifications for this site. Allow them in the address-bar site settings.', 'warning'); }
    });
  }
  const bell = $('bellCount'); let lastCount = null, lastHandover = null, firstLoad = true;
  const baseTitle = document.title;
  if (bell) App.realtime.watch('notifications', {
    interval: App.refresh(1.7),
    fetch: () => App.api('/api/notifications', { quiet: true }),
    onData: r => {
      // handovers waiting for a person (additive field; polling only runs while this page is open and visible, so it never reaches a closed Inbox)
      const ho = r.handover || { count: 0, urgent: 0, items: [] };
      const total = r.count + ho.count;
      const navHo = $('nav-handover'); if (navHo) { navHo.textContent = ho.count > 99 ? '99+' : ho.count; navHo.classList.toggle('d-none', !ho.count); navHo.classList.toggle('text-bg-danger', !!ho.urgent || !!ho.overdue); navHo.classList.toggle('text-bg-warning', !ho.urgent && !ho.overdue); }
      bell.textContent = total > 99 ? '99+' : total; bell.classList.toggle('d-none', !total);
      document.title = (total && App.cfg.titleCount ? `(${total}) ` : '') + baseTitle.replace(/^\(\d+\)\s/, '');
      if (!firstLoad && lastCount !== null && r.count > lastCount && r.items[0]) { App.toast(`New message — ${r.items[0].title}`, 'info', 4000); notifyNew(r.items[0]); }
      if (!firstLoad && lastHandover !== null && ho.count > lastHandover && ho.items[0]) { App.toast(ho.items[0].title, ho.urgent ? 'danger' : 'warning', 6000); notifyNew({ title: ho.items[0].title, body: ho.items[0].body, url: ho.items[0].url }); }
      firstLoad = false; lastCount = r.count; lastHandover = ho.count;
      const list = $('bellList');
      let html = ho.items.map(i => `<a class="notif-item" href="${App.esc(i.url)}">
          <div class="d-flex justify-content-between"><span class="fw-semibold small">${App.esc(i.title)}</span><span class="badge ${i.urgent || i.overdue ? 'text-bg-danger' : 'text-bg-warning'}">${i.overdue ? 'overdue' : (i.urgent ? 'urgent' : 'handover')}</span></div>
          <div class="small text-muted text-truncate">${App.esc(i.body || '')}</div></a>`).join('') + r.items.map(i => `<a class="notif-item" href="${App.esc(i.url)}">
          <div class="d-flex justify-content-between"><span class="fw-semibold small">${App.esc(i.title)}</span><span class="unread-badge">${i.unread}</span></div>
          <div class="small text-muted text-truncate">${App.esc(i.body || '')}</div>
          <span class="chip" style="background:${App.esc(i.color)}">${App.esc(i.channel)}</span></a>`).join('');
      if (r.failed) html += `<a class="notif-item" href="${App.base()}/logs/api"><i class="fa-solid fa-triangle-exclamation text-danger me-1"></i><span class="small">${r.failed} message(s) failed to send in the last 24h</span></a>`;
      list.innerHTML = html || '<div class="empty-state py-4"><div class="ic" style="width:48px;height:48px;font-size:1.1rem"><i class="fa-regular fa-bell"></i></div><div class="small">You are all caught up</div></div>';
    },
  });
  const nav = $('nav-unread');
  if (nav) App.realtime.watch('inbox-badge', {
    interval: App.refresh(1.7), fetch: () => App.api('/api/unread', { quiet: true }),
    onData: r => { nav.textContent = r.unread; nav.classList.toggle('d-none', !r.unread); },
  });

  // presence: heartbeat + status picker
  const setDots = s => { ['presenceDot', 'avatarDot'].forEach(id => { const d = $(id); if (d) d.className = 'presence-dot ' + s; }); if ($('presenceLabel')) $('presenceLabel').textContent = s; };
  document.querySelectorAll('[data-presence]').forEach(b => b.addEventListener('click', async () => {
    try { const r = await App.api('/api/presence', { method: 'POST', json: { state: b.dataset.presence } }); setDots(r.state); App.toast(`You are now ${r.state}`, 'success', 2500); }
    catch (err) { App.toast(err.message, 'danger'); }
  }));
  App.realtime.watch('presence', { interval: 30000, fetch: () => App.api('/api/presence', { method: 'POST', json: {}, quiet: true }), onData: r => setDots(r.state) });
});
