/**
 * PHP ↔ n8n compatibility of the AI-task HMAC.
 *
 * Runs the REAL JavaScript of the n8n nodes "Nora · Task · Validate Event" and "Nora · Task · Verify HMAC" (copied unchanged from the Master workflow export into
 * tests/fixtures/n8n_task_hmac_nodes.json) against requests that the PHP Inbox really sent to the n8n test double during tests/ai_task_commands.php.
 *
 *   HMAC_CAPTURE_FILE=<file> php tests/ai_task_commands.php      (writes the captured deliveries; uses a throw-away DB)
 *   node tests/n8n_hmac_compat.js <file>      (run it right away: the captured request is only valid for 300 s, like in n8n)
 *
 * What is emulated: only the n8n "Crypto" node (action hmac; SHA256; HEX) → node:crypto createHmac. The Crypto node itself was NOT run (no n8n access).
 * What is patched in the node code: only the Inbox origin in Validate Event (the test Inbox is http://127.0.0.1:<port>, production is https://inbox.maliksolution.com).
 */
'use strict';
const fs = require('fs'), crypto = require('crypto');
const cap = JSON.parse(fs.readFileSync(process.argv[2] || process.env.HMAC_CAPTURE_FILE, 'utf8'));
const fx = JSON.parse(fs.readFileSync(__dirname + '/fixtures/n8n_task_hmac_nodes.json', 'utf8'));
let pass = 0, fail = 0;
const t = (c, w) => { if (c) { pass++; console.log('  ok   ' + w); } else { fail++; console.log('  FAIL ' + w); } };

const origin = cap.origin;                                   // e.g. http://127.0.0.1:8305
let vcode = fx.validate.parameters.jsCode;
t(vcode.includes("'https://' + ALLOWED_REPORT_HOST") && vcode.includes("ALLOWED_REPORT_HOST = 'inbox.maliksolution.com'"), 'fixture: Validate Event still has the production host rules (patched below only for the local Inbox origin)');
vcode = vcode.split("'https://' + ALLOWED_REPORT_HOST").join(JSON.stringify(origin));
const run = (code, ctx) => new Function('$input', '$', code)(ctx.$input, ctx.$);

const sha = (s, key) => crypto.createHmac('sha256', key).update(s, 'utf8').digest('hex');
function pipeline(req, key) {
  const v = run(vcode, { $input: { item: { json: { headers: req.headers, body: req.body } } }, $: () => null });
  const vj = v[0] ? v[0].json : v.json;
  if (vj.ok !== true) return { stage: 'validate', out: vj };
  const hmac = sha(vj.sign_input || 'invalid', key);           // Crypto node (emulated)
  const out = run(fx.verify.parameters.jsCode, { $input: { first: () => ({ json: { hmac } }) }, $: (n) => ({ first: () => ({ json: vj }) }) });
  return { stage: 'verify', out: out[0].json, v: vj };
}
const mk = (d) => ({ headers: { 'x-awan-event-id': d.event_id, 'x-awan-timestamp': d.ts, 'x-awan-task-signature': d.task_sig }, body: JSON.parse(JSON.stringify(d.body)) });

console.log('n8n node code vs. real PHP deliveries');
for (const kind of ['created', 'decision']) {
  const d = cap[kind];
  if (!d) { t(false, kind + ': a captured delivery exists'); continue; }
  const r = pipeline(mk(d), cap.key);
  t(r.stage === 'verify' && r.out.ok !== false, kind + ': Validate Event + (emulated Crypto SHA256 HEX) + Verify HMAC ACCEPT the PHP request' + (r.out && r.out.reason ? ' — ' + r.out.reason : ''));
  const chk = r.v ? ('v1=' + sha(r.v.sign_input, cap.key)) === d.task_sig : false;
  t(chk, kind + ': sign_input built by n8n gives exactly the signature PHP sent (' + (r.v ? r.v.sign_input.split('\n').length : 0) + ' fields)');
  // tampering
  const tam = (fn, what, anyRefusal) => { const q = mk(d); fn(q); const x = pipeline(q, cap.key); t(x.out.ok === false && (anyRefusal || (x.stage === 'verify' && x.out.reason === 'invalid signature')), kind + ': ' + what + (anyRefusal ? ' → refused (' + x.stage + ': ' + x.out.reason + ')' : ' → refused (invalid signature)')); };
  if (kind === 'created') { tam((q) => { q.body.task.instruction += ' '; }, 'altered instruction'); tam((q) => { q.body.task.external_id = 'x' + q.body.task.external_id; }, 'altered task id'); }
  else tam((q) => { q.body.note = (q.body.note || '') + 'x'; }, 'altered note');
  tam((q) => { q.body.decision = q.body.decision === 'approved' ? 'rejected' : 'approved'; if (kind === 'created') q.body.routing.method = 'keyword'; }, 'altered decision / routing', true);
  { const q = mk(d); q.headers['x-awan-event-id'] = q.body.event_id = 'ffffffff-0000-4000-8000-0000000000ff'; const x = pipeline(q, cap.key); t(x.stage === 'verify' && x.out.ok === false && x.out.reason === 'invalid signature', kind + ': altered event id (header and body) → refused'); }
  { const q = mk(d); q.headers['x-awan-event-id'] = 'ffffffff-0000-4000-8000-0000000000ff'; const x = pipeline(q, cap.key); t(x.stage === 'validate' && x.out.ok === false, kind + ': event id header ≠ body → refused by Validate Event'); }
  { const q = mk(d); delete q.headers['x-awan-task-signature']; const x = pipeline(q, cap.key); t(x.stage === 'verify' && x.out.ok === false, kind + ': missing signature header → refused'); }
  { const q = mk(d); q.headers['x-awan-timestamp'] = String(Number(d.ts) + 1); const x = pipeline(q, cap.key); t(x.stage === 'verify' && x.out.ok === false, kind + ': changed timestamp → refused'); }
  { const old = String(Math.floor(Date.now() / 1000) - 400); const q = mk(d); q.headers['x-awan-timestamp'] = old;
    // a correctly signed but 400-second-old request (signed with the real key, as PHP would have signed it then)
    const f = (pipeline(mk(d), cap.key).v || {}); const si = ['v1', old, f.event_id, f.event_type, f.external_id, d.body.agent.slug, (d.body.routing && d.body.routing.method) || '', d.body.decision || '', f.report_url, kind === 'created' ? f.instruction : String(d.body.note || '')].join('\n');
    q.headers['x-awan-task-signature'] = 'v1=' + sha(si, cap.key); const x = pipeline(q, cap.key); t(x.stage === 'verify' && x.out.ok === false && /expired/.test(x.out.reason), kind + ': correctly signed but 400 s old → refused (expired)'); }
  { const x = pipeline(mk(d), 'a-different-key-a-different-key-1234'); t(x.stage === 'verify' && x.out.ok === false, kind + ': n8n credential with a different key → refused'); }
}
{ const md5 = crypto.createHmac('md5', cap.key).update('x').digest('hex'); t(!/^[0-9a-f]{64}$/.test(md5), 'a Crypto node left on its default (MD5) would produce 32 hex characters, and Verify HMAC refuses that (fails closed)'); }
console.log(`\n${fail === 0 ? 'PASS' : 'FAIL'}: ${pass} checks passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
