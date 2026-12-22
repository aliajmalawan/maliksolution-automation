/**
 * Offline verifier for the n8n workflow "STAGING – AI task section".
 * Reads an EXPORT of the staging workflow (n8n → workflow menu → Download) and checks every safeguard of the parallel-duplicate-test approval.
 * Reads local files only: nothing contacts n8n, the Inbox or any API. Exports contain no credential values; this script never prints node text.
 *
 *   node scripts/verify_staging_workflow.js "path/to/STAGING – AI task section.json"
 *   node scripts/verify_staging_workflow.js --self-test        (proves the verifier accepts a correct set-up and rejects each unsafe variant)
 *
 * Exit 0 = every check passes, 1 = at least one fails.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const ROOT = path.join(__dirname, '..');
const SOURCE = path.join(ROOT, 'docs', 'n8n', 'malik_master_task_branch_nodes_integrated.json');
const WANT = { name: 'STAGING – AI task section', path: 'awan-ai-tasks-nora-stage', table: 'nora_task_events_stage', host: "ALLOWED_REPORT_HOST = 'inbox.maliksolution.com'", nodes: 39, edges: 43 };
const REPORTS = ['Nora · Task · Report Running', 'Nora · Task · Report Completed', 'Nora · Task · Report Failed'];
const FORBIDDEN_TYPE = /whatsapp|gmail|scheduletrigger|cron|emailsend|telegram|slack|executeworkflow|errortrigger/i;
const canon = (o) => JSON.stringify(o, (k, v) => v && typeof v === 'object' && !Array.isArray(v) ? Object.keys(v).sort().reduce((r, x) => (r[x] = v[x], r), {}) : v);
const sha = (s) => crypto.createHash('sha256').update(s).digest('hex').slice(0, 12);
const edgesOf = (w) => Object.values(w.connections || {}).reduce((s, o) => s + Object.values(o).reduce((q, outs) => q + outs.reduce((r, a) => r + (a || []).length, 0), 0), 0);

/** @returns {{name:string, ok:boolean, detail?:string}[]} */
function verify(w, source = JSON.parse(fs.readFileSync(SOURCE, 'utf8'))) {
  const out = []; const c = (name, ok, detail) => out.push({ name, ok: !!ok, detail });
  const nodes = w.nodes || [], byName = new Map(nodes.map((n) => [n.name, n])), src = new Map(source.nodes.map((n) => [n.name, n]));
  c('workflow name is exactly "' + WANT.name + '"', w.name === WANT.name, 'name: ' + JSON.stringify(w.name));
  c('workflow is INACTIVE', w.active === false || w.active === undefined, 'active: ' + w.active);
  c('exactly ' + WANT.nodes + ' nodes', nodes.length === WANT.nodes, 'nodes: ' + nodes.length);
  c('exactly ' + WANT.edges + ' connections', edgesOf(w) === WANT.edges, 'connections: ' + edgesOf(w));
  const missing = [...src.keys()].filter((n) => !byName.has(n)), extra = nodes.map((n) => n.name).filter((n) => !src.has(n));
  c('the node set is exactly the imported section (nothing missing, nothing extra, no Master node)', !missing.length && !extra.length, (missing.length ? 'missing: ' + missing.join(', ') : '') + (extra.length ? ' extra: ' + extra.join(', ') : ''));
  const badType = nodes.filter((n) => FORBIDDEN_TYPE.test(n.type)).map((n) => n.type);
  c('no WhatsApp, Gmail, schedule, Execute-Workflow or error-trigger node', !badType.length, badType.join(', '));
  const hooks = nodes.filter((n) => /webhook$/i.test(n.type) && !/respond/i.test(n.type));
  c('exactly one webhook node, path ' + WANT.path + ' (POST, Header Auth)', hooks.length === 1 && hooks[0].parameters.path === WANT.path && hooks[0].parameters.httpMethod === 'POST' && hooks[0].parameters.authentication === 'headerAuth',
    hooks.map((h) => h.parameters.path).join(', '));
  c('the production path awan-ai-tasks-nora is not used', !nodes.some((n) => n.parameters && n.parameters.path === 'awan-ai-tasks-nora'), '');
  const hk = hooks[0];
  c('the webhook uses the existing credential "Header Auth account" (name check only)', !!(hk && hk.credentials && hk.credentials.httpHeaderAuth && hk.credentials.httpHeaderAuth.name === 'Header Auth account'), '');
  for (const r of REPORTS) { const n = byName.get(r); c(r.replace('Nora · Task · ', '') + ': DISABLED and no credential', !!n && n.disabled === true && !(n.credentials && Object.keys(n.credentials).length), n ? 'disabled: ' + n.disabled + ', credentials: ' + JSON.stringify(Object.keys(n.credentials || {})) : 'node missing'); }
  const ve = byName.get('Nora · Task · Validate Event'), vs = src.get('Nora · Task · Validate Event');
  c('Validate Event code is unchanged and keeps ALLOWED_REPORT_HOST = inbox.maliksolution.com', !!ve && ve.parameters.jsCode === vs.parameters.jsCode && ve.parameters.jsCode.includes(WANT.host), ve ? 'code ' + sha(ve.parameters.jsCode) + ' vs source ' + sha(vs.parameters.jsCode) : 'missing');
  const dts = nodes.filter((n) => /dataTable$/.test(n.type));
  const ids = dts.map((n) => n.parameters.dataTableId && n.parameters.dataTableId.value);
  c('both Data Table nodes use ONE real table id (no placeholder)', dts.length === 2 && ids[0] && ids[0] === ids[1] && !/REPLACE_WITH/.test(ids.join()), 'ids: ' + ids.map((i) => (i ? String(i).slice(0, 4) + '…' : i)).join(' / '));
  const names = dts.map((n) => n.parameters.dataTableId && n.parameters.dataTableId.cachedResultName);
  c('the table is named ' + WANT.table + ' (never the production table)', names.length === 2 && names.every((x) => x === WANT.table), 'cachedResultName: ' + names.join(' / '));
  const ins = dts.find((n) => !n.parameters.operation || n.parameters.operation === 'insert');
  c('Register Event maps event_id and execution_id', !!ins && ins.parameters.columns && ins.parameters.columns.value && 'event_id' in ins.parameters.columns.value && 'execution_id' in ins.parameters.columns.value, '');
  c('no error workflow is configured', !(w.settings && w.settings.errorWorkflow), 'errorWorkflow: ' + JSON.stringify(w.settings && w.settings.errorWorkflow));
  const exempt = new Set([...REPORTS, 'Nora · Task · Task Webhook', 'Nora · Task · Register Event', 'Nora · Task · Read Event Rows']);
  const drift = nodes.filter((n) => src.has(n.name) && !exempt.has(n.name) && (canon(n.parameters) !== canon(src.get(n.name).parameters) || n.type !== src.get(n.name).type)).map((n) => n.name);
  c('every other node is unchanged (parameters and type)', !drift.length, drift.join(', '));
  const reportDrift = REPORTS.filter((r) => byName.get(r) && canon(byName.get(r).parameters) !== canon(src.get(r).parameters));
  c('the Report nodes keep their original parameters (only disabled / credential removed)', !reportDrift.length, reportDrift.join(', '));
  const pins = Object.keys(w.pinData || {});
  c('no pinned data on non-report nodes', pins.every((p) => REPORTS.includes(p)), pins.join(', '));
  const text = JSON.stringify(w);
  c('no secret-looking value in the export', !/(Bearer\s+[A-Za-z0-9]|\bsk-[A-Za-z0-9]{20,}|[A-Fa-f0-9]{40,}|X-Awan-Signature["']?\s*[:=]\s*["']?[A-Za-z0-9_\-]{12,})/.test(text), '');
  return out;
}

function print(results) {
  let bad = 0;
  for (const r of results) { console.log((r.ok ? '  ok   ' : '  FAIL ') + r.name + (!r.ok && r.detail ? '   [' + r.detail + ']' : '')); if (!r.ok) bad++; }
  console.log('\n' + (bad ? 'FAIL' : 'PASS') + ': ' + (results.length - bad) + ' of ' + results.length + ' checks passed');
  return bad === 0;
}

/** A correct staging set-up, built in memory from the nodes-only file: exactly what the operator does in the n8n UI. */
function correctStaging() {
  const w = JSON.parse(fs.readFileSync(SOURCE, 'utf8'));
  w.name = WANT.name; w.active = false; w.settings = { executionOrder: 'v1' };
  for (const n of w.nodes) {
    if (n.name === 'Nora · Task · Task Webhook') n.parameters.path = WANT.path;
    if (REPORTS.includes(n.name)) { n.disabled = true; delete n.credentials; }
    if (/dataTable$/.test(n.type)) n.parameters.dataTableId = { __rl: true, mode: 'id', value: 'STAGE0TABLE0ID01', cachedResultName: WANT.table };
  }
  return w;
}

if (require.main === module) {
  const arg = process.argv[2];
  if (arg === '--self-test') {
    let fail = 0; const t = (ok, what) => { console.log((ok ? '  ok   ' : '  FAIL ') + what); if (!ok) fail++; };
    const failing = (mut) => { const w = correctStaging(); mut(w); return verify(w).filter((r) => !r.ok).map((r) => r.name); };
    console.log('Self-test of the staging verifier');
    t(verify(correctStaging()).every((r) => r.ok), 'a correctly configured staging workflow passes every check');
    const cases = {
      'a Report node is enabled': (w) => { delete w.nodes.find((n) => n.name === REPORTS[0]).disabled; },
      'a Report node still has its credential': (w) => { w.nodes.find((n) => n.name === REPORTS[1]).credentials = { httpHeaderAuth: { id: 'x', name: 'Header Auth account' } }; },
      'the webhook still has the production path': (w) => { w.nodes.find((n) => n.name === 'Nora · Task · Task Webhook').parameters.path = 'awan-ai-tasks-nora'; },
      'the Data Table placeholder was not replaced': (w) => { for (const n of w.nodes) if (/dataTable$/.test(n.type)) n.parameters.dataTableId.value = 'REPLACE_WITH_NORA_TASK_EVENTS_TABLE_ID'; },
      'the two Data Table nodes use different tables': (w) => { w.nodes.filter((n) => /dataTable$/.test(n.type))[1].parameters.dataTableId.value = 'OTHERTABLE'; },
      'the production Data Table is selected': (w) => { for (const n of w.nodes) if (/dataTable$/.test(n.type)) n.parameters.dataTableId.cachedResultName = 'nora_task_events'; },
      'an error workflow is set': (w) => { w.settings.errorWorkflow = 'B5rO9oB82bkE5He8'; },
      'the workflow is active': (w) => { w.active = true; },
      'a WhatsApp node was added': (w) => { w.nodes.push({ name: 'Send message', type: 'n8n-nodes-base.whatsApp', parameters: {} }); },
      'a Gmail node was added': (w) => { w.nodes.push({ name: 'Gmail x', type: 'n8n-nodes-base.gmail', parameters: {} }); },
      'a Master node was copied in': (w) => { w.nodes.push({ name: 'Inbox Webhook', type: 'n8n-nodes-base.webhook', parameters: { path: 'awan-inbox-csr-events', httpMethod: 'POST' } }); },
      'the report host validation was changed': (w) => { const v = w.nodes.find((n) => n.name === 'Nora · Task · Validate Event'); v.parameters.jsCode = v.parameters.jsCode.replace("'inbox.maliksolution.com'", "'webhook.example.test'"); },
      'a node was deleted': (w) => { w.nodes.pop(); },
      'a connection was removed': (w) => { delete w.connections['Nora · Task · Duplicate?']; },
      'a second webhook was added': (w) => { w.nodes.push({ name: 'Extra', type: 'n8n-nodes-base.webhook', parameters: { path: 'x', httpMethod: 'POST' } }); },
      'the workflow has the wrong name': (w) => { w.name = 'Malik Solution - Master AI Automation'; },
      'a secret-looking header value is in the export': (w) => { w.nodes[1].notes = 'X-Awan-Signature: abcdefghijklmnop'; },
      'a Schedule trigger was added': (w) => { w.nodes.push({ name: 'Daily Summary Schedule', type: 'n8n-nodes-base.scheduleTrigger', parameters: {} }); },
    };
    for (const [label, mut] of Object.entries(cases)) t(failing(mut).length > 0, 'refused: ' + label);
    console.log('\n' + (fail ? 'FAIL' : 'PASS') + ': ' + fail + ' problem(s)');
    process.exit(fail ? 1 : 0);
  }
  if (!arg || !fs.existsSync(arg)) { console.error('usage: node scripts/verify_staging_workflow.js "<export.json>" | --self-test'); process.exit(2); }
  const w = JSON.parse(fs.readFileSync(arg, 'utf8'));
  console.log('Verifying export: ' + path.basename(arg) + ' (sha256 ' + sha(fs.readFileSync(arg)) + '…)');
  process.exit(print(verify(w)) ? 0 : 1);
}
module.exports = { verify, correctStaging, WANT };
