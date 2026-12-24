<?php
/**
 * Migration runner + seeder.
 *   php database/migrate.php          run pending migrations, seed admin if no users
 * Creates the database if missing. Tracks applied files in the `migrations` table.
 */
require __DIR__ . '/../app/bootstrap.php';

$c = require __DIR__ . '/../config/database.php';
// Create the database when we are allowed to. Shared hosting (cPanel) users cannot: create the database and user in cPanel first, then this step is skipped.
try {
    $root = new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec("CREATE DATABASE IF NOT EXISTS `{$c['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (PDOException $e) { /* fall through: connecting to the existing database below tells us if something is really wrong */ }

try { $pdo = db(); } catch (PDOException $e) {
    fwrite(STDERR, "Cannot connect to database '{$c['name']}' as '{$c['user']}' on {$c['host']}: " . redact_secrets($e->getMessage()) . "
Check DB_HOST / DB_NAME / DB_USER / DB_PASS in .env (on cPanel the names carry your account prefix, e.g. cpuser_inbox).
");
    exit(1);
}
$pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(150) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
$done = $pdo->query('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);

$files = glob(__DIR__ . '/migrations/*.{sql,php}', GLOB_BRACE);
sort($files);
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) { echo "skip    $name\n"; continue; }
    if (str_ends_with($file, '.php')) { // data-moving migrations: a PHP file returning function(PDO $pdo)
        $result = (require $file)($pdo);
        // A migration may decline to run now (e.g. 040 while Nora is not paused and idle): it wrote nothing, so it is not recorded and runs again next time.
        if (is_string($result) && str_starts_with($result, 'deferred')) { echo "defer   $name — " . substr($result, 10) . PHP_EOL; continue; }
        $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([$name]);
        echo "applied $name" . PHP_EOL;
        continue;
    }
    // Statements in our migration files never contain ';' inside literals.
    foreach (array_filter(array_map('trim', explode(';', file_get_contents($file)))) as $sql) {
        // drop leading comment lines
        $sql = trim(preg_replace('/^--.*$/m', '', $sql));
        if ($sql !== '') $pdo->exec($sql);
    }
    $pdo->prepare('INSERT INTO migrations (name) VALUES (?)')->execute([$name]);
    echo "applied $name\n";
}

// No default account or password is ever created. Without a Super Admin, issue a one-time setup key
// that must be entered on the /setup page (proves the person has server access).
if ((int)$pdo->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='super_admin'")->fetchColumn() === 0) {
    $keyFile = __DIR__ . '/../storage/setup.key';
    if (!is_file($keyFile)) file_put_contents($keyFile, bin2hex(random_bytes(16)));
    echo "\nNo Super Admin exists yet.\n";
    echo "  1. Open " . rtrim(env('APP_URL', ''), '/') . "/setup\n";
    echo "  2. Enter the setup key stored in storage/setup.key (it is deleted once setup completes).\n";
    echo "     (No terminal later on? Put SETUP_KEY=<16+ random characters> in .env and use that as the key instead.)\n";
}
