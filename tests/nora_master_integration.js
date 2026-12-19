/**
 * SIMULATION of the integrated Master + Nora workflow — this is NOT an n8n execution.
 * The workflow's own code nodes, expressions, conditions and connections run against in-memory data tables and scripted
 * AI / HTTP answers. How n8n itself behaves (node options, execution order, data tables, Wait) is assumed and still has to be
 * confirmed inside n8n. A scripted AI cannot prove language understanding or answer quality. Nothing is contacted.
 *
 *   node tests/nora_master_integration.js ["path/to/Master export.json"]
 */
'use strict';
const fs = require('fs');
const crypto = require('crypto');
const { build, findSource, serialize, OUTPUT, TASK_PREFIX } = require('../scripts/build_nora_master');

const { file: sourceFile, wf: source } = findSource(process.argv[2]);
const sha = () => crypto.createHash('sha256').update(fs.readFileSync(sourceFile)).digest('hex');
const before = sha();
const wf = build(source);
const node = new Map(wf.nodes.map((n) => [n.name, n]));
let pass = 0, fail = 0;
const t = (ok, what) => { if (ok) { pass++; console.log('  ok   ' + what); } else { fail++; console.log('  FAIL ' + what); } };
const g = (name) => console.log('\n' + name);
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// ====================================================================== static checks
g('Preservation');
t(source.nodes.length === 189, 'source export has 189 nodes');
t(wf.nodes.length === 233, 'integrated workflow has 233 nodes (189 + 6 customer branch + 38 task branch)');
t(source.nodes.every((n) => same(n, node.get(n.name))), 'all 189 original nodes are identical (parameters, ids, credentials, positions)');
t(same(wf.settings, source.settings), 'workflow settings are unchanged');
const changed = [];
for (const [from, types] of Object.entries(source.connections)) {
  for (const [type, outputs] of Object.entries(types)) {
    outputs.forEach((targets, i) => { if (!same(targets || [], (wf.connections[from]?.[type] || [])[i] || [])) changed.push(`${from}#${i}`); });
    if ((wf.connections[from]?.[type] || []).length !== outputs.length) changed.push(from + ' (outputs)');
  }
}
t(same(changed.sort(), ['Route to Agent#0', 'Save Conversation State#0']), 'only two original connections changed: ' + changed.join(', '));
t(source.connections['Save Conversation State'].main[0].every((c) => wf.connections['Save Conversation State'].main[0].some((d) => same(c, d))), 'Save Conversation State keeps all its old targets');
t(node.get('Inbox Webhook').parameters.path === 'awan-inbox-csr-events', 'Inbox webhook path unchanged');
t(node.get('WhatsApp Trigger').disabled === true, 'WhatsApp Trigger stays disabled');
t(wf.active === false, 'integrated file is inactive');

g('Structure');
const names = wf.nodes.map((n) => n.name), ids = wf.nodes.map((n) => n.id);
t(new Set(names).size === names.length && new Set(ids).size === ids.length, 'node names and ids are unique');
const dangling = [];
for (const [from, types] of Object.entries(wf.connections)) {
  if (!node.has(from)) dangling.push(from);
  for (const outputs of Object.values(types)) for (const list of outputs) for (const c of list || []) if (!node.has(c.node)) dangling.push(from + ' -> ' + c.node);
}
t(dangling.length === 0, 'every connection points to an existing node');
const badRefs = wf.nodes.flatMap((n) => [...JSON.stringify(n.parameters).matchAll(/\$\('([^']+)'\)/g)].map((m) => m[1]).filter((r) => !node.has(r)).map((r) => n.name + ' -> ' + r));
t(badRefs.length === 0, "every $('…') expression names an existing node " + badRefs.join(', '));
const syntax = wf.nodes.filter((n) => n.type === 'n8n-nodes-base.code').filter((n) => { try { new Function(n.parameters.jsCode); return false; } catch (e) { return true; } });
t(syntax.length === 0, 'every code node parses');
const credKey = (c) => Object.entries(c).map(([k, v]) => k + ':' + v.id).join();
const oldCreds = new Set(source.nodes.filter((n) => n.credentials).map((n) => credKey(n.credentials)));
t(wf.nodes.filter((n) => n.credentials).every((n) => oldCreds.has(credKey(n.credentials))), 'added nodes only reference credentials that already exist in the export');
const paths = wf.nodes.filter((n) => n.type === 'n8n-nodes-base.webhook' && n.parameters.path).map((n) => n.parameters.path);
t(new Set(paths).size === paths.length && paths.includes('awan-ai-tasks-nora'), 'webhook paths are unique');
const added = wf.nodes.filter((n) => !source.nodes.some((s) => s.name === n.name));
t(added.every((n) => n.name.startsWith('Nora · ')), 'every added node is prefixed "Nora · "');
t(!/\bsk-[A-Za-z0-9_-]{20}|EAA[A-Za-z0-9]{30}|N8N_WEBHOOK_SECRET=/.test(JSON.stringify(added)), 'added nodes contain no key or secret values');

g('Task branch isolation');
const isTask = (n) => n.startsWith(TASK_PREFIX);
const crossing = [];
for (const [from, types] of Object.entries(wf.connections)) for (const outputs of Object.values(types)) for (const list of outputs) for (const c of list || []) if (isTask(from) !== isTask(c.node)) crossing.push(from + ' -> ' + c.node);
t(crossing.length === 0, 'no connection between the task branch and any customer node');
const taskNodes = added.filter((n) => isTask(n.name));
t(taskNodes.length === 38, '38 task nodes (36 from the orchestrator + 2 dedup table nodes)');
t(taskNodes.every((n) => [...JSON.stringify(n.parameters).matchAll(/\$\('([^']+)'\)/g)].every((m) => isTask(m[1]))), 'task nodes only read task nodes');
t(taskNodes.every((n) => !JSON.stringify(n.parameters).includes('getWorkflowStaticData')), 'task branch never touches workflow static data (auto-reply switch)');
t(node.get(TASK_PREFIX + 'Task Webhook').disabled === true, 'task webhook is shipped disabled (no dispatch is activated)');
t(node.get('Nora · Escalate in Inbox').disabled === true, 'real Inbox handover call is shipped disabled');
const limit = (name) => Number(/MAX = (\d+)/.exec(node.get(TASK_PREFIX + name).parameters.jsCode)[1]);
const waits = [5, 15, 30, 60], sum = (n) => n * 20 + waits.slice(0, n - 1).reduce((a, b) => a + b, 0);
const worst = sum(limit('Classify Running')) + 60 + sum(limit('Classify Completed')) + sum(limit('Classify Failed'));
t(worst < source.settings.executionTimeout, `worst-case task run (${worst}s) stays inside the ${source.settings.executionTimeout}s Master timeout`);

g('Build');
t(serialize(build(source)) === serialize(wf), 'the build is deterministic');
t(fs.existsSync(OUTPUT) && fs.readFileSync(OUTPUT, 'utf8') === serialize(wf), 'the file on disk equals a fresh build');
t(sha() === before, 'the source export was not modified');

// ====================================================================== simulator
const iso = () => new Date().toISOString();
const dt = (d) => ({
  isValid: !Number.isNaN(d.getTime()), setZone: () => dt(d), set: () => dt(d), toISO: () => d.toISOString(),
  toFormat: (f) => f === 'yyyy-MM-dd' ? d.toISOString().slice(0, 10) : f === 'yyMMdd' ? d.toISOString().slice(2, 10).replace(/-/g, '') : d.toISOString(),
  plus: (o) => dt(new Date(d.getTime() + (o.days || 0) * 864e5 + (o.hours || 0) * 36e5 + (o.minutes || 0) * 6e4)),
  diff: (other) => ({ hours: (d - other.date) / 36e5 }), date: d,
});
const DateTime = { now: () => dt(new Date()), fromISO: (s) => dt(new Date(s)) };

function newWorld() { return { tables: {}, staticData: {}, rowId: 0, exec: 0 }; }
function insert(world, table, row) { const r = { id: ++world.rowId, createdAt: iso(), updatedAt: iso(), ...row }; (world.tables[table] ||= []).push(r); return r; }

/**
 * Runs one execution from `start`. opt.llm(nodeName, prompt) -> text | {output} | Error; opt.http(nodeName, request) -> {statusCode, body} | Error;
 * opt.enable = node names to treat as enabled.
 */
function run(world, start, input, opt = {}) {
  const log = { ran: [], llm: [], http: [], meta: [], error: null, waits: [] };
  const out = {}, runIndex = {};
  const execId = 'sim-' + (++world.exec);
  const $ = (name) => {
    const items = () => { if (!out[name]) throw new Error('no data yet for node ' + name); return out[name]; };
    return { first: () => items()[0], all: () => items(), get item() { return items()[0]; }, get isExecuted() { return !!out[name]; } };
  };
  const scopeFor = (items) => ({
    $json: items[0]?.json, $, $execution: { id: execId }, $workflow: { id: wf.id }, $runIndex: 0, DateTime, $now: DateTime.now(),
    $getWorkflowStaticData: () => world.staticData, $input: { all: () => items, first: () => items[0], item: items[0] },
  });
  const js = (code, scope) => new Function(...Object.keys(scope), code)(...Object.values(scope));
  const expr = (value, scope) => {
    if (typeof value !== 'string' || !value.startsWith('=')) return value;
    const s = value.slice(1), whole = /^\s*\{\{([\s\S]*)\}\}\s*$/.exec(s);
    const one = (e) => js('return (' + e + ');', scope);
    if (whole && !whole[1].includes('}}')) return one(whole[1]);
    return s.replace(/\{\{([\s\S]*?)\}\}/g, (_, e) => String(one(e)));
  };
  const holds = (conditions, scope) => {
    const test = (c) => {
      const left = expr(c.leftValue, scope), op = c.operator.operation;
      if (op === 'true') return left === true || left === 'true';
      if (op === 'equals') return String(left) === String(expr(c.rightValue, scope));
      if (op === 'empty') return left === undefined || left === null || left === '';
      if (op === 'notEmpty') return !(left === undefined || left === null || left === '');
      throw new Error('operator not simulated: ' + op);
    };
    return conditions.combinator === 'or' ? conditions.conditions.some(test) : conditions.conditions.every(test);
  };

  let steps = 0;
  const exec = (name, items) => {
    if (++steps > 500) throw new Error('loop does not end');
    const n = node.get(name), p = n.parameters;
    runIndex[name] = (runIndex[name] ?? -1) + 1;
    const scope = { ...scopeFor(items), $runIndex: runIndex[name] };
    let outputs = [items];
    const disabled = n.disabled && !(opt.enable || []).includes(name) && name !== start;
    if (!disabled) {
      log.ran.push(name);
      switch (n.type) {
        case 'n8n-nodes-base.webhook': case 'n8n-nodes-base.noOp': case 'n8n-nodes-base.scheduleTrigger': break;
        case 'n8n-nodes-base.code': {
          let r = js(p.jsCode, scope);
          r = Array.isArray(r) ? r : (r ? [r] : []);
          outputs = [r];
          break;
        }
        case 'n8n-nodes-base.if': outputs = holds(p.conditions, scope) ? [items, []] : [[], items]; break;
        case 'n8n-nodes-base.switch': {
          let i; let count;
          if (p.mode === 'expression') { count = p.numberOutputs; i = expr(p.output, scope); }
          else { count = p.rules.values.length + 1; i = p.rules.values.findIndex((r) => holds(r.conditions, scope)); if (i < 0) i = count - 1; }
          outputs = Array.from({ length: count }, (_, k) => k === i ? items : []);
          break;
        }
        case 'n8n-nodes-base.set': {
          const json = { ...items[0].json };
          for (const a of p.assignments.assignments) json[a.name] = expr(a.value, scope);
          outputs = [[{ json }]];
          break;
        }
        case 'n8n-nodes-base.wait': log.waits.push(name); break;
        case 'n8n-nodes-base.respondToWebhook': log.http.push({ node: name, respond: p.options.responseCode }); break;
        case 'n8n-nodes-base.stopAndError': throw new Error(expr(p.errorMessage, scope));
        case 'n8n-nodes-base.dataTable': {
          const table = p.dataTableId.cachedResultName;
          if (p.operation === 'get') {
            const match = (row) => (p.filters?.conditions || []).every((c) => {
              const want = expr(c.keyValue, scope), have = row[c.keyName];
              if (c.condition === 'ilike' || c.condition === 'like') return new RegExp('^' + String(want).replace(/%/g, '.*') + '$', 'i').test(String(have));
              return want !== undefined && String(have) === String(want);
            });
            const rows = (world.tables[table] || []).filter(match).map((r) => ({ json: { ...r } }));
            outputs = [rows.length ? rows : (n.alwaysOutputData ? [{ json: {} }] : [])];
          } else {
            const row = {};
            for (const [k, v] of Object.entries(p.columns.value)) row[k] = expr(v, scope);
            outputs = [[{ json: insert(world, table, row) }]];
          }
          break;
        }
        case 'n8n-nodes-base.httpRequest': {
          const req = { node: name, url: expr(p.url, scope), body: p.jsonBody ? JSON.parse(expr(p.jsonBody, scope)) : null };
          log.http.push(req);
          const res = (opt.http || (() => null))(name, req) || { statusCode: 200, body: { ok: true } };
          if (res instanceof Error) { if (n.onError !== 'continueRegularOutput') throw res; outputs = [[{ json: { error: { message: res.message } } }]]; } else outputs = [[{ json: res }]];
          break;
        }
        case '@n8n/n8n-nodes-langchain.chainLlm': case '@n8n/n8n-nodes-langchain.agent': {
          const prompt = String(expr(p.text, scope));
          log.llm.push({ node: name, prompt });
          const answer = (opt.llm || (() => null))(name, prompt);
          const agent = n.type.endsWith('.agent');
          if (answer instanceof Error || answer === null || answer === undefined) {
            const error = { json: { error: { message: answer ? answer.message : 'no scripted answer' } } };
            if (n.onError === 'continueErrorOutput') outputs = [[], [error]];
            else if (n.onError === 'continueRegularOutput') outputs = [[error]];
            else throw answer || new Error(name + ': no scripted answer');
          } else outputs = [[{ json: agent ? { output: answer } : { text: answer } }]];
          break;
        }
        case 'n8n-nodes-base.whatsApp': log.meta.push(name); outputs = [[{ json: { messages: [{ id: 'wamid.sim' }] } }]]; break;
        case 'n8n-nodes-base.gmail': break;
        default: throw new Error('node type not simulated: ' + n.type);
      }
    }
    if (outputs[0]?.length || outputs.some((o) => o.length)) out[name] = outputs.find((o) => o.length);
    const lists = wf.connections[name]?.main || [];
    outputs.forEach((produced, i) => {
      if (!produced.length) return;
      const targets = [...(lists[i] || [])].sort((a, b) => node.get(a.node).position[1] - node.get(b.node).position[1] || node.get(a.node).position[0] - node.get(b.node).position[0]);
      for (const c of targets) exec(c.node, produced);
    });
  };
  try { exec(start, [{ json: input }]); } catch (e) { log.error = e.message; }
  log.sent = log.http.filter((h) => String(h.url || '').endsWith('/api/n8n/reply'));
  log.called = (name) => log.http.filter((h) => h.node === name);
  log.did = (name) => log.ran.includes(name);
  return log;
}

// ====================================================================== customer scenarios (fake data only)
const PHONE = '923000000001';
let seq = 0;
const event = (text, over = {}) => ({ body: { contract_version: 1, event_id: 'evt-' + (++seq), event_type: 'message.received', conversation_id: 900, contact_id: 901, channel_id: 902,
  phone: PHONE, contact_name: 'Test Person', message: { id: 1, wamid: 'wamid.in.' + seq, type: 'text', text }, ...over } });
const returning = () => { const w = newWorld(); insert(w, 'whatsapp_welcomed_contacts', { wa_id: PHONE }); return w; };
const answer = (over = {}) => JSON.stringify({ reply: 'TEST REPLY', escalate_to_human: false, urgent: false, ticket: { create: false }, lead: { create: false }, ...over });
const llm = ({ route = 'csr', language = 'english', nora = answer(), sales, tech } = {}) => (name) => {
  if (name === 'Intent Router (AI)') return route instanceof Error ? route : JSON.stringify({ language, intent: 'test_intent', route, priority: 'medium', confidence: 0.9 });
  if (name === 'Nora · CSR Agent') return nora;
  if (name === 'Sales & Lead Agent') return sales ?? answer();
  if (name === 'Technical Support Agent') return tech ?? answer();
  if (name === 'AI Assistant') return 'General answer';
  return null;
};
const http = ({ knowledge = { statusCode: 200, body: { ok: true, found: true, entries: [{ title: 'Fee vouchers', answer: 'APPROVED-FACT-123' }] } }, reply = { statusCode: 200, body: { ok: true, message_id: 5 } } } = {}) => (name, req) => {
  if (name === 'Nora · Knowledge Search') return knowledge;
  if (req.url.endsWith('/api/n8n/reply')) return reply;
  return null;
};
const send = (world, ev, l = {}, h = {}, extra = {}) => run(world, 'Inbox Webhook', ev, { llm: llm(l), http: http(h), ...extra });
const log_status = (w) => (w.tables.csr_activity_log || []).map((r) => r.status);
const agents = (r) => r.llm.map((c) => c.node).filter((n) => n !== 'Intent Router (AI)');

g('CSR routing to Nora');
let w = returning(), r = send(w, event('How do I print fee vouchers?'));
t(!r.error && same(agents(r), ['Nora · CSR Agent']) && !r.did('CSR Support Agent'), 'normal CSR query is answered by Nora only (old CSR node does not run) ' + (r.error || ''));
t(r.called('Nora · Knowledge Search')[0]?.body.action === 'csr_knowledge' && r.called('Nora · Knowledge Search')[0].body.params.query === 'How do I print fee vouchers?', 'approved knowledge is searched with the customer text');
t(r.llm.at(-1).prompt.includes('APPROVED-FACT-123'), 'the approved answer is given to Nora');
t(r.sent.length === 1 && same(Object.keys(r.sent[0].body), ['reply_id', 'conversation_id', 'contact_id', 'channel_id', 'phone', 'text']) && r.sent[0].body.text === 'TEST REPLY', 'exactly one reply through the Inbox API with the 6-field contract');
t(log_status(w).includes('ok') && (w.tables.csr_outbox || []).length === 1, 'activity log and outbox are written as before');
t(r.called('Nora · Escalate in Inbox').length === 0 && !r.did('Hira: Claim Handover'), 'no escalation for a normal query');

g('Languages (pass-through only; understanding needs a live model test)');
for (const [language, text] of [['urdu', 'فیس واؤچر کیسے پرنٹ کریں؟'], ['roman_urdu', 'fee voucher kaise print karein?'], ['english', 'How do I print a fee voucher?']]) {
  r = send(returning(), event(text), { language });
  t(r.llm.at(-1).prompt.includes('Customer language: ' + language) && r.llm.at(-1).prompt.includes(text) && r.sent.length === 1, language + ': message and language reach Nora unchanged');
  r = send(returning(), event(text), { language, nora: new Error('model down') });
  const script = /[؀-ۿ]/.test(r.sent[0]?.body.text || '');
  t(r.sent.length === 1 && script === (language === 'urdu') && (language !== 'roman_urdu' || r.sent[0].body.text.startsWith('Shukriya')), language + ': model failure gives a holding reply in the same language');
}

g('Other routes are unchanged');
for (const [route, agent] of [['sales', 'Sales & Lead Agent'], ['tech', 'Technical Support Agent'], ['general', 'AI Assistant'], ['clarify', null]]) {
  r = send(returning(), event('route test ' + route), { route });
  t(!r.error && same(agents(r), agent ? [agent] : []) && !r.did('Nora · Knowledge Search') && r.sent.length === 1, `${route} -> ${agent || 'clarification reply'}, Nora not involved ${r.error || ''}`);
}

g('Human escalation (Hira)');
w = returning();
r = send(w, event('I want to talk to a human'), { nora: answer({ escalate_to_human: true }) });
const ho = w.tables.csr_handovers || [];
t(!r.error && r.sent.length === 1 && ho.some((h) => h.status === 'mock_simulated' && h.real_assignment === 'false'), 'CSR escalation reaches the existing Hira flow (still MOCK: no real assignment) ' + (r.error || ''));
t(r.did('Nora · Needs Inbox Handover?') && r.called('Nora · Escalate in Inbox').length === 0, 'with the handover node disabled, nothing is paused in the Inbox');
r = send(returning(), event('refund now'), { nora: answer({ escalate_to_human: true }) }, {}, { enable: ['Nora · Escalate in Inbox'] });
const esc = r.called('Nora · Escalate in Inbox')[0];
t(esc?.body.action === 'escalate' && esc.body.params.conversation_id === 900 && r.http.indexOf(r.sent[0]) < r.http.indexOf(esc), 'when enabled: escalate is called once, after the reply was delivered');
r = send(returning(), event('price?'), { route: 'sales', sales: answer({ escalate_to_human: true }) }, {}, { enable: ['Nora · Escalate in Inbox'] });
t(r.called('Nora · Escalate in Inbox').length === 0, 'a sales escalation does not trigger the CSR handover');

g('AI pause and human takeover');
const paused = (by, ageHours = 0) => { const x = returning(); insert(x, 'csr_conversations', { conversation_id: '900', phone: PHONE, ai_paused: 'true', paused_by: by, updated_at: new Date(Date.now() - ageHours * 36e5).toISOString() }); return x; };
w = paused('ai_handover'); r = send(w, event('hello again'));
t(r.llm.length === 0 && r.sent.length === 0 && log_status(w).includes('skipped_human_takeover'), 'recent AI handover: no model call, no reply');
w = returning(); w.staticData.autoReplyOn = false; r = send(w, event('hello'));
t(r.llm.length === 0 && r.sent.length === 0 && log_status(w).includes('skipped_auto_off'), 'auto replies off: no model call, no reply');
w = returning(); r = send(w, event('fee issue'), { nora: answer({ escalate_to_human: true }) }, { reply: { statusCode: 409, body: { ok: false, reason: 'paused' } } });
t(!r.error && r.sent.length === 1 && log_status(w).includes('refused_paused') && !(w.tables.csr_handovers || []).length && !(w.tables.csr_outbox || []).length, 'PHP says paused (409): logged, no retry, no outbox marker, no Hira handover');
for (const [by, age] of [['Some Agent', 0], ['ai_handover', 24]]) {
  w = paused(by, age); r = send(w, event('hello'));
  t(r.sent.length === 0 && log_status(w).includes('skip_paused_before_send'), `KNOWN PRE-EXISTING BUG kept: paused_by="${by}" age ${age}h -> answer generated but Final Send Gate never sends it`);
}

g('Duplicates');
w = returning(); const ev = event('same event');
r = send(w, ev); let r2 = send(w, ev);
t(r.sent.length === 1 && r2.sent.length === 0 && r2.llm.length === 0, 'the same event delivered twice is answered once');
w = returning(); const ev2 = event('raced event'); insert(w, 'csr_processed_events', { event_id: ev2.body.event_id + ':reply' });
r = send(w, ev2);
t(r.sent.length === 0 && log_status(w).includes('skip_already_sent'), 'an existing reply marker blocks a second send');

g('Empty and invalid input');
for (const [label, input] of [['empty text', event('')], ['missing conversation', event('hi', { conversation_id: '' })], ['not JSON', { body: 'garbage' }]]) {
  w = returning(); r = send(w, input);
  t(!r.error && r.llm.length === 0 && r.sent.length === 0 && log_status(w).includes('malformed_payload'), label + ': logged, no model call, no reply ' + (r.error || ''));
}

g('First contact');
r = send(newWorld(), event('hello'));
t(r.llm.length === 0 && r.sent.length === 1 && /Welcome to EduPortal/.test(r.sent[0].body.text), 'first message of a new contact still gets the fixed welcome (not Nora)');

g('API and model failures');
for (const [label, knowledge] of [['HTTP 503', { statusCode: 503, body: { ok: false } }], ['HTTP 401', { statusCode: 401, body: {} }], ['network error', new Error('ETIMEDOUT')], ['garbage body', { statusCode: 200, body: 'oops' }]]) {
  r = send(returning(), event('fee question'), {}, { knowledge });
  t(!r.error && r.sent.length === 1 && r.llm.at(-1).prompt.includes('(no approved knowledge matches this question)'), `knowledge ${label}: Nora is told there is no approved knowledge ${r.error || ''}`);
}
for (const [label, nora] of [['model error', new Error('credits exhausted')], ['invalid JSON', 'not json']]) {
  w = returning(); r = send(w, event('fee question'), { nora });
  t(!r.error && r.sent.length === 1 && log_status(w).includes('agent_failed') && (w.tables.csr_handovers || []).length > 0, `Nora ${label}: safe holding reply and escalation`);
}
r = send(returning(), event('x'), { route: new Error('router down') });
t(!r.error && r.sent.length === 1 && agents(r).length === 0, 'router failure: human holding reply');
r = send(returning(), event('x'), {}, { reply: { statusCode: 401, body: { error: 'Invalid signature' } } });
t(/HTTP 401/.test(r.error || ''), 'reply API 401: the execution fails visibly (error workflow)');
w = returning(); r = send(w, event('x'), {}, { reply: { statusCode: 502, body: { ok: false } } });
t(!r.error && r.sent.length === 1 && log_status(w).includes('failed_whatsapp_send'), 'reply API 502: logged once, never re-sent');

g('Final Send Gate');
w = returning(); r = send(w, event('test flag', { is_test: true }));
t(r.sent.length === 0 && log_status(w).includes('skip_test'), 'test events are never sent');
t(same(node.get('Final Send Gate'), source.nodes.find((n) => n.name === 'Final Send Gate')), 'Final Send Gate node is the original one');

// ====================================================================== task branch
g('Task branch (run as if its webhook were enabled)');
const task = (id) => ({ headers: { 'x-awan-event-id': id }, body: { contract_version: 1, event_id: id, event_type: 'ai.task.created', task: { external_id: 'task-' + id, title: 't', instruction: 'Summarise' },
  agent: { slug: 'nora-ai-csr', department: 'Customer Support' }, report: { url: 'https://inbox.maliksolution.com/api/n8n/agent-task' } } });
const P = TASK_PREFIX, start = P + 'Task Webhook';
const runTask = (world, id, answers = () => null, ai = 'TASK RESULT') => run(world, start, task(id), { llm: () => ai, http: answers });
const statuses = (x) => x.http.filter((h) => h.body?.status).map((h) => h.body.status);
w = newWorld(); w.staticData.autoReplyOn = false;
r = runTask(w, 'task-event-0001');
t(!r.error && same(statuses(r), ['running', 'completed']) && r.llm.length === 1 && r.llm[0].node === P + 'Nora AI', 'accepted task: running, one model call, completed ' + (r.error || ''));
r2 = runTask(w, 'task-event-0001');
t(!r2.error && r2.llm.length === 0 && statuses(r2).length === 0 && r2.http.some((h) => h.respond === 200), 'repeated delivery: answered 200, not processed again');
w = newWorld(); insert(w, 'nora_task_events', { event_id: 'task-event-0002', execution_id: 'other-execution' });
r = runTask(w, 'task-event-0002');
t(r.llm.length === 0, 'concurrent duplicate: only the execution that registered first continues');
t(same(w.staticData, {}), 'task runs write nothing to workflow static data');
for (const [label, answers, ai] of [['5xx on every callback', () => ({ statusCode: 500, body: {} }), 'x'], ['rejected result then failing "failed" report', (n) => n === P + 'Report Running' ? null : { statusCode: n === P + 'Report Completed' ? 422 : 500, body: {} }, 'x'], ['timeouts on completed', (n) => n === P + 'Report Completed' ? new Error('ETIMEDOUT') : null, 'x']]) {
  r = runTask(newWorld(), 'task-event-' + (++seq) + '-retry', answers, ai);
  const calls = r.http.filter((h) => h.body?.status).length;
  t(!!r.error && !/loop/.test(r.error) && calls <= 8, `${label}: bounded (${calls} callbacks), ends in a visible error`);
}
r = runTask(newWorld(), 'task-event-fail1', () => null, new Error('model down'));
t(!r.error && same(statuses(r), ['running', 'failed']) && r.sent.length === 0, 'model failure: task reported failed, nothing sent to any customer ' + (r.error || ''));

console.log(`\n${fail ? 'FAIL' : 'PASS'}: ${pass} checks passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
