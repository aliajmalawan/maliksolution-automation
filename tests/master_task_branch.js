/**
 * Static validation + SIMULATION of the task-only build (scripts/build_master_task_branch.js).
 * Nothing contacts n8n, the Inbox, WhatsApp or any API. The simulation runs the section's own code, expressions, conditions and connections against scripted
 * HTTP answers with a small interpreter; how n8n itself treats node options (neverError, Wait, Data Table timing) is assumed and still has to be confirmed in n8n.
 *
 *   node tests/master_task_branch.js            run
 *   node tests/master_task_branch.js --report   also (re)write docs/n8n/MASTER_TASK_BRANCH_REPORT.md (no phone numbers, no prompts)
 */
'use strict';
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const B = require('../scripts/build_master_task_branch');

let pass = 0, fail = 0;
const t = (ok, what) => { if (ok) { pass++; console.log('  ok   ' + what); } else { fail++; console.log('  FAIL ' + what); } };
const g = (name) => console.log('\n' + name);
const canon = (o) => JSON.stringify(o, (k, v) => v && typeof v === 'object' && !Array.isArray(v) ? Object.keys(v).sort().reduce((r, x) => (r[x] = v[x], r), {}) : v);
const h = (o) => B.sha(Buffer.from(canon(o))).slice(0, 12);
const P = B.TASK_PREFIX;

// ====================================================================== static comparison
g('Source and build');
const { file: srcFile, wf: source, hash } = B.loadSource();
const backupBefore = { hash, mtime: fs.statSync(srcFile).mtimeMs };
t(hash === B.SOURCE_SHA256 && source.nodes.length === 188, 'the pinned live export is the base (sha256 ' + hash.slice(0, 12) + '…, 188 nodes)');
let refused = false; try { const tmp = path.join(require('os').tmpdir(), 'mtb_tampered.json'); fs.writeFileSync(tmp, fs.readFileSync(srcFile, 'utf8') + ' '); B.loadSource(tmp); } catch (e) { refused = /Refused/.test(e.message); }
t(refused, 'any other export is refused until it has been reviewed');
let old19 = null; for (const f of [process.env.MASTER_EXPORT_OLD, path.join(require('os').homedir(), 'Downloads', 'Malik Solution - Master AI Automation (1).json')]) { if (f && fs.existsSync(f)) old19 = f; }
if (old19) { let r = false; try { B.loadSource(old19); } catch (e) { r = /Refused/.test(e.message); } t(r, 'the 19 December export is refused as a base'); }
const built = B.build(source);
const wf = built.wf;
t(B.serialize(B.build(source).wf) === B.serialize(wf), 'the build is deterministic');
t(fs.existsSync(B.OUTPUT) && fs.readFileSync(B.OUTPUT, 'utf8') === B.serialize(wf), 'the workflow file on disk equals a fresh build');
t(fs.existsSync(B.NODES_OUTPUT) && fs.readFileSync(B.NODES_OUTPUT, 'utf8') === B.serialize(B.snippet(built)), 'the paste-in snippet on disk equals a fresh build');
const ign = spawnSync('git', ['check-ignore', B.OUTPUT, B.NODES_OUTPUT, B.BACKUP], { cwd: path.join(__dirname, '..') });
t(ign.status === 0 && String(ign.stdout).trim().split('\n').length === 3, 'the generated files and the backup folder are git-ignored');

g('Existing nodes are untouched (188)');
const orig = wf.nodes.slice(0, 188);
t(wf.nodes.length === 188 + built.added.length && built.added.length === 39, 'total ' + wf.nodes.length + ' = 188 existing + ' + built.added.length + ' new');
t(orig.every((n, i) => n.id === source.nodes[i].id && n.name === source.nodes[i].name), 'the 188 existing nodes keep their order, ids and names');
const diffNodes = orig.filter((n, i) => canon(n) !== canon(source.nodes[i]));
t(diffNodes.length === 0, 'every field of every existing node is identical (parameters, credentials, position, disabled, notes, webhookId, onError…): ' + (188 - diffNodes.length) + ' of 188');
t(!source.nodes.some((n) => /Nova AI/.test(n.name) === false && false) && orig.some((n) => n.name === 'Nova AI') && orig.some((n) => n.name === 'WhatsApp Trigger'), 'Nova AI and the WhatsApp nodes are still there under their names');
const newNames = new Set(built.added.map((n) => n.name)), oldNames = new Set(orig.map((n) => n.name));
t(built.added.every((n) => !oldNames.has(n.name)) && new Set(wf.nodes.map((n) => n.id)).size === wf.nodes.length && new Set(wf.nodes.map((n) => n.name)).size === wf.nodes.length, 'node ids and names are unique');
t(built.added.every((n) => n.name.startsWith(P) || n.name === B.SECTION_TITLE), 'every new node is named "' + P + '…" (or is the section note)');

g('Connections');
const srcConn = source.connections, newConn = wf.connections;
t(Object.keys(srcConn).every((k) => canon(newConn[k]) === canon(srcConn[k])), 'every existing connection is identical (' + Object.keys(srcConn).length + ' source nodes)');
const addedSources = Object.keys(newConn).filter((k) => !(k in srcConn));
t(addedSources.every((k) => k.startsWith(P)) && Object.keys(newConn).length === Object.keys(srcConn).length + addedSources.length, 'the only new connection sources are new task nodes (' + addedSources.length + ')');
const targets = []; for (const o of Object.values(built.newConnections)) for (const outs of Object.values(o)) for (const arr of outs) for (const c of arr || []) targets.push(c.node);
t(targets.every((x) => newNames.has(x)) && Object.keys(built.newConnections).every((x) => newNames.has(x)), 'new connections run only between new nodes: none from or to an existing node (' + targets.length + ' edges)');
const allNames = new Set(wf.nodes.map((n) => n.name));
t(Object.entries(newConn).every(([k, o]) => allNames.has(k) && Object.values(o).every((outs) => outs.every((arr) => (arr || []).every((c) => allNames.has(c.node))))), 'every connection endpoint exists');

g('Top-level, settings, credentials, webhooks, triggers');
t(canon(wf.settings) === canon(source.settings) && wf.settings.executionTimeout === 300 && wf.settings.errorWorkflow === source.settings.errorWorkflow, 'workflow settings are identical (executionTimeout 300, same error workflow)');
const sameTop = ['name', 'id', 'tags', 'meta', 'pinData', 'nodeGroups', 'versionId'].every((k) => canon(wf[k]) === canon(source[k]));
t(sameTop, 'name, id, tags, meta, pinData, nodeGroups and versionId are unchanged');
t(source.active === true && wf.active === false, 'the only top-level difference is active: true → false (an import must not switch anything on)');
const credUse = (nodes) => nodes.reduce((m, n) => { for (const [ty, c] of Object.entries(n.credentials || {})) { const k = ty + '|' + c.id + '|' + c.name; m[k] = (m[k] || 0) + 1; } return m; }, {});
t(canon(credUse(orig)) === canon(credUse(source.nodes)), 'credential references of the existing nodes are identical');
const newCred = credUse(built.added), srcCredKeys = new Set(Object.keys(credUse(source.nodes)));
t(Object.keys(newCred).length > 0 && Object.keys(newCred).every((k) => srcCredKeys.has(k)) && Object.keys(newCred).every((k) => /^(httpHeaderAuth|openAiApi)\|/.test(k)), 'the new nodes reuse only the existing Header Auth and OpenAI credentials (no new credential): ' + Object.keys(newCred).map((k) => k.split('|')[2]).join(', '));
const hooks = (nodes) => nodes.filter((n) => n.parameters && n.parameters.path && /webhook/i.test(n.type)).map((n) => `${n.name}|${n.parameters.path}|${n.parameters.httpMethod}|${n.disabled ? 'disabled' : 'enabled'}|${n.webhookId}`);
t(canon(hooks(orig)) === canon(hooks(source.nodes)) && hooks(orig).length === 1 && /awan-inbox-csr-events\|POST\|enabled/.test(hooks(orig)[0]), 'webhook paths of the existing nodes are unchanged (Inbox Webhook awan-inbox-csr-events, POST, enabled)');
const nh = hooks(built.added);
t(nh.length === 1 && nh[0].includes('|' + B.TASK_WEBHOOK_PATH + '|POST|disabled|'), 'exactly one new webhook: ' + B.TASK_WEBHOOK_PATH + ' (POST), shipped DISABLED');
t(!new Set(orig.map((n) => n.webhookId).filter(Boolean)).has(built.added.find((n) => n.name === P + 'Task Webhook').webhookId), 'its webhookId does not collide with an existing one');
const tw = built.added.find((n) => n.name === P + 'Task Webhook');
t(tw.parameters.authentication === 'headerAuth' && tw.credentials.httpHeaderAuth.name === 'Header Auth account' && tw.parameters.responseMode === 'responseNode', 'the new webhook uses Header Auth (the existing "Header Auth account", header X-Awan-Signature) and answers through Respond to Webhook');
const waTrig = (w) => w.nodes.find((n) => n.type === 'n8n-nodes-base.whatsAppTrigger');
t(waTrig(wf).disabled === true && canon(waTrig(wf)) === canon(waTrig(source)), 'the WhatsApp Trigger is unchanged and still DISABLED');
const ib = (w) => w.nodes.find((n) => n.name === 'Inbox Webhook');
t(!ib(wf).disabled && canon(ib(wf)) === canon(ib(source)), 'the Inbox Webhook is unchanged and still enabled');
t(built.added.filter((n) => n.disabled).map((n) => n.name).join() === P + 'Task Webhook', 'the only disabled new node is the task webhook');

g('Section content: Nora only, no secrets, no WhatsApp');
const text = (n) => JSON.stringify(n.parameters);
const agentLits = built.added.flatMap((n) => [...text(n).matchAll(/agent: '([^']*)'/g)].map((m) => m[1]));
t(agentLits.length >= 3 && agentLits.every((a) => a === 'nora-ai-csr'), 'every callback names the agent nora-ai-csr (' + agentLits.length + ' places) and no other');
t(!built.added.filter((n) => n.type !== 'n8n-nodes-base.stickyNote').some((n) => /whatsapp|graph\.facebook|api\/n8n\/reply|api\/n8n\/action/i.test(n.type + text(n))), 'no WhatsApp node and no call to the Inbox reply / action endpoints');
const httpNodes = built.added.filter((n) => n.type === 'n8n-nodes-base.httpRequest');
t(httpNodes.length === 3 && httpNodes.every((n) => /report_url/.test(n.parameters.url) && n.parameters.authentication === 'genericCredentialType' && n.parameters.options.redirect.redirect.followRedirects === false), 'the three callbacks go only to the validated report URL, through the credential, without following redirects');
t(!built.added.some((n) => /(Bearer\s+[A-Za-z0-9]|\bsk-[A-Za-z0-9]{20,}|[A-Fa-f0-9]{40,}|\bpassword\s*[:=]\s*['"][^'"]+)/.test(JSON.stringify(n))), 'no secret-looking value in any new node');
t(/REPLACE_WITH_NORA_TASK_EVENTS_TABLE_ID/.test(JSON.stringify(built.added)) && built.added.filter((n) => /dataTable/.test(n.type)).length === 2, 'the Data Table id is still a placeholder on both Data Table nodes (create nora_task_events in n8n and put its id in)');
const ve = built.added.find((n) => n.name === P + 'Validate Event');
t(/unsupported agent/.test(ve.parameters.jsCode) && /routing\.method === 'selected'/.test(ve.parameters.jsCode), 'Validate Event refuses unsupported agents and anything not explicitly selected');

// ====================================================================== simulation
const node = new Map(wf.nodes.map((n) => [n.name, n]));
const evalExpr = (value, scope) => {
  if (typeof value !== 'string' || !value.startsWith('=')) return value;
  const src = value.slice(1).trim().replace(/^\{\{/, '').replace(/\}\}$/, '');
  return new Function(...Object.keys(scope), 'return (' + src + ');')(...Object.values(scope));
};
const holds = (conditions, scope) => conditions.conditions.every((c) => {
  const left = evalExpr(c.leftValue, scope), op = c.operator.operation;
  if (op === 'true') return left === true;
  if (op === 'notEmpty') return typeof left === 'string' && left !== '';
  if (op === 'equals') return left === c.rightValue;
  throw new Error('operator not simulated: ' + op);
});
const world = { tables: { nora_task_events: [] }, nextId: 1 };

/** http: { running|completed|failed: [status | [status, reason] | 'timeout'] } (the last entry repeats). ai: {output} | {error}. */
function execute({ body, http = {}, ai = { output: 'NORA_TEST_OK' }, execId = 'exec-1' }) {
  const log = { sent: [], waits: [], alerts: [], responses: [], aiRuns: 0, rows: 0, end: null, ran: [] };
  const out = {}, runs = {};
  const $ = (name) => { if (!out[name]) throw new Error('no data yet for node ' + name); return { first: () => out[name][0], item: out[name][0], all: () => out[name] }; };
  let name = P + 'Task Webhook';
  let items = [{ json: { headers: { 'x-awan-event-id': body.event_id }, body } }];
  for (let step = 0; name; step++) {
    if (step > 300) throw new Error('loop does not end');
    const n = node.get(name), runIndex = (runs[name] = (runs[name] ?? -1) + 1), json = items[0]?.json;
    const scope = { $json: json, $, $execution: { id: execId }, $workflow: { id: 'sim-wf' } };
    log.ran.push(name);
    let outIdx = 0, result = items;
    switch (n.type) {
      case 'n8n-nodes-base.webhook': break;
      case 'n8n-nodes-base.code': {
        const each = n.parameters.mode === 'runOnceForEachItem';
        const fn = new Function('$input', '$', '$runIndex', '$execution', n.parameters.jsCode);
        const r = fn({ item: { json }, all: () => items, first: () => items[0] }, $, runIndex, scope.$execution);
        result = Array.isArray(r) ? r : [r];
        if (!each && Array.isArray(r)) result = r;
        break;
      }
      case 'n8n-nodes-base.if': outIdx = holds(n.parameters.conditions, scope) ? 0 : 1; break;
      case 'n8n-nodes-base.switch': {
        const rules = n.parameters.rules.values, i = rules.findIndex((r) => holds(r.conditions, scope));
        outIdx = i < 0 ? rules.length : i; break;
      }
      case 'n8n-nodes-base.respondToWebhook': log.responses.push(n.parameters.options.responseCode); break;
      case 'n8n-nodes-base.wait': log.waits.push(evalExpr(n.parameters.amount, scope)); break;
      case 'n8n-nodes-base.stopAndError': log.alerts.push(evalExpr(n.parameters.errorMessage, scope)); break;
      case 'n8n-nodes-base.dataTable': {
        const rows = world.tables.nora_task_events;
        if (n.parameters.operation === 'get') {
          const want = evalExpr(n.parameters.filters.conditions[0].keyValue, scope);
          const found = rows.filter((r) => r.event_id === want).map((r) => ({ json: { ...r } }));
          result = found.length ? found : [{ json: {} }];
        } else {
          const row = { id: world.nextId++ }; for (const [k, v] of Object.entries(n.parameters.columns.value)) row[k] = evalExpr(v, scope);
          rows.push(row); log.rows++; result = [{ json: { ...row } }];
        }
        break;
      }
      case 'n8n-nodes-base.httpRequest': {
        const sent = JSON.parse(evalExpr(n.parameters.jsonBody, scope));
        log.sent.push({ url: evalExpr(n.parameters.url, scope), ...sent });
        const script = http[sent.status] || [200], answer = script[Math.min(runIndex, script.length - 1)];
        const [code, reason] = Array.isArray(answer) ? answer : [answer];
        result = [{ json: code === 'timeout' ? { error: { message: 'ETIMEDOUT' } } : { statusCode: code, body: reason ? { ok: false, reason } : { ok: code < 300 } } }];
        break;
      }
      case '@n8n/n8n-nodes-langchain.agent':
        log.aiRuns++;
        if (ai.error) { outIdx = 1; result = [{ json: { error: { message: ai.error } } }]; } else result = [{ json: { output: ai.output } }];
        break;
      case 'n8n-nodes-base.noOp': break;
      default: throw new Error('node type not simulated: ' + n.type);
    }
    out[name] = result; items = result;
    const next = (wf.connections[name]?.main?.[outIdx] || [])[0];
    if (!next) log.end = name.replace(P, '');
    name = next?.node;
  }
  return log;
}
let seq = 0;
const evt = (over = {}) => {
  const id = 'evt-000000' + String(++seq).padStart(3, '0');
  return { contract_version: 1, event_id: id, event_type: 'ai.task.created', task: { external_id: 'task-' + seq, title: 't', instruction: 'Summarise the refund policy' },
    agent: { slug: 'nora-ai-csr', department: 'Customer Support' }, routing: { method: 'selected' }, report: { url: 'https://inbox.maliksolution.com/api/n8n/agent-task' }, ...over };
};
const count = (log, status) => log.sent.filter((s) => s.status === status).length;
const quiet = (log) => log.aiRuns === 0 && log.sent.length === 0 && log.alerts.length === 0;

g('Simulation: accepted task (explicitly selected Nora AI)');
let r = execute({ body: evt(), execId: 'e1' });
t(r.responses[0] === 200 && r.aiRuns === 1 && count(r, 'running') === 1 && count(r, 'completed') === 1 && r.end === 'Completed Accepted' && r.alerts.length === 0 && r.rows === 1, 'accepted (200), the event is registered once, Nora runs once, one running and one completed callback, no alert');
const done = r.sent.find((s) => s.status === 'completed');
t(done.output === 'NORA_TEST_OK' && /^e1$/.test(done.execution_id) && done.workflow_id === 'sim-wf' && done.agent === 'nora-ai-csr' && /^https:\/\/inbox\.maliksolution\.com\/api\/n8n\/agent-task$/.test(done.url), 'the completed callback carries output and execution_id (and workflow_id) for nora-ai-csr, sent to /api/n8n/agent-task');
r = execute({ body: evt(), ai: { output: '' } });
t(count(r, 'completed') === 0 && count(r, 'failed') === 1 && /empty result/.test(r.sent.find((s) => s.status === 'failed').error), 'an empty result is never reported as completed: a failed report says so');
r = execute({ body: evt(), ai: { error: 'model said Bearer abcdef123456 token=XYZ' } });
const fe = r.sent.find((s) => s.status === 'failed');
t(count(r, 'failed') === 1 && count(r, 'completed') === 0 && !/abcdef123456|XYZ/.test(fe.error) && /redacted/.test(fe.error), 'an AI error is reported as failed with the secret-looking text redacted');

g('Simulation: duplicate event protection');
const dupEvt = evt();
const first = execute({ body: dupEvt, execId: 'e-first' }), second = execute({ body: dupEvt, execId: 'e-second' });
t(first.aiRuns === 1 && second.responses[0] === 200 && second.end === 'Respond 200 Duplicate' && quiet(second) && world.tables.nora_task_events.filter((x) => x.event_id === dupEvt.event_id).length === 2, 'the same X-Awan-Event-Id again: answered 200 duplicate, Nora not run, nothing reported (the first execution owns the event)');
const manual = evt({ event_type: 'ai.task.created' }); manual.task.external_id = dupEvt.task.external_id;
r = execute({ body: manual, execId: 'e-retry' });
t(r.aiRuns === 1, 'a manual Retry from the Command Center has a new event id and runs again');

g('Simulation: only explicitly selected Nora AI runs; everything else is refused with HTTP 400');
const rowsBefore = world.tables.nora_task_events.length;
const refuse = (label, body) => { const x = execute({ body }); t(x.responses.length === 1 && x.responses[0] === 400 && quiet(x) && x.rows === 0 && x.end === 'Respond 400 Invalid', label); };
refuse('Human Hira (hira-csr-agent), even when explicitly selected: refused, not registered, not run, no callback', evt({ agent: { slug: 'hira-csr-agent', department: 'Customer Support' } }));
refuse('another employee (sales-agent): refused', evt({ agent: { slug: 'sales-agent', department: 'Sales' } }));
refuse('no employee (agent null, orchestrator routing): refused, nothing is chosen automatically', evt({ agent: null, routing: { method: 'orchestrator', candidates: [{ slug: 'nora-ai-csr' }, { slug: 'hira-csr-agent' }] } }));
refuse('Nora picked automatically by department: refused', evt({ routing: { method: 'department' } }));
refuse('Nora picked automatically by keywords: refused', evt({ routing: { method: 'keyword' } }));
refuse('Nora with a wrong department: refused', evt({ agent: { slug: 'nora-ai-csr', department: 'Sales' } }));
refuse('no routing information: refused', evt({ routing: undefined }));
refuse('a decision event for Hira: refused', evt({ event_type: 'ai.task.decision', agent: { slug: 'hira-csr-agent' }, decision: 'approved' }));
refuse('wrong contract_version: refused', evt({ contract_version: 2 }));
refuse('report URL on another host: refused (the secret is never sent there)', evt({ report: { url: 'https://evil.example/api/n8n/agent-task' } }));
refuse('report URL over http: refused', evt({ report: { url: 'http://inbox.maliksolution.com/api/n8n/agent-task' } }));
refuse('report URL with credentials: refused', evt({ report: { url: 'https://u:p@inbox.maliksolution.com/api/n8n/agent-task' } }));
refuse('report URL on another path: refused', evt({ report: { url: 'https://inbox.maliksolution.com/api/n8n/reply' } }));
refuse('empty instruction: refused', evt({ task: { external_id: 'x1', instruction: '  ' } }));
refuse('invalid event id: refused', evt({ event_id: 'bad id' }));
t(world.tables.nora_task_events.length === rowsBefore, 'no refused event was registered in the Data Table');
r = execute({ body: evt({ event_type: 'ai.task.decision', routing: undefined, decision: 'approved' }) });
t(r.responses[0] === 200 && quiet(r) && r.end === 'Decision Acknowledged', 'a decision for Nora is only acknowledged (200): approval-resume is NOT implemented');

g('Simulation: callbacks, cancellation and retries');
r = execute({ body: evt(), http: { running: [[409, 'cancelled']] } });
t(r.aiRuns === 0 && r.alerts.length === 0 && r.sent.length === 1 && r.end === 'Stopped (Approval Pending or Cancelled)', 'HTTP 409 cancelled on "running": the run stops quietly, Nora does not run, nothing is marked failed');
r = execute({ body: evt(), http: { completed: [[409, 'cancelled']] } });
t(r.aiRuns === 1 && r.alerts.length === 0 && r.end === 'Stopped (Task Cancelled)' && count(r, 'failed') === 0, 'HTTP 409 cancelled on "completed": stops quietly, the answer is discarded');
r = execute({ body: evt(), http: { running: [[409, 'approval_pending']] } });
t(r.aiRuns === 0 && r.alerts.length === 0 && r.sent.length === 1, 'HTTP 409 approval_pending on "running": stops quietly');
r = execute({ body: evt(), http: { running: [401] } });
t(r.aiRuns === 0 && r.waits.length === 0 && /HTTP 401.*credential/.test(r.alerts[0] || '') && count(r, 'failed') === 0, 'HTTP 401: not retried, Nora does not run, the execution fails with a credential hint, no failed report with a refused credential');
r = execute({ body: evt(), http: { running: [503, 500, 200] } });
t(count(r, 'running') === 2 && r.aiRuns === 0 && r.alerts.length === 1, 'running: 5xx twice = 2 attempts only, then an alert and Nora does not run');
r = execute({ body: evt(), http: { running: [503, 200] } });
t(count(r, 'running') === 2 && r.aiRuns === 1 && r.waits.join() === '5' && r.end === 'Completed Accepted', 'running: one 5xx then 2xx: retried after 5 s, Nora starts only after the accepted answer');
r = execute({ body: evt(), http: { completed: [502, 200] } });
const comp = r.sent.filter((s) => s.status === 'completed');
t(comp.length === 2 && r.aiRuns === 1 && JSON.stringify(comp[0]) === JSON.stringify(comp[1]), 'completed: 5xx then 2xx retries only the callback with an identical body (same output and execution_id); Nora is not run twice');
r = execute({ body: evt(), http: { completed: [503] } });
t(count(r, 'completed') === 3 && r.alerts.length === 1 && count(r, 'failed') === 0 && /NOT marked failed/.test(r.alerts[0]), 'completed: 5xx every time = 3 attempts, then an alert; the task is not marked failed (the Inbox may have stored it)');
r = execute({ body: evt(), http: { completed: [[422, 'result_required']] } });
t(count(r, 'completed') === 1 && count(r, 'failed') === 1, 'completed refused with 422: reported as failed with the reason (the result was certainly not stored)');
r = execute({ body: evt(), http: { completed: ['timeout', 200] } });
t(count(r, 'completed') === 2 && r.end === 'Completed Accepted', 'a timeout on "completed" is retried');

g('Documented limits (not implemented, not claimed)');
const note = built.added.find((n) => n.name === B.SECTION_TITLE);
t(/Not implemented/.test(note.parameters.content) && /resuming a task after approval/.test(note.parameters.content) && /timeout for a task stuck in Running/.test(note.parameters.content), 'the section note states that approval-resume and the stale-Running timeout are not implemented');
t(/ai\.task\.decision/.test(JSON.stringify(built.added.find((n) => n.name === P + 'Is Task Created?').parameters)) || built.added.some((n) => n.name === P + 'Decision Acknowledged'), 'the decision event only reaches an acknowledge node');

g('The live export file is untouched');
const bytesNow = fs.readFileSync(srcFile);
t(B.sha(bytesNow) === B.SOURCE_SHA256 && fs.statSync(srcFile).mtimeMs === backupBefore.mtime, 'the backup file still has the pinned hash and its modification time is unchanged');

console.log('\n' + (fail === 0 ? 'PASS' : 'FAIL') + ': ' + pass + ' checks passed, ' + fail + ' failed');

if (process.argv.includes('--report') && fail === 0) {
  const cnt = (w) => w.nodes.reduce((m, n) => (m[n.type.replace('n8n-nodes-base.', '')] = (m[n.type.replace('n8n-nodes-base.', '')] || 0) + 1, m), {});
  const lines = [];
  lines.push('# Master workflow task-only build — before / after report', '',
    'Generated by `node tests/master_task_branch.js --report`. Contains node names, counts and hashes only (no phone numbers, prompts or credentials).', '',
    '| | Before (live export 22 Dec) | After (task-only build) |', '|---|---|---|',
    `| File sha256 | \`${B.SOURCE_SHA256}\` | \`${B.sha(fs.readFileSync(B.OUTPUT))}\` |`,
    `| Nodes | ${source.nodes.length} | ${wf.nodes.length} (188 existing + ${built.added.length} new) |`,
    `| Existing nodes identical (all fields) | – | ${188 - diffNodes.length} of 188 |`,
    `| Connection sources | ${Object.keys(srcConn).length} | ${Object.keys(newConn).length} (${Object.keys(srcConn).length} existing unchanged + ${addedSources.length} new) |`,
    `| New connections | – | ${targets.length}, all between new nodes |`,
    `| Webhook paths | awan-inbox-csr-events (enabled) | awan-inbox-csr-events (enabled) + ${B.TASK_WEBHOOK_PATH} (**disabled**) |`,
    '| WhatsApp Trigger | disabled | disabled (unchanged) |',
    '| Inbox Webhook | enabled | enabled (unchanged) |',
    `| Settings | executionTimeout 300, error workflow ${source.settings.errorWorkflow} | identical |`,
    `| Top-level \`active\` | ${source.active} | ${wf.active} (only top-level difference) |`,
    `| Credential references (existing nodes) | ${Object.keys(credUse(source.nodes)).length} distinct | identical; new nodes reuse ${Object.keys(newCred).length} of them |`, '',
    '## New nodes (' + built.added.length + ')', '', '| Node | Type | State |', '|---|---|---|');
  for (const n of built.added) lines.push(`| ${n.name} | ${n.type.replace('n8n-nodes-base.', '').replace('@n8n/n8n-nodes-langchain.', 'lc:')} | ${n.disabled ? 'disabled' : 'enabled'} |`);
  lines.push('', '## Node types, before → after', '', '| Type | Before | After |', '|---|---|---|');
  const ca = cnt(source), cb = cnt(wf);
  for (const k of [...new Set([...Object.keys(ca), ...Object.keys(cb)])].sort()) if (ca[k] !== cb[k]) lines.push(`| ${k} | ${ca[k] || 0} | ${cb[k] || 0} |`);
  fs.writeFileSync(path.join(__dirname, '..', 'docs', 'n8n', 'MASTER_TASK_BRANCH_REPORT.md'), lines.join('\n') + '\n');
  console.log('report written: docs/n8n/MASTER_TASK_BRANCH_REPORT.md');
}
process.exit(fail === 0 ? 0 : 1);
