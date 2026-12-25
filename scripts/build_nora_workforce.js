/**
 * S2: builds docs/n8n/nora_ai_workforce_tasks.json, the separate n8n workflow "Nora AI Workforce Tasks", from the reviewed staging export of the
 * Nora task section (STAGING_Nora_Task_Section_from_e98ab55a.json, pinned by SHA-256). It is NOT built from the WhatsApp Master workflow and it
 * never touches it. Local files only: nothing contacts n8n, the Inbox or any API. Same input => byte-identical output.
 *
 *   node scripts/build_nora_workforce.js <path/to/STAGING_Nora_Task_Section_from_e98ab55a.json>     (or env NORA_STAGING_EXPORT)
 *   node scripts/build_nora_workforce.js --check <source>     exit 1 if the committed output differs from a fresh build
 *
 * The output contains no credential values: only credential NAMES, which the owner creates in n8n (docs/NORA_AI_TASKS.md §S2).
 */
'use strict';
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const OUTPUT = path.join(ROOT, 'docs', 'n8n', 'nora_ai_workforce_tasks.json');
/** The one reviewed staging export (24 Dec 2026, 65 nodes). A newer export must be reviewed first, then this value changed on purpose. */
const SOURCE_SHA256 = 'eb33782c894eef5c6ad6f19169bce9efe6bd7b6acaaa1bdd8c3971e27892b68e';
const SOURCE_NODES = 65;
const P = 'Nora · Task · ';
const WORKFLOW_NAME = 'Nora AI Workforce Tasks';
const PATH = 'awan-ai-tasks-nora-master';                       // D-S2-2; must equal AiTaskCommandService::NORA_PATH
const INBOX_HOST = 'inbox.maliksolution.com';
const CALLBACK_URL = 'https://' + INBOX_HOST + '/api/n8n/agent-task';
const TABLE = { __rl: true, mode: 'id', value: 'REPLACE_WITH_NORA_WORKFORCE_TABLE_ID', cachedResultName: 'nora_ai_workforce_task_events' };
/** Credential NAMES only (never values). Three separate credentials; none of them is a WhatsApp Master / Hira credential. */
const CRED = {
  delivery: { httpHeaderAuth: { id: '', name: 'Nora Delivery Token' } },     // header X-Awan-Delivery-Token = N8N_NORA_DELIVERY_TOKEN
  callback: { httpHeaderAuth: { id: '', name: 'Nora Callback Secret' } },    // header X-Awan-Signature     = N8N_NORA_TASK_SECRET
  hmac: { crypto: { id: '', name: 'Nora Task HMAC' } },                       // secret                     = N8N_AI_TASKS_HMAC_KEY
  model: { openAiApi: { id: '', name: 'Nora OpenAI' } },                      // the model provider key (owner's choice)
};

const sha256 = (b) => crypto.createHash('sha256').update(b).digest('hex');
const uuid = (seed) => { const h = sha256('nora-ai-workforce-tasks:' + seed); return `${h.slice(0, 8)}-${h.slice(8, 12)}-4${h.slice(13, 16)}-8${h.slice(17, 20)}-${h.slice(20, 32)}`; };

function loadSource(file) {
  if (!file) throw new Error('Give the staging export path (argument or NORA_STAGING_EXPORT).');
  const raw = fs.readFileSync(file);
  if (sha256(raw) !== SOURCE_SHA256) throw new Error('This is not the pinned, reviewed staging export (SHA-256 differs): review it first.');
  const wf = JSON.parse(raw.toString('utf8'));
  if (wf.nodes.length !== SOURCE_NODES) throw new Error('unexpected node count ' + wf.nodes.length);
  return wf;
}

/** Replace one exact piece of code; refuse when the source does not contain it exactly once (the build must never silently miss an edit). */
function swap(code, from, to, where) {
  const n = code.split(from).length - 1;
  if (n !== 1) throw new Error(`${where}: expected exactly one "${from.slice(0, 60)}…", found ${n}`);
  return code.replace(from, () => to);
}

const VALIDATE_HEAD = `// Validates the Command Center event (contract_version 1). Nothing here contacts any system.
// Nora AI Workforce Tasks (S2): Nora AI Master under her canonical identity or the legacy alias; slug and department must belong together.
const ALLOWED_REPORT_HOST = '${INBOX_HOST}';   // the callback credential is only ever sent to this host; change it if the Inbox domain changes
const NORA_IDENTITIES = [['nora-ai-master', 'AI Operations'], ['nora-ai-csr', 'Customer Support']];
// D-S2-3 Nora-first: every new task reaches Nora first, whichever way it was routed. 'orchestrator', 'pending' and unknown methods are refused.
const ROUTING_METHODS = ['selected', 'department', 'keyword', 'manual'];
const isNoraIdentity = (slug, dept, decision) => NORA_IDENTITIES.some(([s, d]) => slug === s && (dept === d || (decision && dept === undefined)));`;

function build(source) {
  const wf = JSON.parse(JSON.stringify(source));
  const byName = new Map(wf.nodes.map((n) => [n.name, n]));
  const get = (short) => { const n = byName.get(P + short); if (!n) throw new Error('missing node ' + short); return n; };

  for (const n of wf.nodes) {
    delete n.disabled;                                  // a separate, inactive workflow: everything is wired; the owner activates the workflow itself
    n.id = uuid('node:' + n.name);
    if (n.webhookId) n.webhookId = uuid('webhook:' + n.name);   // never the Master's webhook ids
    if (n.type === 'n8n-nodes-base.dataTable') n.parameters.dataTableId = { ...TABLE };
  }

  // ---- inbound: dedicated path + the delivery token credential (Header Auth X-Awan-Delivery-Token)
  const hook = get('Task Webhook');
  hook.parameters.path = PATH; hook.credentials = CRED.delivery;

  // ---- HMAC: explicit HMAC-SHA256 / hex (n8n's Crypto defaults are MD5) with the dedicated key credential
  for (const short of ['Compute HMAC', 'Compute Callback HMAC — Running', 'Compute Callback HMAC — Completed', 'Compute Callback HMAC — Failed', 'Compute Callback HMAC — Stuck Failed']) {
    const n = get(short);
    n.parameters = { action: 'hmac', type: 'SHA256', value: n.parameters.value, dataPropertyName: n.parameters.dataPropertyName, encoding: 'hex' };
    n.credentials = CRED.hmac;
  }

  // ---- callbacks: Nora's own credential (X-Awan-Signature = N8N_NORA_TASK_SECRET), never the shared one
  for (const short of ['Report Running', 'Report Completed', 'Report Failed', 'Check Task Status', 'Report Stuck Failed']) get(short).credentials = CRED.callback;
  for (const short of ['Check Task Status', 'Report Stuck Failed']) get(short).parameters.url = CALLBACK_URL;
  get('Check Task Status').parameters.jsonBody = "={{ JSON.stringify({ agent: $json.agent_slug, action: 'get', external_id: $json.external_id }) }}";
  get('Nora Chat Model').credentials = CRED.model;

  // ---- Validate Event: both identities (paired with their department), the four routing methods, the production callback host
  const v = get('Validate Event');
  let c = v.parameters.jsCode;
  const head = c.slice(0, c.indexOf("const h = $input.item.json.headers"));
  c = swap(c, head, VALIDATE_HEAD + '\n', 'Validate Event head');
  c = swap(c, "// Only an explicit choice of nora-ai-csr is run here. Human Hira (hira-csr-agent), every other employee, a task without an employee and a candidate picked automatically\n// (routing.method other than 'selected') are refused BEFORE anything is accepted, registered or run.\nif (!out.nora) return bad('unsupported agent: this workflow only runs nora-ai-csr');\nif (b.event_type === 'ai.task.created' && !(b.routing && b.routing.method === 'selected')) return bad('unsupported routing: only an explicitly selected employee is run');",
    "// Only Nora AI Master (canonical nora-ai-master / AI Operations, or the legacy alias nora-ai-csr / Customer Support) is run here. Human Hira (hira-csr-agent),\n// every other employee, a task without an employee and any routing method outside ROUTING_METHODS are refused BEFORE anything is accepted, registered or run.\nif (!out.nora) return bad('unsupported agent: this workflow only runs Nora AI Master (nora-ai-master, legacy nora-ai-csr)');\nconst method = b.routing && typeof b.routing.method === 'string' ? b.routing.method : '';\nif (b.event_type === 'ai.task.created' && !ROUTING_METHODS.includes(method)) return bad('unsupported routing method');\nout.routing_method = method;\n// Planning hints from the Inbox (not signed, never trusted for authorization): whom / which department the administrator asked for.\nconst ra = b.routing && b.routing.requested_agent && typeof b.routing.requested_agent === 'object' ? b.routing.requested_agent : null;\nconst rd = b.routing && typeof b.routing.requested_department === 'string' ? b.routing.requested_department : '';\nconst hint = [ra && ra.slug ? 'Requested employee: ' + String(ra.name || ra.slug).slice(0, 80) + ' (' + String(ra.slug).slice(0, 60) + ')' : '', rd ? 'Requested department: ' + rd.slice(0, 80) : '', method ? 'Routing: ' + method : ''].filter(Boolean).join('. ');\nout.prompt_text = out.instruction + (hint ? '\\n\\n[Command Center routing hint] ' + hint + '.' : '');",
    'Validate Event agent/routing rule');
  v.parameters.jsCode = c;

  // ---- the agent string of every callback = the slug the Inbox sent (already validated), signed exactly as sent (spec E6 rule 1)
  for (const short of ['Sign Callback — Running', 'Sign Callback — Completed', 'Sign Callback — Failed']) {
    const n = get(short);
    n.parameters.jsCode = swap(n.parameters.jsCode, "agent: 'nora-ai-csr'", 'agent: e.agent_slug', short);
  }
  // completed / needs_approval is never reported without real output and the execution id
  const sc = get('Sign Callback — Completed');
  sc.parameters.jsCode = swap(sc.parameters.jsCode, "if (fields.some(f => typeof f !== 'string') || !body.external_id)",
    "if (!String(body.output || '').trim() || !body.execution_id) throw new Error('Completed is never reported without output and execution_id');\nif (fields.some(f => typeof f !== 'string') || !body.external_id)", 'Sign Callback — Completed guard');
  // ---- recovery: callback contract v2 (names the run it recovers). The staging export still had the v1 recovery, which the Inbox refuses with
  // 401 missing_run_id once callback HMAC is on. The code below is the reviewed v2 recovery of Master_DRAFT_e61ebdc9_v2-recovery_fix1.json
  // (tests/n8n_recovery_v2.js 30/0), plus the stored agent slug.
  get('Sign Callback — Stuck Failed').parameters.jsCode = `// Recovery (callback contract v2): runs once for each stuck task and uses only that task. No event id and no execution/workflow ids, but it NAMES THE RUN it recovers
// (run_event_id = event_id of the newest registry row of the task, passed on by Find Stuck Tasks and Still Open). The run id is the tenth signed field, so it cannot be changed
// in transit; the Inbox answers 409 stale_run when it is not the task's current run. The agent is the slug the task was received with (registry). The body that Report sends
// and the signed text are both built from the one object "body". Text: 10 fields, same order as the Inbox (AiTaskSignature::callbackSigningString, v2).
const runId = String($input.item.json.run_event_id || '');
if (!/^[A-Za-z0-9._:-]{8,100}$/.test(runId)) throw new Error('Recovery cannot be signed: the run id of the task is missing or invalid');
const body = { agent: $input.item.json.agent_slug, external_id: $input.item.json.external_id, status: 'failed', error: 'The run stopped before finishing. Use Retry to run the task again.' };
const ts = String(Math.floor(Date.now() / 1000)); // taken on every pass, so each retry gets a new time and signature
const fields = ['v2-callback', ts, '', body.agent, body.external_id, body.status, body.execution_id ?? '', body.workflow_id ?? '', body.error, runId];
if (fields.some(f => typeof f !== 'string') || !body.external_id) throw new Error('Callback cannot be signed: a field is missing or not text');
return { json: { cb_body: body, cb_ts: ts, cb_run_id: runId, cb_sign_input: fields.join('\\n') } };`;
  get('Report Stuck Failed').parameters.headerParameters.parameters = [
    { name: 'X-Awan-Timestamp', value: '={{ $json.cb_ts }}' },
    { name: 'X-Awan-Callback-Signature', value: "={{ 'v2=' + $json.cb_hmac }}" },
    { name: 'X-Awan-Callback-Version', value: '2' },
    { name: 'X-Awan-Run-Event-Id', value: '={{ $json.cb_run_id }}' },
  ];
  get('Recovery Recorded').parameters.jsCode = `// 2xx = recorded; 409 = the Inbox refused it as stale_run / cancelled / approval pending: the answer is known too, so the row is closed and the NEWER run is never touched.
const c = Number($input.item.json.statusCode) || 0;
return { json: { external_id: $('Nora · Task · Still Open').item.json.external_id, known: (c >= 200 && c < 300) || c === 409 } };`;

  // ---- the registry remembers the identity of each task (recovery reports under the same slug)
  const reg = get('Register Event');
  reg.parameters.columns.value.agent_slug = '={{ $json.agent_slug }}';
  reg.parameters.columns.value.agent_department = '={{ $json.agent_department || \'\' }}';
  for (const id of ['agent_slug', 'agent_department'])
    reg.parameters.columns.schema.push({ id, displayName: id, required: false, defaultMatch: false, display: true, type: 'string', canBeUsedToMatch: true });
  get('Find Stuck Tasks').parameters.jsCode = `// Runs are cut off after 300 s, so a task still open after 15 minutes has lost its run. Only the newest row of each task counts.
const newest = new Map();
for (const r of $input.all().map(i => i.json)) if (r.external_id && (!newest.has(r.external_id) || Number(r.id) > Number(newest.get(r.external_id).id))) newest.set(r.external_id, r);
// Contract v2 needs the event id of the run that is recovered. A task whose NEWEST row has no valid event id, or no Nora identity, cannot be signed: it is skipped here
// (not recovered, not closed), so one bad row never stops the other tasks. The check comes after the newest-row selection and before the slice.
const ID = /^[A-Za-z0-9._:-]{8,100}$/;
return [...newest.values()].filter(r => Date.now() - Number(r.registered_at) > 900000 && typeof r.event_id === 'string' && ID.test(r.event_id) && ['nora-ai-master', 'nora-ai-csr'].includes(r.agent_slug))
  .slice(0, 50).map(r => ({ json: { external_id: r.external_id, state: r.state, run_event_id: r.event_id, agent_slug: r.agent_slug } }));`;
  const so = get('Still Open');
  so.parameters.jsCode = swap(so.parameters.jsCode, 'return { json: { external_id: t.external_id, open, known: open || ended } };',
    'return { json: { external_id: t.external_id, run_event_id: t.run_event_id, agent_slug: t.agent_slug, open, known: open || ended } };', 'Still Open');

  // ---- node notes: the staging instructions are replaced by the ones for this workflow (credential NAMES only, never values)
  const NOTES = {
    'Task Webhook': 'Credential "Nora Delivery Token" (Header Auth, name X-Awan-Delivery-Token, value = N8N_NORA_DELIVERY_TOKEN of the Inbox .env). Path ' + PATH + '.',
    'Nora Chat Model': 'Credential "Nora OpenAI" (the model provider key chosen by the owner).',
    'Compute HMAC': 'Credential "Nora Task HMAC" (secret = N8N_AI_TASKS_HMAC_KEY). HMAC-SHA256, hex. Without it every request is refused (503).',
    'Recovery Schedule': 'Every 2 hours: reports a task whose run was lost as failed (only while the Inbox still shows it open).',
  };
  for (const short of ['Report Running', 'Report Completed', 'Report Failed', 'Check Task Status', 'Report Stuck Failed'])
    NOTES[short] = 'Credential "Nora Callback Secret" (Header Auth, name X-Awan-Signature, value = N8N_NORA_TASK_SECRET). Never the shared WhatsApp Master / Hira credential.';
  for (const [short, text] of Object.entries(NOTES)) get(short).notes = text;
  for (const n of wf.nodes) if (/STAGING|DISABLED/.test(n.notes || '')) throw new Error('staging note left on ' + n.name);

  // ---- texts
  for (const short of ['Classify Running', 'Classify Completed', 'Classify Failed']) {
    const n = get(short);
    n.parameters.jsCode = swap(n.parameters.jsCode, "' - check the Header Auth credential (N8N_WEBHOOK_SECRET)'", "' - check the credential \"Nora Callback Secret\" (N8N_NORA_TASK_SECRET)'", short);
  }
  const fr = get('Failure Reason');
  fr.parameters.jsCode = swap(fr.parameters.jsCode, "reason = 'This workflow only runs nora-ai-csr (Customer Support); the task was routed to another employee';",
    "reason = 'This workflow only runs Nora AI Master (nora-ai-master, legacy nora-ai-csr); the task was routed to another employee';", 'Failure Reason');
  fr.parameters.jsCode = swap(fr.parameters.jsCode, "  // STAGING: the raw provider message is never forwarded (it can hold key fragments, instructions or customer text); only a fixed category is.\n", '', 'Failure Reason (obsolete staging comment)');
  const ai = get('Nora AI');
  ai.parameters.text = "={{ $json.prompt || $('Nora · Task · Validate Event').first().json.prompt_text }}";
  ai.parameters.options.systemMessage = swap(ai.parameters.options.systemMessage, 'You are Nora, the AI Customer Support Agent of Malik Solution.',
    'You are Nora AI Master, the central AI Workforce Manager of Malik Solution. Every new Command Center task reaches you first; a routing hint may name the employee or department the staff member had in mind. Plan the work and complete it yourself: delegation to other AI employees is not available yet, so do not claim that anyone else worked on it.', 'Nora AI system message');
  const note = wf.nodes.find((n) => n.type === 'n8n-nodes-base.stickyNote');
  note.parameters.content = `## ${WORKFLOW_NAME}
Separate workflow for Nora AI Master's Command Center tasks (built by scripts/build_nora_workforce.js from the reviewed staging export). It is not part of the WhatsApp Master workflow and shares no node, webhook, data table or credential with it.

**Webhook:** POST /webhook/${PATH} (Header Auth credential "Nora Delivery Token": X-Awan-Delivery-Token).
**Accepts:** agent nora-ai-master (AI Operations) or the legacy alias nora-ai-csr (Customer Support); routing selected, department, keyword or manual; a valid X-Awan-Task-Signature (credential "Nora Task HMAC", HMAC-SHA256 hex) not older than 300 s.
**Refused with HTTP 400:** Human Hira, any other employee, orchestrator/pending routing, wrong HMAC, old timestamp. Missing HMAC key: 503.
**Callbacks:** ${CALLBACK_URL} with credential "Nora Callback Secret" (X-Awan-Signature) and X-Awan-Callback-Signature; the agent is the slug the Inbox sent.
**State:** Data Table nora_ai_workforce_task_events (set its id in every Data Table node). Bottom row: recovery of tasks whose run was lost.
Import inactive. Activate only after the staging test plan in docs/NORA_AI_TASKS.md §S2 has passed.`;

  wf.name = WORKFLOW_NAME;
  wf.active = false;
  wf.tags = [];
  delete wf.id; delete wf.versionId; delete wf.meta; delete wf.pinData;
  return wf;
}

const serialize = (wf) => JSON.stringify(wf, null, 2) + '\n';

if (require.main === module) {
  const args = process.argv.slice(2);
  const check = args[0] === '--check';
  const file = (check ? args[1] : args[0]) || process.env.NORA_STAGING_EXPORT;
  const out = serialize(build(loadSource(file)));
  if (check) {
    const same = fs.existsSync(OUTPUT) && fs.readFileSync(OUTPUT, 'utf8') === out;
    console.log(same ? 'OK: docs/n8n/nora_ai_workforce_tasks.json equals a fresh build' : 'DIFFERS: rebuild docs/n8n/nora_ai_workforce_tasks.json');
    process.exit(same ? 0 : 1);
  }
  fs.writeFileSync(OUTPUT, out);
  console.log('wrote ' + path.relative(ROOT, OUTPUT) + ' (' + JSON.parse(out).nodes.length + ' nodes, sha256 ' + sha256(out) + ')');
}
module.exports = { build, loadSource, serialize, OUTPUT, PATH, SOURCE_SHA256, CRED, CALLBACK_URL };
