<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/app_settings_test_support.php';
require dirname(__DIR__) . '/includes/app_settings_view.php';
require dirname(__DIR__) . '/includes/cron_run_history.php';

function auth_can(string $permission): bool
{
    return $permission === 'orders.view';
}

function checkCronHistory(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = settingsTestDatabase();
// Keep the migration's column definitions, adapting only MariaDB-specific DDL.
$sql = file_get_contents(dirname(__DIR__) . '/db/cron_run_history.sql');
$sql = preg_replace('/id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,/', 'id INTEGER PRIMARY KEY AUTOINCREMENT,', $sql);
$sql = preg_replace('/,\s*PRIMARY KEY \(id\),[\s\S]*$/', ');', $sql);
$pdo->exec($sql);
$pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT, external_order_id TEXT)");
$pdo->exec("INSERT INTO orders (id, order_number) VALUES (10, 'TEST-10')");

$run = CronHistoryRun::start($pdo, 'development', 'order_priorities', false);
checkCronHistory($run !== null, 'History writer cannot start a run');
checkCronHistory($pdo->query('SELECT status FROM cron_run_history')->fetchColumn() === 'running', 'Record start immediately');
for ($i = 0; $i < 30; $i++) {
    $run->recordResult('missing_history', 10 + $i);
}
$run->finish('warning');
$run->finish('failed');
$row = $pdo->query('SELECT * FROM cron_run_history')->fetch(PDO::FETCH_ASSOC);
$details = json_decode($row['details_json'], true, 512, JSON_THROW_ON_ERROR);
checkCronHistory($row['status'] === 'warning' && $row['run_mode'] === 'dry_run', 'Persist warning and dry-run mode once');
checkCronHistory(count($details['rows']) === 25 && $details['total'] === 30, 'Bound details without losing total');
checkCronHistory(json_decode($row['counters_json'], true)['missing_history'] === 30, 'Keep all counters');

$legacyMessage = 'FedEx integrácia je pre toto prostredie vypnutá.';
CronHistoryRun::start($pdo, 'development', 'fedex_tracking', true)->finish('skipped', $legacyMessage);
CronHistoryRun::start($pdo, 'production', 'fedex_tracking', true)->finish('success', 'Production-only row');
$failedRun = CronHistoryRun::start($pdo, 'development', 'custom_order_statuses', true);
$failedRun->recordResult('changed', 7);
$failedRun->finish('failed', CronHistoryRun::CUSTOM_STATUSES_FAILED);

$store = new AppSettingsStore($pdo, settingsTestConfig());
ob_start();
appRenderSettings($store, 'cron', 'unused');
$html = ob_get_clean();
checkCronHistory(str_contains($html, 'Cron Run History') && str_contains($html, 'Completed with warnings')
    && str_contains($html, 'Skipped') && str_contains($html, 'Failed')
    && str_contains($html, 'Missing status history') && str_contains($html, 'Orders (25 of 30)')
    && str_contains($html, CronHistoryRun::CUSTOM_STATUSES_FAILED), 'Render English history, statuses and results');
checkCronHistory(str_contains($html, 'TEST-10#order-10') && !str_contains($html, 'custom_order_id=7'), 'Gate order links by access');
checkCronHistory(!str_contains($html, 'Production-only row') && !str_contains($html, 'class="as-form"'), 'Keep environment and forms separate');
checkCronHistory(substr_count($html, 'No successful run yet') === 3, 'Ignore test, skipped and failed runs for last success');

$_GET['job'] = 'fedex_tracking';
ob_start();
appRenderSettings($store, 'cron', 'unused');
$filtered = ob_get_clean();
checkCronHistory(str_contains($filtered, CronHistoryRun::FEDEX_DISABLED) && !str_contains($filtered, $legacyMessage)
    && !str_contains($filtered, 'TEST-10'), 'Job filter and translation of previously stored messages');

CronHistoryRun::start($pdo, 'development', 'fedex_tracking', true)->finish('success');
ob_start();
appRenderSettings($store, 'cron', 'unused');
$withSuccess = ob_get_clean();
checkCronHistory(substr_count($withSuccess, 'No successful run yet') === 2, 'Include completed local apply runs in last success');

echo "Cron history: all checks passed.\n";
