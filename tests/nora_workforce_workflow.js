/**
 * S2 — SIMULATION of docs/n8n/nora_ai_workforce_tasks.json ("Nora AI Workforce Tasks"). This is NOT an n8n execution.
 * A small engine runs the export's OWN code nodes, expressions, IF/Switch conditions, connections and node options (executeOnce,
 * alwaysOutputData, onError) with in-memory Data Tables, node:crypto for the Crypto node (HMAC-SHA256 hex) and a scripted AI.
 * How n8n itself behaves (execution order, Data Tables, Wait, Respond to Webhook) is assumed and still has to be confirmed in a staging n8n.
 * A scripted AI cannot prove answer quality. Nothing is contacted except, in --e2e mode, the local test Inbox given on stdin.
 *
 *   node tests/nora_workforce_workflow.js [staging-export.json]   static checks + n8n-side scenarios (scripted Inbox answers)
 *   node tests/nora_workforce_workflow.js --e2e < job.json         one execution against a real local Inbox (used by tests/nora_workforce_e2e.php)
 *        job = {request:{headers,raw}|null, recovery:bool, inbox:"http://127.0.0.1:port", creds:{delivery,callback,hmac}, ai:{output|error}, state:"file"}
 */
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const FILE = path.join(__dirname, '..', 'docs', 'n8n', 'nora_ai_workforce_tasks.json');
const wf = JSON.parse(fs.readFileSync(FILE, 'utf8'));
const P = 'Nora · Task · ';
const node = new Map(wf.nodes.map((n) => [n.name, n]));
const PROD = 'https://inbox.maliksolution.com';

// ====================================================================== engine
function evalExpr(value, scope) {
  if (typeof value !== 'string' || !value.startsWith('=')) return value;
  const s = value.slice(1);
  const run = (src) => new Function(...Object.keys(scope), 'return (' + src + ');')(...Object.values(scope));
  const one = s.trim().match(/^\{\{([\s\S]*)\}\}$/);
  if (one && !one[1].includes('}}')) return run(one[1]);
  return s.replace(/\{\{([\s\S]*?)\}\}/g, (_, src) => String(run(src)));
}
const holds = (conditions, scope) => {
  const res = conditions.conditions.map((c) => {
    const left = evalExpr(c.leftValue, scope), right = evalExpr(c.rightValue, scope), op = c.operator.type + ':' + c.operator.operation;
    if (op === 'boolean:true') return left === true;
    if (op === 'boolean:false') return left === false;
    if (op === 'string:equals') return left === right;
    if (op === 'string:notEmpty') return typeof left === 'string' && left !== '';
    throw new Error('operator not simulated: ' + op);
  });
  return conditions.combinator === 'or' ? res.some(Boolean) : res.every(Boolean);
};

/**
 * ctx: { creds:{'Nora Delivery Token':{name,value}, 'Nora Callback Secret':{name,value}, 'Nora Task HMAC':{secret}}, ai:{output|error|outputs[]},
 *        http: async (url, {headers, body}) => ({statusCode, body}) | throws, tables:{rows,seq}, executionId }
 */
async function execute(start, firstItems, ctx) {
  const log = { response: null, sent: [], waits: [], alerts: [], aiRuns: 0, prompts: [], error: null, ran: [] };
  const outputs = {}, runs = {};
  const $ = (name) => {
    const items = outputs[name]; if (!items) throw new Error('no data yet for node ' + name);
    return { first: () => items[0], last: () => items[items.length - 1], all: () => items, item: items[$.paired] || items[0] };
  };
  $.paired = 0;
  const scopeFor = (item, runIndex) => ({ $json: item ? item.json : {}, $, $execution: { id: ctx.executionId }, $workflow: { id: 'sim-wf' }, $runIndex: runIndex });
  const norm = (r) => (r && r.json !== undefined ? r : { json: r });
  const credOf = (n, type) => { const c = n.credentials && n.credentials[type]; return c ? ctx.creds[c.name] : undefined; };

  async function exec(name, items) {
    const n = node.get(name);
    if (!n) throw new Error('missing node ' + name);
    const runIndex = (runs[name] = (runs[name] ?? -1) + 1);
    log.ran.push(name.replace(P, ''));
    if (n.executeOnce) items = items.slice(0, 1);
    let out = [[]];
    const t = n.type, p = n.parameters;
    switch (t) {
      case 'n8n-nodes-base.webhook': {
        const cred = credOf(n, 'httpHeaderAuth');
        const h = items[0].json.headers || {};
        if (!cred || !cred.value || h[cred.name.toLowerCase()] !== cred.value) { log.response = { code: 403, body: { message: 'Authorization data is wrong!' } }; return; }
        out = [items]; break;
      }
      case 'n8n-nodes-base.scheduleTrigger': out = [items]; break;
      case 'n8n-nodes-base.code': {
        const fn = new Function('$input', '$', '$runIndex', '$execution', '$workflow', p.jsCode);
        if (p.mode === 'runOnceForEachItem') {
          out = [items.map((item, i) => { $.paired = i; return norm(fn({ item, all: () => items, first: () => items[0] }, $, runIndex, { id: ctx.executionId }, { id: 'sim-wf' })); })];
          $.paired = 0;
        } else {
          const r = fn({ all: () => items, first: () => items[0], item: items[0] }, $, runIndex, { id: ctx.executionId }, { id: 'sim-wf' });
          out = [(Array.isArray(r) ? r : [r]).map(norm)];
        }
        break;
      }
      case 'n8n-nodes-base.if': {
        const yes = [], no = [];
        items.forEach((it, i) => { $.paired = i; (holds(p.conditions, scopeFor(it, runIndex)) ? yes : no).push(it); }); $.paired = 0;
        out = [yes, no]; break;
      }
      case 'n8n-nodes-base.switch': {
        const rules = p.rules.values; out = rules.map(() => []).concat([[]]);
        items.forEach((it, i) => { $.paired = i; const k = rules.findIndex((r) => holds(r.conditions, scopeFor(it, runIndex))); out[k < 0 ? rules.length : k].push(it); }); $.paired = 0;
        break;
      }
      case 'n8n-nodes-base.respondToWebhook': {
        const sc = scopeFor(items[0], runIndex);
        if (!log.response) log.response = { code: Number(evalExpr(p.options.responseCode, sc)), body: JSON.parse(evalExpr(p.responseBody, sc)) };
        out = [items]; break;
      }
      case 'n8n-nodes-base.dataTable': {
        const sc = scopeFor(items[0], runIndex), T = ctx.tables;
        const match = (r) => (p.filters?.conditions || []).every((f) => { const v = evalExpr(f.keyValue, sc); return (f.condition || 'eq') === 'neq' ? String(r[f.keyName]) !== String(v) : String(r[f.keyName]) === String(v); });
        if (!p.operation) out = [items.map((it) => { const s2 = scopeFor(it, runIndex); const row = { id: ++T.seq }; for (const [k, v] of Object.entries(p.columns.value)) row[k] = evalExpr(v, s2); T.rows.push(row); return { json: { ...row } }; })];
        else if (p.operation === 'get') out = [T.rows.filter(match).map((r) => ({ json: { ...r } }))];
        else if (p.operation === 'update') {
          const hit = T.rows.filter(match);
          for (const r of hit) for (const [k, v] of Object.entries(p.columns.value)) r[k] = evalExpr(v, sc);
          out = [hit.map((r) => ({ json: { ...r } }))];
        } else throw new Error('data table operation not simulated: ' + p.operation);
        if (!out[0].length && n.alwaysOutputData) out = [[{ json: {} }]];
        break;
      }
      case 'n8n-nodes-base.crypto': {
        const cred = credOf(n, 'crypto');
        if (p.action !== 'hmac' || p.type !== 'SHA256' || p.encoding !== 'hex') throw new Error(name + ': Crypto node must be HMAC-SHA256 hex');
        out = [items.map((it) => {
          if (!cred || !cred.secret) { if (n.onError === 'continueRegularOutput') return { json: { ...it.json, error: 'no crypto credential' } }; throw new Error('no crypto credential'); }
          return { json: { ...it.json, [p.dataPropertyName]: crypto.createHmac('sha256', cred.secret).update(String(evalExpr(p.value, scopeFor(it, runIndex)))).digest('hex') } };
        })];
        break;
      }
      case 'n8n-nodes-base.httpRequest': {
        const res = [];
        for (const [i, it] of items.entries()) {
          $.paired = i;
          const sc = scopeFor(it, runIndex);
          const url = evalExpr(p.url, sc), body = evalExpr(p.jsonBody, sc);
          const headers = { 'Content-Type': 'application/json' };
          for (const h of p.headerParameters?.parameters || []) headers[h.name] = String(evalExpr(h.value, sc));
          const cred = credOf(n, 'httpHeaderAuth'); if (cred) headers[cred.name] = cred.value;
          const rec = { node: name.replace(P, ''), url, headers, body: JSON.parse(body) };
          log.sent.push(rec);
          try { const r = await ctx.http(url, { headers, body }); rec.code = r.statusCode; rec.reason = r.body && typeof r.body === 'object' ? (r.body.reason || r.body.error || '') : String(r.body).slice(0, 120); res.push({ json: { statusCode: r.statusCode, body: r.body, headers: {} } }); }
          catch (e) { rec.code = 0; if (n.onError !== 'continueRegularOutput') throw e; res.push({ json: { error: { message: e.message } } }); }
        }
        $.paired = 0; out = [res]; break;
      }
      case 'n8n-nodes-base.wait': log.waits.push(evalExpr(p.amount, scopeFor(items[0], runIndex))); out = [items]; break;
      case 'n8n-nodes-base.stopAndError': { const m = evalExpr(p.errorMessage, scopeFor(items[0], runIndex)); log.alerts.push(m); throw Object.assign(new Error(m), { stop: true }); }
      case 'n8n-nodes-base.noOp': out = [items]; break;
      case '@n8n/n8n-nodes-langchain.agent': {
        log.aiRuns++;
        const prompt = String(evalExpr(p.text, scopeFor(items[0], runIndex))); log.prompts.push(prompt);
        const ai = ctx.ai.outputs ? ctx.ai.outputs[Math.min(log.aiRuns - 1, ctx.ai.outputs.length - 1)] : ctx.ai;
        out = ai.error ? [[], [{ json: { error: { message: ai.error } } }]] : [[{ json: { output: ai.output } }]];
        break;
      }
      default: throw new Error('node type not simulated: ' + t);
    }
    outputs[name] = out.flat();
    const conns = wf.connections[name]?.main || [];
    for (let i = 0; i < conns.length; i++) for (const c of conns[i] || []) if ((out[i] || []).length) await exec(c.node, out[i]);
  }
  try { await exec(start, firstItems); } catch (e) { log.error = e.message; if (!e.stop) log.crash = e.stack; }
  return log;
}

// ====================================================================== Inbox contract helpers (mirror of AiTaskSignature, used only to build test input)
const signTask = (key, ts, f) => 'v1=' + crypto.createHmac('sha256', key).update(['v1', ts, f.event_id, f.event_type, f.external_id, f.agent_slug, f.routing_method, f.decision, f.report_url, f.text].join('\n')).digest('hex');
const cbFields = (ts, eventId, b) => ['v1-callback', ts, eventId, b.agent, b.external_id, b.status, b.execution_id ?? '', b.workflow_id ?? '',
  b.status === 'failed' ? b.error : (['completed', 'needs_approval'].includes(b.status) ? b.output : '')].join('\n');

async function realHttp(inbox) {
  return async (url, { headers, body }) => {
    if (!url.startsWith(PROD + '/')) throw new Error('refused: the simulation only maps ' + PROD);
    const r = await fetch(inbox + url.slice(PROD.length), { method: 'POST', headers, body, redirect: 'manual', signal: AbortSignal.timeout(20000) });
    const text = await r.text(); let b; try { b = JSON.parse(text); } catch { b = text; }
    return { statusCode: r.status, body: b };
  };
}

// ====================================================================== --e2e mode
async function e2e() {
  const job = JSON.parse(fs.readFileSync(0, 'utf8'));
  const tables = job.state && fs.existsSync(job.state) ? JSON.parse(fs.readFileSync(job.state, 'utf8')) : { rows: [], seq: 0 };
  if (job.age_rows_ms) for (const r of tables.rows) r.registered_at = String(Number(r.registered_at) - job.age_rows_ms);
  const ctx = {
    creds: { 'Nora Delivery Token': { name: 'X-Awan-Delivery-Token', value: job.creds.delivery }, 'Nora Callback Secret': { name: 'X-Awan-Signature', value: job.creds.callback },
      'Nora Task HMAC': { secret: job.creds.hmac } },
    ai: job.ai || { output: 'NORA_E2E_RESULT' }, http: await realHttp(job.inbox), tables, executionId: 'e2e-' + crypto.randomBytes(4).toString('hex'),
  };
  let log;
  if (job.recovery) log = await execute(P + 'Recovery Schedule', [{ json: {} }], ctx);
  else {
    const headers = Object.fromEntries(Object.entries(job.request.headers).map(([k, v]) => [k.toLowerCase(), v]));
    log = await execute(P + 'Task Webhook', [{ json: { headers, params: {}, query: {}, body: JSON.parse(job.request.raw) } }], ctx);
  }
  if (job.state) fs.writeFileSync(job.state, JSON.stringify(tables));
  process.stdout.write(JSON.stringify(log));
}

// ====================================================================== self-contained checks
async function selfTest() {
  let pass = 0, fail = 0;
  const t = (ok, what) => { if (ok) { pass++; console.log('  ok   ' + what); } else { fail++; console.log('  FAIL ' + what); } };
  const g = (s) => console.log('\n' + s);
  const KEY = 'k'.repeat(40), TOKEN = 't'.repeat(40), CBSEC = 'c'.repeat(40);

  g('Static: a separate workflow, nothing from the WhatsApp Master');
  t(wf.name === 'Nora AI Workforce Tasks' && wf.active === false, 'name "Nora AI Workforce Tasks", imported inactive');
  t(!wf.id && !wf.versionId, 'no workflow id (n8n assigns a new one: it can never overwrite an existing workflow)');
  const hooks = wf.nodes.filter((n) => n.type === 'n8n-nodes-base.webhook');
  t(hooks.length === 1 && hooks[0].parameters.path === 'awan-ai-tasks-nora-master' && hooks[0].parameters.authentication === 'headerAuth', 'one webhook, path awan-ai-tasks-nora-master, Header Auth');
  const s = JSON.stringify(wf);
  t(!/awan-inbox-csr-events|"path":\s*"awan-ai-tasks-nora"/.test(s), 'neither the WhatsApp Master path nor the retired awan-ai-tasks-nora path');
  const credNames = wf.nodes.filter((n) => n.credentials).flatMap((n) => Object.values(n.credentials).map((c) => c.name));
  t(!credNames.some((c) => /Header Auth account|Crypto account|WhatsApp|Hira|STAGING/i.test(c)) && !wf.nodes.some((n) => /whatsApp/i.test(n.type) || /^Hira/.test(n.name)) && !/STAGING-INBOX|N8N_WEBHOOK_SECRET/.test(s), 'no WhatsApp Master / Hira credential or node, no staging placeholder, no shared-secret reference');
  const creds = wf.nodes.filter((n) => n.credentials).map((n) => [n.name.replace(P, ''), Object.entries(n.credentials).map(([k, v]) => k + '=' + v.name + (v.id ? '#' + v.id : '')).join()]);
  t(creds.every(([, c]) => /^(httpHeaderAuth=Nora (Delivery Token|Callback Secret)|crypto=Nora Task HMAC|openAiApi=Nora OpenAI)$/.test(c)), 'only the dedicated credentials, by name, with no id or value: ' + [...new Set(creds.map((c) => c[1]))].join(', '));
  t(node.get(P + 'Task Webhook').credentials.httpHeaderAuth.name === 'Nora Delivery Token', 'webhook: "Nora Delivery Token" (X-Awan-Delivery-Token)');
  t(['Report Running', 'Report Completed', 'Report Failed', 'Check Task Status', 'Report Stuck Failed'].every((x) => node.get(P + x).credentials.httpHeaderAuth.name === 'Nora Callback Secret'), 'all five Inbox calls: "Nora Callback Secret" (X-Awan-Signature)');
  t(wf.nodes.filter((n) => n.type === 'n8n-nodes-base.crypto').every((n) => n.parameters.type === 'SHA256' && n.parameters.encoding === 'hex' && n.credentials.crypto.name === 'Nora Task HMAC'), 'all five Crypto nodes: HMAC-SHA256 hex, "Nora Task HMAC"');
  t(wf.nodes.every((n) => !n.disabled), 'no node is disabled (the workflow as a whole is inactive)');
  t(['Report Running', 'Report Completed', 'Report Failed', 'Check Task Status', 'Report Stuck Failed'].every((x) => /inbox\.maliksolution\.com\/api\/n8n\/agent-task|report_url/.test(node.get(P + x).parameters.url)), 'callbacks only to https://inbox.maliksolution.com/api/n8n/agent-task');
  t(wf.nodes.filter((n) => n.type === 'n8n-nodes-base.dataTable').every((n) => n.parameters.dataTableId.cachedResultName === 'nora_ai_workforce_task_events'), 'its own Data Table nora_ai_workforce_task_events');
  const names = wf.nodes.map((n) => n.name), ids = wf.nodes.map((n) => n.id);
  t(new Set(names).size === names.length && new Set(ids).size === ids.length, 'node names and ids are unique');
  const dangling = Object.entries(wf.connections).flatMap(([f, o]) => [f, ...Object.values(o).flat(2).map((c) => c && c.node)]).filter((x) => x && !node.has(x));
  t(dangling.length === 0, 'every connection points to an existing node');
  const badRefs = wf.nodes.flatMap((n) => [...JSON.stringify(n.parameters).matchAll(/\$\('([^']+)'\)/g)].map((m) => m[1]).filter((r) => !node.has(r)));
  t(badRefs.length === 0, "every $('…') reference names an existing node");
  t(wf.nodes.filter((n) => n.type === 'n8n-nodes-base.code').every((n) => { try { new Function(n.parameters.jsCode); return true; } catch { return false; } }), 'every code node parses');
  const master = (f) => f && fs.existsSync(f);
  const src = process.argv[2];
  if (master(src)) {
    const { build, loadSource, serialize } = require('../scripts/build_nora_workforce');
    t(serialize(build(loadSource(src))) === fs.readFileSync(FILE, 'utf8'), 'the committed export equals a fresh build from the pinned staging export');
  } else console.log('  (skipped: rebuild comparison — pass the staging export path to include it)');

  // ---- scenario helpers
  let seq = 0;
  const mk = ({ slug = 'nora-ai-master', dept = 'AI Operations', method = 'department', type = 'ai.task.created', instruction = 'Prepare the weekly workforce summary', decision, note, ext, requested, noDept } = {}) => {
    const id = 'evt-s2-' + String(++seq).padStart(4, '0');
    const body = { contract_version: 1, event_id: id, event_type: type, occurred_at: new Date().toISOString(),
      task: { id: ext || 'task-s2-' + seq, external_id: ext || 'task-s2-' + seq, title: 't', instruction, run: 1 },
      agent: slug === null ? null : (noDept ? { slug, name: 'Nora' } : { slug, name: 'Nora', department: dept }),
      routing: { method, reason: 'r', department: dept || null, ...(requested ? { requested_agent: requested, requested_department: requested.department } : {}) } };
    if (type === 'ai.task.created') body.report = { url: PROD + '/api/n8n/agent-task' }; else { body.decision = decision; body.note = note || ''; delete body.task.instruction; }
    return body;
  };
  const deliver = (body, { key = KEY, token = TOKEN, ts = String(Math.floor(Date.now() / 1000)), tamper } = {}) => {
    const f = { event_id: body.event_id, event_type: body.event_type, external_id: body.task.external_id, agent_slug: body.agent ? body.agent.slug : '', routing_method: body.routing ? body.routing.method : '',
      decision: body.decision || '', report_url: body.event_type === 'ai.task.created' ? body.report.url : PROD + '/api/n8n/agent-task', text: body.event_type === 'ai.task.created' ? body.task.instruction : (body.note || '') };
    const sent = tamper ? tamper(JSON.parse(JSON.stringify(body))) : body;
    return { headers: { 'x-awan-event-id': body.event_id, 'x-awan-event-type': body.event_type, 'x-awan-timestamp': ts, 'x-awan-task-signature': signTask(key, ts, f), 'x-awan-delivery-token': token }, body: sent };
  };
  const scripted = (answers) => { const n = {}; return async (url, { body }) => { const b = JSON.parse(body); const k = b.action === 'get' ? 'get' : b.status; const a = answers[k] || [200]; const x = a[Math.min((n[k] = (n[k] ?? -1) + 1), a.length - 1)];
    if (x === 'timeout') throw new Error('ETIMEDOUT'); const [code, reason, extra] = Array.isArray(x) ? x : [x]; return { statusCode: code, body: reason ? { ok: false, reason, ...extra } : { ok: code < 300, ...extra } }; }; };
  const run = async (req, { http = {}, ai = { output: 'NORA_TEST_OK' }, tables = { rows: [], seq: 0 }, creds = {} } = {}) => execute(P + 'Task Webhook', [{ json: { headers: req.headers, params: {}, query: {}, body: req.body } }],
    { creds: { 'Nora Delivery Token': { name: 'X-Awan-Delivery-Token', value: TOKEN }, 'Nora Callback Secret': { name: 'X-Awan-Signature', value: CBSEC }, 'Nora Task HMAC': { secret: KEY }, ...creds },
      ai, http: scripted(http), tables, executionId: 'sim-' + (++seq) });
  const reports = (log, status) => log.sent.filter((x) => x.body.status === status);
  const cbValid = (x, eventId) => x.headers['X-Awan-Callback-Signature'] === 'v1=' + crypto.createHmac('sha256', KEY).update(cbFields(x.headers['X-Awan-Timestamp'], eventId, x.body)).digest('hex');

  g('E1 / E2: both identities, task received → validated → executed → authenticated callbacks → output → completed');
  for (const [slug, dept, method] of [['nora-ai-csr', 'Customer Support', 'selected'], ['nora-ai-master', 'AI Operations', 'department']]) {
    const body = mk({ slug, dept, method });
    const r = await run(deliver(body));
    const run_ = reports(r, 'running')[0], done = reports(r, 'completed')[0];
    t(r.response.code === 200 && r.response.body.accepted === true && r.aiRuns === 1 && !r.error, `${slug}: 200 accepted, Nora runs once`);
    t(run_ && done && done.body.output === 'NORA_TEST_OK' && done.body.execution_id && done.body.workflow_id, `${slug}: running, then completed with the real output and execution_id`);
    t([run_, done].every((x) => x.body.agent === slug && x.headers['X-Awan-Signature'] === CBSEC && cbValid(x, body.event_id) && x.url === PROD + '/api/n8n/agent-task'), `${slug}: callbacks carry the slug that was sent, Nora's callback secret and a valid callback HMAC`);
  }

  g('E5: Nora-first routing methods');
  for (const method of ['selected', 'department', 'keyword', 'manual']) { const r = await run(deliver(mk({ method }))); t(r.response.code === 200 && r.aiRuns === 1, `${method}: accepted and run`); }
  for (const method of ['orchestrator', 'pending', '', 'delegated']) { const r = await run(deliver(mk({ method }))); t(r.response.code === 400 && r.response.body.reason === 'unsupported routing method' && r.aiRuns === 0 && r.sent.length === 0, `"${method}": 400, nothing run or reported`); }
  const req = await run(deliver(mk({ method: 'selected', requested: { slug: 'sales-agent', name: 'Sales Agent', department: 'Sales' } })));
  t(/Requested employee: Sales Agent \(sales-agent\)\. Requested department: Sales\. Routing: selected/.test(req.prompts[0] || ''), 'the requested employee / department reach Nora as a planning hint in the prompt');

  g('E3 / E4: identity is validated (slug and department belong together; nobody else)');
  for (const [slug, dept, why] of [['nora-ai-master', 'Customer Support', 'canonical slug + legacy department'], ['nora-ai-csr', 'AI Operations', 'legacy slug + new department'], ['hira-csr-agent', 'Customer Support', 'Human Hira'],
    ['sales-agent', 'Sales', 'another employee'], ['NORA-AI-MASTER', 'AI Operations', 'case variant'], [null, null, 'no employee']]) {
    const r = await run(deliver(mk({ slug, dept })));
    t(r.response.code === 400 && /unsupported agent/.test(r.response.body.reason) && r.aiRuns === 0 && r.sent.length === 0, `${why}: 400, not registered, not run`);
  }

  g('E6 / E7: delivery authentication and the task signature');
  let r = await run(deliver(mk(), { token: 'wrong-token-' + 'x'.repeat(30) }));
  t(r.response.code === 403 && r.ran.length === 1 && r.aiRuns === 0, 'wrong delivery token: 403 at the webhook, no node behind it runs');
  r = await run({ ...deliver(mk()), headers: { ...deliver(mk()).headers, 'x-awan-delivery-token': undefined } });
  t(r.response.code === 403 && r.aiRuns === 0, 'missing delivery token: 403');
  r = await run(deliver(mk(), { key: 'w'.repeat(40) }));
  t(r.response.code === 400 && r.response.body.reason === 'invalid signature' && r.aiRuns === 0, 'signature with another key: 400 invalid signature');
  r = await run(deliver(mk(), { ts: String(Math.floor(Date.now() / 1000) - 301) }));
  t(r.response.code === 400 && r.response.body.reason === 'missing or expired timestamp', 'timestamp older than 300 s: 400');
  r = await run(deliver(mk(), { tamper: (b) => { b.task.instruction = 'Something else'; return b; } }));
  t(r.response.code === 400 && r.response.body.reason === 'invalid signature' && r.aiRuns === 0, 'instruction changed after signing: 400');
  r = await run(deliver(mk({ slug: 'nora-ai-csr', dept: 'Customer Support' }), { tamper: (b) => { b.agent = { slug: 'nora-ai-master', department: 'AI Operations' }; return b; } }));
  t(r.response.code === 400 && r.response.body.reason === 'invalid signature', 'identity swapped after signing: 400 (the slug is signed)');
  r = await run(deliver(mk()), { creds: { 'Nora Task HMAC': { secret: '' } } });
  t(r.response.code === 503 && r.aiRuns === 0, 'no HMAC key in n8n: 503, fails closed');
  r = await run(deliver(mk(), { tamper: (b) => { b.report.url = 'https://evil.example/api/n8n/agent-task'; return b; } }));
  t(r.response.code === 400 && r.sent.length === 0, 'report url on another host: 400, the callback secret is never sent there');

  g('E8: idempotency (same event id twice)');
  const tables = { rows: [], seq: 0 }, dupBody = mk();
  const first = await run(deliver(dupBody), { tables }), second = await run(deliver(dupBody), { tables });
  t(first.aiRuns === 1 && second.response.code === 200 && second.response.body.duplicate === true && second.aiRuns === 0 && second.sent.length === 0, 'second delivery: 200 duplicate, Nora does not run again, nothing reported');
  t(tables.rows.some((x) => x.agent_slug === 'nora-ai-master' && x.agent_department === 'AI Operations'), 'the registry keeps the identity of the task (slug and department)');

  g('E12: never completed without output');
  r = await run(deliver(mk()), { ai: { output: '   ' } });
  t(reports(r, 'completed').length === 0 && reports(r, 'failed')[0]?.body.error === 'Nora AI returned an empty result', 'empty AI output: "failed" with a reason, never "completed"');
  r = await run(deliver(mk()), { ai: { error: 'Request timed out' } });
  t(reports(r, 'completed').length === 0 && reports(r, 'failed')[0]?.body.error === 'Nora AI error: timeout' && cbValid(reports(r, 'failed')[0], reports(r, 'failed')[0].headers['X-Awan-Event-Id']), 'AI error: signed "failed" with a safe category only');
  r = await run(deliver(mk()), { http: { completed: [[422, 'output_required']] } });
  t(reports(r, 'failed').length === 1 && /rejected the result/.test(reports(r, 'failed')[0].body.error), 'Inbox refuses the completed report (422): a "failed" report follows');

  g('E13 / E16: callback retry, cancellation');
  r = await run(deliver(mk()), { http: { completed: [503] } });
  t(reports(r, 'completed').length === 3 && r.waits.join() === '5,15' && /after 3 attempts.*NOT marked failed/.test(r.alerts[0] || '') && reports(r, 'failed').length === 0, 'completed callback 5xx ×3: retried 5 s / 15 s, then an alert; never marked failed');
  r = await run(deliver(mk()), { http: { running: ['timeout', 200] } });
  t(reports(r, 'running').length === 2 && r.aiRuns === 1, 'no answer to "running": retried, Nora starts only after it was accepted');
  r = await run(deliver(mk()), { http: { running: [[409, 'cancelled']] } });
  t(r.aiRuns === 0 && r.alerts.length === 0 && reports(r, 'completed').length === 0, 'task cancelled in the Inbox (409 cancelled): Nora does not run, nothing else is reported');
  r = await run(deliver(mk()), { http: { running: [401] } });
  t(r.aiRuns === 0 && /Nora Callback Secret/.test(r.alerts[0] || ''), '401 on a callback: not retried, alert names the "Nora Callback Secret" credential');

  g('E15: approval decision (both identities, no department on decisions)');
  for (const [slug, dept] of [['nora-ai-master', 'AI Operations'], ['nora-ai-csr', 'Customer Support']]) {
    const tb = { rows: [], seq: 0 }, ext = 'task-appr-' + slug;
    const c = await run(deliver(mk({ slug, dept, ext, instruction: 'Draft the policy update, needs approval' })), { tables: tb, ai: { output: 'DRAFT_V1' } });
    t(reports(c, 'needs_approval')[0]?.body.output === 'DRAFT_V1' && reports(c, 'completed').length === 0, `${slug}: asked for approval → needs_approval with the draft`);
    const d = await run(deliver(mk({ slug, noDept: true, type: 'ai.task.decision', decision: 'approved', ext })), { tables: tb });
    const done = reports(d, 'completed')[0];
    t(d.response.code === 200 && done && done.body.output === 'DRAFT_V1' && done.body.agent === slug && d.aiRuns === 0, `${slug}: approved → completed with the approved draft, same slug, Nora not run again` + (done ? '' : ' [' + JSON.stringify({ resp: d.response, err: d.error, ran: d.ran.slice(-8) }) + ']'));
  }

  g('Recovery: a lost run is reported failed under the identity it had');
  const tb = { rows: [{ id: 1, event_id: 'evt-old-run-0001', execution_id: 'x', external_id: 'task-lost', state: 'accepted', registered_at: String(Date.now() - 3600e3), instruction: '', draft: '', agent_slug: 'nora-ai-master', agent_department: 'AI Operations' }], seq: 1 };
  const rec = await execute(P + 'Recovery Schedule', [{ json: {} }], { creds: { 'Nora Delivery Token': { name: 'X-Awan-Delivery-Token', value: TOKEN }, 'Nora Callback Secret': { name: 'X-Awan-Signature', value: CBSEC }, 'Nora Task HMAC': { secret: KEY } },
    ai: {}, http: scripted({ get: [[200, null, { task: { status: 'running' } }]] }), tables: tb, executionId: 'sim-rec' });
  const chk = rec.sent.find((x) => x.body.action === 'get'), stuck = rec.sent.find((x) => x.body.status === 'failed');
  const v2 = stuck && stuck.headers['X-Awan-Callback-Signature'] === 'v2=' + crypto.createHmac('sha256', KEY).update(['v2-callback', stuck.headers['X-Awan-Timestamp'], '', stuck.body.agent, stuck.body.external_id, 'failed', '', '', stuck.body.error, 'evt-old-run-0001'].join('\n')).digest('hex');
  t(v2 && stuck.headers['X-Awan-Callback-Version'] === '2' && stuck.headers['X-Awan-Run-Event-Id'] === 'evt-old-run-0001', 'recovery uses callback contract v2 (run id signed and sent)');
  t(chk && chk.body.agent === 'nora-ai-master' && stuck && stuck.body.agent === 'nora-ai-master' && stuck.headers['X-Awan-Signature'] === CBSEC && !rec.error, 'status check and the "failed" report use the stored slug and Nora\'s callback secret');

  console.log(`\n${fail ? 'FAIL' : 'PASS'}: ${pass} checks passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
}

(process.argv[2] === '--e2e' ? e2e() : selfTest()).catch((e) => { console.error(e.stack); process.exit(2); });
