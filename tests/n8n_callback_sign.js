/**
 * Builds the n8n → Inbox callbacks the way the planned n8n nodes will (docs/n8n/HMAC_CALLBACK_CONTRACT.md): one Code node builds the body and the signing
 * text from ONE object, the Crypto node computes HMAC-SHA256 HEX over it. Used by tests/ai_task_commands.php so PHP verifies what independent JavaScript signed.
 * The Crypto node itself is emulated with node:crypto (no n8n access). Input JSON on stdin (never argv): {key, ts, items:[{kind, external_id, event_id, output, error, execution_id, workflow_id, needs_approval}]}
 * Output: JSON array of {kind, headers:{...}, body:{...}, sign_input}. Nothing is printed to stderr; the key is never echoed.
 */
'use strict';
const crypto = require('crypto');

// ---- the four Code-node bodies (what goes into the n8n "Sign Callback · …" nodes) --------------------------------------------------------------------
const build = {
  running: (ev) => ({ body: { agent: 'nora-ai-csr', external_id: ev.external_id, status: 'running' }, text: '' }),
  completed: (ev) => { const body = { agent: 'nora-ai-csr', external_id: ev.external_id, status: ev.needs_approval ? 'needs_approval' : 'completed', output: ev.output, execution_id: String(ev.execution_id), workflow_id: String(ev.workflow_id) }; return { body, text: body.output }; },
  failed: (ev) => { const body = { agent: 'nora-ai-csr', external_id: ev.external_id, status: 'failed', error: ev.error, execution_id: String(ev.execution_id), workflow_id: String(ev.workflow_id) }; return { body, text: body.error }; },
  stuck: (ev) => { const body = { agent: 'nora-ai-csr', external_id: ev.external_id, status: 'failed', error: ev.error }; return { body, text: body.error }; },   // recovery path: no event id, no execution/workflow id
};

function sign(ev, key, ts) {
  const { body, text } = build[ev.kind](ev);
  const event_id = ev.kind === 'stuck' ? '' : String(ev.event_id || '');
  // Contract v2 (recovery only): a stuck item that names the run it recovers (run_event_id) is signed as v2 = the 9 fields + the run id, tag v2-callback, prefix v2=.
  // A stuck item WITHOUT run_event_id is the old v1 recovery callback (the tests use it to prove that it is refused now).
  const v2 = ev.kind === 'stuck' && typeof ev.run_event_id === 'string';
  const fields = [v2 ? 'v2-callback' : 'v1-callback', ts, event_id, body.agent, body.external_id, body.status, body.execution_id || '', body.workflow_id || '', text ?? ''];
  if (v2) fields.push(ev.run_event_id);
  const sign_input = fields.join('\n');
  const hmac = crypto.createHmac('sha256', key).update(sign_input, 'utf8').digest('hex');      // Crypto node: SHA256, HEX
  const headers = { 'X-Awan-Timestamp': ts, 'X-Awan-Callback-Signature': (v2 ? 'v2=' : 'v1=') + hmac };
  if (event_id !== '') headers['X-Awan-Event-Id'] = event_id;
  if (v2) { headers['X-Awan-Callback-Version'] = '2'; headers['X-Awan-Run-Event-Id'] = ev.run_event_id; }
  return { kind: ev.kind, headers, body, sign_input };
}

let raw = '';
process.stdin.on('data', (d) => (raw += d)).on('end', () => {
  const inp = JSON.parse(raw);
  process.stdout.write(JSON.stringify(inp.items.map((ev) => sign(ev, inp.key, String(inp.ts)))));
});
