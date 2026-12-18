<?php /** @var bool $manage @var array $agents @var array $departments */
$ready = \App\Services\AiTaskCommandService::ready();
[$cs, $cv] = $ready ? \App\Services\AiTaskCommandService::config() : ['missing', 'Migration 027_ai_task_commands is not applied.'];
$cfg = ['ok' => $cs === 'ok', 'reason' => $cs === 'ok' ? '' : $cv];
$pool = $ready ? \App\Services\AiTaskCommandService::candidates() : [];
$depts = array_values(array_unique(array_filter(array_map(fn($a) => $a['department'] ?? '', $pool)))); sort($depts);
?>
<section class="ai-command-center" id="aiCommandCenter" aria-labelledby="aiCommandCenterTitle">
  <header class="ai-command-head">
    <div>
      <h2 id="aiCommandCenterTitle"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i> AI Employee Command Center</h2>
      <p>Give instructions to your AI team using text or voice.</p>
    </div>
    <?php if (!$ready): ?><span class="ai-command-ready-status is-off"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Setup needed: migration 027</span>
    <?php elseif (!$cfg['ok']): ?><span class="ai-command-ready-status is-warn" title="<?= e($cfg['reason']) ?>"><i class="fa-solid fa-plug-circle-xmark" aria-hidden="true"></i> Tasks queue; n8n not connected</span>
    <?php else: ?><span class="ai-command-ready-status"><i class="fa-solid fa-link" aria-hidden="true"></i> n8n webhook configured</span><?php endif; ?>
  </header>
  <?php if ($ready && !$cfg['ok']): ?>
  <div class="ai-command-banner is-warn" role="status">
    <i class="fa-solid fa-plug-circle-xmark" aria-hidden="true"></i>
    <div><b>n8n is not connected yet</b><p><?= preg_replace('/\b(N8N_[A-Z_]+)\b/', '<code>$1</code>', e($cfg['reason'])) ?> Tasks wait safely in the queue and are sent automatically once it is connected.</p></div>
  </div>
  <?php endif; ?>
  <div class="ai-command-work">
    <?php if ($manage): ?>
    <form class="ai-command-composer" id="aiCommandForm" novalidate>
      <div class="ai-command-composer-head">
        <span class="ai-command-composer-ic" aria-hidden="true"><i class="fa-solid fa-wand-magic-sparkles"></i></span>
        <div>
          <h3>New task</h3>
          <p>Write or dictate an instruction. It is saved, queued and sent to n8n, and shows <b>Completed</b> only after n8n returns a verified result.</p>
        </div>
      </div>
      <label for="aiCommandInstruction" class="ai-command-label">Task instruction <span class="text-muted">· or the transcript of your voice, which you can edit before sending</span></label>
      <div class="ai-command-input-wrap">
        <textarea id="aiCommandInstruction" name="instruction" class="form-control" rows="4" maxlength="3000" placeholder="Describe what you want your AI team to do..." data-command-instruction></textarea>
        <button type="button" class="ai-command-clear" data-command-clear aria-label="Clear instruction" title="Clear instruction"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        <button type="button" class="ai-command-mic" data-command-mic aria-label="Record a voice instruction" title="Record a voice instruction"><i class="fa-solid fa-microphone" aria-hidden="true"></i></button>
      </div>
      <div class="ai-command-voice" data-command-voice-note role="note">Checking what this browser supports for voice…</div>
      <div class="ai-command-recording" data-command-recording hidden>
        <span class="ai-command-recording-dot" aria-hidden="true"></span>
        <span><b data-command-recording-label>Recording</b> <time data-command-time>00:00</time></span>
        <button type="button" class="btn btn-sm btn-light" data-command-stop><i class="fa-solid fa-stop" aria-hidden="true"></i> Stop</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-command-cancel><i class="fa-solid fa-xmark" aria-hidden="true"></i> Cancel</button>
      </div>
      <div class="ai-command-preview" data-command-preview hidden>
        <audio controls preload="metadata" data-command-audio aria-label="Recorded voice instruction preview"></audio>
        <span><i class="fa-solid fa-file-waveform" aria-hidden="true"></i> Voice instruction ready</span>
        <button type="button" class="btn btn-sm btn-outline-primary" data-command-rerecord><i class="fa-solid fa-microphone" aria-hidden="true"></i> Re-record</button>
        <label class="ai-command-attach" data-command-attach-wrap hidden><input type="checkbox" data-command-attach> Also send the recording with the text</label>
        <button type="button" class="btn btn-sm btn-outline-danger" data-command-delete><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete</button>
      </div>
      <div class="ai-command-route">
        <label for="aiCommandAgent">Send to</label>
        <select id="aiCommandAgent" name="agent_id" class="form-select form-select-sm" data-command-agent>
          <option value="">Automatic — route by task</option>
          <?php foreach ($depts as $d): ?><option value="d:<?= e($d) ?>">Department · <?= e($d) ?></option><?php endforeach; ?>
          <?php foreach ($pool as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['name']) ?> — <?= e($a['role'] ?: $a['department']) ?></option><?php endforeach; ?>
        </select>
        <span class="ai-command-langwrap" data-command-lang-wrap hidden><label for="aiCommandLang">Speech language</label>
          <select id="aiCommandLang" class="form-select form-select-sm" data-command-lang aria-label="Speech recognition language"><option value="en-US">English (US)</option><option value="en-GB">English (UK)</option><option value="en-IN">English (India)</option><option value="ur-PK">Urdu (Pakistan)</option><option value="hi-IN">Hindi</option><option value="ar-SA">Arabic</option></select></span>
      </div>
      <div class="ai-command-footer">
        <div class="ai-command-hint"><span data-command-count>0 / 3000</span><span data-command-status role="status" aria-live="polite">Text or voice can be submitted.</span></div>
        <div class="ai-command-actions">
          <button type="button" class="btn btn-outline-secondary" data-command-draft title="Save without sending"><i class="fa-regular fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
          <button type="submit" class="btn btn-primary" id="aiCommandSend" data-command-send><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send Task</button>
        </div>
      </div>
    </form>
    <?php else: ?>
    <div class="ai-command-readonly"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><b>Command submission is restricted</b><p>Ask an automation manager to submit instructions to the AI Task Orchestrator.</p></div></div>
    <?php endif; ?>
    <section class="ai-command-activity" aria-labelledby="aiCommandActivityTitle">
      <header><div><span>Recent task activity</span><h3 id="aiCommandActivityTitle">Your latest submissions</h3></div><a href="<?= url($ready ? '/ai-employees/command-tasks' : '/ai-employees/tasks') ?>">View task board <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></header>
      <ol data-command-activity data-command-url="<?= url('/ai-employees/commands') ?>" data-command-agents="<?= e(json_encode(array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'department' => $a['department']], $pool))) ?>">
        <li class="ai-command-empty" data-command-empty><i class="fa-regular fa-paper-plane" aria-hidden="true"></i><b>No tasks yet</b><span>Tasks you send appear here with their live status.</span></li>
      </ol>
    </section>
  </div>
</section>
