/**
 * Command Center voice: browser-support detection, error messages, the editable transcript and the dictation wrapper.
 * Runs the real public/assets/js/command-center.js in a stubbed browser (no microphone, no network).
 *
 *   node tests/command_center_voice.js
 *
 * What this cannot prove: the browser's microphone prompt and the quality of a browser's speech service. Those need a person and a real
 * browser (see the manual checklist in docs/AI_TASK_COMMANDS.md).
 */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
let pass = 0, fail = 0;
const t = (ok, what) => { if (ok) { pass++; console.log('  ok   ' + what); } else { fail++; console.log('  FAIL ' + what); } };
const g = n => console.log('\n' + n);

const store = {};
const win = { isSecureContext: true, addEventListener() {}, localStorage: { getItem: k => store[k] ?? null, setItem: (k, v) => { store[k] = v; } } };
const sandbox = {
  window: win, navigator: {}, localStorage: win.localStorage, console, setTimeout, clearTimeout, setInterval, clearInterval, URL: { createObjectURL: () => 'blob:x', revokeObjectURL() {} },
  document: { addEventListener() {}, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, body: { dataset: {} } },
};
sandbox.window.document = sandbox.document;
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'js', 'command-center.js'), 'utf8'), sandbox, { filename: 'command-center.js' });
const V = win.AiVoice;
t(!!V && typeof V.voiceSupport === 'function', 'the script loads in a browser without a microphone and exposes its voice helpers');

g('Support detection: a clear message in every case');
const env = (o = {}) => ({ nav: o.nav ?? { mediaDevices: { getUserMedia() {} } }, win: { isSecureContext: o.secure !== false, MediaRecorder: o.rec === false ? undefined : function () {}, ...(o.sr ? { webkitSpeechRecognition: function () {} } : {}) } });
const both = V.voiceSupport(env({ sr: true })), rec = V.voiceSupport(env()), sp = V.voiceSupport(env({ rec: false, sr: true })), none = V.voiceSupport(env({ rec: false, nav: {} })), ins = V.voiceSupport(env({ secure: false, sr: true }));
t(both.mode === 'both' && /edit/.test(both.message), 'recording + speech recognition → both, and it tells the person they can edit the text');
t(rec.mode === 'record' && /not supported/i.test(rec.message) && /Chrome or Edge/.test(rec.message) && /n8n transcribes/.test(rec.message), 'no speech recognition → a clear "not supported" message that says what still works (recording, transcribed by n8n)');
t(sp.mode === 'speech' && /recording is not supported/i.test(sp.message), 'dictation without recording is explained');
t(none.mode === 'none' && /neither/i.test(none.message) && /type/i.test(none.message), 'nothing supported → says so and says to type');
t(ins.mode === 'insecure' && /secure connection \(https\)/.test(ins.message), 'an insecure page is named as the reason (browsers block the microphone there)');
t(new Set([both.message, rec.message, sp.message, none.message, ins.message]).size === 5, 'every case has its own message (nothing fails silently or with a generic text)');

g('Microphone permission and device errors');
for (const [name, re] of [['NotAllowedError', /blocked/], ['SecurityError', /blocked/], ['PermissionDeniedError', /blocked/], ['NotFoundError', /No microphone/], ['NotReadableError', /[Aa]nother app/], ['OverconstrainedError', /cannot be used/]])
  t(re.test(V.micErrorMessage(name)), `${name} → "${V.micErrorMessage(name).slice(0, 60)}…"`);
t(/NoSuchThing/.test(V.micErrorMessage('NoSuchThing')) && /could not be started/.test(V.micErrorMessage()), 'an unknown error still gets a message that names it');
t(/lock icon/.test(V.micErrorMessage('NotAllowedError')), 'a denied permission tells the person how to fix it');

g('Speech-recognition errors');
for (const code of ['not-allowed', 'service-not-allowed', 'no-speech', 'audio-capture', 'network', 'language-not-supported', 'bad-grammar'])
  t(typeof V.speechErrorMessage(code) === 'string' && V.speechErrorMessage(code).length > 20, `${code} → a readable message`);
t(V.speechErrorMessage('aborted') === null, 'a deliberate stop (aborted) is not shown as an error');
t(/weird-code/.test(V.speechErrorMessage('weird-code')), 'an unknown code is still reported, with the code');
t(/internet/.test(V.speechErrorMessage('network')), 'the network error explains that the browser\'s speech service needs the internet');

g('Editable transcript');
t(V.mergeTranscript('Please', 'send the quote', 'to Ali') === 'Please send the quote to Ali', 'text typed before dictating, the recognised words and the live guess are joined');
t(V.mergeTranscript('', 'hello', '') === 'hello' && V.mergeTranscript('', '', '') === '' && V.mergeTranscript(undefined, ' x ', null) === 'x', 'empty parts and stray spaces are handled');
t(V.mergeTranscript('a'.repeat(2990), 'b'.repeat(50)).length === V.MAX_TEXT, 'the transcript never exceeds the 3000-character instruction limit');
const src = fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'js', 'command-center.js'), 'utf8');
t(/setText\(mergeTranscript\(/.test(src) && /getElementById\('aiCommandInstruction'\)/.test(src), 'the transcript is written into the instruction box itself, so it is editable before sending');

g('Dictation wrapper (fake SpeechRecognition)');
const made = [];
function FakeSR() { this.starts = 0; made.push(this); }
FakeSR.prototype.start = function () { this.starts++; }; FakeSR.prototype.stop = function () { this.onend && this.onend(); }; FakeSR.prototype.abort = function () { };
const res = (isFinal, transcript) => ({ isFinal, 0: { transcript } });
const log = { updates: [], errors: [], ends: [] };
const d = V.createDictation(FakeSR, { lang: 'ur-PK', onUpdate: (f, i) => log.updates.push([f, i]), onError: c => log.errors.push(c), onEnd: f => log.ends.push(f) });
const sr = made[0];
d.start();
t(sr.lang === 'ur-PK' && sr.continuous === true && sr.interimResults === true && sr.starts === 1, 'it starts the browser recogniser with the chosen language, continuous, with live results');
sr.onresult({ resultIndex: 0, results: [res(false, 'hel')] });
t(JSON.stringify(log.updates.at(-1)) === '["","hel"]', 'a partial result is passed on as the live guess');
sr.onresult({ resultIndex: 0, results: [res(true, 'hello world')] });
t(JSON.stringify(log.updates.at(-1)) === '["hello world",""]', 'a final result becomes recognised text');
sr.onresult({ resultIndex: 1, results: [res(true, 'hello world'), res(true, 'send the quote')] });
t(log.updates.at(-1)[0] === 'hello world send the quote', 'later phrases are appended in order');
sr.onend();
t(sr.starts === 2 && log.ends.length === 0, 'when the browser ends the session by itself (silence) it restarts while the person is still recording');
sr.onerror({ error: 'no-speech' }); sr.onend();
t(log.errors.at(-1) === 'no-speech' && sr.starts === 3, 'no-speech is reported but is not fatal (it listens again)');
sr.onerror({ error: 'aborted' });
t(log.errors.length === 1, 'aborted is ignored');
d.stop();
t(log.ends.length === 1 && log.ends[0] === 'hello world send the quote' && sr.starts === 3, 'stop ends it, hands back the full transcript, and does not restart');
const d2 = V.createDictation(FakeSR, { onUpdate() {}, onError: c => log.errors.push(c), onEnd: f => log.ends.push(f) }); const sr2 = made[1];
d2.start(); sr2.onerror({ error: 'not-allowed' }); sr2.onend();
t(log.errors.at(-1) === 'not-allowed' && sr2.starts === 1 && log.ends.length === 2, 'a blocked microphone is fatal: reported once, no restart loop, and it ends cleanly');
const d3 = V.createDictation(FakeSR, { onEnd: f => log.ends.push(f) }); const sr3 = made[2];
d3.start(); sr3.start = () => { throw new Error('already started'); }; sr3.onend();
t(log.ends.length === 3, 'if the browser refuses to restart, it ends cleanly instead of hanging');

console.log(`\n${fail === 0 ? 'PASS' : 'FAIL'}: ${pass} checks passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
