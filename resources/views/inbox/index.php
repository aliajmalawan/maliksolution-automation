<?php
/** @var array $channels @var array $me @var int $openId */
view('layout/header', compact('title', 'active', 'fullHeight'));
?>
<div class="inbox" id="inbox" data-open="<?= (int)$openId ?>" data-filter="<?= e(input('filter', 'all')) ?>" data-channel="<?= (int)$activeChannel ?>" data-source="<?= e($source) ?>" data-me="<?= (int)$me['id'] ?>" <?php foreach ($caps as $k => $v): ?> data-<?= $k ?>="<?= $v ? 1 : 0 ?>"<?php endforeach; ?>>
  <!-- LEFT: filters, numbers, search -->
  <aside class="inbox-nav d-none d-xl-flex" aria-label="Filters">
    <div class="input-group input-group-sm mb-3">
      <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
      <input type="search" id="q" class="form-control" placeholder="Name or number" aria-label="Search by name or number" autocomplete="off">
    </div>
    <div class="nav-title">Conversations</div>
    <div id="filters" class="nav-filters">
      <button data-f="all"><i class="fa-solid fa-inbox"></i><span>All conversations</span><b data-cnt="all"></b></button>
      <button data-f="unread"><i class="fa-solid fa-envelope"></i><span>Unread</span><b data-cnt="unread" class="hot"></b></button>
      <button data-f="mine"><i class="fa-solid fa-user-check"></i><span>Assigned to me</span><b data-cnt="mine"></b></button>
      <button data-f="unassigned"><i class="fa-solid fa-user-clock"></i><span>Unassigned</span><b data-cnt="unassigned"></b></button>
      <button data-f="team"><i class="fa-solid fa-people-group"></i><span>My teams</span><b data-cnt="team"></b></button>
      <button data-f="followup"><i class="fa-solid fa-flag"></i><span>Follow-up</span><b data-cnt="followup"></b></button>
      <button data-f="closed"><i class="fa-solid fa-circle-check"></i><span>Resolved</span><b data-cnt="closed"></b></button>
    </div>
    <?php if ($sources): ?>
    <div class="nav-title mt-3">Lead source</div>
    <div id="srcList" class="nav-filters">
      <button data-src=""><i class="fa-solid fa-layer-group"></i><span>All sources</span></button>
      <?php foreach ($sources as $k => $n): ?><button data-src="<?= e($k) ?>" title="<?= (int)$n ?> imported lead(s)"><i class="fa-solid fa-cloud-arrow-down"></i><span><?= e(\App\Services\LeadImportService::label($k)) ?></span></button><?php endforeach; ?>
      <button data-src="direct"><i class="fa-brands fa-whatsapp"></i><span>Direct (WhatsApp)</span></button>
    </div>
    <?php endif; ?>
    <div class="nav-title mt-3">WhatsApp numbers</div>
    <div id="chanList" class="nav-filters">
      <button data-ch="0"><i class="fa-brands fa-whatsapp"></i><span>All numbers</span></button>
      <?php foreach ($channels as $c): ?>
        <button data-ch="<?= (int)$c['id'] ?>" title="<?= e($c['display_phone']) ?>"><span class="dot" style="background:<?= e($c['color']) ?>"></span><span><?= e($c['name']) ?></span><b data-chcnt="<?= (int)$c['id'] ?>" class="hot"></b></button>
      <?php endforeach; ?>
    </div>
  </aside>

  <!-- MIDDLE: conversation list -->
  <aside class="inbox-list">
    <div class="inbox-list-head d-xl-none">
      <div class="input-group input-group-sm mb-2">
        <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
        <input type="search" id="qM" class="form-control" placeholder="Name or number" aria-label="Search by name or number" autocomplete="off">
      </div>
      <div class="d-flex gap-2">
        <select id="filterSel" class="form-select form-select-sm" aria-label="Filter">
          <option value="all">All conversations</option><option value="unread">Unread</option><option value="mine">Assigned to me</option>
          <option value="unassigned">Unassigned</option><option value="team">My teams</option><option value="closed">Resolved</option>
        </select>
        <select id="channelSel" class="form-select form-select-sm" aria-label="WhatsApp number">
          <option value="0">All numbers</option>
          <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
        <?php if ($sources): ?><select id="sourceSel" class="form-select form-select-sm" aria-label="Lead source">
          <option value="">All sources</option>
          <?php foreach ($sources as $k => $n): ?><option value="<?= e($k) ?>"><?= e(\App\Services\LeadImportService::label($k)) ?></option><?php endforeach; ?>
          <option value="direct">Direct (WhatsApp)</option>
        </select><?php endif; ?>
      </div>
    </div>
    <div class="list-title d-none d-xl-flex"><span id="listTitle">All conversations</span><span class="text-muted small" id="listCount"></span></div>
    <div class="conv-items" id="convItems"><div class="text-center text-muted p-4 small">Loading…</div></div>
  </aside>
  <!-- thread -->
  <section class="chat" id="chat">
    <div class="chat-empty" id="chatEmpty"><i class="fa-brands fa-whatsapp display-3"></i><div class="mt-2 fw-semibold text-body">Select a conversation</div><div class="small">Pick a chat on the left to start replying.</div></div>
    <div class="d-none flex-column h-100" id="chatPane" style="display:none">
      <div class="chat-head">
        <div class="ch-row">
          <button class="btn btn-sm btn-light d-lg-none" id="backBtn" aria-label="Back to conversations"><i class="fa-solid fa-arrow-left"></i></button>
          <div class="avatar" id="hAvatar"></div>
          <div class="ch-title">
            <div class="text-truncate" id="hName"></div>
            <div class="ch-meta"><span id="hPhone"></span><span class="chip" id="hChannel"></span><span id="hChannelPhone"></span><span id="hWindow"></span><span class="badge text-bg-info d-none" id="hSource"></span></div>
          </div>
          <div class="ch-actions">
            <button class="btn btn-sm btn-outline-primary d-none" id="aiBtn"><i class="fa-solid fa-robot"></i> <span id="aiTxt"></span></button>
            <button class="btn btn-sm btn-primary d-none" id="claimBtn" title="Nobody owns this chat yet — take it"><i class="fa-solid fa-hand"></i> <span class="d-none d-md-inline">Take chat</span></button>
            <button class="btn btn-sm btn-success" id="resolveBtn" title="Mark resolved"><i class="fa-solid fa-circle-check"></i> <span class="d-none d-md-inline">Resolve</span></button>
            <button class="btn btn-sm btn-outline-success d-none" id="reopenBtn" title="Reopen conversation"><i class="fa-solid fa-rotate-left"></i> <span class="d-none d-md-inline">Reopen</span></button>
            <div class="dropdown" id="moreWrap">
              <button class="btn btn-sm btn-light ch-more" data-bs-toggle="dropdown" aria-label="More actions" aria-expanded="false" title="More actions"><i class="fa-solid fa-ellipsis-vertical"></i></button>
              <ul class="dropdown-menu dropdown-menu-end">
                <li><button class="dropdown-item" id="transferBtn" title="Transfer to another agent"><i class="fa-solid fa-right-left"></i> Transfer to agent</button></li>
                <li><button class="dropdown-item" id="historyBtn" title="Who owned this conversation, and when"><i class="fa-solid fa-clock-rotate-left"></i> Assignment history</button></li>
                <li><button class="dropdown-item d-none" id="workloadBtn" title="Open chats per agent and the unassigned queue"><i class="fa-solid fa-chart-simple"></i> Team workload</button></li>
                <li><button class="dropdown-item" id="followBtn" title="Mark for follow-up"><i class="fa-solid fa-flag"></i> <span id="followTxt">Follow-up</span></button></li>
                <li><button class="dropdown-item text-danger d-none" id="clearChatBtn" title="Clear all messages in this chat (the chat itself stays)"><i class="fa-solid fa-broom"></i> Clear chat</button></li>
              </ul>
            </div>
          </div>
        </div>
        <div class="ch-sub">
          <label class="ch-field" id="fTeam"><span>Team</span><select id="teamSel" class="form-select form-select-sm" aria-label="Team"></select></label>
          <label class="ch-field" id="fAssign"><span>Agent</span><select id="assignSel" class="form-select form-select-sm" aria-label="Assign to agent"></select></label>
          <label class="ch-field" id="fStatus"><span>Status</span><select id="statusSel" class="form-select form-select-sm" aria-label="Status">
            <option value="open">Open</option><option value="pending">Pending</option><option value="closed">Resolved</option>
          </select></label>
        </div>
      </div>
      <div class="chat-msgs" id="msgs"></div>
      <div class="window-closed d-none" id="windowBar">
        <i class="fa-solid fa-clock-rotate-left"></i>
        <span class="wc-text"><strong>24-hour reply window closed.</strong> <span id="windowSince"></span>WhatsApp only allows an approved template now.</span>
        <button class="btn btn-sm btn-success" id="tplBtn2" title="The 24-hour reply window is closed — only an approved template can be sent">Send template</button>
      </div>
      <div class="composer" id="composer">
        <div id="attachPreview" class="small mb-1 d-none"></div>
        <div class="emoji-pop d-none" id="emojiPop" role="dialog" aria-label="Emoji"></div>
        <div class="d-flex gap-2 align-items-end">
          <input type="file" id="fileInput" class="d-none" accept="image/jpeg,image/png,video/mp4,video/3gpp,audio/aac,audio/mp4,audio/mpeg,audio/amr,audio/ogg,application/pdf,text/plain,.doc,.docx,.xls,.xlsx,.ppt,.pptx">
          <button class="btn btn-light" id="emojiBtn" title="Emoji" type="button"><i class="fa-regular fa-face-smile"></i></button>
          <button class="btn btn-light" id="attachBtn" title="Attach image, document, audio or video" type="button"><i class="fa-solid fa-paperclip"></i></button>
          <button class="btn btn-light" id="tplBtn" title="Send template"><i class="fa-solid fa-file-lines"></i></button>
          <textarea id="text" class="form-control" rows="1" placeholder="Type a message (Enter to send, Shift+Enter for new line)"></textarea>
          <div class="btn-group">
            <button class="btn btn-success" id="sendBtn"><i class="fa-solid fa-paper-plane"></i></button>
            <button class="btn btn-warning" id="noteBtn" title="Save as internal note (customer does not see it)"><i class="fa-solid fa-note-sticky"></i></button>
          </div>
        </div>
      </div>
    </div>
  </section>
</div>

<!-- transfer modal -->
<div class="modal fade" id="transferModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Transfer conversation</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label">Transfer to</label><select id="transferAgent" class="form-select"></select></div>
    <div><label class="form-label">Note for the next agent <span class="text-muted small">(optional, internal)</span></label><textarea id="transferNote" class="form-control" rows="2" maxlength="1000"></textarea></div>
  </div>
  <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="transferGo">Transfer</button></div>
</div></div></div>

<!-- assignment history + workload modal (filled by inbox.js) -->
<div class="modal fade" id="infoModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="infoTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="infoBody"></div>
</div></div></div>

<!-- template modal -->
<div class="modal fade" id="tplModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Send template</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label">Template</label><select id="tplSel" class="form-select"></select>
      <div class="form-text" id="tplEmpty"></div></div>
    <div id="tplParams"></div>
    <div class="border rounded p-2 bg-light small" id="tplPreview" style="white-space:pre-wrap"></div>
  </div>
  <div class="modal-footer"><button class="btn btn-success" id="tplSend">Send</button></div>
</div></div></div>
<?php $scripts = ['inbox.js']; view('layout/footer', compact('scripts')); ?>
