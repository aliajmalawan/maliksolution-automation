/* AI Employee Command Center: submits to the server queue (/ai-employees/command), follows each task to its verified result. */
(function () {
  'use strict';
  const MAX_SECONDS = 300, MIN_MS = 800, MAX_AUDIO = 10 * 1024 * 1024, MAX_TEXT = 3000;
  const state = { asDraft: false, recorder: null, stream: null, blob: null, url: null, timer: null, seconds: 0, startedAt: 0, recording: false, cancelled: false, submitting: false,
    parts: 0, dictation: null, base: '', finalText: '', heard: false, speechError: '' };
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---------- voice helpers (pure: unit-tested in tests/command_center_voice.js) ----------
  /** What this browser can do. Never throws, never assumes. */
  const voiceSupport = (env = { nav: typeof navigator !== 'undefined' ? navigator : {}, win: typeof window !== 'undefined' ? window : {} }) => {
    const secure = env.win.isSecureContext !== false;
    const recording = !!(env.nav.mediaDevices && env.nav.mediaDevices.getUserMedia && typeof env.win.MediaRecorder !== 'undefined');
    const speech = !!(env.win.SpeechRecognition || env.win.webkitSpeechRecognition);
    if (!secure) return { secure, recording, speech, mode: 'insecure', message: 'Voice needs a secure connection (https). This page is not secure, so the browser blocks the microphone. Type your instruction instead.' };
    if (recording && speech) return { secure, recording, speech, mode: 'both', message: 'Press the microphone and speak. Your words appear below as text you can edit before sending. The speech recognition is done by your browser’s speech service.' };
    if (recording) return { secure, recording, speech, mode: 'record', message: 'Speech-to-text is not supported in this browser (try Chrome or Edge). You can still record: the voice message is sent as a recording and n8n transcribes it. Or type your instruction.' };
    if (speech) return { secure, recording, speech, mode: 'speech', message: 'Voice recording is not supported in this browser, but dictation is: your words appear as text you can edit before sending.' };
    return { secure, recording, speech, mode: 'none', message: 'This browser supports neither voice recording nor speech-to-text. Please type your instruction (Chrome, Edge or Safari add voice support).' };
  };
  const micErrorMessage = name => ({
    NotAllowedError: 'Microphone access was blocked. Allow the microphone for this site (lock icon in the address bar) and try again.',
    SecurityError: 'Microphone access was blocked. Allow the microphone for this site (lock icon in the address bar) and try again.',
    PermissionDeniedError: 'Microphone access was blocked. Allow the microphone for this site (lock icon in the address bar) and try again.',
    NotFoundError: 'No microphone was found. Connect one and try again.',
    DevicesNotFoundError: 'No microphone was found. Connect one and try again.',
    NotReadableError: 'The microphone could not be started. Another app may be using it.',
    AbortError: 'The microphone could not be started. Another app may be using it.',
    OverconstrainedError: 'This microphone cannot be used with the browser’s settings.',
  }[name] || 'The microphone could not be started' + (name ? ' (' + name + ')' : '') + '.');
  const SPEECH_ERRORS = {
    'not-allowed': 'Speech recognition was blocked. Allow the microphone for this site and try again.',
    'service-not-allowed': 'Speech recognition is not allowed in this browser or on this page.',
    'no-speech': 'No speech was heard. Speak closer to the microphone and try again.',
    'audio-capture': 'No microphone was found for speech recognition.',
    'network': 'Speech recognition needs an internet connection: your browser sends the audio to its speech service.',
    'language-not-supported': 'This browser cannot recognise speech in the selected language. Choose another language or type it.',
    'bad-grammar': 'Speech recognition failed. Try again.',
    'aborted': null,
  };
  const speechErrorMessage = code => (code in SPEECH_ERRORS) ? SPEECH_ERRORS[code] : 'Speech recognition stopped unexpectedly (' + code + '). Try again or type your instruction.';
  /** The editable transcript: what was typed before dictation + what was recognised (+ the live guess), within the instruction limit. */
  const mergeTranscript = (base, finalText, interim = '') => {
    const parts = [String(base || '').trimEnd(), String(finalText || '').trim(), String(interim || '').trim()].filter(Boolean);
    return parts.join(' ').slice(0, MAX_TEXT);
  };
  /** Wraps a SpeechRecognition constructor: live text updates, restarts after browser-imposed pauses, reports errors by code. */
  const createDictation = (SR, { lang = 'en-US', onUpdate = () => {}, onError = () => {}, onEnd = () => {} } = {}) => {
    const rec = new SR();
    rec.continuous = true; rec.interimResults = true; rec.lang = lang;
    let active = false, fatal = false, restarts = 0, finalAll = '';
    rec.onresult = ev => {
      let interim = '';
      for (let i = ev.resultIndex; i < ev.results.length; i++) {
        const r = ev.results[i], text = (r[0] && r[0].transcript) || '';
        if (r.isFinal) finalAll += (finalAll && !/\s$/.test(finalAll) ? ' ' : '') + text.trim(); else interim += text;
      }
      onUpdate(finalAll, interim.trim());
    };
    rec.onerror = ev => {
      const code = ev && ev.error;
      if (code === 'aborted') return;
      if (code !== 'no-speech') fatal = true;
      onError(code);
    };
    rec.onend = () => {
      if (active && !fatal && restarts < 5) { restarts++; try { rec.start(); return; } catch (_) { /* fall through to end */ } }
      active = false; onEnd(finalAll);
    };
    return {
      start() { active = true; fatal = false; restarts = 0; finalAll = ''; rec.start(); },
      stop() { active = false; try { rec.stop(); } catch (_) { onEnd(finalAll); } },
      abort() { active = false; try { rec.abort(); } catch (_) { /* already stopped */ } },
      text: () => finalAll,
    };
  };
  if (typeof window !== 'undefined') window.AiVoice = { voiceSupport, micErrorMessage, speechErrorMessage, mergeTranscript, createDictation, MAX_SECONDS, MIN_MS, MAX_AUDIO, MAX_TEXT };

  // ---------- page wiring ----------
  const status = (message, tone = '') => {
    const el = document.querySelector('[data-command-status]');
    if (!el) return;
    el.textContent = message;
    el.classList.toggle('is-error', tone === 'error');
    el.classList.toggle('is-success', tone === 'success');
  };
  const input = () => document.getElementById('aiCommandInstruction');
  const setText = value => {
    const el = input(); if (!el) return;
    el.value = value;
    const count = document.querySelector('[data-command-count]'); if (count) count.textContent = el.value.length + ' / ' + MAX_TEXT;
    document.body.dataset.commandDraft = (el.value.trim() !== '' || !!state.blob) ? 'true' : 'false';
  };
  const busy = value => { document.body.dataset.commandBusy = value ? 'true' : 'false'; };
  const clearTimer = () => { if (state.timer) clearInterval(state.timer); state.timer = null; };
  const showTime = () => {
    const m = String(Math.floor(state.seconds / 60)).padStart(2, '0');
    const s = String(state.seconds % 60).padStart(2, '0');
    const el = document.querySelector('[data-command-time]');
    if (el) el.textContent = m + ':' + s;
  };
  const lang = () => document.querySelector('[data-command-lang]')?.value || 'en-US';
  /** Tell the person, before they press anything, what this browser can do; disable the microphone when it can do nothing. */
  const initVoiceUI = () => {
    const sup = voiceSupport();
    const note = document.querySelector('[data-command-voice-note]');
    if (note) { note.textContent = sup.message; note.classList.toggle('is-warn', sup.mode !== 'both'); }
    document.querySelectorAll('[data-command-mic]').forEach(b => {
      const off = sup.mode === 'none' || sup.mode === 'insecure';
      b.disabled = off; b.setAttribute('aria-disabled', off ? 'true' : 'false');
      b.title = off ? sup.message : 'Record a voice instruction';
    });
    document.querySelectorAll('[data-command-lang-wrap]').forEach(w => { w.hidden = !sup.speech; });
    const sel = document.querySelector('[data-command-lang]');
    try { const saved = localStorage.getItem('awan.ai-command-lang'); if (sel && saved && [...sel.options].some(o => o.value === saved)) sel.value = saved; } catch (_) { /* preference only */ }
  };
  const hideRecordingUi = () => {
    document.querySelectorAll('[data-command-mic]').forEach(b => { b.classList.remove('is-recording'); b.setAttribute('aria-pressed', 'false'); });
    document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = true);
  };
  const reset = () => {
    clearTimer();
    state.recording = false; state.parts = 0;
    state.dictation?.abort(); state.dictation = null;
    state.blob = null;
    if (state.url) URL.revokeObjectURL(state.url);
    state.url = null;
    state.stream?.getTracks().forEach(track => track.stop());
    state.stream = null;
    state.recorder = null;
    state.seconds = 0; state.heard = false; state.speechError = '';
    showTime();
    busy(false);
    hideRecordingUi();
    document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = true);
    document.querySelectorAll('[data-command-attach-wrap]').forEach(p => p.hidden = true);
    document.querySelectorAll('[data-command-attach]').forEach(c => { c.checked = false; });
    document.querySelectorAll('[data-command-audio]').forEach(a => { a.removeAttribute('src'); a.load(); });
  };
  /** Both the recorder and the dictation have ended: show what we got. */
  const finalize = () => {
    clearTimer();
    state.recording = false;
    state.stream?.getTracks().forEach(track => track.stop());
    state.stream = null; state.recorder = null; state.dictation = null;
    busy(false);
    hideRecordingUi();
    if (state.cancelled) return;
    const ms = Date.now() - state.startedAt;
    const text = (input()?.value || '').trim();
    if (ms < MIN_MS && !state.heard) { const e = state.speechError; reset(); setText(state.base); status(e || 'That was too short. Press the microphone, speak, then press Stop.', 'error'); return; }
    if (state.blob && state.blob.size > MAX_AUDIO) { reset(); status('That recording is larger than 10 MB. Record a shorter message or type it.', 'error'); return; }
    if (state.blob) {
      state.url = URL.createObjectURL(state.blob);
      document.querySelectorAll('[data-command-audio]').forEach(a => { a.src = state.url; a.load(); });
      document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = false);
    }
    const hasTranscript = state.heard && text !== '';
    document.querySelectorAll('[data-command-attach-wrap]').forEach(p => p.hidden = !(state.blob && hasTranscript));
    document.body.dataset.commandDraft = (text !== '' || !!state.blob) ? 'true' : 'false';
    if (hasTranscript) status('Transcript ready. Check and edit the text if needed, then press Send.', 'success');
    else if (state.blob && voiceSupport().speech) status((state.speechError || 'No speech was recognised.') + ' The recording can still be sent: n8n will transcribe it. Or type your instruction.', state.speechError ? 'error' : '');
    else if (state.blob) status('Recording ready. n8n will transcribe it after you press Send.', 'success');
    else status(state.speechError || 'Nothing was captured. Check your microphone and try again.', 'error');
  };
  const partDone = () => { state.parts = Math.max(0, state.parts - 1); if (state.parts === 0) finalize(); };
  const stop = () => {
    if (!state.recording) return;
    if (state.recorder && state.recorder.state !== 'inactive') state.recorder.stop();
    if (state.dictation) state.dictation.stop();
  };
  const start = async () => {
    const sup = voiceSupport();
    if (sup.mode === 'none' || sup.mode === 'insecure') { status(sup.message, 'error'); return; }
    reset();
    state.cancelled = false; state.base = input()?.value || ''; state.startedAt = Date.now();
    try {
      if (sup.recording) {
        state.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        const candidates = ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];
        const mime = typeof MediaRecorder.isTypeSupported === 'function' ? candidates.find(t => MediaRecorder.isTypeSupported(t)) : '';
        state.recorder = new MediaRecorder(state.stream, mime ? { mimeType: mime } : undefined);
        const recorder = state.recorder, recorderType = recorder.mimeType || mime || 'audio/webm', chunks = [];
        recorder.addEventListener('dataavailable', e => { if (e.data.size) chunks.push(e.data); });
        recorder.addEventListener('stop', () => { if (!state.cancelled && chunks.length) state.blob = new Blob(chunks, { type: recorderType }); partDone(); });
        recorder.addEventListener('error', () => { state.cancelled = true; reset(); status('The recording failed. Try again.', 'error'); });
        state.parts++;
        recorder.start(250);
      }
      if (sup.speech) {
        const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
        try { localStorage.setItem('awan.ai-command-lang', lang()); } catch (_) { /* preference only */ }
        state.dictation = createDictation(SR, {
          lang: lang(),
          onUpdate: (fin, interim) => { state.heard = state.heard || fin !== '' || interim !== ''; state.finalText = fin; setText(mergeTranscript(state.base, fin, interim)); },
          onError: code => { const m = speechErrorMessage(code); if (m) { state.speechError = m; if (code !== 'no-speech') status(m, 'error'); } },
          onEnd: fin => { setText(mergeTranscript(state.base, fin)); partDone(); },
        });
        state.parts++;
        state.dictation.start();
      }
      state.recording = true;
      busy(true);
      document.querySelectorAll('[data-command-mic]').forEach(b => { b.classList.add('is-recording'); b.setAttribute('aria-pressed', 'true'); });
      document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = false);
      document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = true);
      status(sup.speech ? 'Listening… speak now, then press Stop.' : 'Recording… press Stop when finished.');
      showTime();
      state.timer = setInterval(() => {
        state.seconds++; showTime();
        if (state.seconds >= MAX_SECONDS) { status('Stopped after 5 minutes (the maximum). Check the result below.', 'error'); stop(); }
      }, 1000);
    } catch (e) {
      state.cancelled = true; const base = state.base; reset(); setText(base);
      status(e && e.name === 'InvalidStateError' ? 'Speech recognition is already running. Wait a moment and try again.' : micErrorMessage(e && e.name), 'error');
    }
  };
  /** Cancel while recording: drop the audio and put the text back the way it was. */
  const discardVoice = () => { state.cancelled = true; const base = state.base; stop(); reset(); setText(base); };
  const LABEL = { draft: ['Draft', 'fa-file-pen', 'draft'], queued: ['Queued', 'fa-hourglass-half', 'queued'], running: ['Running', 'fa-spinner fa-spin', 'running'],
    awaiting_approval: ['Awaiting approval', 'fa-user-clock', 'approval'], completed: ['Completed', 'fa-circle-check', 'done'], failed: ['Failed', 'fa-triangle-exclamation', 'failed'], cancelled: ['Cancelled', 'fa-ban', 'cancelled'] };
  const OPEN = ['queued', 'running', 'awaiting_approval'];
  let poll = null, last = [];
  const agentOptions = () => { try { return JSON.parse(document.querySelector('[data-command-agents]')?.dataset.commandAgents || '[]').map(a => '<option value="' + a.id + '">' + esc(a.name) + ' · ' + esc(a.department) + '</option>').join(''); } catch (_) { return ''; } };
  const newKey = () => (typeof crypto !== 'undefined' && crypto.randomUUID) ? crypto.randomUUID() : 'k' + Date.now() + Math.random().toString(16).slice(2);
  let key = newKey();
  const when = v => v ? new Date(String(v).replace(' ', 'T')).toLocaleString() : 'Just now';
  const row = c => {
    const l = c.pending_assignment ? ['Pending assignment', 'fa-user-clock', 'pending'] : (LABEL[c.status] || LABEL.queued), voice = c.input_type !== 'text';
    const who = c.agent ? c.agent.name : (c.pending_assignment ? 'Not assigned yet' + (c.department ? ' · ' + c.department : '') : (c.department ? 'Department · ' + c.department : 'Orchestrator will choose'));
    let body = '';
    if (c.status === 'completed' && c.result) body = '<details class="ai-command-result"><summary>View result</summary><pre>' + esc(c.result) + '</pre></details>';
    else if (c.error) body = '<small class="ai-command-err">' + esc(c.error) + '</small>';
    else if (c.info) body = '<small>' + esc(c.info) + '</small>';
    const acts = [];
    if (c.can.assign) acts.push('<select class="form-select form-select-sm ai-command-assign" data-command-assign-for="' + c.id + '" aria-label="Assign to an AI employee"><option value="">Assign to…</option>' + agentOptions() + '</select> <button type="button" class="btn btn-sm btn-primary" data-command-act="assign" data-id="' + c.id + '">Assign</button>');
    if (c.can.submit) acts.push('<button type="button" class="btn btn-sm btn-primary" data-command-act="submit" data-id="' + c.id + '">Send</button>');
    if (c.can.retry) acts.push('<button type="button" class="btn btn-sm btn-outline-primary" data-command-act="retry" data-id="' + c.id + '"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry</button>');
    if (c.can.cancel) acts.push('<button type="button" class="btn btn-sm btn-outline-danger" data-command-act="cancel" data-id="' + c.id + '">Cancel</button>');
    return '<li data-command-row="' + esc(c.uuid) + '"><span class="ai-command-activity-ic"><i class="fa-solid ' + (voice ? 'fa-microphone-lines' : 'fa-align-left') + '" aria-hidden="true"></i></span>'
      + '<div><p>' + esc(c.instruction || 'Voice instruction') + '</p><span>' + esc(who) + ' · ' + esc(when(c.created_at)) + (c.run > 1 ? ' · run ' + c.run : '') + '</span>' + body
      + (acts.length ? '<div class="ai-command-acts">' + acts.join(' ') + '</div>' : '') + '</div>'
      + '<b class="ai-command-status tone-' + l[2] + '"><i class="fa-solid ' + l[1] + '" aria-hidden="true"></i> ' + l[0] + '</b></li>';
  };
  const render = list => {
    const activity = document.querySelector('[data-command-activity]');
    if (!activity) return;
    last = list;
    activity.innerHTML = list.length ? list.map(row).join('')
      : '<li class="ai-command-empty" data-command-empty><i class="fa-regular fa-paper-plane" aria-hidden="true"></i><b>No tasks yet</b><span>Tasks you send appear here with their live status.</span></li>';
  };
  const call = async (path, opts) => App.api(path, opts);
  const hydrate = async () => {
    const activity = document.querySelector('[data-command-activity]');
    if (!activity || !window.App) return;
    try {
      const d = await call('/ai-employees/commands', { quiet: true });
      render(d.commands || []);
    } catch (e) { if (!last.length) status(e.message, 'error'); }
    clearTimeout(poll);
    if (last.some(c => OPEN.includes(c.status))) poll = setTimeout(hydrate, 5000);
  };
  const act = async (name, id) => {
    try {
      const json = { id };
      if (name === 'assign') { json.agent_id = Number(document.querySelector('[data-command-assign-for="' + id + '"]')?.value || 0); if (!json.agent_id) throw new Error('Choose an AI employee first.'); }
      const d = await call('/ai-employees/command/' + name, { method: 'POST', json });
      App.toast(name === 'cancel' ? 'Task cancelled' : (name === 'assign' ? 'Task assigned' : 'Task sent'), 'success', 2200);
      status(d.command?.info || '', '');
    } catch (e) { status(e.message, 'error'); App.toast(e.message, 'danger', 4000); }
    hydrate();
  };
  document.addEventListener('input', e => {
    if (!e.target.matches('[data-command-instruction]')) return;
    const count = document.querySelector('[data-command-count]');
    if (count) count.textContent = e.target.value.length + ' / 3000';
    document.body.dataset.commandDraft = (e.target.value.trim() !== '' || !!state.blob) ? 'true' : 'false'; // keep live refresh from wiping unsent text
  });
  document.addEventListener('click', e => {
    if (e.target.closest('[data-command-mic]')) {
      e.preventDefault(); if (e.target.closest('[data-command-mic]').disabled) { status(voiceSupport().message, 'error'); return; } state.recording ? stop() : start();
    } else if (e.target.closest('[data-command-stop]')) {
      e.preventDefault(); stop();
    } else if (e.target.closest('[data-command-cancel]')) {
      e.preventDefault(); discardVoice(); status('Recording cancelled.');
    } else if (e.target.closest('[data-command-delete]')) {
      e.preventDefault(); state.cancelled = true; stop(); reset(); status('Recording removed. The text is kept.');
    } else if (e.target.closest('[data-command-rerecord]')) {
      e.preventDefault(); discardVoice(); start();
    } else if (e.target.closest('[data-command-act]')) {
      e.preventDefault(); const b = e.target.closest('[data-command-act]'); b.disabled = true; act(b.dataset.commandAct, Number(b.dataset.id));
    } else if (e.target.closest('button[data-command-draft]')) { // button only: <body data-command-draft> is a state flag, and closest() would match it for every click (Send would save a draft)
      e.preventDefault(); state.asDraft = true; document.getElementById("aiCommandForm")?.requestSubmit();
    } else if (e.target.closest('[data-command-clear]')) {
      e.preventDefault();
      const input = document.getElementById('aiCommandInstruction');
      if (input) input.value = '';
      document.body.dataset.commandDraft = state.blob ? 'true' : 'false';
      const count = document.querySelector('[data-command-count]');
      if (count) count.textContent = '0 / 3000';
      status('Instruction cleared.');
      input?.focus();
    }
  });
  document.addEventListener('submit', async e => {
    if (e.target.id !== 'aiCommandForm') return;
    e.preventDefault();
    const draft = state.asDraft === true; state.asDraft = false;
    const input = document.getElementById('aiCommandInstruction');
    const instruction = (input?.value || '').trim();
    if (state.recording) { status('Press Stop first, then check the transcript and send.', 'error'); return; }
    if (instruction.length > MAX_TEXT) { status('The instruction is too long (max ' + MAX_TEXT + ' characters).', 'error'); return; }
    if (!instruction && !state.blob) { status('Write an instruction or record a voice task.', 'error'); return; }
    if (state.blob && state.blob.size > MAX_AUDIO) { status('The recording is larger than 10 MB. Record a shorter message.', 'error'); return; }
    if (state.submitting) return;
    state.submitting = true;
    const send = document.getElementById('aiCommandSend');
    if (send) send.disabled = true;
    status(draft ? 'Saving draft…' : 'Sending task…');
    try {
      const fd = new FormData();
      fd.append('instruction', instruction);
      fd.append('idempotency_key', key);
      if (draft) fd.append('draft', '1');
      const target = document.getElementById('aiCommandAgent')?.value || '';
      if (target.startsWith('d:')) fd.append('department', target.slice(2)); else if (target) fd.append('agent_id', target);
      const attach = !instruction || document.querySelector('[data-command-attach]')?.checked;   // a transcript replaces the recording unless you ask to send both
      if (state.blob && attach) { const ext = /ogg/.test(state.blob.type) ? 'ogg' : /mp4/.test(state.blob.type) ? 'm4a' : 'webm'; fd.append('audio', state.blob, 'instruction.' + ext); }
      const d = await call('/ai-employees/command', { method: 'POST', body: fd });
      if (input) input.value = '';
      const count = document.querySelector('[data-command-count]');
      if (count) count.textContent = '0 / 3000';
      reset(); state.cancelled = false; key = newKey(); document.body.dataset.commandDraft = 'false';
      const c = d.command || {};
      status(draft ? 'Draft saved. Press Send on it when ready.' : (c.info || 'Task queued.'), 'success');
      if (window.App) App.toast(draft ? 'Draft saved' : 'Task queued', 'success', 2200);
      hydrate();
    } catch (err) {
      status(err.message || 'The task could not be sent.', 'error');   // the key is kept: pressing Send again cannot create a duplicate
    } finally {
      state.submitting = false;
      if (send) send.disabled = false;
    }
  });
  window.addEventListener('pagehide', () => { state.cancelled = true; reset(); });
  window.addEventListener('ai-live-refreshed', () => { initVoiceUI(); hydrate(); });
  document.addEventListener('change', e => { if (e.target.matches('[data-command-lang]')) { try { localStorage.setItem('awan.ai-command-lang', e.target.value); } catch (_) { /* preference only */ } } });
  initVoiceUI();
  hydrate();
})();
