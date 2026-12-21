/* Inbox UI: polling list + thread, send text/media/template, assign, status, notes. */
(() => {
  const { api, esc } = App;
  const $ = id => document.getElementById(id);
  const root = $('inbox');
  const ME = +root.dataset.me;
  // What this role may do (server re-checks every action; this only hides controls that would be refused).
  const CAP = Object.fromEntries(['reply', 'attach', 'note', 'resolve', 'assign', 'delete'].map(k => [k, root.dataset[k] === '1']));
  const hideIf = (id, cond) => $(id).classList.toggle('d-none', cond);
  hideIf('fAssign', !CAP.assign); hideIf('fTeam', !CAP.assign); hideIf('fStatus', !CAP.resolve); hideIf('transferBtn', !CAP.assign); hideIf('resolveBtn', !CAP.resolve);
  hideIf('clearChatBtn', !CAP.delete);
  hideIf('attachBtn', !CAP.attach); hideIf('emojiBtn', !CAP.reply && !CAP.note); hideIf('tplBtn', !CAP.reply); hideIf('sendBtn', !CAP.reply); hideIf('noteBtn', !CAP.note);
  hideIf('composer', !CAP.reply && !CAP.note);

  const st = {
    filter: root.dataset.filter || 'all', channel: +root.dataset.channel || 0, source: root.dataset.source || '', q: '',
    convId: 0, conv: null, lastId: 0, lastNote: 0, items: [], file: null, tpls: [], sending: false,
  };

  // ---------- helpers ----------
  const initials = n => (n || '?').replace(/^\+/, '').trim().split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '#';
  const fmtTime = iso => App.fmt.time(iso);
  const fmtList = iso => {
    if (!iso) return '';
    const d = new Date(iso), now = new Date();
    if (App.fmt.isToday(iso)) return fmtTime(iso);
    if ((now - d) < 6 * 864e5) return App.fmt.weekday(iso);
    return App.fmt.date(iso);
  };
  const fmtDay = iso => {
    if (App.fmt.isToday(iso)) return 'Today';
    if (App.fmt.isYesterday(iso)) return 'Yesterday';
    return App.fmt.date(iso);
  };
  const linkify = s => esc(s).replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
  const toast = (msg, type = 'danger') => App.toast(msg, type);

  // ---------- conversation list ----------
  async function loadList() {
    try {
      const p = new URLSearchParams({ filter: st.filter, channel_id: st.channel, q: st.q });
      if (st.source) p.set('source', st.source);
      const r = await api('/api/conversations?' + p, { quiet: true });
      st.items = r.items; renderList(); renderCounts(r.counts);
    } catch (e) { /* transient */ }
  }
  const FILTER_TITLES = { all: 'All conversations', unread: 'Unread', mine: 'Assigned to me', unassigned: 'Unassigned', team: 'My teams', closed: 'Resolved', open: 'Open conversations' };
  function renderCounts(c) {
    if (!c) return;
    document.querySelectorAll('[data-cnt]').forEach(b => { const n = c.filters[b.dataset.cnt] || 0; b.textContent = n || ''; });
    document.querySelectorAll('[data-chcnt]').forEach(b => { const n = (c.channels[b.dataset.chcnt] || {}).unread || 0; b.textContent = n || ''; });
    $('listTitle').textContent = FILTER_TITLES[st.filter] || 'Conversations';
    $('listCount').textContent = st.items.length ? st.items.length + (st.items.length >= 150 ? '+' : '') : '';
  }
  function renderList() {
    const box = $('convItems');
    if (!st.items.length) { box.innerHTML = `<div class="text-center text-muted p-4 small"><i class="fa-regular fa-comments fs-3 d-block mb-2"></i>${st.q ? 'No conversation matches your search' : 'No conversations here'}</div>`; return; }
    box.innerHTML = st.items.map(c => `
      <div class="conv-item ${c.id === st.convId ? 'active' : ''}" data-id="${c.id}">
        <span class="bar" style="background:${esc(c.color)}"></span>
        <div class="avatar-wrap"><div class="avatar">${esc(initials(c.name))}</div>${c.window_open ? '<span class="live-dot" title="Active: the customer wrote within the last 24 hours"></span>' : ''}</div>
        <div class="conv-body">
          <div class="conv-title"><span class="name">${esc(c.name)}</span><span class="conv-meta ${c.unread ? 'text-success fw-semibold' : ''}">${fmtList(c.last_at)}</span></div>
          <div class="conv-phone">+${esc(c.wa_id)}</div>
          <div class="d-flex justify-content-between gap-2">
            <span class="conv-preview ${c.unread ? 'fw-semibold text-body' : ''}">${esc(c.preview || 'No messages yet')}</span>
            ${c.unread ? `<span class="unread-badge">${c.unread}</span>` : ''}
          </div>
          <div class="conv-meta"><span class="chip" style="background:${esc(c.color)}">${esc(c.channel_name)}</span>${c.lead_source_label ? ' <span class="badge text-bg-info" title="Lead imported from ' + esc(c.lead_source_label) + '"><i class="fa-solid fa-cloud-arrow-down"></i> ' + esc(c.lead_source_label) + '</span>' : ''}
            ${c.agent_name ? ` · <span class="agent-dot ${c.agent_online ? 'on' : ''}" title="${c.agent_online ? 'Agent online' : 'Agent offline'}"></span>${esc(c.agent_name)}` : ' · <em>unassigned</em>'}${c.team_name ? ' · <i class="fa-solid fa-people-group"></i> ' + esc(c.team_name) : ''}
            ${c.follow_up ? '<span class="badge text-bg-warning" title="' + esc(c.follow_up_reason || 'Follow-up') + '"><i class="fa-solid fa-flag"></i> Follow-up</span> ' : ''}<span class="status-pill st-${esc(c.status)}">${c.status === 'closed' ? 'resolved' : esc(c.status)}</span></div>
        </div>
      </div>`).join('');
  }
  $('convItems').addEventListener('click', e => {
    const it = e.target.closest('.conv-item'); if (it) openConv(+it.dataset.id);
  });
  const syncFilterButtons = () => {
    document.querySelectorAll('#filters button').forEach(b => b.classList.toggle('active', b.dataset.f === st.filter));
    document.querySelectorAll('#chanList button').forEach(b => b.classList.toggle('active', +b.dataset.ch === st.channel));
    $('filterSel').value = st.filter; $('channelSel').value = st.channel;
    document.querySelectorAll('#srcList button').forEach(b => b.classList.toggle('active', b.dataset.src === st.source));
    if ($('sourceSel')) $('sourceSel').value = st.source;
  };
  const setFilter = f => { st.filter = f; syncFilterButtons(); loadList(); };
  const setChannel = id => {
    st.channel = id; syncFilterButtons(); loadList();
    App.api('/api/active-channel', { method: 'POST', json: { channel_id: id }, quiet: true }).catch(() => {});
  };
  $('filters').addEventListener('click', e => { const b = e.target.closest('button'); if (b) setFilter(b.dataset.f); });
  $('chanList').addEventListener('click', e => { const b = e.target.closest('button'); if (b) setChannel(+b.dataset.ch); });
  $('filterSel').addEventListener('change', e => setFilter(e.target.value));
  const setSource = v => { st.source = v; syncFilterButtons(); loadList(); };
  if ($('srcList')) $('srcList').addEventListener('click', e => { const b = e.target.closest('button'); if (b) setSource(b.dataset.src); });
  if ($('sourceSel')) $('sourceSel').addEventListener('change', e => setSource(e.target.value));
  $('channelSel').addEventListener('change', e => setChannel(+e.target.value));
  let qTimer;
  for (const id of ['q', 'qM']) $(id).addEventListener('input', e => {
    $(id === 'q' ? 'qM' : 'q').value = e.target.value; // the two search boxes (wide / narrow layouts) stay in step
    clearTimeout(qTimer); qTimer = setTimeout(() => { st.q = e.target.value.trim(); loadList(); }, 300);
  });

  // ---------- thread ----------
  async function openConv(id) {
    st.convId = id; st.lastId = 0; st.lastNote = 0; st.file = null; clearAttach();
    $('msgs').innerHTML = '<div class="text-center text-muted small p-3">Loading…</div>';
    $('chatEmpty').style.display = 'none';
    const pane = $('chatPane'); pane.classList.remove('d-none'); pane.style.display = 'flex';
    root.classList.add('chat-open');
    history.replaceState(null, '', location.pathname + '?c=' + id);
    renderList();
    try {
      const r = await api(`/api/messages?conversation_id=${id}&mark_read=1`);
      setConv(r.conversation);
      $('msgs').innerHTML = '';
      if (r.has_more) $('msgs').insertAdjacentHTML('afterbegin', '<button class="btn btn-sm btn-light align-self-center" id="olderBtn">Load older messages</button>');
      appendMessages(r.messages, true);
      if (CAP.assign) loadAgents();
      loadList();
    } catch (e) { toast(e.message); }
  }

  function setConv(c) {
    st.conv = c;
    $('hAvatar').textContent = initials(c.name);
    $('hName').textContent = c.name;
    $('hPhone').textContent = '+' + c.wa_id;
    const hs = $('hSource'); hs.classList.toggle('d-none', !c.lead_source_label); hs.textContent = c.lead_source_label ? 'Lead · ' + c.lead_source_label : '';
    const ch = $('hChannel'); ch.textContent = c.channel_name; ch.style.background = c.color;
    $('hChannelPhone').textContent = c.display_phone ? '(' + c.display_phone + ')' : '';
    $('hWindow').innerHTML = c.window_open ? '<span class="text-success"><i class="fa-solid fa-circle" style="font-size:.5rem"></i> 24h window open</span>' : '<span class="text-warning">24h window closed</span>';
    $('statusSel').value = c.status;
    const closed = c.status === 'closed';
    $('followBtn').classList.toggle('d-none', closed || !CAP.reply); $('followBtn').classList.toggle('active', !!c.follow_up); $('followBtn').title = c.follow_up ? 'Flagged for follow-up' + (c.follow_up_reason ? ' — ' + c.follow_up_reason + '. Click to clear.' : '. Click to clear.') : 'Mark for follow-up';
    $('followTxt').textContent = c.follow_up ? 'Clear follow-up' : 'Follow-up';
    $('claimBtn').classList.toggle('d-none', !!c.agent_id || closed || !CAP.reply);   // an unowned, open chat can be taken with one click
    $('resolveBtn').classList.toggle('d-none', closed || !CAP.resolve); $('reopenBtn').classList.toggle('d-none', !closed || !CAP.resolve);
    $('moreWrap').classList.toggle('d-none', ['transferBtn', 'followBtn', 'clearChatBtn'].every(i => $(i).classList.contains('d-none'))); // nothing left to offer
    if ($('assignSel').options.length) $('assignSel').value = c.agent_id ?? '';
    if ($('teamSel').options.length) $('teamSel').value = c.team_id ?? '';
    // AI control: only on channels that run in AI mode. Assigning an agent does NOT pause the AI; "Take over" does, "Resume AI" releases it.
    const ai = c.ai, aib = $('aiBtn');
    aib.classList.toggle('d-none', !ai || !CAP.reply);
    if (ai) {
      aib.classList.toggle('btn-warning', ai.paused); aib.classList.toggle('btn-outline-primary', !ai.paused);
      aib.disabled = !!ai.disabled;
      $('aiTxt').textContent = ai.disabled ? 'AI off' : ai.paused ? 'Resume AI' : 'Take over';
      if (ai.disabled) aib.title = 'AI auto-replies are switched off for all chats (Automation Settings).'; else aib.title = ai.paused ? 'The AI is paused for this chat (a human took over). Click to let the AI answer again.' : 'The AI is answering this chat. Click to take over and pause the AI.';
    }
    $('windowBar').classList.toggle('d-none', c.window_open || !CAP.reply);
    $('windowSince').textContent = (!c.window_open && c.window_expires
      ? 'The customer last wrote on ' + new Date(new Date(c.window_expires).getTime() - 864e5).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) + '. ' : '')
      + (!c.window_open && c.auto_template ? 'Typed messages go out inside your template “' + c.auto_template + '”. ' : '');
    // Free text needs the 24h window, unless the number has an "after 24 hours" template; attachments always need it; notes never do.
    const canText = c.window_open || !!c.auto_template;
    $('text').disabled = !(CAP.note || (CAP.reply && canText));
    $('attachBtn').disabled = !c.window_open; $('sendBtn').disabled = !canText;
    $('text').placeholder = !CAP.reply ? 'Add an internal note (the customer never sees it)'
      : c.window_open ? 'Type a message (Enter to send, Shift+Enter for new line)'
      : c.auto_template ? 'Window closed — your message is sent with the template “' + c.auto_template + '”'
      : 'Reply window closed — send a template, or add an internal note';
  }

  // " — online · 3 open": availability and workload next to a name (the server decides who may be picked; this is only information)
  const agentTag = a => a.presence ? ` — ${a.presence}${a.open_chats != null ? ' · ' + a.open_chats + ' open' : ''}` : '';

  async function loadAgents() {
    const r = await api('/api/agents?channel_id=' + st.conv.channel_id);
    $('assignSel').innerHTML = '<option value="">Unassigned</option>' +
      r.items.map(a => `<option value="${a.id}">${esc(a.name)}${a.id === ME ? ' (me)' : ''}${agentTag(a)}</option>`).join('');
    $('assignSel').value = st.conv.agent_id ?? '';
    $('teamSel').innerHTML = '<option value="">No team</option>' + r.teams.map(t => `<option value="${t.id}">${esc(t.name)}</option>`).join('');
    $('teamSel').value = st.conv.team_id ?? '';
  }

  function bubble(m, prev) {
    let html = '';
    const day = App.fmt.key(m.at);
    if (!prev || App.fmt.key(prev.at) !== day) html += `<div class="day-sep">${esc(fmtDay(m.at))}</div>`;
    if (m.internal) {
      return html + `<div class="msg note" data-id="${m.id}"><div class="sender">${m.type === 'note' && m.sender ? esc(m.sender) + ' · ' : ''}internal note</div><div class="body">${linkify(m.body)}</div><div class="meta">${fmtTime(m.at)}</div></div>`;
    }
    if (m.media_url || m.media_state) MEDIA[m.id] = m;
    const media = mediaHtml(m);
    const tick = m.dir === 'out' ? ` <span class="tick" data-tick="${m.id}">${tickHtml(m)}</span>` : '';
    // who sent it: the AI (n8n), a built-in automatic reply, an inbox agent, a person on the WhatsApp app, or another tool outside the inbox
    const tpl = m.type === 'template' ? ' · template' : '';
    const label = m.type === 'external' ? '<div class="sender ext-tag"><i class="fa-solid fa-arrow-up-right-from-square"></i> Sent outside the inbox</div>'
      : m.by === 'ai' ? `<div class="sender ai-tag"><i class="fa-solid fa-robot"></i> AI assistant${tpl}</div>`
      : m.auto ? `<div class="sender auto-tag"><i class="fa-solid fa-bolt"></i> Automatic reply${tpl}</div>`
      : m.dir === 'out' && m.by === 'agent' && !m.sender ? `<div class="sender phone-tag"><i class="fa-solid fa-mobile-screen-button"></i> Sent from the WhatsApp app${tpl}</div>`
      : m.dir === 'out' && m.sender ? `<div class="sender">${esc(m.sender)}${tpl}</div>`
      : m.type === 'template' ? '<div class="sender">Template</div>' : '';
    const body = m.body ? `<div class="body">${linkify(m.body)}</div>`
      : m.type === 'external' ? '<div class="body text-muted fst-italic">Sent by n8n (AI) or from the WhatsApp app. Meta does not share the text of messages sent outside the inbox — only that it was sent, delivered and read.</div>'
      : (media ? '' : '<div class="body text-muted fst-italic">Unsupported message type</div>');
    const err = m.status === 'failed' && m.error ? `<div class="err" data-err="${m.id}">${esc(m.error)}</div>` : `<div class="err" data-err="${m.id}"></div>`;
    return html + `<div class="msg ${m.dir === 'out' ? 'out' : ''}" data-id="${m.id}">${label}${media}${body}${err}<div class="meta">${fmtTime(m.at)}${tick}</div></div>`;
  }
  // ---- attachments ---------------------------------------------------------------------------------------------
  const MEDIA = {}, TRIED = new Set(), BUSY = new Set();
  const docIcon = mt => /pdf/.test(mt) ? 'fa-file-pdf' : /word/.test(mt) ? 'fa-file-word' : /sheet|excel/.test(mt) ? 'fa-file-excel' : /powerpoint|presentation/.test(mt) ? 'fa-file-powerpoint' : 'fa-file-lines';
  const kindLabel = mt => /pdf/.test(mt) ? 'PDF' : /word/.test(mt) ? 'Word' : /sheet|excel/.test(mt) ? 'Excel' : /powerpoint|presentation/.test(mt) ? 'PowerPoint' : ((mt.split('/')[1] || 'file').replace(/^vnd\..*\./, '').toUpperCase().slice(0, 12));
  function stateCard(m, kind, text, retry) {
    const name = m.filename ? esc(m.filename) : esc(m.type.charAt(0).toUpperCase() + m.type.slice(1));
    return `<div class="file-card media-state ${kind}" data-mstate="${m.id}"><i class="fa-solid ${kind === 'loading' ? 'fa-spinner fa-spin' : 'fa-triangle-exclamation'} file-ic"></i>
      <div class="file-meta"><div class="file-name">${name}</div><div class="file-sub">${esc(text)}</div></div>
      ${retry ? `<div class="file-actions"><a href="#" data-mretry="${m.id}" title="Retry download"><i class="fa-solid fa-rotate-right"></i> Retry</a></div>` : ''}</div>`;
  }
  function mediaHtml(m) {
    if (!['image', 'video', 'audio', 'document', 'sticker'].includes(m.type)) return '';
    const mt = m.media_mime || '', dl = m.media_url + '&download=1';
    if (m.media_state === 'pending') { setTimeout(() => autoFetch(m.id), 0); return stateCard(m, 'loading', 'Downloading attachment…', false); }
    if (m.media_state !== 'ready' || !m.media_url) return stateCard(m, 'failed', 'Attachment not available (no file was received, or it was refused — see the message text).', false);
    if (m.type === 'image' || m.type === 'sticker') return `<a href="${m.media_url}" target="_blank" rel="noopener" title="Open full size"><img class="media" src="${m.media_url}" alt="${esc(m.filename || 'image')}" loading="lazy"></a>`;
    if (m.type === 'video') return `<video class="media" controls preload="metadata" playsinline src="${m.media_url}"></video><div class="file-sub"><a href="${dl}"><i class="fa-solid fa-download"></i> Download video${m.media_size ? ' (' + esc(fmtSize(m.media_size)) + ')' : ''}</a></div>`;
    if (m.type === 'audio') {
      const voice = /ogg|opus/.test(mt);   // WhatsApp voice notes are Opus-in-Ogg; other audio arrives as mp3/m4a/aac
      return `<div class="audio-card"><div class="file-sub mb-1"><i class="fa-solid ${voice ? 'fa-microphone' : 'fa-music'}"></i> ${voice ? 'Voice message' : esc(m.filename || 'Audio file')}${m.media_size ? ' · ' + esc(fmtSize(m.media_size)) : ''}</div>
        <audio controls preload="metadata" src="${m.media_url}" style="width:100%;min-width:230px"></audio>
        <div class="file-sub"><a href="${dl}"><i class="fa-solid fa-download"></i> Download</a></div></div>`;
    }
    // documents: file card; PDFs can also be previewed in the browser, everything else downloads
    return `<div class="file-card"><i class="fa-solid ${docIcon(mt)} file-ic"></i><div class="file-meta"><div class="file-name">${esc(m.filename || 'Document')}</div>
      <div class="file-sub">${esc(fmtSize(m.media_size))}${m.media_size ? ' · ' : ''}${esc(kindLabel(mt))}</div></div>
      <div class="file-actions">${/pdf/.test(mt) ? `<a href="${m.media_url}" target="_blank" rel="noopener" title="Preview"><i class="fa-solid fa-eye"></i></a>` : ''}<a href="${dl}" title="Download"><i class="fa-solid fa-download"></i></a></div></div>`;
  }
  // A customer's file that is not on disk yet: try the download once automatically; if it fails, show the reason and a Retry button (never a spinner forever).
  async function fetchMedia(id) {
    const card = document.querySelector(`[data-mstate="${id}"]`), m = MEDIA[id]; if (!m || BUSY.has(id)) return;
    BUSY.add(id);
    if (card) card.outerHTML = stateCard(m, 'loading', 'Downloading attachment…', false);
    try {
      const r = await App.api('/api/media-retry', { method: 'POST', json: { id }, quiet: true });
      if (r && r.ok) { m.media_state = 'ready'; const c = document.querySelector(`[data-mstate="${id}"]`); if (c) c.outerHTML = mediaHtml(m); return; }
      failCard(id, (r && r.error) || 'The file could not be downloaded.');
    } catch (e) { failCard(id, (e && e.message) || 'The file could not be downloaded.'); }
    finally { BUSY.delete(id); }
  }
  function failCard(id, why) { const c = document.querySelector(`[data-mstate="${id}"]`), m = MEDIA[id]; if (c && m) c.outerHTML = stateCard(m, 'failed', 'Download failed: ' + why, true); }
  function autoFetch(id) { if (BUSY.has(id)) return; if (TRIED.has(id)) { failCard(id, 'previous attempt did not succeed.'); return; } TRIED.add(id); fetchMedia(id); }
  document.getElementById('msgs').addEventListener('click', e => { const a = e.target.closest('[data-mretry]'); if (!a) return; e.preventDefault(); fetchMedia(+a.dataset.mretry); });
  const fmtSize = n => !n ? '' : n < 1024 ? n + ' B' : n < 1048576 ? (n / 1024).toFixed(0) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
  // a preview that cannot be loaded (expired media, refused file) degrades to a note instead of a broken icon
  document.getElementById('msgs').addEventListener('error', e => {
    const t = e.target; if (!['IMG', 'VIDEO', 'AUDIO'].includes(t.tagName)) return;
    const el = t.closest('a, .audio-card') || t, id = (t.closest('[data-id]') || {}).dataset ? +t.closest('[data-id]').dataset.id : 0, m = MEDIA[id];
    if (!m) { el.replaceWith(Object.assign(document.createElement('div'), { className: 'text-muted small', innerHTML: '<i class="fa-solid fa-paperclip"></i> media unavailable' })); return; }
    const w = document.createElement('div'); w.innerHTML = stateCard(m, 'failed', 'This file cannot be shown. It may have expired or been refused.', m.dir === 'in'); el.replaceWith(w.firstElementChild);
  }, true);
  // Status indicators (WhatsApp style): clock = pending, ✓ sent, ✓✓ delivered, blue ✓✓ read, red ! failed.
  const STATUS_LABEL = { pending: 'Pending', sent: 'Sent', delivered: 'Delivered', read: 'Read', failed: 'Failed' };
  function tickHtml(m) {
    const t = m.times || {}, at = k => t[k] ? ' · ' + fmtTime(t[k]) : '';
    const label = (STATUS_LABEL[m.status] || '') + at(m.status);
    const icon = {
      pending: '<i class="fa-solid fa-clock"></i>', sent: '<i class="fa-solid fa-check"></i>',
      delivered: '<i class="fa-solid fa-check-double"></i>', read: '<i class="fa-solid fa-check-double read"></i>',
      failed: '<i class="fa-solid fa-circle-exclamation text-danger"></i>',
    }[m.status];
    return icon ? `<span title="${esc(label)}" aria-label="${esc(label)}">${icon}</span>${m.status === 'failed' ? ' <span class="st-word">Failed</span>' : ''}` : '';
  }

  let renderedMsgs = [];
  function appendMessages(list, replace = false) {
    const box = $('msgs'), nearBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 120;
    if (replace) renderedMsgs = [];
    let html = '';
    for (const m of list) {
      if (box.querySelector(`[data-id="${m.id}"]`)) continue;
      html += bubble(m, renderedMsgs[renderedMsgs.length - 1]);
      renderedMsgs.push(m);
      if (typeof m.id === 'string') st.lastNote = Math.max(st.lastNote, parseInt(m.id.slice(1), 10)); // internal note (own table)
      else st.lastId = Math.max(st.lastId, m.id);
    }
    if (!html) return;
    box.insertAdjacentHTML('beforeend', html);
    if (replace || nearBottom) box.scrollTop = box.scrollHeight;
  }

  $('msgs').addEventListener('click', async e => {
    if (e.target.id !== 'olderBtn') return;
    const first = renderedMsgs.find(m => typeof m.id === 'number'); if (!first) return;
    try {
      const r = await api(`/api/messages?conversation_id=${st.convId}&before_id=${first.id}`);
      const box = $('msgs'), h = box.scrollHeight;
      let html = ''; let prev = null;
      for (const m of r.messages) { html += bubble(m, prev); prev = m; }
      renderedMsgs = r.messages.concat(renderedMsgs);
      e.target.insertAdjacentHTML('afterend', html);
      if (!r.has_more) e.target.remove();
      box.scrollTop = box.scrollHeight - h;
    } catch (err) { toast(err.message); }
  });

  // poll the open thread: new messages + tick updates
  async function pollThread() {
    if (!st.convId || document.hidden) return;
    const id = st.convId;
    try {
      const r = await api(`/api/messages?conversation_id=${id}&after_id=${st.lastId}&after_note_id=${st.lastNote}&mark_read=1`, { quiet: true });
      if (id !== st.convId) return;
      setConv(r.conversation); appendMessages(r.messages);
      const s = await api(`/api/statuses?conversation_id=${id}`, { quiet: true });
      for (const m of s.items) {
        const t = document.querySelector(`[data-tick="${m.id}"]`); if (t) t.innerHTML = tickHtml(m);
        const er = document.querySelector(`[data-err="${m.id}"]`); if (er) er.textContent = m.status === 'failed' ? (m.error || 'Failed') : '';
      }
    } catch (e) { /* transient */ }
  }

  // ---------- sending ----------
  async function send() {
    if (st.sending || !st.conv || !CAP.reply) return;
    const text = $('text').value.trim();
    if (!text && !st.file) return;
    st.sending = true; $('sendBtn').disabled = true;
    try {
      let r;
      if (st.file) {
        const fd = new FormData();
        fd.append('conversation_id', st.convId); fd.append('file', st.file); fd.append('caption', text);
        r = await api('/api/send-media', { method: 'POST', body: fd });
      } else {
        r = await api('/api/send', { method: 'POST', json: { conversation_id: st.convId, text } });
      }
      $('text').value = ''; autosize(); st.file = null; clearAttach();
      appendMessages([r.message]); loadList();
    } catch (e) { toast(e.message); pollThread(); }
    finally { st.sending = false; $('sendBtn').disabled = !(st.conv && (st.conv.window_open || st.conv.auto_template)); }
  }
  async function addNote() {
    const text = $('text').value.trim(); if (!text || !st.conv) return;
    try { await api('/api/note', { method: 'POST', json: { conversation_id: st.convId, text } }); $('text').value = ''; autosize(); pollThread(); }
    catch (e) { toast(e.message); }
  }
  $('sendBtn').addEventListener('click', send);
  $('noteBtn').addEventListener('click', addNote);
  $('text').addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); if (CAP.reply && (st.conv?.window_open || st.conv?.auto_template)) send(); else if (CAP.note) addNote(); }
  });
  const autosize = () => { const t = $('text'); t.style.height = 'auto'; t.style.height = Math.min(t.scrollHeight, 140) + 'px'; };
  $('text').addEventListener('input', autosize);

  $('attachBtn').addEventListener('click', () => $('fileInput').click());
  $('fileInput').addEventListener('change', e => {
    const f = e.target.files[0]; e.target.value = ''; if (!f) return;
    if (f.size > 16 * 1024 * 1024) return toast('File too large (max 16 MB)');
    st.file = f; $('attachPreview').classList.remove('d-none');
    $('attachPreview').innerHTML = `<i class="fa-solid fa-paperclip"></i> ${esc(f.name)} <a href="#" id="rmAttach" class="ms-2">remove</a> <span class="text-muted">— text below becomes the caption</span>`;
  });
  document.addEventListener('click', e => { if (e.target.id === 'rmAttach') { e.preventDefault(); st.file = null; clearAttach(); } });
  function clearAttach() { $('attachPreview').classList.add('d-none'); $('attachPreview').innerHTML = ''; }

  // ---------- assign / status ----------
  $('assignSel').addEventListener('change', async e => {
    try { await api('/api/assign', { method: 'POST', json: { conversation_id: st.convId, agent_id: e.target.value } }); pollThread(); loadList(); }
    catch (err) { toast(err.message); }
  });
  $('teamSel').addEventListener('change', async e => {
    try { await api('/api/assign', { method: 'POST', json: { conversation_id: st.convId, team_id: e.target.value } }); pollThread(); loadList(); }
    catch (err) { toast(err.message); }
  });
  $('statusSel').addEventListener('change', async e => {
    try { await api('/api/status', { method: 'POST', json: { conversation_id: st.convId, status: e.target.value } }); pollThread(); loadList(); }
    catch (err) { toast(err.message); }
  });
  const setStatus = async status => {
    try { await api('/api/status', { method: 'POST', json: { conversation_id: st.convId, status } }); await pollThread(); loadList(); }
    catch (err) { toast(err.message); }
  };
  $('followBtn').addEventListener('click', async () => {
    const on = !$('followBtn').classList.contains('active');
    try { await api('/api/followup', { method: 'POST', json: { conversation_id: st.convId, on } }); await pollThread(); loadList(); }
    catch (err) { toast(err.message); }
  });
  $('resolveBtn').addEventListener('click', () => setStatus('closed'));
  $('claimBtn').addEventListener('click', async () => {
    $('claimBtn').disabled = true;
    try { await api('/api/claim', { method: 'POST', json: { conversation_id: st.convId } }); toast('You now own this conversation', 'success'); await pollThread(); loadList(); }
    catch (e) { toast(e.message); pollThread(); loadList(); }   // 409: someone else was faster — the thread refresh shows the new owner
    finally { $('claimBtn').disabled = false; }
  });
  // ---------- assignment history / workload ----------
  const infoModal = new bootstrap.Modal($('infoModal'));
  const when = iso => new Date(iso).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
  $('historyBtn').addEventListener('click', async () => {
    $('infoTitle').textContent = 'Assignment history'; $('infoBody').innerHTML = '<div class="text-muted small">Loading…</div>'; infoModal.show();
    try {
      const r = await api('/api/assignments?conversation_id=' + st.convId);
      $('infoBody').innerHTML = r.items.length ? '<ul class="list-unstyled mb-0">' + r.items.map(h => `<li class="mb-2"><b>${h.agent ? esc(h.agent) : 'Nobody'}</b> <span class="text-muted small">${h.action === 'unassigned' ? 'unassigned by' : h.action === 'took' ? 'took the chat' : 'assigned by'} ${h.action === 'took' ? '' : esc(h.by)} · ${esc(when(h.at))}</span></li>`).join('') + '</ul>' : '<div class="text-muted">This conversation has never been assigned.</div>';
    } catch (e) { $('infoBody').innerHTML = '<div class="text-danger">' + esc(e.message) + '</div>'; }
  });
  $('workloadBtn').classList.toggle('d-none', !CAP.assign);   // same permission as the Agent / Transfer controls
  $('workloadBtn').addEventListener('click', async () => {
    $('infoTitle').textContent = 'Team workload'; $('infoBody').innerHTML = '<div class="text-muted small">Loading…</div>'; infoModal.show();
    try {
      const r = await api('/api/workload' + (st.conv ? '?channel_id=' + st.conv.channel_id : ''));
      $('infoBody').innerHTML = `<p class="mb-2"><b>${r.queue.unassigned}</b> unassigned open chat(s)${r.queue.oldest_waiting_at ? ' · oldest customer message ' + esc(when(r.queue.oldest_waiting_at)) : ''}</p>`
        + '<table class="table table-sm mb-0"><thead><tr><th>Agent</th><th>Status</th><th class="text-end">Open</th><th class="text-end">Unread</th></tr></thead><tbody>'
        + r.agents.map(a => `<tr><td>${esc(a.name)}</td><td class="text-capitalize">${esc(a.presence)}</td><td class="text-end">${a.open_chats}</td><td class="text-end">${a.unread_chats}</td></tr>`).join('') + '</tbody></table>';
    } catch (e) { $('infoBody').innerHTML = '<div class="text-danger">' + esc(e.message) + '</div>'; }
  });
  $('reopenBtn').addEventListener('click', () => setStatus('open'));
  $('clearChatBtn').addEventListener('click', async () => {
    if (!st.convId || !st.conv || !CAP.delete) return;
    const confirmed = await App.confirm({
      title: 'Clear all messages in this chat?',
      text: `Remove every message, attachment and note from the chat with ${st.conv.name}? The chat itself, its assignment and status stay. This cannot be undone, and messages already delivered in WhatsApp cannot be recalled.`,
      ok: 'Clear messages',
    });
    if (!confirmed) return;
    $('clearChatBtn').disabled = true;
    try {
      const r = await api('/api/conversations/clear', { method: 'POST', json: { conversation_id: st.convId } });
      st.lastId = 0; st.lastNote = 0; renderedMsgs = []; $('msgs').innerHTML = '';
      await pollThread(); loadList();
      toast(r.warning || `Chat cleared (${r.removed} message${r.removed === 1 ? '' : 's'} removed).`, r.warning ? 'warning' : 'success');
    } catch (e) {
      toast(e.message);
    } finally {
      $('clearChatBtn').disabled = false;
    }
  });
  // ---------- transfer ----------
  const transferModal = new bootstrap.Modal($('transferModal'));
  $('transferBtn').addEventListener('click', async () => {
    if (!st.conv) return;
    try {
      const r = await api('/api/agents?channel_id=' + st.conv.channel_id);
      const others = r.items.filter(a => a.id !== st.conv.agent_id);
      $('transferAgent').innerHTML = others.length ? others.map(a => `<option value="${a.id}">${esc(a.name)}${a.id === ME ? ' (me)' : ''}${agentTag(a)}</option>`).join('') : '<option value="">No other agent can access this number</option>';
      $('transferGo').disabled = !others.length; $('transferNote').value = ''; transferModal.show();
    } catch (e) { toast(e.message); }
  });
  $('transferGo').addEventListener('click', async () => {
    const agent = $('transferAgent').value; if (!agent) return;
    $('transferGo').disabled = true;
    try {
      await api('/api/assign', { method: 'POST', json: { conversation_id: st.convId, agent_id: agent, note: $('transferNote').value } });
      transferModal.hide(); toast('Conversation transferred', 'success'); await pollThread(); loadList(); loadAgents();
    } catch (e) { toast(e.message); } finally { $('transferGo').disabled = false; }
  });

  // ---------- emoji ----------
  const EMOJI = '😀 😃 😄 😁 😆 😅 😂 🤣 😊 🙂 😉 😍 🥰 😘 😎 🤩 🥳 😇 🤗 🤔 😐 😴 😢 😭 😡 😱 🙏 👍 👎 👌 ✌️ 🤝 👏 🙌 💪 👋 ❤️ 💙 💚 💛 🔥 ⭐ ✨ 🎉 🎁 ✅ ❌ ⚠️ 💯 📞 📍 📦 🚚 💳 💰 🧾 📅 ⏰ 📄 📎 🔔 😷 🤞 👀 💬'.split(' ');
  $('emojiPop').innerHTML = EMOJI.map(e => `<button type="button" class="emoji" data-e="${e}">${e}</button>`).join('');
  $('emojiBtn').addEventListener('click', e => { e.stopPropagation(); $('emojiPop').classList.toggle('d-none'); });
  $('emojiPop').addEventListener('click', e => {
    const b = e.target.closest('.emoji'); if (!b) return;
    const t = $('text'), s = t.selectionStart ?? t.value.length, en = t.selectionEnd ?? s;
    t.value = t.value.slice(0, s) + b.dataset.e + t.value.slice(en);
    t.focus(); t.selectionStart = t.selectionEnd = s + b.dataset.e.length; autosize();
  });
  document.addEventListener('click', e => { if (!e.target.closest('#emojiPop')) $('emojiPop').classList.add('d-none'); });
  $('backBtn').addEventListener('click', () => root.classList.remove('chat-open'));
  $('aiBtn').addEventListener('click', async () => {
    if (!st.conv || !st.conv.ai) return;
    const pause = !st.conv.ai.paused;
    try {
      const body = { conversation_id: st.conv.id };
      try { await api(pause ? '/api/ai/pause' : '/api/ai/resume', { method: 'POST', json: body }); }
      catch (e) {
        // a handover opened for a sensitive reason needs an explicit "this is resolved" before the AI answers again
        if (pause || !(e.data && e.data.needs_confirmation) || !window.confirm(e.message)) throw e;
        await api('/api/ai/resume', { method: 'POST', json: { ...body, confirm: '1' } });
      }
      st.conv.ai.paused = pause; setConv(st.conv);
      toast(pause ? 'You took over — the AI will not reply in this chat.' : 'The AI will answer this chat again.');
    } catch (e) { toast(e.message); }
  });

  // ---------- templates ----------
  const tplModal = new bootstrap.Modal($('tplModal'));
  async function openTpl() {
    try {
      const r = await api('/api/templates?channel_id=' + st.conv.channel_id);
      st.tpls = r.items;
      $('tplSel').innerHTML = r.items.map(t => `<option value="${t.id}">${esc(t.name)} (${esc(t.language)})</option>`).join('');
      $('tplEmpty').textContent = r.items.length ? '' : 'No approved templates for this number. Open Templates and press Sync.';
      $('tplSend').disabled = !r.items.length;
      renderTplParams(); tplModal.show();
    } catch (e) { toast(e.message); }
  }
  function renderTplParams() {
    const t = st.tpls.find(x => x.id == $('tplSel').value);
    if (!t) { $('tplParams').innerHTML = ''; $('tplPreview').textContent = ''; return; }
    let h = '';
    for (let i = 1; i <= +t.param_count; i++) h += `<div class="mb-2"><label class="form-label small">Variable {{${i}}}</label><input class="form-control form-control-sm tpl-param" data-i="${i}"></div>`;
    $('tplParams').innerHTML = h; previewTpl();
  }
  function previewTpl() {
    const t = st.tpls.find(x => x.id == $('tplSel').value); if (!t) return;
    const v = [...document.querySelectorAll('.tpl-param')].map(i => i.value);
    $('tplPreview').textContent = t.body.replace(/\{\{(\d+)\}\}/g, (m, n) => v[n - 1] || m);
  }
  $('tplSel').addEventListener('change', renderTplParams);
  $('tplParams').addEventListener('input', previewTpl);
  $('tplBtn').addEventListener('click', openTpl); $('tplBtn2').addEventListener('click', openTpl);
  $('tplSend').addEventListener('click', async () => {
    const params = [...document.querySelectorAll('.tpl-param')].map(i => i.value);
    $('tplSend').disabled = true;
    try {
      const r = await api('/api/send-template', { method: 'POST', json: { conversation_id: st.convId, template_id: +$('tplSel').value, params } });
      tplModal.hide(); appendMessages([r.message]); loadList();
    } catch (e) { toast(e.message); } finally { $('tplSend').disabled = false; }
  });

  // ---------- boot ----------
  syncFilterButtons();
  // Live updates go through App.realtime (polling now; swappable for WebSockets, see app.js).
  App.realtime.watch('inbox', { interval: App.refresh(1.7), fetch: loadList, onData: () => {} });
  App.realtime.watch('thread', { interval: App.refresh(1), fetch: pollThread, onData: () => {} });
  if (+root.dataset.open) openConv(+root.dataset.open);
})();
