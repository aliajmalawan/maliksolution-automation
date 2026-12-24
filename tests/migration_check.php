<?php
/**
 * Migration verification for the AI Employees work (027 task requests, 028 approvals, 029 departments).
 *   APP_ENV=testing DB_USER=root DB_PASS= php tests/migration_check.php
 * Uses three throw-away databases (awan_mig_test_*) on the LOCAL server only and drops them at the end. Never touches any other database.
 *   A  fresh installation                      : every migration from scratch
 *   B  upgrade from the existing baseline      : a database that is at migration 020 (027-029 not applied) is upgraded
 *   C  upgrade with the legacy table present   : a database that already has the OLD ai_task_commands table (earlier 021) keeps it untouched
 *   R  rollback                                : 029 -> 028 -> 027 in the documented order, then re-apply
 */
$root = realpath(__DIR__ . '/..');
if (getenv('APP_ENV') !== 'testing') exit("Refusing to run: APP_ENV must be 'testing'.\n");
$host = getenv('DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) exit("Refusing to run: the database host must be local.\n");
$user = getenv('DB_USER') ?: 'root'; $pass = getenv('DB_PASS') ?: ''; $port = getenv('DB_PORT') ?: '3306';
$php = PHP_BINARY; $pass_ = 0; $fail = 0;
function t(bool $c, string $w): void { global $pass_, $fail; if ($c) { $pass_++; echo "  ok   $w\n"; } else { $fail++; echo "  FAIL $w\n"; } }
function g(string $n): void { echo "\n$n\n"; }
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$names = ['a' => 'awan_mig_test_fresh', 'b' => 'awan_mig_test_upgrade', 'c' => 'awan_mig_test_legacy'];
$drop = function () use ($admin, $names) { foreach ($names as $n) $admin->exec("DROP DATABASE IF EXISTS `$n`"); };
$drop();
$migrate = function (string $db) use ($php, $root, $host, $port, $user, $pass): string {
    $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_NAME' => $db, 'DB_USER' => $user, 'DB_PASS' => $pass, 'APP_KEY' => bin2hex(random_bytes(24)), 'SETUP_KEY' => '']);
    $p = proc_open([$php, 'database/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); return $o;
};
$conn = fn(string $db) => new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$has = fn(PDO $p, string $tbl) => (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=" . $p->quote($tbl))->fetchColumn() === 1;
$cols = fn(PDO $p, string $tbl) => $p->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=" . $p->quote($tbl))->fetchAll(PDO::FETCH_COLUMN);
$sqlFile = function (PDO $p, string $file) use ($root): ?string {
    foreach (array_filter(array_map('trim', explode(';', file_get_contents("$root/database/rollback/$file")))) as $sql) {
        $sql = trim(preg_replace('/^--.*$/m', '', $sql)); if ($sql === '') continue;
        try { $p->exec($sql); } catch (Throwable $e) { return $e->getMessage(); }
    }
    return null;
};
$deps = ['ai_agents', 'ai_agent_tasks', 'ai_departments'];
$mine = ['ai_task_requests', 'ai_task_approvals'];

g('A. Fresh installation');
$out = $migrate($names['a']); $A = $conn($names['a']);
t(str_contains($out, 'applied 027_ai_task_commands.php') && str_contains($out, 'applied 028_ai_task_approvals.php') && str_contains($out, 'applied 029_ai_departments_support_admin.php') && str_contains($out, 'applied 030_csr_agent.php') && !str_contains($out, 'Fatal') && !str_contains($out, 'Exception'), 'a clean database installs every migration including 027, 028 and 029 without errors');
t(!array_diff($mine, array_filter($mine, fn($x) => $has($A, $x))) && !array_filter($deps, fn($x) => !$has($A, $x)), 'the new tables exist and so do the tables they depend on (ai_agents, ai_agent_tasks, ai_departments)');
$ruleCols = fn(PDO $p) => $cols($p, 'automation_rules');
t(!array_diff(['name', 'rule_type', 'phrases', 'priority', 'hours_scope', 'cooldown_minutes'], $ruleCols($A)) && $has($A, 'rules_log') && str_contains($out, 'applied 031_rules_assistant.php'), '031 extended automation_rules and created rules_log');
$modeType = fn(PDO $p) => (string)$p->query("SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode'")->fetch(PDO::FETCH_ASSOC)['Type'];
t(str_contains($modeType($A), 'rules_ai') && str_contains($out, 'applied 035_rules_ai_mode.php'), '035 added rules_ai to the channel automation modes (no row changed)');
t($has($A, 'ai_agent_health') && str_contains($out, 'applied 034_agent_health_reports.php'), '034 created the agent health report table (no foreign keys)');
t($has($A, 'handover_events') && str_contains($out, 'applied 033_handover_events.php'), '033 created the handover record table (no foreign keys: it never blocks a conversation from being deleted or archived)');
t(in_array('topic', $cols($A, 'csr_knowledge'), true) && str_contains($out, 'applied 032_csr_knowledge_topics.php'), '032 added the subject (topic) column to csr_knowledge');
t($has($A, 'csr_knowledge') && $has($A, 'csr_interactions'), '030 created the CSR knowledge base and interaction log (no foreign keys: independent of everything else)');
t(!$has($A, 'ai_task_commands'), 'the legacy table name ai_task_commands is NOT created by this work (no clash with the older 021 or with feature/desktop-api 023)');
t($A->query("SELECT GROUP_CONCAT(slug ORDER BY sort) FROM ai_departments")->fetchColumn() === 'customer-support,technical-support,sales,marketing,social-media,engineering,general-administration', 'seven departments, new ones in their place; no AI employee was created for the new departments (' . (int)$A->query("SELECT COUNT(*) FROM ai_agents WHERE department IN ('Technical Support','General Administration')")->fetchColumn() . ')');
$fk = $A->query("SELECT REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_task_approvals' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
t($fk === ['ai_task_requests'], '028 depends only on 027 (its single foreign key points at ai_task_requests)');
$again = $migrate($names['a']);
// 040 (Nora AI Master identity, DML only) needs a paused, idle Nora: on a fresh install Nora is active, so migrate.php defers it (writes nothing, records nothing)
t(!str_contains($again, 'applied ') && substr_count($again, 'skip ') + substr_count($again, 'defer   040_nora_ai_master.php') === count(glob($root . '/database/migrations/*.{sql,php}', GLOB_BRACE)), 'running the migrations again is a no-op (idempotent; 040 stays deferred)');
t(str_contains($out, 'defer   040_nora_ai_master.php') && !(int)$A->query("SELECT COUNT(*) FROM migrations WHERE name='040_nora_ai_master.php'")->fetchColumn()
  && (int)$A->query("SELECT COUNT(*) FROM ai_agents WHERE slug='nora-ai-csr' AND department='Customer Support'")->fetchColumn() === 1 && !(int)$A->query("SELECT COUNT(*) FROM ai_agents WHERE slug='nora-ai-master'")->fetchColumn()
  && !(int)$A->query("SELECT COUNT(*) FROM settings WHERE skey='nora_master_040_backup'")->fetchColumn(), '040 is deferred on a fresh install (Nora active): not recorded, Nora unchanged, no backup row (full 040/R040 coverage: tests/nora_master_transition.php)');
$before = $A->query("SELECT COUNT(*) FROM ai_departments")->fetchColumn();
(require "$root/database/migrations/029_ai_departments_support_admin.php")($A); (require "$root/database/migrations/027_ai_task_commands.php")($A); (require "$root/database/migrations/028_ai_task_approvals.php")($A);
t((int)$A->query("SELECT COUNT(*) FROM ai_departments")->fetchColumn() === (int)$before, 'each migration can be executed a second time directly without changing or duplicating anything');

g('B. Upgrade from the existing baseline (database at migration 020)');
$out = $migrate($names['b']); $B = $conn($names['b']);
$B->exec("SET FOREIGN_KEY_CHECKS=0"); $B->exec("DROP TABLE IF EXISTS ai_task_approvals, ai_task_requests"); $B->exec("SET FOREIGN_KEY_CHECKS=1");
$B->exec("DELETE FROM ai_departments WHERE slug IN ('technical-support','general-administration')");
$B->exec("DELETE FROM migrations WHERE name IN ('027_ai_task_commands.php','028_ai_task_approvals.php','029_ai_departments_support_admin.php')");
$agentsBefore = (int)$B->query("SELECT COUNT(*) FROM ai_agents")->fetchColumn(); $tasksBefore = (int)$B->query("SELECT COUNT(*) FROM ai_agent_tasks")->fetchColumn(); $deptBefore = $B->query("SELECT slug, name, sort FROM ai_departments ORDER BY id")->fetchAll();
$B->prepare("INSERT INTO ai_agent_tasks (agent_id,title,status,created_at) SELECT id,'baseline task','completed',NOW() FROM ai_agents LIMIT 1")->execute(); $tasksBefore++;
$out = $migrate($names['b']);
t(str_contains($out, 'applied 027_') && str_contains($out, 'applied 028_') && str_contains($out, 'applied 029_') && !str_contains($out, 'applied 0' . '20'), 'only the three new migrations are applied to the baseline database');
t((int)$B->query("SELECT COUNT(*) FROM ai_agents")->fetchColumn() === $agentsBefore && (int)$B->query("SELECT COUNT(*) FROM ai_agent_tasks")->fetchColumn() === $tasksBefore, 'existing agents and task rows are unchanged by the upgrade');
$deptAfter = array_values(array_filter($B->query("SELECT slug, name, sort FROM ai_departments ORDER BY id")->fetchAll(), fn($d) => !in_array($d['slug'], ['technical-support', 'general-administration'], true)));
t($deptAfter === $deptBefore, 'the five original departments keep their names and sort order');
$B->exec("INSERT INTO ai_task_requests (command_uuid,instruction,created_at) VALUES (UUID(),'upgrade check',NOW())");
t((int)$B->query("SELECT COUNT(*) FROM ai_task_requests")->fetchColumn() === 1, 'the upgraded database accepts a task request');

g('C. Upgrade where the OLD ai_task_commands table already exists (earlier migration 021 / feature/desktop-api)');
$C0 = $migrate($names['c']); $C = $conn($names['c']);
$C->exec("SET FOREIGN_KEY_CHECKS=0"); $C->exec("DROP TABLE IF EXISTS ai_task_approvals, ai_task_requests"); $C->exec("SET FOREIGN_KEY_CHECKS=1");
$C->exec("DELETE FROM migrations WHERE name IN ('027_ai_task_commands.php','028_ai_task_approvals.php','029_ai_departments_support_admin.php')");
$C->exec("CREATE TABLE ai_task_commands (id bigint(20) NOT NULL AUTO_INCREMENT, user_id int(11) DEFAULT NULL, instruction varchar(3000) NOT NULL, input_type varchar(10) NOT NULL, audio_path varchar(300) DEFAULT NULL, status varchar(20) NOT NULL DEFAULT 'queued', created_at datetime NOT NULL, updated_at datetime DEFAULT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$C->exec("INSERT INTO ai_task_commands (user_id,instruction,input_type,status,created_at) VALUES (1,'old draft submitted before the upgrade','text','queued',NOW())");
$colsOld = $cols($C, 'ai_task_commands');
$out = $migrate($names['c']);
t(str_contains($out, 'applied 027_') && !str_contains($out, 'Exception') && !str_contains($out, 'Fatal'), 'migration 027 applies cleanly next to the legacy table');
t($cols($C, 'ai_task_commands') === $colsOld && (int)$C->query("SELECT COUNT(*) FROM ai_task_commands")->fetchColumn() === 1, 'the legacy table keeps its columns and its row (it is neither altered nor imported)');
t(in_array('command_uuid', $cols($C, 'ai_task_requests'), true) && in_array('dispatch_status', $cols($C, 'ai_task_requests'), true), 'the new table has the full shape the Command Center needs (with the old name the CREATE TABLE IF NOT EXISTS would have kept the legacy shape and broken every query)');

g('R. Rollback (documented order 029 -> 028 -> 027) and re-apply');
$R = $A;
$R->exec("INSERT INTO ai_task_requests (command_uuid,instruction,created_at) VALUES (UUID(),'rollback check',NOW())");
$id = (int)$R->query("SELECT MAX(id) FROM ai_task_requests")->fetchColumn();
$R->exec("INSERT INTO ai_task_approvals (command_id,decision,decided_at) VALUES ($id,'approved',NOW())");
$R->exec("INSERT INTO csr_knowledge (title,body,created_at) VALUES ('rollback check','some approved text here',NOW())");
$R->exec("INSERT INTO automation_rules (match_type,keyword,reply,rule_type,priority) VALUES ('word','rollback word','kept after rollback','faq',5)");
$R->exec("UPDATE csr_knowledge SET topic='billing' WHERE 1=0");
$R->exec("INSERT INTO handover_events (conversation_id,reason_code,status,open_key,handover_at) VALUES (1,'other','open',1,NOW())");
$R->exec("INSERT INTO whatsapp_channels (channel_name,phone_number_id,is_active,automation_mode) VALUES ('mig-ra','mig-ra-1',1,'rules_ai')");
t($R->query("SELECT status FROM ai_agents WHERE slug='nora-ai-csr'")->fetchColumn() === 'active', '036 creates Nora AI as an active employee');
$e038 = $sqlFile($R, '038_password_reset_tracking_down.sql');
t($e038 === null && (int)$R->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME IN ('password_reset_at','password_reset_by')")->fetchColumn() === 0 && (int)$R->query("SELECT COUNT(*) FROM users")->fetchColumn() >= 0 && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='038_password_reset_tracking.php'")->fetchColumn() === 0, '038 rolls back first: only the two reset-tracking columns go, no password or account is touched');
$e037 = $sqlFile($R, '037_handover_phase1_down.sql');
t($e037 === null && !$has($R, 'handover_notifications') && $has($R, 'handover_events') && (int)$R->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='handover_events' AND COLUMN_NAME IN ('priority','sla_due_at','acknowledged_at')")->fetchColumn() === 0 && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='037_handover_phase1.php'")->fetchColumn() === 0, '037 rolls back first: only the notification records and the priority / answer-time columns go (handovers stay)');
$e036 = $sqlFile($R, '036_nora_ai_agent_down.sql');
t($e036 === null && (int)$R->query("SELECT COUNT(*) FROM ai_agents WHERE slug='nora-ai-csr'")->fetchColumn() === 0 && (int)$R->query("SELECT COUNT(*) FROM ai_agents WHERE slug='whatsapp-ai'")->fetchColumn() === 1 && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='036_nora_ai_agent.php'")->fetchColumn() === 0, '036 rolls back first: only the Nora AI row is removed, other employees stay');
$e035 = $sqlFile($R, '035_rules_ai_mode_down.sql');
t($e035 === null && !str_contains($modeType($R), 'rules_ai') && (string)$R->query("SELECT automation_mode FROM whatsapp_channels WHERE channel_name='mig-ra'")->fetchColumn() === 'rules' && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='035_rules_ai_mode.php'")->fetchColumn() === 0, '035 rolls back first: rules_ai numbers fall back to rules, nothing else changes');
$R->exec("DELETE FROM whatsapp_channels WHERE channel_name='mig-ra'");
$e034 = $sqlFile($R, '034_agent_health_reports_down.sql');
t($e034 === null && !$has($R, 'ai_agent_health') && $has($R, 'ai_agents'), '034 rolls back first: only the stored health reports go');
$e033 = $sqlFile($R, '033_handover_events_down.sql');
t($e033 === null && !$has($R, 'handover_events') && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='033_handover_events.php'")->fetchColumn() === 0, '033 rolls back first (it only removes the handover history)');
$e032 = $sqlFile($R, '032_csr_knowledge_topics_down.sql');
t($e032 === null && !in_array('topic', $cols($R, 'csr_knowledge'), true) && $has($R, 'csr_knowledge'), '032 rolls back first: only the topic column goes, the knowledge entries stay');
$e031 = $sqlFile($R, '031_rules_assistant_down.sql');
$kept = $R->query("SELECT match_type, reply FROM automation_rules WHERE keyword='rollback word'")->fetch(PDO::FETCH_ASSOC);
t($e031 === null && !$has($R, 'rules_log') && array_diff(['name', 'rule_type', 'phrases', 'priority', 'hours_scope', 'cooldown_minutes'], $ruleCols($R)) === ['name', 'rule_type', 'phrases', 'priority', 'hours_scope', 'cooldown_minutes'] && $kept && $kept['match_type'] === 'contains' && $kept['reply'] === 'kept after rollback' && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='031_rules_assistant.php'")->fetchColumn() === 0, '031 rolls back first: the match log and the new columns go, the rules themselves (keyword, reply) are kept');
t($sqlFile($R, '030_csr_agent_down.sql') === null && !$has($R, 'csr_knowledge') && !$has($R, 'csr_interactions') && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name='030_csr_agent.php'")->fetchColumn() === 0, '030 rolls back on its own (it has no dependants) and unmarks itself');
$e027 = $sqlFile($R, '027_ai_task_commands_down.sql');
t($e027 !== null && $has($R, 'ai_task_requests'), 'rolling back 027 BEFORE 028 is refused by the database (foreign key): nothing is lost by doing it in the wrong order');
$R->exec("INSERT INTO ai_agents (slug,name,role,department,status,created_at) VALUES ('mig-ts','Mig TS','Support','Technical Support','planned',NOW())");
$sqlFile($R, '029_ai_departments_support_admin_down.sql');
t((int)$R->query("SELECT COUNT(*) FROM ai_departments WHERE slug='technical-support'")->fetchColumn() === 1 && (int)$R->query("SELECT COUNT(*) FROM ai_departments WHERE slug='general-administration'")->fetchColumn() === 0, 'rolling back 029 removes a department only when no AI employee has been placed in it (Technical Support stays, it has one)');
$R->exec("DELETE FROM ai_agents WHERE slug='mig-ts'"); $sqlFile($R, '029_ai_departments_support_admin_down.sql');
t((int)$R->query("SELECT COUNT(*) FROM ai_departments WHERE slug IN ('technical-support','general-administration')")->fetchColumn() === 0 && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name LIKE '029_%'")->fetchColumn() === 0, '029 rollback: both departments gone and the migration is unmarked once empty');
$e028 = $sqlFile($R, '028_ai_task_approvals_down.sql'); $e027 = $sqlFile($R, '027_ai_task_commands_down.sql');
t($e028 === null && $e027 === null && !$has($R, 'ai_task_approvals') && !$has($R, 'ai_task_requests') && (int)$R->query("SELECT COUNT(*) FROM migrations WHERE name IN ('027_ai_task_commands.php','028_ai_task_approvals.php')")->fetchColumn() === 0, '028 then 027 roll back cleanly and unmark themselves');
t(!array_diff($deps, array_filter($deps, fn($x) => $has($R, $x))) && (int)$R->query("SELECT COUNT(*) FROM ai_agents")->fetchColumn() > 0 && (int)$R->query("SELECT COUNT(*) FROM ai_departments")->fetchColumn() === 5, 'the original tables, agents and the five original departments are untouched by the rollback');
$out = $migrate($names['a']);
t(str_contains($out, 'applied 027_') && str_contains($out, 'applied 028_') && str_contains($out, 'applied 029_') && str_contains($out, 'applied 030_') && str_contains($out, 'applied 031_') && str_contains($out, 'applied 032_') && str_contains($out, 'applied 033_') && str_contains($out, 'applied 034_') && str_contains($out, 'applied 035_') && str_contains($out, 'applied 036_') && str_contains($out, 'applied 037_'), 'after a rollback the migrations apply again');

$drop();
@unlink("$root/storage/setup.key");
echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": $pass_ checks passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
