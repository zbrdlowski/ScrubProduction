<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/includes/app_config.php';
$config = appPrivateConfig();
$db = $config['database'];
if ($config['environment'] !== 'development' || !in_array($db['host'], ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('This test requires a local development database.');
}
function adminTestConnect(array $db, string $database): PDO
{
    return new PDO('mysql:host=' . $db['host'] . ';dbname=' . $database . ';charset=utf8mb4',
        $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
$endpoints = [
    'insert_position.php', 'update_position.php', 'insert_schedule.php', 'update_schedule.php',
    'scripts/settings/insert_product_spec_option.php', 'scripts/settings/update_product_spec_option.php',
    'scripts/settings/delete_product_spec_option.php', 'scripts/settings/insert_status_definition.php',
    'scripts/settings/update_status_definition.php', 'scripts/settings/delete_status_definition.php',
    'scripts/process_archive.php', 'scripts/cleanup_empty_shelves.php', 'scripts/archive_data.php',
    'scripts/warehouse_fiscal_rollover.php',
];

// Child requests use the disposable database and never include the app's connector.
$mode = $argv[1] ?? '';
if (in_array($mode, ['endpoint', 'guard', 'rollover_csrf', 'rollover_get', 'rollover_year', 'rollover'], true)) {
    $database = (string) getenv('DARKSCRUB_ADMIN_TEST_DATABASE');
    if (!preg_match('/^darkscrub_admin_test_[a-f0-9]{12}$/', $database)) {
        throw new RuntimeException('Disposable test database required.');
    }
    $path = (string) ($argv[2] ?? '');
    if (!in_array($path, $endpoints, true)) { throw new RuntimeException('Unknown test endpoint.'); }
    $pdo = adminTestConnect($db, $database);
    session_start();
    $userId = (int) ($argv[3] ?? 0);
    $stmt = $pdo->prepare('SELECT permission FROM employees WHERE id = ?');
    $stmt->execute([$userId]);
    $_SESSION = $userId > 0 ? ['user_id' => $userId, 'permission' => (int) $stmt->fetchColumn()] : [];
    $_SERVER['REQUEST_METHOD'] = $mode === 'rollover_get' ? 'GET' : 'POST';
    $_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__) . '/' . $path;
    $_POST = ['id' => 1, 'description' => 'Must not write', 'period' => '1 DAY'];
    $_SESSION['warehouse_fiscal_rollover_token'] = 'rollover-session-token';
    $_POST['csrf_token'] = $mode === 'rollover_csrf' ? 'incorrect-token' : 'rollover-session-token';
    $_POST['closing_year'] = $mode === 'rollover_year' ? '2026_backup' : '2026';
    $guardOnly = $mode === 'guard';
    $expected = ['guard' => 200, 'rollover_get' => 405, 'rollover_year' => 400, 'rollover' => 200][$mode] ?? 403;
    http_response_code(200);
    register_shutdown_function(static function () use ($expected): void {
        if (http_response_code() !== $expected || error_get_last() !== null) {
            fwrite(STDERR, 'Unexpected endpoint result: ' . http_response_code() . "\n");
            exit(1);
        }
    });
    if ($guardOnly) {
        require dirname(__DIR__) . ($path === 'insert_position.php'
            ? '/scripts/settings/controls_access.php' : '/scripts/plastics_access.php');
    } else {
        require dirname(__DIR__) . '/' . $path;
    }
    exit;
}

$checks = 0;
function adminCheck(bool $condition, string $message): void
{
    global $checks;
    ++$checks;
    if (!$condition) { throw new RuntimeException($message); }
}
function adminMigrate(PDO $pdo): void
{
    foreach (['administration_permissions.sql', 'warehouse_fiscal_rollover_permission.sql'] as $file) {
        $migration = file_get_contents(dirname(__DIR__) . '/db/' . $file);
        foreach (explode(';', $migration) as $sql) {
            if (trim($sql) !== '') { $pdo->exec($sql); }
        }
    }
}
function adminGrantSnapshot(PDO $pdo): array
{
    return [
        $pdo->query('SELECT * FROM auth_role_permissions ORDER BY role_id, permission_id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM auth_employee_overrides ORDER BY employee_id, permission_id')->fetchAll(PDO::FETCH_ASSOC),
    ];
}
function adminRunChild(string $mode, string $path, int $user): string
{
    $process = proc_open([PHP_BINARY, '-n', '-d', 'extension_dir=' . ini_get('extension_dir'),
        '-d', 'extension=pdo_mysql', __FILE__, $mode, $path, (string) $user],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start endpoint test.'); }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    adminCheck(proc_close($process) === 0, $path . ': ' . $output . $error);
    return $output;
}

$source = adminTestConnect($db, $db['database']);
$database = 'darkscrub_admin_test_' . bin2hex(random_bytes(6));
$source->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
try {
    $pdo = adminTestConnect($db, $database);
    adminCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === $database, 'Wrong test database.');
    $pdo->exec('CREATE TABLE employees (id INT PRIMARY KEY, permission INT NOT NULL, firstname VARCHAR(80) DEFAULT \'Test\', lastname VARCHAR(80) DEFAULT \'Employee\', employee_id VARCHAR(40) DEFAULT \'TEST\', active VARCHAR(20) DEFAULT \'Active\', position_id INT DEFAULT 1) ENGINE=InnoDB');
    foreach (['auth_permissions', 'auth_roles', 'auth_role_permissions', 'auth_employee_roles', 'auth_employee_overrides'] as $table) {
        // Copy only table definitions, including real enum and key constraints.
        $pdo->exec($source->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM)[1]);
    }
    $pdo->exec('CREATE TABLE position (id INT PRIMARY KEY, description VARCHAR(80))');
    $pdo->exec("INSERT INTO position VALUES (1, 'Test department')");
    $pdo->exec('CREATE TABLE auth_permission_audit (id INT PRIMARY KEY, employee_id INT, changed_by INT, created_at DATETIME, previous_json TEXT, current_json TEXT)');
    $pdo->exec("INSERT INTO auth_permissions (id,permission_key,module_key,label) VALUES (1,'plastics.manage','Plastics','Manage warehouse'),(2,'access.manage','Administration','User Permissions')");
    $pdo->exec("INSERT INTO auth_roles (id,role_key,label) VALUES (1,'administrator','Administrator'),(2,'warehouse_manager','Warehouse manager')");
    $pdo->exec('INSERT INTO auth_role_permissions (role_id,permission_id) VALUES (1,1),(1,2),(2,1)');
    $pdo->exec('INSERT INTO employees (id,permission) VALUES (701,400),(702,500),(703,100),(704,100),(705,500),(706,100),(707,500),(708,900),(709,100),(710,100)');
    $pdo->exec('INSERT INTO auth_employee_roles (employee_id,role_id) VALUES (702,1),(704,2),(705,2),(709,1)');
    $pdo->exec("INSERT INTO auth_employee_overrides (employee_id,permission_id,effect) VALUES (705,1,'deny'),(706,1,'allow')");

    require_once dirname(__DIR__) . '/includes/administration_navigation.php';
    $_SESSION = ['user_id' => 701, 'permission' => 400];
    adminCheck(administrationPageAllowed('controlls') && administrationPageAllowed('status_policies'), 'Pre-migration numeric fallback.');
    $_SESSION = ['user_id' => 705, 'permission' => 500];
    adminCheck(!administrationPageAllowed('cleanup'), 'Pre-migration warehouse deny must be preserved.');
    $_SESSION = ['user_id' => 706, 'permission' => 100];
    adminCheck(administrationPageAllowed('cleanup'), 'Pre-migration warehouse allow must be preserved.');
    adminCheck(!administrationPageAllowed('warehouse_fiscal_rollover'), 'Warehouse maintenance access alone does not grant rollover access.');
    $_SESSION = ['user_id' => 708, 'permission' => 900];
    adminCheck(administrationPageAllowed('warehouse_fiscal_rollover'), 'Superadmin can open the rollover before the permission is installed.');
    putenv('DARKSCRUB_ADMIN_TEST_DATABASE=' . $database);
    adminRunChild('rollover_get', 'scripts/warehouse_fiscal_rollover.php', 708);
    adminRunChild('endpoint', 'scripts/warehouse_fiscal_rollover.php', 706);

    adminMigrate($pdo);
    $permissions = $pdo->query("SELECT permission_key,id FROM auth_permissions WHERE module_key='Administration' AND permission_key LIKE 'administration.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    adminCheck(count($permissions) === 4, 'Register four independent administration permissions.');
    $controls = (int) $permissions['administration.controls'];
    $policies = (int) $permissions['administration.status_policies'];
    $maintenance = (int) $permissions['administration.warehouse_maintenance'];
    $rollover = (int) $permissions['administration.warehouse_fiscal_rollover'];
    adminCheck((int) $pdo->query("SELECT COUNT(*) FROM auth_role_permissions WHERE permission_id=$rollover")->fetchColumn() === 0, 'Rollover requires an explicit grant for ordinary roles.');
    adminCheck($pdo->query("SELECT effect FROM auth_employee_overrides WHERE employee_id=701 AND permission_id=$controls")->fetchColumn() === 'allow', 'Preserve existing Controls access.');
    adminCheck($pdo->query("SELECT effect FROM auth_employee_overrides WHERE employee_id=705 AND permission_id=$maintenance")->fetchColumn() === 'deny', 'Copy warehouse deny.');
    adminCheck($pdo->query("SELECT effect FROM auth_employee_overrides WHERE employee_id=706 AND permission_id=$maintenance")->fetchColumn() === 'allow', 'Copy warehouse allow.');

    // Simulate saved user choices, including reverting a migrated allow to inherit.
    $pdo->exec("DELETE FROM auth_employee_overrides WHERE employee_id=701 AND permission_id=$controls");
    $pdo->exec("INSERT INTO auth_role_permissions (role_id,permission_id) VALUES (1,$rollover)");
    $pdo->exec("INSERT INTO auth_employee_overrides (employee_id,permission_id,effect) VALUES (702,$controls,'deny'),(702,$policies,'deny'),(702,$maintenance,'deny'),(702,$rollover,'deny'),(703,$controls,'allow'),(703,$maintenance,'allow'),(710,$rollover,'allow') ON DUPLICATE KEY UPDATE effect=VALUES(effect)");
    $snapshot = adminGrantSnapshot($pdo);
    adminMigrate($pdo);
    adminCheck(adminGrantSnapshot($pdo) === $snapshot, 'Rerunning must preserve allow, deny and inherit choices.');
    $pdo->exec("DELETE FROM auth_role_permissions WHERE role_id=2 AND permission_id=$maintenance");
    $roleSnapshot = adminGrantSnapshot($pdo);
    adminMigrate($pdo);
    adminCheck(adminGrantSnapshot($pdo) === $roleSnapshot, 'Rerunning must not restore a removed role permission.');
    $pdo->exec("INSERT INTO auth_role_permissions (role_id,permission_id) VALUES (2,$maintenance)");

    // A fresh connection models the next HTTP request, without the auth request cache.
    $migrationConnection = $pdo;
    $pdo = adminTestConnect($db, $database);
    $pages = ['controlls', 'status_policies', 'cleanup', 'warehouse_fiscal_rollover'];
    $expected = [701 => [false,true,false,false], 702 => [false,false,false,false], 703 => [true,false,true,false],
        704 => [false,false,true,false], 705 => [true,true,false,false], 706 => [false,false,true,false],
        707 => [true,true,false,false], 708 => [true,true,true,true], 709 => [true,true,true,true], 710 => [false,false,false,true]];
    foreach ($expected as $user => $access) {
        $_SESSION = ['user_id' => $user, 'permission' => (int) $pdo->query('SELECT permission FROM employees WHERE id=' . $user)->fetchColumn()];
        foreach ($pages as $i => $page) {
            adminCheck(administrationPageAllowed($page) === $access[$i], 'Page permission: ' . $user . ' / ' . $page);
            adminCheck(isset(administrationLinks()[$page]) === $access[$i], 'Card visibility: ' . $user . ' / ' . $page);
        }
    }
    $_SESSION = ['user_id' => 702, 'permission' => 500];
    adminCheck(auth_can('plastics.manage') && !auth_can('administration.warehouse_maintenance'), 'Maintenance deny must not revoke general warehouse management.');
    $_SESSION = ['user_id' => 703, 'permission' => 100];
    adminCheck(!auth_can('plastics.manage') && auth_can('administration.warehouse_maintenance'), 'Maintenance allow must not grant general warehouse management.');
    adminCheck(auth_page_permission('controlls_product_specs') === 'administration.controls', 'Protect the old Controls page alias.');

    $_SESSION = ['user_id' => 702, 'permission' => 500];
    foreach (['controlls','controlls_product_specs','status_policies','cleanup','warehouse_fiscal_rollover'] as $page) {
        http_response_code(200);
        ob_start();
        require dirname(__DIR__) . '/includes/' . $page . '.php';
        $html = ob_get_clean();
        adminCheck(http_response_code() === 403 && strpos($html, 'You do not have permission') !== false, 'Deny direct page include before queries: ' . $page);
    }

    $_SESSION = ['user_id' => 708, 'permission' => 900];
    $_GET = ['employee_id' => 703];
    ob_start();
    require dirname(__DIR__) . '/includes/access_admin.php';
    $html = ob_get_clean();
    foreach (['System Controls','Status Policies','Warehouse Maintenance','Uzávierka fiškálneho obdobia skladu'] as $label) {
        adminCheck(strpos($html, $label) !== false, 'Permission visible in User Permissions: ' . $label);
    }
    foreach ([$controls => 'allow', $policies => 'inherit', $maintenance => 'allow'] as $id => $effect) {
        adminCheck(strpos($html, 'name="overrides[' . $id . ']" value="' . $effect . '" checked') !== false, 'Saved override reflected in User Permissions.');
    }

    foreach ($endpoints as $path) {
        adminRunChild('endpoint', $path, 702);
        adminRunChild('endpoint', $path, 0);
    }
    adminRunChild('guard', 'insert_position.php', 703);
    adminRunChild('guard', 'scripts/process_archive.php', 703);

    $endpoint = 'scripts/warehouse_fiscal_rollover.php';
    adminRunChild('endpoint', $endpoint, 703);
    adminRunChild('rollover_csrf', $endpoint, 710);
    adminRunChild('rollover_get', $endpoint, 710);
    adminRunChild('rollover_year', $endpoint, 710);

    require_once dirname(__DIR__) . '/includes/inventory_movement_archive.php';
    $pdo->exec('CREATE TABLE archive_inventory_movements (id INT AUTO_INCREMENT PRIMARY KEY, order_id VARCHAR(50),
        item_name VARCHAR(50), shelf_name VARCHAR(30), quantity INT, movement_type VARCHAR(10), operator VARCHAR(50),
        `timestamp` DATETIME, INDEX (`timestamp`)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE inventory_movements LIKE archive_inventory_movements');
    $pdo->exec('CREATE TABLE archive_inventory_movements_2025 LIKE archive_inventory_movements');
    $pdo->exec('CREATE TABLE archive_inventory_movements_2030_backup (id INT)');
    $pdo->exec("INSERT INTO archive_inventory_movements (order_id) VALUES ('already archived')");
    $pdo->exec("INSERT INTO inventory_movements (order_id, `timestamp`) VALUES ('recent', '2026-12-31'), ('older', '2020-01-01')");

    $pdo->exec("CREATE TRIGGER test_stop_delete BEFORE DELETE ON inventory_movements FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test rollback'");
    try {
        rollOverInventoryMovementArchive($pdo, 2026, static function (): void {});
        adminCheck(false, 'A failed delete must stop the rollover.');
    } catch (PDOException $e) {
        adminCheck($e->getCode() === '45000', 'The fixture rejected the delete.');
    }
    $pdo->exec('DROP TRIGGER test_stop_delete');
    adminCheck((int) $pdo->query('SELECT COUNT(*) FROM inventory_movements')->fetchColumn() === 2, 'Failed delete retains both live movements.');
    adminCheck((int) $pdo->query('SELECT COUNT(*) FROM archive_inventory_movements')->fetchColumn() === 1, 'Failed delete also rolls back the copy.');
    adminCheck(inventoryMovementYearlyArchives($pdo) === [2025 => 'archive_inventory_movements_2025'], 'A failed move does not publish an annual archive.');

    try {
        rollOverInventoryMovementArchive($pdo, 2026, static function (string $message) use ($pdo): void {
            if (strpos($message, 'Presunuté pohyby:') === 0) {
                $pdo->exec('CREATE TABLE archive_inventory_movements_2026 (id INT)');
            }
        });
        adminCheck(false, 'A conflicting rename must stop the rollover.');
    } catch (PDOException $e) {
        adminCheck((int) $e->errorInfo[1] === 1050, 'The fixture rejected the rename because the annual name was taken.');
    }
    adminCheck((int) $pdo->query('SELECT COUNT(*) FROM archive_inventory_movements')->fetchColumn() === 3, 'If rename fails after commit, all movements remain searchable in the current archive.');
    adminCheck((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME LIKE 'archive!_inventory!_movements!_next!_%' ESCAPE '!'")->fetchColumn() === 0, 'Failed attempts remove the staged empty archive.');
    $pdo->exec('DROP TABLE archive_inventory_movements_2026');
    $pdo->exec("INSERT INTO inventory_movements (order_id, `timestamp`) VALUES ('after failure', '2026-12-31')");

    $sessionToken = 'warehouse_fiscal_rollover_token';
    $_SESSION = ['user_id' => 710, 'permission' => 100];
    ob_start();
    require dirname(__DIR__) . '/includes/warehouse_fiscal_rollover.php';
    $html = ob_get_clean();
    adminCheck(isset($_SESSION[$sessionToken]) && strpos($html, 'value="2026" required') !== false, 'Rollover page suggests the next closing year and provides a session token.');

    $contender = adminTestConnect($db, $database);
    withInventoryMovementArchiveLock($contender, static function () use ($endpoint): void {
        $output = adminRunChild('rollover', $endpoint, 710);
        adminCheck(json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR)['type'] === 'error', 'A concurrent rollover fails before writing.');
    });

    $output = adminRunChild('rollover', $endpoint, 710);
    $events = array_map(static function (string $line): array {
        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }, explode("\n", trim($output)));
    adminCheck(array_column($events, 'type') === array_merge(array_fill(0, 6, 'progress'), ['success']), 'The endpoint emits all progress stages and the result.');
    adminCheck(strpos(end($events)['message'], '2027') !== false, 'The endpoint confirms the opened period.');
    adminCheck((int) $pdo->query('SELECT COUNT(*) FROM inventory_movements')->fetchColumn() === 0, 'All active movements were transferred.');
    adminCheck((int) $pdo->query('SELECT COUNT(*) FROM archive_inventory_movements')->fetchColumn() === 0, 'The new current archive is empty.');
    $orders = $pdo->query('SELECT order_id FROM archive_inventory_movements_2026 ORDER BY order_id')->fetchAll(PDO::FETCH_COLUMN);
    adminCheck($orders === ['after failure', 'already archived', 'older', 'recent'], 'Retry after a rename failure archives every movement exactly once.');
    adminCheck(array_keys(inventoryMovementYearlyArchives($pdo)) === [2025, 2026], 'History discovers the annual archive without backup tables.');

    $pdo->exec("INSERT INTO inventory_movements (order_id) VALUES ('new period')");
    $output = adminRunChild('rollover', $endpoint, 710);
    adminCheck(strpos($output, '"type":"error"') !== false && strpos($output, 'už existuje') !== false, 'Retry rejects a year already archived.');
    adminCheck($pdo->query('SELECT order_id FROM inventory_movements')->fetchColumn() === 'new period', 'Retry leaves new-period data in the live table.');

    echo "Administration permissions: $checks checks passed (disposable MySQL database).\n";
} finally {
    putenv('DARKSCRUB_ADMIN_TEST_DATABASE');
    $source->exec('DROP DATABASE `' . $database . '`');
}
