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
const { build, findSource, serialize, OUTPUT, TASK_PREFIX, SOURCE_SHA256 } = require('../scripts/build_nora_master');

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
t(source.nodes.length === 189 && before === SOURCE_SHA256, 'source is the pinned 189-node export (SHA-256)');
const os = require('os'), path = require('path');
const tampered = path.join(os.tmpdir(), 'nora-tampered-' + process.pid + '.json');
fs.writeFileSync(tampered, fs.readFileSync(sourceFile, 'utf8') + ' ');
let refused = false; try { findSource(tampered); } catch (e) { refused = /pinned/.test(e.message); } finally { fs.unlinkSync(tampered); }
t(refused, 'an export that differs by one byte is refused by the build');
t(wf.nodes.length === 249, 'integrated workflow has 249 nodes (189 + 22 customer branch + 38 task branch)');
const edited = source.nodes.filter((n) => !same(n, node.get(n.name))).map((n) => n.name).sort();
const CHANGED = ['AI Assistant', 'Clarify or Human Handover', 'EduPortal PDF Check', 'Final Send Gate', 'Owner Assistant', 'Parse Agent Output', 'Sales & Lead Agent', 'Technical Support Agent', 'Wrap General Reply', 'send_whatsapp_message'];
t(same(edited, CHANGED), 'only the ten documented original nodes changed: ' + edited.join(', '));
const stripCode = ({ disabled, notes, ...n }) => ({ ...n, parameters: { ...n.parameters, jsCode: '', options: n.parameters.options && { ...n.parameters.options, systemMessage: '' }, messages: '' } });
t(edited.every((name) => same(stripCode(source.nodes.find((n) => n.name === name)), stripCode(node.get(name)))), 'in those only JavaScript or prompt text changed');
t(source.nodes.filter((n) => n.name.startsWith('Hira')).every((n) => same(n, node.get(n.name))), 'all Hira nodes are identical');
t(same(wf.settings, source.settings), 'workflow settings are unchanged');
const changed = [];
for (const [from, types] of Object.entries(source.connections)) {
  for (const [type, outputs] of Object.entries(types)) {
    outputs.forEach((targets, i) => { if (!same(targets || [], (wf.connections[from]?.[type] || [])[i] || [])) changed.push(`${from}#${i}`); });
    if ((wf.connections[from]?.[type] || []).length !== outputs.length) changed.push(from + ' (outputs)');
  }
}
t(same(changed.sort(), ['EduPortal PDF Check#0', 'Log Send Skipped#0', 'Re-check Pause State#0', 'Route to Agent#0', 'Save Conversation State#0', 'send_whatsapp_message#0', 'send_whatsapp_message (outputs)'].sort()), 'only the six documented original connections changed: ' + changed.join(', '));
t(source.connections['Log Send Skipped'].main[0].every((c) => wf.connections['Log Send Skipped'].main[0].some((d) => same(c, d))), 'Log Send Skipped keeps its old target');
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
  const log = { ran: [], llm: [], http: [], meta: [], metaItems: [], error: null, waits: [] };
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
          if ((opt.broken || []).includes(name)) { if (n.onError !== 'continueRegularOutput') throw new Error(name + ' failed'); outputs = [[{ json: { error: 'table unavailable' } }]]; break; }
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
        case 'n8n-nodes-base.whatsApp': {
          log.meta.push(name); log.metaItems.push(items[0]);
          const res = opt.meta ? opt.meta(name) : null;
          if (res instanceof Error) { if (n.onError !== 'continueRegularOutput') throw res; outputs = [[{ json: { error: res.message } }]]; }
          else outputs = [[{ json: res || { messages: [{ id: 'wamid.sim' }] } }]];
          break;
        }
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
const llm = ({ route = 'csr', language = 'english', nora = answer(), sales, tech, general } = {}) => (name) => {
  if (name === 'Intent Router (AI)') return route instanceof Error ? route : JSON.stringify({ language, intent: 'test_intent', route, priority: 'medium', confidence: 0.9 });
  if (name === 'Nora · CSR Agent') return nora;
  if (name === 'Sales & Lead Agent') return sales ?? answer();
  if (name === 'Technical Support Agent') return tech ?? answer();
  if (name === 'AI Assistant') return general ?? 'General answer';
  return null;
};
const http = ({ pdfInbox, inbox = { statusCode: 200, body: { ok: true, ai_may_reply: true } }, escalate = { statusCode: 200, body: { ok: true, escalated: true, handover: { assignment: 'queued' } } }, knowledge = { statusCode: 200, body: { ok: true, found: true, entries: [{ title: 'Fee vouchers', answer: 'APPROVED-FACT-123' }] } }, reply = { statusCode: 200, body: { ok: true, message_id: 5 } } } = {}) => (name, req) => {
  if (name === 'Nora · Knowledge Search') return knowledge;
  if (name === 'Nora · Inbox Pause Check') return inbox;
  if (name === 'Nora · PDF Permission Check') return pdfInbox === undefined ? inbox : pdfInbox;
  if (name === 'Nora · Escalate in Inbox') return escalate;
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
  t(r.sent.length === 1 && script === (language === 'urdu') && (language !== 'roman_urdu' || r.sent[0].body.text.startsWith('Maazrat')), language + ': model failure gives a holding reply in the same language');
}

g('Other routes are unchanged');
for (const [route, agent] of [['sales', 'Sales & Lead Agent'], ['tech', 'Technical Support Agent'], ['general', 'AI Assistant'], ['clarify', null]]) {
  r = send(returning(), event('route test ' + route), { route });
  t(!r.error && same(agents(r), agent ? [agent] : []) && !r.did('Nora · Knowledge Search') && r.sent.length === 1, `${route} -> ${agent || 'clarification reply'}, Nora not involved ${r.error || ''}`);
}

g('Human escalation and Inbox handover');
const ENABLE = { enable: ['Nora · Escalate in Inbox'] };
const esc = (over) => ({ nora: answer({ escalate_to_human: true }), ...over });
const trail = (x) => (x.tables.csr_activity_log || []).filter((row) => row.direction === 'escalation');
w = returning(); r = send(w, event('I want to talk to a human'), esc());
t(!r.error && r.sent.length === 1 && (w.tables.csr_handovers || []).some((h) => h.status === 'mock_simulated' && h.real_assignment === 'false'), 'CSR escalation still reaches the existing Hira flow (MOCK) ' + (r.error || ''));
t(r.called('Nora · Escalate in Inbox').length === 0 && trail(w)[0]?.status === 'escalation_not_sent' && /No person has been notified/.test(trail(w)[0].message), 'handover node disabled: recorded as NOT sent, nobody notified, no error');
w = returning(); r = send(w, event('refund now'), esc(), {}, ENABLE);
let call = r.called('Nora · Escalate in Inbox');
t(!r.error && call.length === 1 && call[0].body.action === 'escalate' && call[0].body.params.conversation_id === 900 && r.http.indexOf(r.sent[0]) < r.http.indexOf(call[0]) && trail(w)[0]?.status === 'escalation_recorded' && /not a notification/.test(trail(w)[0].message), 'enabled + success: one call after the reply, recorded as a record, not a notification ' + (r.error || ''));
for (const [label, escalate] of [['HTTP 500', { statusCode: 500, body: {} }], ['HTTP 401', { statusCode: 401, body: {} }], ['network error', new Error('ETIMEDOUT')], ['200 ok:false', { statusCode: 200, body: { ok: false } }], ['paused but no handover record', { statusCode: 200, body: { ok: true, escalated: true, handover: null } }]]) {
  w = returning(); r = send(w, event('refund now'), esc(), { escalate }, ENABLE);
  t(/escalation .*FAILED.*No person has been notified/.test(r.error || '') && trail(w)[0]?.status === 'escalation_failed' && r.sent.length === 1 && log_status(w).includes('ok'), label + ': execution fails visibly and is logged; the delivered reply and its log stay');
}
for (const [label, reply] of [['reply 502', { statusCode: 502, body: { ok: false } }], ['24h window closed', { statusCode: 422, body: { window_closed: true } }]]) {
  r = send(returning(), event('help'), esc(), { reply }, ENABLE);
  t(!r.error && r.called('Nora · Escalate in Inbox').length === 1, label + ': the undelivered escalation is still handed over');
  r = send(returning(), event('help'), esc(), { reply, escalate: { statusCode: 500, body: {} } }, ENABLE);
  t(/FAILED/.test(r.error || ''), label + ' + escalate 500: visible failure');
}
r = send(returning(), event('help'), esc(), { reply: { statusCode: 409, body: { reason: 'paused' } } }, ENABLE);
t(r.called('Nora · Escalate in Inbox').length === 0, 'reply refused as paused: no handover call (a human already has it)');
r = send(returning(), event('price?'), { route: 'sales', sales: answer({ escalate_to_human: true }) }, {}, ENABLE);
t(r.called('Nora · Escalate in Inbox').length === 0, 'a sales escalation does not trigger the CSR handover');

g('urgent and escalate_to_human share one handover decision');
const okEsc = { statusCode: 200, body: { ok: true, escalated: true, handover: { assignment: 'queued' } } };
for (const [label, flags] of [['escalate_to_human', { escalate_to_human: true }], ['urgent', { urgent: true }], ['both flags', { escalate_to_human: true, urgent: true }]]) {
  w = returning(); r = send(w, event('school blocked'), { nora: answer(flags) }, {}, ENABLE);
  t(!r.error && r.called('Nora · Escalate in Inbox').length === 1 && trail(w).length === 1 && trail(w)[0].status === 'escalation_recorded', label + ': exactly one handover call and one record ' + (r.error || ''));
  r = send(returning(), event('school blocked'), { nora: answer(flags) });
  t(r.called('Nora · Escalate in Inbox').length === 0, label + ': with the node disabled (as shipped) nothing is called');
}
t(node.get('Nora · Escalate in Inbox').disabled === true, 'the handover node is still disabled');
w = returning(); const evDup = event('school blocked'); const urgentNora = { nora: answer({ urgent: true }) };
r = send(w, evDup, urgentNora, {}, ENABLE); let r3 = send(w, evDup, urgentNora, {}, ENABLE);
t(r.called('Nora · Escalate in Inbox').length === 1 && r3.called('Nora · Escalate in Inbox').length === 0 && trail(w).length === 1, 'the same event delivered twice creates one handover call');
{
  let pausedInInbox = false;
  const stateful = (name, req) => {
    if (name === 'Nora · Escalate in Inbox') { pausedInInbox = true; return okEsc; }
    if (name === 'Nora · Inbox Pause Check') return { statusCode: 200, body: { ok: true, ai_may_reply: !pausedInInbox, ai_blocked_reason: pausedInInbox ? 'paused' : null } };
    return http()(name, req);
  };
  w = returning();
  const first = run(w, 'Inbox Webhook', event('school blocked'), { llm: llm({ nora: answer({ urgent: true }) }), http: stateful, ...ENABLE });
  const next = run(w, 'Inbox Webhook', event('hello?'), { llm: llm(), http: stateful, ...ENABLE });
  t(first.sent.length === 1 && next.sent.length === 0 && log_status(w).includes('skip_paused_before_send'), 'after a successful handover the next message gets no AI reply');
  const x = returning(); send(x, event('school blocked'), urgentNora);
  t(send(x, event('hello?')).sent.length === 1, 'NOTE (as shipped, node disabled): no pause happens, so the AI keeps answering');
}

g('No claim of human notification');
const prompt = node.get('Nora · CSR Agent').parameters.messages.messageValues[0].message;
t(!/team will follow up|handles these/i.test(prompt) && /Never say or imply that a person, team or Hira has been informed/.test(prompt), 'Nora prompt forbids claiming or promising human action (model compliance needs a live test)');
const PROMISE = /(team|someone) (will|can|may)|we (will|may)|will (contact|call|reply|get back|confirm|follow|give|check)|get back to you|shortly|numainda|jald|rabta karega|ٹیم|جلد|رابطہ کرے/i;
for (const language of ['english', 'roman_urdu', 'urdu']) {
  for (const [label, l] of [
    ['Nora failure', { nora: new Error('down') }], ['Nora invalid JSON', { nora: 'oops' }],
    ['Sales failure (Parse Agent Output)', { route: 'sales', sales: 'oops' }], ['Technical failure (Parse Agent Output)', { route: 'tech', tech: 'oops' }],
    ['General failure (Wrap General Reply)', { route: 'general', general: '' }],
    ['router asks for a human (Clarify or Human Handover)', { route: 'human' }], ['router failure (Clarify or Human Handover)', { route: new Error('down') }], ['clarification question', { route: 'clarify' }],
  ]) {
    r = send(returning(), event('problem', { message: { id: 1, wamid: 'wamid.p.' + (++seq), type: 'text', text: language === 'urdu' ? 'مسئلہ' : 'problem' } }), { language, ...l });
    const text = r.sent[0]?.body.text || '';
    t(!r.error && r.sent.length === 1 && text.length > 20 && !PROMISE.test(text) && /[؀-ۿ]/.test(text) === (language === 'urdu'), language + ': ' + label + ' promises nothing and keeps the language ' + (r.error || text.slice(0, 60)));
  }
}
const active = (n) => !n.disabled && !n.name.startsWith(TASK_PREFIX);
const promptOf = (n) => [n.parameters.options?.systemMessage, ...(n.parameters.messages?.messageValues || []).map((v) => v.message)].filter(Boolean).join('\n');
for (const name of ['AI Assistant', 'Sales & Lead Agent', 'Technical Support Agent', 'Nora · CSR Agent']) {
  const lines = promptOf(node.get(name)).split('\n').filter((line) => !/never (say|promise|claim)/i.test(line));
  const hits = lines.filter((line) => /team (will|can|may)|will (contact|call|get back|confirm|follow)|say the team/i.test(line));
  t(hits.length === 0 && /Never (say or imply|promise or imply)/.test(promptOf(node.get(name))), name + ' prompt has no instruction to promise human action ' + hits.join(' | ').slice(0, 120));
}

g('Fail-closed permission gate');
const withRow = (by, ageHours = 0, updated) => { const x = returning(); insert(x, 'csr_conversations', { conversation_id: '900', phone: PHONE, ai_paused: 'true', paused_by: by, updated_at: updated ?? new Date(Date.now() - ageHours * 36e5).toISOString() }); return x; };
const may = { statusCode: 200, body: { ok: true, ai_may_reply: true } };
const no = (reason) => ({ statusCode: 200, body: { ok: true, ai_may_reply: false, ai_blocked_reason: reason } });
const BROKEN = [['timeout', new Error('ETIMEDOUT')], ['network failure', new Error('ECONNREFUSED')], ['HTTP 401', { statusCode: 401, body: { error: 'x' } }], ['HTTP 404', { statusCode: 404, body: {} }],
  ['HTTP 500', { statusCode: 500, body: {} }], ['invalid JSON', { statusCode: 200, body: '<html>' }], ['missing ai_may_reply', { statusCode: 200, body: { ok: true } }],
  ['string "true"', { statusCode: 200, body: { ok: true, ai_may_reply: 'true' } }], ['number 1', { statusCode: 200, body: { ok: true, ai_may_reply: 1 } }], ['ok:false with true', { statusCode: 200, body: { ok: false, ai_may_reply: true } }]];
for (const [label, inbox] of BROKEN) {
  for (const [state, make] of [['normal chat', returning], ['agent pause row', () => withRow('Some Agent', 1)], ['expired AI handover', () => withRow('ai_handover', 24)]]) {
    const x = make(); const y = send(x, event('secret words'), {}, { inbox });
    t(y.sent.length === 0 && log_status(x).includes(state === 'fresh' ? '' : 'skip_inbox_unverified') && /^Inbox permission check failed for conversation 900: reply NOT sent/.test(y.error || ''), label + ', ' + state + ': blocked with a visible error ' + (y.error || ''));
    t(!(y.error || '').includes(PHONE) && !(y.error || '').includes('secret words'), label + ', ' + state + ': the error carries no customer data');
  }
}
const gate = (label, make, inbox, expectSent, status) => {
  const x = make(); const y = send(x, event('hello'), {}, { inbox });
  t(!y.error && y.sent.length === (expectSent ? 1 : 0) && (!status || log_status(x).includes(status)), label + (y.error ? ' :: ' + y.error : ''));
};
gate('explicit ai_may_reply=true: replies', returning, may, true);
gate('explicit ai_may_reply=false: blocked', returning, no('something'), false, 'skip_inbox_blocked');
for (const by of ['agent_reply', 'Some Agent', 'human']) gate('human-agent pause (' + by + '): blocked', () => withRow(by, 48), no('paused'), false, 'skip_paused_before_send');
gate('active human takeover known only to the Inbox: blocked', returning, no('paused'), false, 'skip_paused_before_send');
gate('resumed in the Inbox (old agent row, explicit true): replies', () => withRow('agent_reply', 1), may, true);
gate('fresh AI handover: blocked even with true', () => withRow('ai_handover', 1), may, false);
gate('expired AI handover + true: replies', () => withRow('ai_handover', 7), may, true);
gate('expired AI handover + takeover: blocked', () => withRow('ai_handover', 24), no('paused'), false, 'skip_paused_before_send');
gate('global AI Auto Reply OFF in the Inbox: blocked', returning, no('ai_switched_off'), false, 'skip_auto_off');
w = returning(); w.staticData.autoReplyOn = false; r = send(w, event('hello'));
t(r.sent.length === 0 && log_status(w).includes('skipped_auto_off'), 'n8n "auto off": blocked');
r = send(returning(), event('test event', { is_test: true }), {}, { inbox: new Error('x') });
t(!r.error && r.sent.length === 0, 'test events are never sent and raise no permission error');
for (const route of ['sales', 'tech', 'general', 'clarify']) {
  t(send(returning(), event('x'), { route }, { inbox: no('paused') }).sent.length === 0 && send(returning(), event('x'), { route }, { inbox: new Error('x') }).sent.length === 0, route + ' route obeys the same gate');
}
r = send(newWorld(), event('hello'), {}, { inbox: new Error('x') });
t(r.sent.length === 0 && /permission check failed/.test(r.error || ''), 'the welcome message obeys the same gate');
r = send(returning(), event('hello'));
call = r.called('Nora · Inbox Pause Check')[0];
t(call?.body.action === 'csr_context' && call.body.params.conversation_id === 900 && r.http.indexOf(call) === r.http.indexOf(r.sent[0]) - 1, 'the permission check is the request immediately before the send');
w = returning(); const ev409 = event('paused meanwhile');
r = send(w, ev409, {}, { reply: { statusCode: 409, body: { ok: false, reason: 'paused' } } });
let again = send(w, ev409);
t(!r.error && r.sent.length === 1 && again.sent.length === 0 && !(w.tables.csr_processed_events || []).some((x) => x.event_id === ev409.body.event_id + ':reply') && !(w.tables.csr_outbox || []).length, 'PHP 409: one attempt, no retry, no sent marker, no outbox row');
t(log_status(w).includes('refused_paused') && !(w.tables.csr_handovers || []).length, 'PHP 409: logged, no Hira handover');

g('EduPortal PDF (direct to Meta)');
const price = () => event('what is the price of eduportal?');
const PDF = 'Send EduPortal PDF';
const pdfRows = (x) => (x.tables.csr_outbox || []).filter((row) => row.agent === 'pdf');
const outcomes = (x) => pdfRows(x).map((row) => row.delivery_status).filter((v) => v !== 'pdf_claim');
const sends = (x) => x.meta.filter((n) => n === PDF).length;
const age = (x, minutes) => pdfRows(x).forEach((row) => { row.created_at = new Date(Date.now() - minutes * 6e4).toISOString(); });
w = returning(); r = send(w, price());
const item = r.metaItems[r.meta.indexOf(PDF)];
t(!r.error && sends(r) === 1 && item?.binary?.data?.mimeType === 'application/pdf' && item.binary.data.data.length > 1000 && item.json.to === PHONE, 'allowed: PDF sent once with its attachment and number ' + (r.error || ''));
t(r.ran.indexOf('Nora · PDF Permission Check') > r.ran.indexOf('Nora · PDF Claim Owner?') && r.ran.indexOf(PDF) - r.ran.indexOf('Nora · PDF Permission Check') === 3, 'permission is checked immediately before the send (check, gate, blocked?, send)');
t(same(outcomes(w), ['pdf_accepted']) && pdfRows(w).at(-1).reply.includes('wamid=wamid.sim'), 'success is recorded as pdf_accepted with the Meta message id');
t(sends(send(w, price())) === 0, 'not sent again within 24 h of an accepted send');
age(w, 25 * 60);
t(sends(send(w, price())) === 1, 'sent again after 24 h');
w = returning(); r = send(w, price(), {}, {}, { meta: () => new Error('Bad request - please check your parameters (#131047) Re-engagement message SECRET-TEXT') });
t(!r.error && sends(r) === 1 && same(outcomes(w), ['pdf_failed']) && pdfRows(w).at(-1).reply.includes('meta=131047') && !pdfRows(w).at(-1).reply.includes('SECRET-TEXT') && r.sent.length === 1, 'Meta failure: recorded as pdf_failed with the numeric code only; text reply unaffected ' + (r.error || ''));
t(sends(send(w, price())) === 1, 'a failed send is not counted: the next request tries again');
for (const [label, inbox, status] of [['paused by a human', no('paused'), 'pdf_blocked'], ['master switch off', no('ai_switched_off'), 'pdf_blocked']]) {
  w = returning(); r = send(w, price(), {}, { inbox });
  t(!r.error && sends(r) === 0 && same(outcomes(w), [status]), label + ': no PDF, recorded separately as ' + status);
  t(sends(send(w, price())) === 1, label + ': a blocked PDF does not count toward 24 h');
}
w = returning(); r = send(w, price(), {}, { inbox: may, pdfInbox: no('paused') });
t(sends(r) === 0 && r.sent.length === 1, 'takeover seen at PDF time: no PDF (text reply judged by its own check)');
for (const [label, broken] of BROKEN) {
  w = returning(); r = send(w, price(), {}, { inbox: may, pdfInbox: broken });
  t(sends(r) === 0 && r.sent.length === 1 && same(outcomes(w), ['pdf_unverified']) && /PDF NOT sent/.test(r.error || '') && !(r.error || '').includes(PHONE), 'PDF check ' + label + ': no PDF, text reply still sent, visible error');
}
for (const [label, make] of [['fresh AI handover', () => withRow('ai_handover', 1)], ['n8n auto off', () => { const x = returning(); x.staticData.autoReplyOn = false; return x; }]]) {
  t(sends(send(make(), price())) === 0, label + ': no PDF');
}

g('PDF duplicates, concurrency and failures');
for (const [label, hook] of [['during the permission check', 'http'], ['while Meta is being called', 'meta']]) {
  w = returning(); let second = null;
  const nested = () => { if (!second) { second = {}; second = send(w, price()); } };
  const first = hook === 'http'
    ? run(w, 'Inbox Webhook', price(), { llm: llm(), http: (name, req) => { if (name === 'Nora · PDF Permission Check') nested(); return http()(name, req); } })
    : run(w, 'Inbox Webhook', price(), { llm: llm(), http: http(), meta: () => { nested(); return null; } });
  t(!first.error && !second.error && sends(first) + sends(second) === 1 && same(outcomes(w), ['pdf_accepted']), 'a second request ' + label + ' sends no second PDF ' + (first.error || second.error || ''));
}
w = returning(); const same1 = price(); r = send(w, same1); let r4 = send(w, same1);
t(sends(r) === 1 && sends(r4) === 0 && !r4.did('Nora · PDF Claim'), 'the same event delivered twice: one PDF (event dedup stops the second)');
w = returning(); insert(w, 'csr_outbox', { phone: PHONE, agent: 'pdf', delivery_status: 'pdf_claim', reply: 'exec:crashed', created_at: new Date().toISOString() });
t(sends(send(w, price())) === 0, 'an open claim of another execution blocks the send');
age(w, 11);
t(sends(send(w, price())) === 1, 'a claim abandoned for 10+ minutes no longer blocks');
for (const broken of ['Nora · PDF Claim', 'Nora · PDF Claim Rows']) {
  r = send(returning(), price(), {}, {}, { broken: [broken] });
  t(!r.error && sends(r) === 0 && r.sent.length === 1, broken + ' fails: no PDF, text reply still sent ' + (r.error || ''));
}
w = returning(); r = send(w, price(), {}, { reply: { statusCode: 401, body: {} } });
t(sends(r) === 1 && !!r.error && same(outcomes(w), ['pdf_accepted']), 'execution fails after the PDF: the accepted record is already written');
t(sends(send(w, price())) === 0, 'so the failed execution does not lead to a second PDF');
w = returning(); r = send(w, price(), {}, {}, { broken: ['Nora · Log PDF Delivery'] });
t(sends(r) === 1 && outcomes(w).length === 0, 'LIMIT: if the outcome cannot be written, only the claim remains');
t(sends(send(w, price())) === 0 && (age(w, 11), sends(send(w, price())) === 1), 'LIMIT: it blocks for 10 minutes, after which a duplicate is possible');
w = returning(); send(w, price());
t(!w.staticData.eduPdfSent, 'workflow static data is no longer used as a PDF sent marker');

g('Every customer messaging path');
const reach = new Set();
const walk = (name) => { if (reach.has(name)) return; reach.add(name); for (const list of wf.connections[name]?.main || []) for (const c of list || []) walk(c.node); };
wf.nodes.filter((n) => /Trigger|webhook$/i.test(n.type) && !n.disabled && !n.name.startsWith(TASK_PREFIX)).forEach((n) => walk(n.name));
const toolSenders = wf.nodes.filter((n) => !n.disabled && /whatsAppTool$/.test(n.type)).map((n) => n.name);
const senders = wf.nodes.filter((n) => !n.disabled && reach.has(n.name) && (/\.whatsApp$/.test(n.type) || String(n.parameters.url || '').endsWith('/api/n8n/reply'))).map((n) => n.name).sort();
t(same(senders, ['Notify Owner Follow-up Result', 'Send EduPortal PDF', 'Send Follow-up Ack', 'Send Follow-up via Inbox', 'Send Owner Reply via Inbox', 'Send Reply via Inbox API']), 'reachable send nodes are the audited set: ' + senders.join(', '));
t(senders.filter((n) => n !== PDF).every((n) => String(node.get(n).parameters.url).endsWith('/api/n8n/reply')), 'all except the PDF go through /api/n8n/reply, which enforces pause and the master switch in PHP');
t(toolSenders.length === 0, 'no enabled AI tool can send WhatsApp');

g('Owner assistant cannot send WhatsApp');
const toolsOf = (workflow) => Object.entries(workflow.connections).filter(([, v]) => (v.ai_tool?.[0] || []).some((c) => c.node === 'Owner Assistant')).map(([k]) => k).sort();
t(node.get('send_whatsapp_message').disabled === true && !wf.connections['send_whatsapp_message'], 'send_whatsapp_message is disabled and disconnected');
t(same(toolsOf(wf), toolsOf(source).filter((n) => n !== 'send_whatsapp_message')), 'every other owner tool is still connected (Drive, CRM, tables, inbox_action)');
t(!toolsOf(wf).some((n) => /whatsApp/i.test(node.get(n).type)), 'no remaining owner tool is a WhatsApp node');
t(toolsOf(wf).filter((n) => node.get(n).parameters.url).every((n) => String(node.get(n).parameters.url).endsWith('/api/n8n/action')), 'the only HTTP tool is inbox_action, whose PHP action list has no send action');
const ownerPrompt = node.get('Owner Assistant').parameters.options.systemMessage;
t(!/send_whatsapp_message|send tool|send it right away|send it via|message send kro|Send WhatsApp messages to customers/i.test(ownerPrompt), 'owner prompt no longer instructs direct WhatsApp sending');
t(/WHATSAPP SENDING IS NOT AVAILABLE/.test(ownerPrompt) && /Unified Inbox/.test(ownerPrompt), 'owner prompt says to use the Unified Inbox and never to claim a send');
t(['eduportal_crm', 'drive_read_file', 'drive_search', 'CAMPUS STATUS', 'inbox_action'].every((k) => ownerPrompt.includes(k)), 'Drive, CRM and inbox instructions are kept');
const OWNER = /=== '(\d+)'/.exec(node.get('Is Owner Message?').parameters.conditions.conditions[0].leftValue)[1];
r = run(returning(), 'Inbox Webhook', event('send a message to a customer', { phone: OWNER }), { llm: (n) => n === 'Owner Assistant' ? 'Here is your draft.' : null, http: http() });
t(!r.error && r.did('Owner Assistant') && r.meta.length === 0 && r.sent.length === 1 && r.sent[0].body.phone === OWNER, 'owner request: answered through the Inbox reply API only, nothing goes straight to Meta ' + (r.error || ''));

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
