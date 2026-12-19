/**
 * SIMULATION of docs/n8n/nora_ai_task_orchestrator.json — this is NOT an n8n execution.
 * It runs the workflow file's own code, expressions, conditions and connections against scripted HTTP answers, with a small
 * interpreter for the node types the file uses. How n8n itself treats node options (neverError, onError, Wait, static data)
 * is assumed here and still has to be confirmed inside n8n. Nothing is contacted.
 *
 *   node tests/nora_workflow.js
 */
'use strict';
const fs = require('fs');
const path = require('path');
const wf = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'docs', 'n8n', 'nora_ai_task_orchestrator.json'), 'utf8'));
const node = Object.fromEntries(wf.nodes.map(n => [n.name, n]));
let pass = 0, fail = 0;
const t = (ok, what) => { if (ok) { pass++; console.log('  ok   ' + what); } else { fail++; console.log('  FAIL ' + what); } };
const g = name => console.log('\n' + name);

const evalExpr = (value, scope) => {
  if (typeof value !== 'string' || !value.startsWith('=')) return value;
  const src = value.slice(1).trim().replace(/^\{\{/, '').replace(/\}\}$/, '');
  return new Function(...Object.keys(scope), 'return (' + src + ');')(...Object.values(scope));
};
const holds = (conditions, scope) => conditions.conditions.every(c => {
  const left = evalExpr(c.leftValue, scope);
  if (c.operator.operation === 'true') return left === true;
  if (c.operator.operation === 'notEmpty') return typeof left === 'string' && left !== '';
  if (c.operator.operation === 'equals') return left === c.rightValue;
  throw new Error('operator not simulated: ' + c.operator.operation);
});

/** http: {running:[...], completed:[...], failed:[...]} of status | [status, reason] | 'timeout' (the last entry repeats). */
function execute({ http = {}, ai = { output: 'NORA_TEST_OK' }, body, staticData = {} }) {
  const log = { sent: [], waits: [], alerts: [], responses: [], aiRuns: 0, end: null };
  const outputs = {}, runs = {};
  const $ = name => { if (!outputs[name]) throw new Error('no data yet for node ' + name); return { first: () => ({ json: outputs[name] }), item: { json: outputs[name] } }; };
  let name = 'Validate Event';
  let json = { headers: { 'x-awan-event-id': body.event_id }, body };
  for (let step = 0; name; step++) {
    if (step > 200) throw new Error('loop does not end');
    const n = node[name], runIndex = (runs[name] = (runs[name] ?? -1) + 1);
    const scope = { $json: json, $, $execution: { id: 'sim-exec' }, $workflow: { id: 'sim-wf' } };
    let out = 0, result = json;
    switch (n.type) {
      case 'n8n-nodes-base.code':
        if (n.parameters.mode !== 'runOnceForEachItem') throw new Error(name + ': uses $input.item without per-item mode');
        result = new Function('$input', '$', '$runIndex', '$getWorkflowStaticData', n.parameters.jsCode)({ item: { json } }, $, runIndex, () => staticData).json;
        break;
      case 'n8n-nodes-base.if': out = holds(n.parameters.conditions, scope) ? 0 : 1; break;
      case 'n8n-nodes-base.switch': {
        const rules = n.parameters.rules.values, i = rules.findIndex(r => holds(r.conditions, scope));
        out = i < 0 ? rules.length : i; break;
      }
      case 'n8n-nodes-base.respondToWebhook': log.responses.push(n.parameters.options.responseCode); break;
      case 'n8n-nodes-base.wait': log.waits.push(evalExpr(n.parameters.amount, scope)); break;
      case 'n8n-nodes-base.stopAndError': log.alerts.push(evalExpr(n.parameters.errorMessage, scope)); break;
      case 'n8n-nodes-base.httpRequest': {
        const sent = JSON.parse(evalExpr(n.parameters.jsonBody, scope));
        const url = evalExpr(n.parameters.url, scope);
        log.sent.push({ url, ...sent });
        const script = http[sent.status] || [200], answer = script[Math.min(runIndex, script.length - 1)];
        const [code, reason] = Array.isArray(answer) ? answer : [answer];
        result = code === 'timeout' ? { error: { message: 'ETIMEDOUT' } } : { statusCode: code, body: reason ? { ok: false, reason } : { ok: code < 300 } };
        break;
      }
      case '@n8n/n8n-nodes-langchain.agent':
        log.aiRuns++;
        if (ai.error) { out = 1; result = { error: { message: ai.error } }; } else result = { output: ai.output };
        break;
      case 'n8n-nodes-base.noOp': break;
      default: throw new Error('node type not simulated: ' + n.type);
    }
    outputs[name] = result; json = result;
    const next = (wf.connections[name]?.main?.[out] || [])[0];
    if (!next) log.end = name;
    name = next?.node;
  }
  return log;
}

let seq = 0;
const task = (over = {}) => {
  const id = 'evt-0000000' + (++seq);
  return { contract_version: 1, event_id: id, event_type: 'ai.task.created', task: { external_id: 'task-' + seq, title: 't', instruction: 'Summarise' },
    agent: { slug: 'nora-ai-csr', department: 'Customer Support' }, report: { url: 'https://inbox.maliksolution.com/api/n8n/agent-task' }, ...over };
};
const count = (log, status) => log.sent.filter(s => s.status === status).length;

g('Running callback');
let r = execute({ body: task() });
t(r.aiRuns === 1 && count(r, 'running') === 1 && count(r, 'completed') === 1 && r.end === 'Completed Accepted' && r.alerts.length === 0, '2xx: Nora runs once, one completed report, no alert');
r = execute({ body: task(), http: { running: [401] } });
t(r.aiRuns === 0 && count(r, 'running') === 1 && r.waits.length === 0 && /HTTP 401.*credential/.test(r.alerts[0] || ''), '401: not retried, Nora does not run, the execution fails with a credential hint');
t(count(r, 'failed') === 0, '401: no "failed" report is sent with a credential the Inbox refuses');
r = execute({ body: task(), http: { running: [[409, 'approval_pending']] } });
t(r.aiRuns === 0 && r.sent.length === 1 && r.alerts.length === 0 && r.end === 'Stopped (Approval Pending or Cancelled)', '409 approval_pending: stops quietly, nothing marked failed');
r = execute({ body: task(), http: { running: [[409, 'cancelled']] } });
t(r.aiRuns === 0 && r.alerts.length === 0 && r.sent.length === 1, '409 cancelled: stops quietly');
r = execute({ body: task(), http: { running: [[409, 'wrong_agent']] } });
t(r.aiRuns === 0 && /wrong_agent/.test(r.alerts[0] || '') && count(r, 'failed') === 0, '409 wrong_agent: alert, Nora does not run');
r = execute({ body: task(), http: { running: [503, 500, 200] } });
t(count(r, 'running') === 3 && r.aiRuns === 1 && r.waits.join() === '5,15' && r.end === 'Completed Accepted', '5xx then 2xx: retried with 5s, 15s; Nora starts only after the accepted answer');
r = execute({ body: task(), http: { running: [500] } });
t(count(r, 'running') === 3 && r.aiRuns === 0 && /after 3 attempts.*NOT marked failed.*did not run/.test(r.alerts[0] || '') && count(r, 'failed') === 0, '5xx every time: 3 attempts, alert, no "failed" report');

g('Completed callback');
r = execute({ body: task(), http: { completed: [502, 200] } });
t(count(r, 'completed') === 2 && r.aiRuns === 1 && r.end === 'Completed Accepted', '5xx then 2xx: only the callback is retried, Nora is not run again');
const done = r.sent.filter(s => s.status === 'completed');
t(JSON.stringify(done[0]) === JSON.stringify(done[1]), 'the retried completed report is identical (same output and execution_id), so it cannot change the stored result');
r = execute({ body: task(), http: { completed: [503] } });
t(count(r, 'completed') === 5 && r.aiRuns === 1 && r.waits.join() === '5,15,30,60' && r.alerts.length === 1 && /NOT marked failed.*Prepare Result/.test(r.alerts[0]) && count(r, 'failed') === 0, '5xx every time: 5 attempts, the execution fails visibly, the task is not marked failed');
r = execute({ body: task(), http: { completed: ['timeout', 'timeout', 200] } });
t(count(r, 'completed') === 3 && r.end === 'Completed Accepted' && r.aiRuns === 1, 'network timeout: retried until accepted');
r = execute({ body: task(), http: { completed: ['timeout'] } });
t(count(r, 'completed') === 5 && /no response/.test(r.alerts[0] || '') && count(r, 'failed') === 0, 'network timeout every time: alert "no response", not marked failed');
r = execute({ body: task(), http: { completed: [429, 200] } });
t(count(r, 'completed') === 2 && r.end === 'Completed Accepted', '429 is treated as temporary');
for (const code of [400, 401, 404, 413, 302]) {
  r = execute({ body: task(), http: { completed: [code] } });
  t(count(r, 'completed') === 1 && r.waits.length === 0 && r.alerts.length === 1 && count(r, 'failed') === 0, 'permanent ' + code + ': one attempt, alert, not retried');
}
r = execute({ body: task(), http: { completed: [[422, 'result_required']] } });
t(count(r, 'completed') === 1 && count(r, 'failed') === 1 && /rejected the result \(HTTP 422 result_required\)/.test(r.sent.at(-1).error) && r.end === 'Failure Recorded', '422: certainly not stored, so it is reported as failed with the reason');
r = execute({ body: task(), http: { completed: [[409, 'cancelled']] } });
t(r.alerts.length === 0 && count(r, 'failed') === 0 && r.end === 'Stopped (Task Cancelled)', '409 cancelled on completed: stops quietly');
r = execute({ body: task(), http: { completed: [[409, 'approval_pending']] } });
t(r.alerts.length === 1 && count(r, 'completed') === 1 && count(r, 'failed') === 0, '409 approval_pending on completed: alert (answer kept in the execution), not marked failed');

g('Failed callback');
r = execute({ body: task(), ai: { error: 'model timeout' } });
t(count(r, 'failed') === 1 && count(r, 'completed') === 0 && /model timeout/.test(r.sent.at(-1).error) && r.end === 'Failure Recorded', 'AI error is reported as failed');
r = execute({ body: task(), ai: { error: 'x' }, http: { failed: [500, 200] } });
t(count(r, 'failed') === 2 && r.end === 'Failure Recorded', 'the failed report is retried on 5xx');
r = execute({ body: task(), ai: { output: '' } });
t(count(r, 'failed') === 1 && count(r, 'completed') === 0 && /empty result/.test(r.sent.at(-1).error), 'an empty answer is never reported as completed');

g('Duplicates');
const store = {}, same = task();
const first = execute({ body: same, staticData: store }), second = execute({ body: same, staticData: store });
t(first.aiRuns === 1 && second.aiRuns === 0 && second.sent.length === 0 && second.end === 'Respond 200 Duplicate', 'the same event id delivered again: answered 200 duplicate, Nora does not run, nothing is reported');
t([first, second].reduce((n, l) => n + count(l, 'completed'), 0) === 1, 'no duplicate completion across the two deliveries');

g('Structure');
const https = wf.nodes.filter(n => n.type === 'n8n-nodes-base.httpRequest');
t(https.length === 3 && https.every(n => !n.retryOnFail && n.onError === 'continueRegularOutput' && n.parameters.options.response.response.neverError && n.parameters.options.response.response.fullResponse), 'three callback nodes read the status themselves (no blind node-level retry)');
t(Object.entries(wf.connections).every(([from, c]) => node[from] && Object.values(c).flat(2).every(l => node[l.node])), 'every connection points to an existing node');
t([...JSON.stringify(wf).matchAll(/\$\('([^']+)'\)/g)].every(m => node[m[1]]), 'every $(\'…\') expression names an existing node');
t(wf.active === false, 'the workflow file is inactive');
t(https.every(n => n.credentials.httpHeaderAuth.id === 'REPLACE_WITH_YOUR_CREDENTIAL_ID'), 'credentials are placeholders');

console.log('\n' + (fail ? 'FAIL' : 'PASS') + ': ' + pass + ' checks passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
