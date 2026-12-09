<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../scripts/social_calendar/service.php';
require __DIR__ . '/../includes/auth.php';
// Dedicated disposable database only. Never connect through the application's conn.php.
$dsn = getenv('SOCIAL_CALENDAR_TEST_DSN') ?: '';
if (strpos($dsn, 'dbname=social_calendar_test') === false) throw new RuntimeException('Set SOCIAL_CALENDAR_TEST_DSN to an isolated social_calendar_test database.');
$pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'social_calendar_test') throw new RuntimeException('Unsafe test database.');
$checks = 0;
function sc_check(bool $condition, string $message): void {
    global $checks; ++$checks;
    if (!$condition) throw new RuntimeException($message);
}
function sc_fails(callable $fn, int $code): void {
    try { $fn(); } catch (SocialCalendarError $e) { sc_check($e->getCode() === $code, 'Expected ' . $code . ', received ' . $e->getCode()); return; }
    throw new RuntimeException('Expected failure ' . $code);
}
foreach (['auth_employee_overrides', 'auth_employee_roles', 'auth_role_permissions', 'auth_roles', 'auth_permissions', 'social_calendar_posts'] as $table) $pdo->exec('DROP TABLE IF EXISTS ' . $table);
$pdo->exec('CREATE TABLE auth_permissions (id INT AUTO_INCREMENT PRIMARY KEY, permission_key VARCHAR(100) UNIQUE, module_key VARCHAR(100), label VARCHAR(200), description TEXT, risk_level VARCHAR(30), sort_order INT, is_active TINYINT)');
$pdo->exec('CREATE TABLE auth_roles (id INT PRIMARY KEY, role_key VARCHAR(100), label VARCHAR(200), is_active TINYINT)');
$pdo->exec('CREATE TABLE auth_role_permissions (role_id INT, permission_id INT, PRIMARY KEY(role_id, permission_id))');
$pdo->exec('CREATE TABLE auth_employee_roles (employee_id INT, role_id INT)');
$pdo->exec('CREATE TABLE auth_employee_overrides (employee_id INT, permission_id INT, effect VARCHAR(10))');
$pdo->exec("INSERT INTO auth_roles VALUES (1, 'administrator', 'Administrator', 1), (2, 'access_manager', 'Access manager', 1), (3, 'production_worker', 'Production worker', 1)");
$migration = file_get_contents(__DIR__ . '/../db/social_calendar.sql');
foreach (explode(';', $migration) as $sql) if (trim($sql)) $pdo->exec($sql);
sc_check(sc_ready($pdo), 'Migration creates a usable schema.');
$permission = (int) $pdo->query("SELECT id FROM auth_permissions WHERE permission_key='social_calendar.manage'")->fetchColumn();
sc_check($permission > 0, 'Permission is registered.');
sc_check($pdo->query('SELECT role_id FROM auth_role_permissions')->fetchAll(PDO::FETCH_COLUMN) == [1], 'Only Administrator receives access.');
$pdo->exec("INSERT INTO auth_employee_roles VALUES (701,1),(702,1),(703,2),(704,3)");
$pdo->exec("INSERT INTO auth_employee_overrides VALUES (702,$permission,'deny'),(704,$permission,'allow')");
foreach ([701 => true, 702 => false, 703 => false, 704 => true, 705 => false, 706 => true] as $user => $expected) {
    $_SESSION = ['user_id' => $user, 'permission' => $user === 706 ? 900 : 100];
    sc_check(auth_can('social_calendar.manage') === $expected, 'Role / override / admin permission for employee ' . $user);
}
sc_check(auth_page_permission('social_calendar') === 'social_calendar.manage', 'Page is protected.');
$_SESSION = ['permission' => 500];
sc_check(!auth_legacy_can('social_calendar.manage'), 'Legacy non-admin is denied.');
$_SESSION = ['permission' => 900];
sc_check(auth_legacy_can('social_calendar.manage'), 'Legacy administrator is allowed.');
$post = ['title' => 'Winter collection 🎬', 'platform' => 'instagram', 'content_type' => 'reel',
    'publish_date' => '2028-02-29', 'publish_time' => '09:30', 'status' => 'created',
    'caption' => "First line\n#scrub", 'notes' => 'Review the final cut.', 'asset_url' => 'https://example.com/video', 'published_url' => ''];
$id = sc_mutate($pdo, 701, 'save', $post)['id'];
$second = sc_mutate($pdo, 704, 'save', array_replace($post, ['title' => '<img src=x onerror=alert(1)>', 'status' => 'idea', 'publish_time' => '']))['id'];
sc_mutate($pdo, 701, 'save', array_replace($post, ['publish_date' => '2028-03-01']));
$rows = sc_read($pdo, ['month' => '2028-02'])['posts'];
sc_check(count($rows) === 2, 'Multiple posts per day, excluding adjacent month.');
sc_check($rows[0]['id'] === $second && $rows[1]['id'] === $id, 'Stable date/time/id ordering.');
sc_check($rows[1]['caption'] === $post['caption'] && $rows[1]['publish_time'] === '09:30', 'Text and wall-clock time round trip.');
sc_check($rows[0]['publish_time'] === '', 'Unspecified time round trips.');
sc_check($rows[1]['created_by'] === 701 && $rows[1]['version'] === 1, 'Actor and initial version are server assigned.');
foreach (array_keys(sc_options()['statuses']) as $index => $status) {
    sc_mutate($pdo, 704, 'save', array_replace($post, ['id' => $id, 'version' => $index + 1, 'status' => $status, 'created_by' => 999, 'updated_by' => 999]));
}
$row = sc_query($pdo, 'SELECT * FROM social_calendar_posts WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
sc_check($row['status'] === 'published' && (int) $row['created_by'] === 701 && (int) $row['updated_by'] === 704, 'Workflow and actor updates are persisted.');
sc_fails(fn() => sc_mutate($pdo, 701, 'save', $post + ['id' => $id, 'version' => 1]), 409);
sc_fails(fn() => sc_mutate($pdo, 701, 'delete', ['id' => $id, 'version' => 1]), 409);
sc_check((int) $pdo->query('SELECT version FROM social_calendar_posts WHERE id=' . $id)->fetchColumn() === 7, 'Stale writes leave data intact.');
sc_mutate($pdo, 704, 'save', array_replace($post, ['id' => $id, 'version' => 7, 'publish_date' => '2028-03-02', 'publish_time' => '23:59']));
sc_check(count(sc_read($pdo, ['month' => '2028-02'])['posts']) === 1, 'Moving a post updates the calendar month.');
sc_mutate($pdo, 704, 'delete', ['id' => $id, 'version' => 8]);
sc_fails(fn() => sc_mutate($pdo, 701, 'delete', ['id' => $id, 'version' => 8]), 404);
foreach ([['publish_date' => '2027-02-29'], ['publish_date' => '2028-13-01'], ['publish_date' => '2028-2-01'],
    ['publish_date' => '0999-12-01'], ['publish_date' => "2028-02-2\0"], ['publish_time' => '24:00'], ['publish_time' => '12:60'], ['publish_time' => '9:30'],
    ['title' => '  '], ['title' => str_repeat('a',181)], ['title' => []], ['status' => 'unknown'], ['platform' => 'fake'],
    ['content_type' => 'fake'], ['caption' => str_repeat('a',10001)], ['asset_url' => 'javascript:alert(1)'], ['published_url' => 'file:///tmp/x']] as $invalid) {
    sc_fails(fn() => sc_mutate($pdo, 701, 'save', array_replace($post, $invalid)), 422);
}
sc_fails(fn() => sc_read($pdo, ['month' => '2028-00']), 422);
sc_fails(fn() => sc_mutate($pdo, 0, 'save', $post), 401);
sc_fails(fn() => sc_mutate($pdo, 701, 'drop', []), 400);
sc_fails(fn() => sc_mutate($pdo, 701, 'delete', []), 422);
$count = (int) $pdo->query('SELECT COUNT(*) FROM social_calendar_posts')->fetchColumn();
foreach (explode(';', $migration) as $sql) if (trim($sql)) $pdo->exec($sql);
sc_check((int) $pdo->query('SELECT COUNT(*) FROM social_calendar_posts')->fetchColumn() === $count, 'Reapplying migration preserves posts.');
sc_check((int) $pdo->query('SELECT COUNT(*) FROM auth_role_permissions')->fetchColumn() === 1, 'Role grant is idempotent.');
sc_check((int) $pdo->query('SELECT COUNT(*) FROM auth_employee_overrides')->fetchColumn() === 2, 'Individual permissions are preserved.');
$_SESSION = ['user_id' => 705, 'permission' => 100];
ob_start();
require __DIR__ . '/../includes/social_calendar.php';
$deniedPage = ob_get_clean();
sc_check(http_response_code() === 403 && strpos($deniedPage, 'id="sc-form"') === false, 'Direct page access is denied without permission.');
$_SESSION = ['user_id' => 704, 'permission' => 100];
http_response_code(200);
ob_start();
require __DIR__ . '/../includes/social_calendar.php';
$allowedPage = ob_get_clean();
sc_check(strpos($allowedPage, 'id="sc-form"') !== false && !empty($_SESSION['social_calendar_csrf']), 'Individually allowed user receives the form and CSRF token.');
echo "social_calendar: $checks checks passed (isolated MySQL database).\n";
