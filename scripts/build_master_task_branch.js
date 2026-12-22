/**
 * TASK-ONLY build: adds the "AI EMPLOYEE TASK AUTOMATION" section to the fresh live Master export and changes NOTHING else.
 * Local files only: nothing contacts n8n, the Inbox, WhatsApp or any API. Same inputs => byte-identical output.
 *
 *   node scripts/build_master_task_branch.js ["path/to/Master export.json"]     (or env MASTER_EXPORT)
 *
 * Base:     storage/n8n-backups/Malik Solution - Master AI Automation.json, pinned by SHA-256 (the 22 Dec 2026 export of the live Master, 188 nodes).
 * Template: docs/n8n/nora_ai_task_orchestrator.json (the draft the section is derived from; its nodes are renamed "Nora · Task · …").
 * Output:   docs/n8n/malik_master_task_branch_integrated.json        full workflow (gitignored: contains the export's phone numbers and prompts)
 *           docs/n8n/malik_master_task_branch_nodes_integrated.json  only the new nodes + their connections, to paste into the open workflow
 *
 * What is added: 39 nodes (the 36 draft nodes + Register Event + Read Event Rows + 1 section sticky note) and 43 connections between them. Nothing existing is
 * edited: no node, parameter, credential, position, connection, webhook path, setting or trigger state. The one new webhook ships DISABLED.
 * Differences from the draft: Nora-only (explicit selection) validation, the 'nora_task_events' Data Table de-duplication, bounded retries, no static data.
 */
'use strict';
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const BACKUP = path.join(ROOT, 'storage', 'n8n-backups', 'Malik Solution - Master AI Automation.json');
const TASK_FILE = path.join(ROOT, 'docs', 'n8n', 'nora_ai_task_orchestrator.json');
const OUTPUT = path.join(ROOT, 'docs', 'n8n', 'malik_master_task_branch_integrated.json');
const NODES_OUTPUT = path.join(ROOT, 'docs', 'n8n', 'malik_master_task_branch_nodes_integrated.json');
const WORKFLOW_NAME = 'Malik Solution - Master AI Automation';
const SOURCE_NODES = 188;
/** The reviewed live export (22 Dec 2026). A newer export must be reviewed first, then this value changed on purpose. */
const SOURCE_SHA256 = 'd9133f8d7a879ab45f116b47bc60cffe82536891813328f9ff7cbdad15c07270';
const TASK_PREFIX = 'Nora · Task · ';
const TASK_WEBHOOK_PATH = 'awan-ai-tasks-nora';
const TASK_TABLE = { __rl: true, mode: 'id', value: 'REPLACE_WITH_NORA_TASK_EVENTS_TABLE_ID', cachedResultName: 'nora_task_events' };
const SECTION_TITLE = 'AI EMPLOYEE TASK AUTOMATION';

const NORA_TASK_PROMPT = `You are Nora, the AI Customer Support Agent of Malik Solution. You are working on an internal Command Center task written by a staff member. Return the result as plain text for that staff member.
You cannot send messages to customers, change records or run actions: never say you did. Do not invent prices, policies, features, dates or commitments; say what information is missing instead. Never include passwords, tokens or keys.`;

const clone = (v) => JSON.parse(JSON.stringify(v));
const sha = (buf) => crypto.createHash('sha256').update(buf).digest('hex');

/** Reads and verifies the pinned export. Any other file is refused. */
const cliFile = () => (process.argv[2] && !process.argv[2].startsWith('--') ? process.argv[2] : null);
function loadSource(file = cliFile() || process.env.MASTER_EXPORT || BACKUP) {
  if (!fs.existsSync(file)) throw new Error('Master export not found: ' + file);
  const bytes = fs.readFileSync(file);
  const hash = sha(bytes);
  if (hash !== SOURCE_SHA256) throw new Error(`Refused: ${file} has sha256 ${hash.slice(0, 12)}…, the reviewed live export is ${SOURCE_SHA256.slice(0, 12)}…. Review the new export, then change SOURCE_SHA256 on purpose.`);
  const wf = JSON.parse(bytes.toString('utf8'));
  if (wf.name !== WORKFLOW_NAME || wf.nodes.length !== SOURCE_NODES) throw new Error('Pinned file is not the expected workflow: ' + file);
  return { file, wf, hash };
}

/** Replaces exactly one occurrence, or fails. */
function patchCode(node, find, replacement) {
  const parts = node.parameters.jsCode.split(find);
  if (parts.length !== 2) throw new Error('Cannot patch ' + node.name + ' (expected text not found exactly once)');
  node.parameters.jsCode = parts.join(replacement);
}

function build(source, task = JSON.parse(fs.readFileSync(TASK_FILE, 'utf8'))) {
  const wf = clone(source);
  const byName = new Map(wf.nodes.map((n) => [n.name, n]));
  const ids = new Set(wf.nodes.map((n) => n.id));
  if (wf.nodes.some((n) => n.name.startsWith('Nora'))) throw new Error('Source already contains Nora nodes.');
  if (wf.nodes.some((n) => n.parameters && n.parameters.path === TASK_WEBHOOK_PATH)) throw new Error('Source already uses the webhook path ' + TASK_WEBHOOK_PATH);
  const need = (name) => { const n = byName.get(name); if (!n) throw new Error('Source workflow has no node: ' + name); return n; };
  const headerAuth = clone(need('Inbox Webhook').credentials);   // the existing "Header Auth account" (header X-Awan-Signature)
  const openAi = clone(need('Agent Model').credentials);
  const model = clone(need('Agent Model').parameters.model);
  const added = [];
  const add = (node) => {
    if (byName.has(node.name)) throw new Error('Duplicate node name: ' + node.name);
    if (ids.has(node.id)) throw new Error('Duplicate node id: ' + node.id);
    wf.nodes.push(node); byName.set(node.name, node); ids.add(node.id); added.push(node);
  };
  const newConnections = {};
  const link = (from, to, out = 0, type = 'main') => {
    if (!from.startsWith(TASK_PREFIX) || !to.startsWith(TASK_PREFIX)) throw new Error('A new connection must stay inside the task section: ' + from + ' -> ' + to);
    const lists = ((newConnections[from] ||= {})[type] ||= []);
    while (lists.length <= out) lists.push([]);
    lists[out].push({ node: to, type, index: 0 });
  };

  const rename = (name) => TASK_PREFIX + name;
  const rewrite = (value) => {
    if (typeof value === 'string') return task.nodes.reduce((s, n) => s.split(`$('${n.name}')`).join(`$('${rename(n.name)}')`), value);
    if (Array.isArray(value)) return value.map(rewrite);
    if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, rewrite(v)]));
    return value;
  };
  // new nodes go below everything that exists
  const maxY = Math.max(...wf.nodes.map((n) => n.position[1]));
  const minTaskY = Math.min(...task.nodes.map((n) => n.position[1]));
  const minTaskX = Math.min(...task.nodes.map((n) => n.position[0]));
  const maxTaskX = Math.max(...task.nodes.map((n) => n.position[0]));
  const maxTaskY = Math.max(...task.nodes.map((n) => n.position[1]));
  const dy = maxY + 900 - minTaskY;
  const DEDUP = 'Deduplicate Event ID';

  for (const original of task.nodes) {
    const node = rewrite(clone(original));
    node.name = rename(original.name);
    node.id = 'nora-task-' + original.id.replace(/-+$/, '');
    node.position = [original.position[0], original.position[1] + dy];
    if (node.credentials?.httpHeaderAuth) node.credentials = clone(headerAuth);
    const p = node.parameters;
    if (original.name === 'Task Webhook') {
      if (p.path !== TASK_WEBHOOK_PATH) throw new Error('Unexpected task webhook path in the template');
      node.disabled = true;
      node.webhookId = [8, 4, 4, 4, 12].reduce((acc, len) => { const h = crypto.createHash('sha1').update('awan-ai-tasks-nora-master').digest('hex'); const at = acc.n; acc.n += len; acc.parts.push(h.slice(at, at + len)); return acc; }, { n: 0, parts: [] }).parts.join('-');
      node.notes = 'DISABLED. The Inbox does not send tasks here until N8N_AI_TASKS_WEBHOOK_URL is set. Enable only after the staging test and the nora_task_events Data Table exist.';
    }
    if (original.name === 'Validate Event') {
      // Nora only, and only when an administrator selected her explicitly. Anything else is refused with HTTP 400 (the Inbox treats a 4xx as a permanent refusal and marks the task Failed, no retry).
      patchCode(node, 'return { json: out };', [
        "// Only an explicit choice of nora-ai-csr is run here. Human Hira (hira-csr-agent), every other employee, a task without an employee and a candidate picked automatically",
        "// (routing.method other than 'selected') are refused BEFORE anything is accepted, registered or run.",
        "if (!out.nora) return bad('unsupported agent: this workflow only runs nora-ai-csr');",
        "if (b.event_type === 'ai.task.created' && !(b.routing && b.routing.method === 'selected')) return bad('unsupported routing: only an explicitly selected employee is run');",
        'return { json: out };',
      ].join('\n'));
    }
    if (original.name === DEDUP) {
      p.mode = 'runOnceForAllItems';
      p.jsCode = [
        '// Insert-then-read-back on the nora_task_events table: the earliest row for an event id owns it. No workflow static data.',
        "const ev = $('" + rename('Validate Event') + "').first().json;",
        '// Read Event Rows returns every row of this event; the first one inserted (lowest id) is the owner.',
        "const rows = $input.all().map(i => i.json).filter(r => r && r.event_id === ev.event_id).sort((a, b) => Number(a.id) - Number(b.id));",
        'const duplicate = !(rows.length && String(rows[0].execution_id) === String($execution.id));',
        'return [{ json: { ...ev, duplicate } }];',
      ].join('\n');
    }
    if (original.name.startsWith('Classify ')) {
      const bounded = p.jsCode.replace('MAX = 5;', 'MAX = 3;').replace("const PHASE = 'running', MAX = 3;", "const PHASE = 'running', MAX = 2;");
      if (bounded === p.jsCode) throw new Error('Retry limit not found in ' + original.name);
      p.jsCode = bounded;
    }
    if (original.name === 'Nora AI') p.options.systemMessage = NORA_TASK_PROMPT;
    if (original.name === 'Nora Chat Model') {
      node.typeVersion = 1.3; node.credentials = clone(openAi);
      node.parameters = { model: clone(model), builtInTools: {}, options: { timeout: 60000, maxRetries: 0 } };
    }
    add(node);
  }
  const dedup = task.nodes.find((n) => n.name === DEDUP);
  add({
    parameters: { dataTableId: clone(TASK_TABLE), columns: { mappingMode: 'defineBelow', value: { event_id: '={{ $json.event_id }}', execution_id: '={{ $execution.id }}' }, matchingColumns: [], schema: [] }, options: {} },
    id: 'nora-task-register-event', name: rename('Register Event'), type: 'n8n-nodes-base.dataTable', typeVersion: 1.1, position: [dedup.position[0] - 240, dedup.position[1] + dy],
  });
  add({
    parameters: { operation: 'get', dataTableId: clone(TASK_TABLE), matchType: 'allConditions',
      filters: { conditions: [{ keyName: 'event_id', keyValue: "={{ $('" + rename('Validate Event') + "').first().json.event_id }}" }] }, returnAll: true },
    id: 'nora-task-read-event', name: rename('Read Event Rows'), type: 'n8n-nodes-base.dataTable', typeVersion: 1.1, position: [dedup.position[0] - 120, dedup.position[1] + dy], alwaysOutputData: true, executeOnce: true,
  });
  add({
    parameters: { content: `## ${SECTION_TITLE}\nCommand Center tasks → Nora AI (nora-ai-csr) only.\n\n**Webhook \`${TASK_WEBHOOK_PATH}\` is DISABLED.** Separate from the WhatsApp flow above: no connection to any customer node, own Header Auth, own validation, own de-duplication (Data Table \`nora_task_events\`), own callbacks to /api/n8n/agent-task.\nRefused with HTTP 400: Human Hira, any other employee, unassigned tasks, automatically chosen candidates.\n**Not implemented:** resuming a task after approval (the decision event is only acknowledged) and a timeout for a task stuck in Running.`,
      height: maxTaskY - minTaskY + 460, width: maxTaskX - minTaskX + 700, color: 4 },
    id: 'nora-task-section-note', name: SECTION_TITLE, type: 'n8n-nodes-base.stickyNote', typeVersion: 1, position: [minTaskX - 260, minTaskY + dy - 220],
  });

  for (const [from, types] of Object.entries(task.connections)) {
    for (const [type, outputs] of Object.entries(types)) {
      outputs.forEach((targets, out) => (targets || []).forEach((t) => {
        const to = t.node === DEDUP ? 'Register Event' : t.node; // Event Valid? -> Register -> Read -> Deduplicate
        link(rename(from), rename(to), out, type);
      }));
    }
  }
  link(rename('Register Event'), rename('Read Event Rows'));
  link(rename('Read Event Rows'), rename(DEDUP));
  for (const [from, v] of Object.entries(newConnections)) { if (wf.connections[from]) throw new Error('Connection source already exists: ' + from); wf.connections[from] = v; }
  wf.active = false; // importing must never switch anything on by itself
  return { wf, added, newConnections };
}

/** Only the new nodes and their connections, for pasting into the open workflow. */
const snippet = (built) => ({ nodes: clone(built.added), connections: clone(built.newConnections), pinData: {}, meta: { note: 'AI EMPLOYEE TASK AUTOMATION section only. Webhook node is disabled.' } });
const serialize = (wf) => JSON.stringify(wf, null, 2) + '\n';

module.exports = { build, loadSource, snippet, serialize, sha, clone, BACKUP, OUTPUT, NODES_OUTPUT, TASK_FILE, TASK_PREFIX, TASK_WEBHOOK_PATH, SOURCE_SHA256, SOURCE_NODES, SECTION_TITLE };

if (require.main === module) {
  const { file, wf: source, hash } = loadSource();
  const built = build(source);
  const out = serialize(built.wf), nodes = serialize(snippet(built));
  fs.writeFileSync(OUTPUT, out); fs.writeFileSync(NODES_OUTPUT, nodes);
  console.log('base       :', file, '\n           sha256', hash, `(${source.nodes.length} nodes)`);
  console.log('added      :', built.added.length, 'nodes,', Object.values(built.newConnections).reduce((s, t) => s + Object.values(t).reduce((q, o) => q + o.reduce((r, a) => r + a.length, 0), 0), 0), 'connections');
  console.log('output     :', OUTPUT, '\n           sha256', sha(Buffer.from(out)));
  console.log('nodes only :', NODES_OUTPUT, '\n           sha256', sha(Buffer.from(nodes)));
}
