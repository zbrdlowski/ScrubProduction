<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Uses only a connection-local temporary table; no application records are changed.
$connection = getenv('SOCIAL_CALENDAR_TEST_CONN');
if (!$connection || !is_file($connection)) throw new RuntimeException('Set SOCIAL_CALENDAR_TEST_CONN to the development connection file.');
require $connection;
require __DIR__ . '/../scripts/social_calendar/service.php';
$schema = explode(';', file_get_contents(__DIR__ . '/../db/social_calendar.sql'))[0];
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $schema));
$pdo->exec(file_get_contents(__DIR__ . '/../db/social_calendar_tasks.sql'));
$pdo->exec(file_get_contents(__DIR__ . '/../db/social_calendar_tasks.sql'));
if (strpos($pdo->query('SHOW CREATE TABLE social_calendar_posts')->fetch(PDO::FETCH_NUM)[1], 'CREATE TEMPORARY TABLE') !== 0) throw new RuntimeException('Temporary test table required.');
$checks = 0;
function taskCheck(bool $ok, string $message): void { global $checks; ++$checks; if (!$ok) throw new RuntimeException($message); }
function taskFails(callable $fn, int $code): void {
    try { $fn(); } catch (SocialCalendarError $e) { taskCheck($e->getCode() === $code, 'Expected failure ' . $code); return; }
    throw new RuntimeException('Expected failure ' . $code);
}
$data = ['title' => 'Launch reel', 'platform' => 'instagram', 'content_type' => 'reel', 'status' => 'idea', 'caption' => 'Caption', 'notes' => 'Shoot on location.', 'asset_url' => 'https://example.com/asset', 'thumbnail_url' => 'https://example.com/cover.jpg'];
$id = sc_mutate($pdo, 701, 'save_task', $data)['id'];
$result = sc_read($pdo, ['month' => '2026-12']);
taskCheck(count($result['tasks']) === 1 && !$result['posts'], 'Undated task is listed only in the sidebar.');
taskCheck($result['tasks'][0]['publish_date'] === null && $result['tasks'][0]['publish_time'] === '', 'Task does not require date or time.');
taskCheck(count(sc_read($pdo, ['month' => '2027-01'])['tasks']) === 1, 'Tasks are independent of selected month.');
sc_mutate($pdo, 702, 'save_task', array_replace($data, ['id' => $id, 'version' => 1, 'status' => 'created', 'notes' => 'Final cut ready.']));
taskFails(fn() => sc_mutate($pdo, 701, 'plan_task', ['id' => $id, 'version' => 1, 'publish_date' => '2026-12-20']), 409);
taskFails(fn() => sc_mutate($pdo, 701, 'plan_task', ['id' => $id, 'version' => 2, 'publish_date' => '2026-02-30']), 422);
taskCheck(count(sc_read($pdo, ['month' => '2026-12'])['tasks']) === 1, 'Rejected drop preserves task.');
sc_mutate($pdo, 701, 'plan_task', ['id' => $id, 'version' => 2, 'publish_date' => '2026-12-20']);
$result = sc_read($pdo, ['month' => '2026-12']);
taskCheck(!$result['tasks'] && count($result['posts']) === 1, 'Drop moves task into selected month.');
$post = $result['posts'][0];
taskCheck($post['id'] === $id && $post['version'] === 3 && $post['status'] === 'created', 'Move retains identity and workflow status.');
taskCheck($post['caption'] === 'Caption' && $post['notes'] === 'Final cut ready.' && $post['asset_url'] === $data['asset_url'], 'All task details survive planning.');
taskFails(fn() => sc_mutate($pdo, 701, 'plan_task', ['id' => $id, 'version' => 2, 'publish_date' => '2026-12-21']), 409);
taskFails(fn() => sc_mutate($pdo, 701, 'plan_task', ['id' => $id, 'version' => 3, 'publish_date' => '2026-12-21']), 409);
taskCheck((int) $pdo->query('SELECT COUNT(*) FROM social_calendar_posts')->fetchColumn() === 1, 'Repeated drops never duplicate posts.');
sc_mutate($pdo, 701, 'save', array_replace($post, ['publish_time' => '14:30', 'status' => 'scheduled']));
taskCheck(sc_read($pdo, ['month' => '2026-12'])['posts'][0]['publish_time'] === '14:30', 'Planned post can be fine-tuned.');
$new = sc_mutate($pdo, 701, 'save_task', $data)['id'];
sc_mutate($pdo, 701, 'save', array_replace($data, ['id' => $new, 'version' => 1, 'publish_date' => '2027-01-03']));
taskCheck(count(sc_read($pdo, ['month' => '2027-01'])['posts']) === 1, 'Plan form supports another month.');
$deleted = sc_mutate($pdo, 701, 'save_task', $data)['id'];
sc_mutate($pdo, 701, 'delete', ['id' => $deleted, 'version' => 1]);
taskCheck(!sc_read($pdo, ['month' => '2026-12'])['tasks'], 'Task deletion works.');
taskFails(fn() => sc_mutate($pdo, 701, 'save_task', array_replace($data, ['status' => 'invalid'])), 422);
taskFails(fn() => sc_mutate($pdo, 0, 'plan_task', ['id' => $id, 'version' => 4, 'publish_date' => '2026-12-21']), 401);
sc_mutate($pdo, 702, 'move_post', ['id' => $id, 'version' => 4, 'publish_date' => '2027-01-15']);
$moved = sc_query($pdo, 'SELECT * FROM social_calendar_posts WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
taskCheck($moved['publish_date'] === '2027-01-15' && $moved['publish_time'] === '14:30:00' && $moved['status'] === 'scheduled', 'Moving across months preserves time and status.');
taskFails(fn() => sc_mutate($pdo, 701, 'move_post', ['id' => $id, 'version' => 4, 'publish_date' => null]), 409);
taskFails(fn() => sc_mutate($pdo, 701, 'move_post', ['id' => $id, 'version' => 5, 'publish_date' => 'invalid']), 422);
taskFails(fn() => sc_mutate($pdo, 701, 'move_post', ['id' => $id, 'version' => 5]), 422);
sc_mutate($pdo, 702, 'move_post', ['id' => $id, 'version' => 5, 'publish_date' => null]);
$returned = sc_read($pdo, ['month' => '2026-12'])['tasks'][0];
taskCheck($returned['id'] === $id && $returned['publish_time'] === '14:30' && $returned['status'] === 'scheduled' && $returned['notes'] === $post['notes'], 'Return to ideas retains the same record and all details.');
taskCheck($returned['thumbnail_url'] === $data['thumbnail_url'], 'Cover image survives creation, edits and moving back to ideas.');
taskFails(fn() => sc_mutate($pdo, 701, 'save_task', array_replace($data, ['thumbnail_url' => 'javascript:alert(1)'])), 422);
taskFails(fn() => sc_mutate($pdo, 701, 'move_post', ['id' => $id, 'version' => 6, 'publish_date' => null]), 409);
sc_mutate($pdo, 702, 'save_task', array_replace($returned, ['title' => 'Edited after return']));
sc_mutate($pdo, 702, 'plan_task', ['id' => $id, 'version' => 7, 'publish_date' => '2026-12-28']);
$replanned = sc_read($pdo, ['month' => '2026-12'])['posts'][0];
taskCheck($replanned['id'] === $id && $replanned['publish_time'] === '14:30' && $replanned['title'] === 'Edited after return', 'Editing and replanning returned ideas preserves time.');
taskFails(fn() => sc_mutate($pdo, 0, 'move_post', ['id' => $id, 'version' => 8, 'publish_date' => null]), 401);
echo "social_calendar_tasks: $checks checks passed using a temporary table.\n";
