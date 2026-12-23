/**
 * SIMULATION of the Nora recovery path (Report Stuck Failed) of a Master workflow export, callback contract v2. This is NOT an n8n execution.
 * It runs the export's OWN Code-node JavaScript and header expressions for the nodes
 *   Find Stuck Tasks → (Check Task Status = scripted Inbox answer) → Still Open → Is Stuck? → Sign Callback — Stuck Failed → Compute Callback HMAC — Stuck Failed
 *   → Report Stuck Failed (headers + body) → Recovery Recorded
 * The n8n Crypto node is emulated with node:crypto (HMAC-SHA256, HEX); Data Table, HTTP Request and node ordering are assumed. Nothing is contacted.
 *
 *   node tests/n8n_recovery_v2.js <draft.json> [<original-draft.json>]    static checks + simulation (the second file is the unmodified export it was derived from)
 *   node tests/n8n_recovery_v2.js --emit <draft.json> < {key, rows, answer}   prints the requests the workflow would send (used by tests/ai_task_commands.php)
 */
'use strict';
const fs = require('fs');
const crypto = require('crypto');

const P = 'Nora · Task · ';
const load = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const byName = (wf) => new Map(wf.nodes.map((n) => [n.name, n]));
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

function evalExpr(value, json) {
  if (typeof value !== 'string' || !value.startsWith('=')) return value;
  const src = value.slice(1).trim().replace(/^\{\{/, '').replace(/\}\}$/, '').trim();
  return new Function('$json', 'return (' + src + ');')(json);
}

/** rows = registry rows (nora_task_events); answer(external_id) = scripted Inbox answer {statusCode, body} for the "get" call. */
function recovery(wf, rows, answer, key, now = Date.now()) {
  const node = byName(wf), out = [];
  const code = (name) => node.get(P + name).parameters.jsCode;
  const find = new Function('$input', 'Date', code('Find Stuck Tasks'))({ all: () => rows.map((json) => ({ json })) }, { now: () => now });
  const stuck = find.map((x) => x.json);
  for (const t of stuck) {
    const ans = answer(t.external_id);
    const scope$ = (name) => { if (name !== P + 'Find Stuck Tasks') throw new Error('unexpected node reference ' + name); return { item: { json: t } }; };
    const open = new Function('$input', '$', code('Still Open'))({ item: { json: ans } }, scope$).json;
    const isStuck = evalExpr(node.get(P + 'Is Stuck?').parameters.conditions.conditions[0].leftValue, open) === true;
    const item = { external_id: t.external_id, found: t, open, isStuck };
    if (isStuck) {
      const sign = new Function('$input', code('Sign Callback — Stuck Failed'))({ item: { json: open } }).json;
      const hm = node.get(P + 'Compute Callback HMAC — Stuck Failed').parameters;
      if (hm.action !== 'hmac' || hm.value !== '={{ $json.cb_sign_input }}' || hm.dataPropertyName !== 'cb_hmac') throw new Error('the Crypto node is not the expected hmac node');
      const json = { ...sign, cb_hmac: crypto.createHmac('sha256', key).update(evalExpr(hm.value, sign), 'utf8').digest('hex') };   // Crypto node (SHA256, HEX) emulated
      const rep = node.get(P + 'Report Stuck Failed').parameters;
      const headers = {};
      for (const p of rep.headerParameters.parameters) headers[p.name] = String(evalExpr(p.value, json));
      item.sign = sign; item.headers = headers; item.body = JSON.parse(evalExpr(rep.jsonBody, json)); item.sign_input = json.cb_sign_input;
      item.recorded = (statusCode) => new Function('$input', '$', code('Recovery Recorded'))({ item: { json: { statusCode } } }, () => ({ item: { json: open } })).json;
    }
    out.push(item);
  }
  return out;
}

module.exports = { recovery, load, evalExpr };

if (require.main === module) {
  const args = process.argv.slice(2);
  if (args[0] === '--emit') {
    const wf = load(args[1]); let raw = '';
    process.stdin.on('data', (d) => (raw += d)).on('end', () => {
      const inp = JSON.parse(raw);
      const res = recovery(wf, inp.rows, (id) => (inp.answers && inp.answers[id]) || inp.answer, inp.key, inp.now);
      process.stdout.write(JSON.stringify(res.map((r) => ({ external_id: r.external_id, isStuck: r.isStuck, headers: r.headers || null, body: r.body || null, sign_input: r.sign_input || null,
        known: Object.fromEntries([200, 409, 401, 404, 422, 503].map((c) => [c, r.recorded ? r.recorded(c).known : null])) }))));
    });
  } else {
    let pass = 0, fail = 0;
    const t = (ok, what) => { if (ok) { pass++; console.log('  ok   ' + what); } else { fail++; console.log('  FAIL ' + what); } };
    const g = (name) => console.log('\n' + name);
    const wf = load(args[0]), orig = args[1] ? load(args[1]) : null, node = byName(wf);
    const KEY = 'k'.repeat(40);
    g('Scope (only the recovery nodes changed)');
    if (orig) {
      const changed = orig.nodes.filter((n) => !same(n, node.get(n.name))).map((n) => n.name).sort();
      t(wf.nodes.length === orig.nodes.length && same(wf.nodes.map((n) => n.name), orig.nodes.map((n) => n.name)), 'same node count, names and order');
      t(same(changed, ['Find Stuck Tasks', 'Still Open', 'Sign Callback — Stuck Failed', 'Report Stuck Failed', 'Recovery Recorded'].map((n) => P + n).sort()), 'only Find Stuck Tasks, Still Open, Sign Callback — Stuck Failed, Report Stuck Failed and Recovery Recorded changed: ' + changed.map((n) => n.replace(P, '')).join(', '));
      t(same(wf.connections, orig.connections), 'no connection changed');
      t(same({ ...wf, nodes: 0 }, { ...orig, nodes: 0 }), 'name, settings, active flag, ids, pinData and meta are unchanged');
      const strip = (n) => ({ ...n, parameters: { ...n.parameters, jsCode: undefined, headerParameters: undefined } });
      t(['Find Stuck Tasks', 'Still Open', 'Sign Callback — Stuck Failed', 'Report Stuck Failed', 'Recovery Recorded'].every((n) => same(strip(node.get(P + n)), strip(orig.nodes.find((x) => x.name === P + n)))), 'in those nodes only the code and the header list changed (type, credentials, options, position are identical)');
      const others = wf.nodes.filter((n) => /Sign Callback — (Running|Completed|Failed)|Compute Callback HMAC|Report (Running|Completed|Failed)|Hira|Sales/.test(n.name) && !/Stuck/.test(n.name));
      t(others.length > 0 && others.every((n) => same(n, orig.nodes.find((x) => x.name === n.name))), 'the Running / Completed / Failed callback paths (v1), Hira and Sales nodes are identical (' + others.length + ' nodes)');
    }
    const sg = node.get(P + 'Sign Callback — Stuck Failed').parameters.jsCode, run = node.get(P + 'Report Stuck Failed').parameters.headerParameters.parameters;
    t(sg.includes("'v2-callback'") && !sg.includes("'v1-callback'"), 'the recovery signer uses the v2-callback tag only');
    t(['Sign Callback — Running', 'Sign Callback — Completed', 'Sign Callback — Failed'].every((n) => node.get(P + n).parameters.jsCode.includes("'v1-callback'") && !node.get(P + n).parameters.jsCode.includes('v2-callback')), 'Running / Completed / Failed signers still sign v1');
    t(['Report Running', 'Report Completed', 'Report Failed'].every((n) => { const h = node.get(P + n); return !h || !JSON.stringify(h.parameters).includes('Run-Event-Id'); }), 'no other Report node sends the v2 headers');

    g('Recovery simulation (workflow code, scripted Inbox answers)');
    const RUN1 = 'a1b2c3d4-0000-4000-8000-000000000001', RUN2 = 'a1b2c3d4-0000-4000-8000-000000000002', now = Date.now(), old = String(now - 1000000);
    const row = (id, ext, ev, state = 'accepted', at = old) => ({ id, external_id: ext, event_id: ev, state, registered_at: at });
    const running = { statusCode: 200, body: { task: { status: 'running' } } };
    let r = recovery(wf, [row(1, 'TASK-1', RUN1)], () => running, KEY, now);
    t(r.length === 1 && r[0].isStuck && r[0].found.run_event_id === RUN1, 'Find Stuck Tasks passes the registry event_id of the task as run_event_id');
    t(r[0].open.run_event_id === RUN1 && r[0].sign.cb_run_id === RUN1, 'Still Open passes it to the signer, the signer keeps it');
    t(r[0].sign_input === ['v2-callback', r[0].headers['X-Awan-Timestamp'], '', 'nora-ai-csr', 'TASK-1', 'failed', '', '', 'The run stopped before finishing. Use Retry to run the task again.', RUN1].join('\n'), 'signed text = 10 fields: v2-callback, ts, empty event id, agent, task, status, empty execution/workflow id, error, run id');
    t(r[0].headers['X-Awan-Callback-Version'] === '2' && r[0].headers['X-Awan-Run-Event-Id'] === RUN1 && /^v2=[0-9a-f]{64}$/.test(r[0].headers['X-Awan-Callback-Signature']) && !('X-Awan-Event-Id' in r[0].headers), 'headers: version 2, run event id, v2=<64 hex> signature, no event-id header');
    t(r[0].headers['X-Awan-Callback-Signature'] === 'v2=' + crypto.createHmac('sha256', KEY).update(r[0].sign_input, 'utf8').digest('hex'), 'signature = v2= + HMAC-SHA256 HEX of that text');
    t(same(Object.keys(r[0].body).sort(), ['agent', 'error', 'external_id', 'status']) && r[0].body.status === 'failed' && r[0].body.external_id === 'TASK-1', 'body: agent, external_id, status, error only (no event id, execution id or workflow id)');
    t([200, 201, 299, 409].every((c) => r[0].recorded(c).known === true) && [0, 401, 404, 422, 500, 503].every((c) => r[0].recorded(c).known === false), 'Recovery Recorded: 2xx and 409 (stale_run) are a known result; 401 / 404 / 422 / 5xx / no answer are not');
    r = recovery(wf, [row(1, 'TASK-1', RUN1), row(2, 'TASK-1', RUN2, 'accepted')], () => running, KEY, now);
    t(r.length === 1 && r[0].found.run_event_id === RUN2, 'with two rows of one task the NEWEST row (the newer run) is the one that is named');
    r = recovery(wf, [row(1, 'TASK-1', RUN1, 'accepted', String(now - 1000))], () => running, KEY, now);
    t(r.length === 0, 'a task younger than 15 minutes is not recovered');
    r = recovery(wf, [row(1, 'TASK-1', RUN1)], () => ({ statusCode: 200, body: { task: { status: 'completed' } } }), KEY, now);
    t(r.length === 1 && !r[0].isStuck && !r[0].headers, 'a task the Inbox shows as completed is closed, not failed (no callback built)');
    r = recovery(wf, [row(1, 'TASK-1', RUN1, 'waiting')], () => running, KEY, now);
    t(r.length === 1 && !r[0].isStuck, 'a row that waits for approval is never failed by the recovery');
    // ---- malformed registry event_id: such a task is skipped, it never stops the other tasks (fix 1; before it, one bad row made Sign throw and ended the whole batch)
    g('Malformed event_id in the registry');
    const ids = (res) => res.map((x) => x.external_id);
    const VALID = (n) => 'valid-run-' + String(n).padStart(4, '0');
    let threw = false, res = [];
    try { res = recovery(wf, [row(1, 'A', VALID(1)), row(2, 'B', 'bad id!'), row(3, 'C', VALID(3)), row(4, 'D', ''), row(5, 'E', VALID(5))], () => running, KEY, now); } catch (e) { threw = true; }
    t(!threw && same(ids(res), ['A', 'C', 'E']) && res.every((x) => x.isStuck && x.headers['X-Awan-Run-Event-Id'] === x.found.run_event_id), 'mixed batch [valid, malformed, valid, empty, valid]: no exception; requests for the valid tasks only (A, C, E)');
    const many = [row(1, 'BAD-1', 'bad id!'), row(2, 'BAD-2', ''), row(3, 'BAD-3', 'x')]; for (let i = 0; i < 55; i++) many.push(row(10 + i, 'T' + i, VALID(i)));
    res = recovery(wf, many, () => running, KEY, now);
    t(res.length === 50 && res.every((x) => /^T\d+$/.test(x.external_id)), '55 valid + 3 invalid rows (the invalid ones first): exactly 50 requests, none for an invalid row (filter before the slice)');
    res = recovery(wf, [row(1, 'TASK-9', VALID(1)), row(2, 'TASK-9', 'bad id!')], () => running, KEY, now);
    t(res.length === 0, 'older valid row + NEWER invalid row of one task: no request (an older run id never stands in for the newest row)');
    res = recovery(wf, [row(1, 'TASK-9', 'bad id!'), row(2, 'TASK-9', VALID(2))], () => running, KEY, now);
    t(res.length === 1 && res[0].found.run_event_id === VALID(2) && res[0].headers['X-Awan-Run-Event-Id'] === VALID(2), 'older invalid row + NEWER valid row: the request names the newer id');
    const probe = (v) => { try { return recovery(wf, [row(1, 'B1', v)], () => running, KEY, now).length; } catch (e) { return 'threw'; } };
    const okIds = ['a'.repeat(8), 'a'.repeat(100), 'a1.b_c:d-e9'], badIds = ['a'.repeat(7), 'a'.repeat(101), 'abc def12', 'abcdefgh\n', 'abcd;efgh', 'ünïcödé-id1', 'abc/defgh', '', ' abcdefgh', 'abcdefgh '];
    t(okIds.every((v) => probe(v) === 1), 'boundary: ids of 8 and 100 characters and the allowed punctuation . _ : - are signed');
    t(badIds.every((v) => probe(v) === 0), 'boundary: 7 / 101 characters, space, newline, semicolon, slash, non-ASCII and empty ids are skipped without an exception');
    t([12345678, 12345678.5, true, null, undefined, {}, [], ['valid-run-0001']].every((v) => probe(v) === 0), 'non-text event ids (number, boolean, null, undefined, object, array) are skipped without an exception');
    const noKey = { ...row(1, 'B2', VALID(1)) }; delete noKey.event_id; t(recovery(wf, [noKey], () => running, KEY, now).length === 0, 'a row without an event_id column is skipped without an exception');
    res = recovery(wf, [row(1, 'ONLY-BAD', 'bad id!')], () => running, KEY, now);
    t(res.length === 0, 'a batch of only malformed rows returns nothing and does not throw');
    // second line of defence: the signer itself still refuses an unsigned-able run id (it is simply no longer reached from the batch)
    const signCode = node.get(P + 'Sign Callback — Stuck Failed').parameters.jsCode, signs = (v) => { try { new Function('$input', signCode)({ item: { json: { external_id: 'T', run_event_id: v } } }); return true; } catch (e) { return /run id/.test(e.message) ? false : 'other: ' + e.message; } };
    t(['', 'bad id!', 'short', undefined].every((v) => signs(v) === false) && signs(VALID(1)) === true, 'Sign Callback — Stuck Failed still throws on a missing / malformed run id when called directly (defence in depth) and signs a valid one');
    console.log(`\n${fail ? 'FAIL' : 'PASS'}: ${pass} checks passed, ${fail} failed`);
    process.exit(fail ? 1 : 0);
  }
}
