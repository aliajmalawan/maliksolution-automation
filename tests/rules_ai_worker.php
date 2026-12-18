<?php
/** Test helper for tests/rules_ai.php: runs the inbound automation hook once, in its own process (to prove concurrent webhooks stay exactly-once). */
if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') exit(3);
require_once __DIR__ . '/../app/bootstrap.php';
[$ch, $conv, $wa, $text] = [(int)$argv[1], (int)$argv[2], (string)$argv[3], (string)$argv[4]];
$b = ['last_inbound_at' => ($argv[6] ?? '') === 'first' ? null : date('Y-m-d H:i:s'), 'agent_id' => null, 'last_auto_away_at' => null];
\App\Services\N8nService::enqueueInbound((int)($argv[5] ?? 0));
\App\Services\AutomationService::onInbound(\App\Models\Channel::find($ch), $conv, $wa, $b, 'text', $text);
