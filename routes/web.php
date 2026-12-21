<?php
use App\Controllers\{AuthController, DashboardController, ChatController, N8nController, ContactController, ChannelController, AgentController, TemplateController,
    ReportController, AutomationController, LogController, SystemController, ApiController, IntegrationController, AiAgentController, AiTaskCommandController, CsrAgentController, RulesAssistantController, HandoverController};
use App\Middleware\{AuthMiddleware, PermissionMiddleware};

$auth = [AuthMiddleware::class];
/** Signed in AND holding the permission(s) (any-of when separated by "|"). See App\Models\Permissions. */
$perm = fn(string $p) => [AuthMiddleware::class, [PermissionMiddleware::class, $p]];

// [method, path, [Controller, action], middleware[]]
return [
    // public: sign-in and first-run setup (setup only works while no Super Admin exists)
    ['GET',  '/login',  [AuthController::class, 'index']],
    ['POST', '/login',  [AuthController::class, 'login']],
    ['GET',  '/setup',  [AuthController::class, 'setupForm']],
    ['POST', '/setup',  [AuthController::class, 'setupSave']],
    ['POST', '/logout', [AuthController::class, 'logout']],

    // my account
    ['GET',  '/settings',          [AuthController::class, 'settings'], $auth],
    ['POST', '/settings/password', [AuthController::class, 'password'], $auth],

    ['GET',  '/', [DashboardController::class, 'index'], $auth],
    ['POST', '/dashboard/n8n-secret', [DashboardController::class, 'revealN8nSecret'], $auth],   // Super Admin check inside; CSRF via global middleware

    // WhatsApp numbers
    ['GET',  '/channels',           [ChannelController::class, 'index'],     $perm('channels.view')],
    ['POST', '/channels',           [ChannelController::class, 'store'],     $perm('credentials.manage')],
    ['POST', '/channels/update',    [ChannelController::class, 'update'],    $perm('channels.manage')],
    ['POST', '/channels/delete',    [ChannelController::class, 'delete'],    $perm('credentials.manage')],
    ['POST', '/channels/subscribe', [ChannelController::class, 'subscribe'], $perm('channels.manage')],
    ['POST', '/channels/subscribe-all', [ChannelController::class, 'subscribeAll'], $perm('channels.manage')],
    ['POST', '/channels/test',      [ChannelController::class, 'test'],      $perm('channels.manage')],
    ['POST', '/channels/validate',  [ChannelController::class, 'validateCredentials'], $perm('credentials.manage')],
    ['POST', '/channels/default',   [ChannelController::class, 'makeDefault'], $perm('channels.manage')],
    ['POST', '/channels/verify-token', [ChannelController::class, 'revealVerifyToken'], $perm('channels.view')],   // Super Admin check inside; CSRF via global middleware
    ['POST', '/channels/app-secret', [ChannelController::class, 'revealAppSecret'], $perm('credentials.manage')],   // Super Admin check inside; CSRF via global middleware
    ['POST', '/channels/access-token', [ChannelController::class, 'revealAccessToken'], $perm('credentials.manage')],   // Super Admin check inside; CSRF via global middleware
    ['GET',  '/channels/n8n',        [ChannelController::class, 'n8nInspect'], $perm('credentials.manage')],
    ['POST', '/channels/n8n-sync',   [ChannelController::class, 'n8nSync'],    $perm('credentials.manage')],
    ['POST', '/channels/automation', [ChannelController::class, 'setAutomation'], $perm('channels.manage')],

    // users, teams, roles
    ['GET',  '/agents',        [AgentController::class, 'index'],      $perm('users.manage|teams.manage|permissions.manage')],
    ['POST', '/agents',        [AgentController::class, 'store'],      $perm('users.manage')],
    ['POST', '/agents/update', [AgentController::class, 'update'],     $perm('users.manage')],
    ['POST', '/agents/toggle', [AgentController::class, 'toggle'],     $perm('users.manage')],
    ['POST', '/agents/delete', [AgentController::class, 'delete'],     $perm('users.manage')],
    ['GET',  '/agents/password-status', [AgentController::class, 'passwordStatus'], $perm('users.manage')],
    ['POST', '/agents/reset-password', [AgentController::class, 'resetPassword'], $perm('users.manage')],
    ['POST', '/teams',         [AgentController::class, 'teamStore'],  $perm('teams.manage')],
    ['POST', '/teams/update',  [AgentController::class, 'teamUpdate'], $perm('teams.manage')],
    ['POST', '/teams/delete',  [AgentController::class, 'teamDelete'], $perm('teams.manage')],
    ['POST', '/roles',         [AgentController::class, 'rolesSave'],  $perm('permissions.manage')],
    ['POST', '/roles/reset',   [AgentController::class, 'rolesReset'], $perm('permissions.manage')],

    // reports
    ['GET',  '/reports', [ReportController::class, 'index'], $perm('reports.view')],

    // automation
    ['GET',  '/automation',              [AutomationController::class, 'index'],      $perm('automation.manage')],
    ['POST', '/automation',              [AutomationController::class, 'save'],       $perm('automation.manage')],
    ['POST', '/automation/ai',           [AutomationController::class, 'aiSwitch'],   $perm('automation.manage')],
    ['POST', '/automation/rules',        [AutomationController::class, 'ruleStore'],  $perm('automation.manage')],
    ['POST', '/automation/rules/toggle', [AutomationController::class, 'ruleToggle'], $perm('automation.manage')],
    ['POST', '/automation/rules/delete', [AutomationController::class, 'ruleDelete'], $perm('automation.manage')],
    ['GET',  '/automation/rules',        [RulesAssistantController::class, 'index'],  $perm('automation.manage')],
    ['POST', '/automation/rules/save',   [RulesAssistantController::class, 'save'],   $perm('automation.manage')],
    ['POST', '/automation/rules/channels', [RulesAssistantController::class, 'channels'], $perm('automation.manage')],
    ['POST', '/automation/rules/enable', [RulesAssistantController::class, 'toggle'], $perm('automation.manage')],
    ['POST', '/automation/rules/remove', [RulesAssistantController::class, 'delete'], $perm('automation.manage')],
    ['POST', '/automation/rules/hours',  [RulesAssistantController::class, 'hours'],  $perm('automation.manage')],
    ['POST', '/automation/rules/test',   [RulesAssistantController::class, 'test'],   $perm('automation.manage')],

    // integrations (EduPortal): credentials are write-only; every action needs the credentials permission
    ['GET',  '/integrations',                      [IntegrationController::class, 'index'],               $perm('credentials.manage')],
    // AI Employees (dashboard of the AI team)
    ['GET',  '/ai-employees',          [AiAgentController::class, 'index'],   $perm('reports.view|automation.manage')],
    ['GET',  '/ai-employees/csr',            [CsrAgentController::class, 'index'],   $perm('automation.manage')],
    ['POST', '/ai-employees/csr/knowledge',  [CsrAgentController::class, 'save'],    $perm('automation.manage')],
    ['POST', '/ai-employees/csr/approve',    [CsrAgentController::class, 'approve'], $perm('automation.manage')],
    ['POST', '/ai-employees/csr/archive',    [CsrAgentController::class, 'archive'], $perm('automation.manage')],
    ['POST', '/ai-employees/csr/starter',    [CsrAgentController::class, 'starter'], $perm('automation.manage')],
    ['GET',  '/handover',         [HandoverController::class, 'index'],  $perm('conversations.reply|conversations.assign|agents.monitor')],
    ['POST', '/handover/claim',   [HandoverController::class, 'claim'],  $perm('conversations.reply')],
    ['POST', '/handover/settings', [HandoverController::class, 'settings'], $perm('automation.manage')],   // preferred agent + SLA minutes
    ['POST', '/handover/resume',  [HandoverController::class, 'resume'], $perm('conversations.reply|agents.monitor|automation.manage')],
    ['GET',  '/ai-employees/stats',    [AiAgentController::class, 'stats'],   $perm('reports.view|automation.manage')],
    ['GET',  '/ai-employees/view',     [AiAgentController::class, 'show'],    $perm('reports.view|automation.manage')],
    ['GET',  '/ai-employees/task',     [AiAgentController::class, 'task'],    $perm('reports.view|automation.manage')],
    ['GET',  '/ai-employees/department', [AiAgentController::class, 'department'], $perm('reports.view|automation.manage')],
    ['GET',  '/ai-employees/tasks',    [AiAgentController::class, 'tasks'],   $perm('reports.view|automation.manage')],
    ['POST', '/ai-employees/command',        [AiTaskCommandController::class, 'submit'],    $perm('automation.manage')],
    ['GET',  '/ai-employees/command-tasks',      [AiTaskCommandController::class, 'board'], $perm('automation.manage')],
    ['GET',  '/ai-employees/command-tasks/view', [AiTaskCommandController::class, 'show'],  $perm('automation.manage')],
    ['GET',  '/ai-employees/commands',       [AiTaskCommandController::class, 'list'],      $perm('reports.view|automation.manage')],
    ['POST', '/ai-employees/command/cancel', [AiTaskCommandController::class, 'cancel'],    $perm('automation.manage')],
    ['POST', '/ai-employees/command/decide', [AiTaskCommandController::class, 'decide'],    $perm('automation.manage')],
    ['POST', '/ai-employees/command/assign', [AiTaskCommandController::class, 'assign'],    $perm('automation.manage')],
    ['POST', '/ai-employees/command/retry',  [AiTaskCommandController::class, 'retry'],     $perm('automation.manage')],
    ['POST', '/ai-employees/command/submit', [AiTaskCommandController::class, 'sendDraft'], $perm('automation.manage')],
    ['POST', '/ai-employees/install',  [AiAgentController::class, 'install'], $perm('system.manage')],
    ['POST', '/ai-employees/save',     [AiAgentController::class, 'save'],    $perm('automation.manage')],
    ['POST', '/ai-employees/toggle',   [AiAgentController::class, 'toggle'],  $perm('automation.manage')],
    ['POST', '/ai-employees/delete',   [AiAgentController::class, 'delete'],  $perm('automation.manage')],
    ['POST', '/ai-employees/decide',   [AiAgentController::class, 'decide'],  $perm('automation.manage')],
    ['GET',  '/integrations/n8n',                  [IntegrationController::class, 'n8n'],                 $perm('credentials.manage')],
    ['POST', '/integrations/n8n/connection',       [IntegrationController::class, 'saveN8nConnection'],   $perm('credentials.manage')],   // Super Admin check inside
    ['GET',  '/integrations/whatsapp',             [IntegrationController::class, 'whatsapp'],            $perm('channels.view')],
    ['POST', '/integrations/whatsapp/app-id',      [IntegrationController::class, 'saveMetaAppId'],       $perm('credentials.manage')],
    ['POST', '/integrations/whatsapp/fallback',    [IntegrationController::class, 'saveFallbackTemplates'], $perm('credentials.manage')],
    ['POST', '/integrations/whatsapp/commands',    [IntegrationController::class, 'saveCommandNumbers'],  $perm('credentials.manage')],
    ['GET',  '/integrations/eduportal',            [IntegrationController::class, 'eduportal'],           $perm('credentials.manage')],
    ['POST', '/integrations/eduportal',            [IntegrationController::class, 'eduportalSave'],       $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/test',       [IntegrationController::class, 'eduportalTest'],       $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/sync',       [IntegrationController::class, 'eduportalSync'],       $perm('credentials.manage')],
    ['GET',  '/integrations/eduportal/import/status', [IntegrationController::class, 'importStatus'],     $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/dryrun',       [IntegrationController::class, 'dryRun'],           $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/import/start',  [IntegrationController::class, 'importStart'],      $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/import/step',   [IntegrationController::class, 'importStep'],       $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/webhook/retry', [IntegrationController::class, 'webhookRetry'],  $perm('credentials.manage')],
    ['POST', '/integrations/eduportal/lead',       [IntegrationController::class, 'eduportalLead'],       $perm('credentials.manage')],
    ['GET',  '/integrations/eduportal/dashboard',  [IntegrationController::class, 'dashboard'],           $perm('credentials.manage')],
    ['GET',  '/integrations/eduportal/logs',       [IntegrationController::class, 'logs'],                $perm('credentials.manage')],
    ['GET',  '/integrations/eduportal/automation', [IntegrationController::class, 'automation'],     $perm('automation.manage')],
    ['POST', '/integrations/eduportal/automation', [IntegrationController::class, 'automationSave'], $perm('automation.manage')],
    ['POST', '/integrations/eduportal/handover',   [IntegrationController::class, 'handover'],         $perm('conversations.assign')],
    ['POST', '/integrations/eduportal/disconnect', [IntegrationController::class, 'eduportalDisconnect'], $perm('credentials.manage')],

    // logs + system
    ['GET',  '/logs/api',            [LogController::class, 'api'],            $perm('logs.view')],
    ['GET',  '/logs/webhooks',       [LogController::class, 'webhooks'],       $perm('logs.view')],
    ['POST', '/logs/webhooks/retry', [LogController::class, 'retryWebhook'],   $perm('system.manage')],
    ['GET',  '/logs/audit',          [LogController::class, 'audit'],          $perm('logs.view')],
    ['GET',  '/system',              [SystemController::class, 'index'],       $perm('system.manage')],
    ['GET',  '/branding/logo',       [SystemController::class, 'logo']],
    ['POST', '/system',              [SystemController::class, 'save'],        $perm('system.manage')],
    ['POST', '/system/retry-failed', [SystemController::class, 'retryFailed'], $perm('system.manage')],

    // top bar API (every result is scoped to what the user may see)
    ['GET',  '/api/search',         [ApiController::class, 'search'],        $auth],
    ['GET',  '/api/notifications',  [ApiController::class, 'notifications'], $auth],
    ['POST', '/api/presence',       [ApiController::class, 'presence'],      $auth],
    ['POST', '/api/active-channel', [ApiController::class, 'activeChannel'], $auth],

    // inbox
    ['GET',  '/inbox',             [ChatController::class, 'index'],        $auth],
    ['GET',  '/api/conversations', [ChatController::class, 'conversations'], $auth],
    ['GET',  '/api/unread',        [ChatController::class, 'unread'],        $auth],
    ['GET',  '/api/messages',      [ChatController::class, 'messages'],      $auth],
    ['GET',  '/api/statuses',      [ChatController::class, 'statuses'],      $auth],
    ['POST', '/api/conversations/delete', [ChatController::class, 'deleteConversation'], $auth],
    ['POST', '/api/conversations/clear', [ChatController::class, 'clearMessages'], $auth],
    ['POST', '/api/ai/pause',  [ChatController::class, 'pauseAi'],  $perm('conversations.reply')],
    ['POST', '/api/ai/resume', [ChatController::class, 'resumeAi'], $perm('conversations.reply')],
    ['POST', '/api/n8n/reply', [N8nController::class, 'reply']],   // machine endpoint: Header Auth, no session/CSRF (see index.php)
    ['POST', '/api/n8n/action', [N8nController::class, 'action']],
    ['GET',  '/api/n8n/command-audio', [AiTaskCommandController::class, 'audio']],  // machine endpoint: short-lived HMAC-signed link, no session
    ['POST', '/api/n8n/agent-task', [N8nController::class, 'agentTask']], // machine endpoint: Header Auth, AI employees report tasks / progress / approvals // machine endpoint: Header Auth, owner/admin actions from n8n (templates, …)
    ['GET',  '/api/templates',     [ChatController::class, 'templates'],     $perm('conversations.reply')],
    ['GET',  '/api/agents',        [ChatController::class, 'agents'],        $perm('conversations.assign')],
    ['POST', '/api/send',          [ChatController::class, 'send'],          $perm('conversations.reply')],
    ['POST', '/api/send-media',    [ChatController::class, 'sendMedia'],     $perm('conversations.attach')],
    ['POST', '/api/send-template', [ChatController::class, 'sendTemplate'],  $perm('conversations.reply')],
    ['POST', '/api/start',         [ChatController::class, 'start'],         $perm('conversations.reply')],
    ['POST', '/api/note',          [ChatController::class, 'note'],          $perm('conversations.note')],
    ['POST', '/api/assign',        [ChatController::class, 'assign'],        $perm('conversations.assign')],
    ['POST', '/api/claim',         [ChatController::class, 'claim'],         $perm('conversations.reply')],      // take an unassigned chat for yourself
    ['GET',  '/api/assignments',   [ChatController::class, 'assignments'],   $auth],                             // history; conversation scope is checked inside
    ['GET',  '/api/workload',      [ChatController::class, 'workload'],      $perm('conversations.assign|agents.monitor')],
    ['POST', '/api/status',        [ChatController::class, 'setStatus'],     $perm('conversations.resolve')],
    ['POST', '/api/followup',      [ChatController::class, 'setFollowUp'],   $perm('conversations.reply')],
    ['GET',  '/media',             [ChatController::class, 'media'],         $auth],
    ['POST', '/api/media-retry',   [ChatController::class, 'mediaRetry'],    $auth],

    // contacts
    ['GET',  '/contacts',          [ContactController::class, 'index'],   $auth],
    ['GET',  '/contacts/view',     [ContactController::class, 'show'],    $auth],
    ['POST', '/contacts',          [ContactController::class, 'store'],   $perm('contacts.edit')],
    ['POST', '/contacts/update',   [ContactController::class, 'update'],  $perm('contacts.edit')],
    ['POST', '/contacts/message',  [ContactController::class, 'message'], $perm('conversations.reply')],

    // templates
    ['GET',  '/templates',      [TemplateController::class, 'index'], $auth],
    ['POST', '/templates/sync', [TemplateController::class, 'sync'],  $perm('templates.manage')],
    ['POST', '/templates',      [TemplateController::class, 'store'], $perm('templates.manage')],
];
