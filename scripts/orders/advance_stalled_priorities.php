<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
$args = array_slice($argv, 1);
if ($args === ['--help']) {
    echo "Usage: php scripts/orders/advance_stalled_priorities.php [--dry-run|--apply]\n";
    echo "Default: preview. Deadline after 7 working days without any eligible item status change.\n";
    exit(0);
}
if ($args && $args !== ['--dry-run'] && $args !== ['--apply']) {
    fwrite(STDERR, "Invalid arguments. Use --help.\n");
    exit(2);
}
require_once dirname(__DIR__, 2) . '/includes/orders_priority_automation.php';
require_once dirname(__DIR__, 2) . '/includes/cron_run_history.php';
$run = null;
$finished = false;
register_shutdown_function(static function () use (&$finished, &$run): void {
    // The existing connector exits directly if it cannot connect.
    if (!$finished) {
        if ($run !== null) {
            $run->finish('failed', CronHistoryRun::INTERRUPTED);
        }
        exit(1);
    }
});
try {
    require dirname(__DIR__, 2) . '/includes/conn.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $apply = $args === ['--apply'];
    $run = CronHistoryRun::start($pdo, appSettingsStore()->environment(), 'order_priorities', $apply);
    $holidays = ordersPriorityHolidays();
    echo $apply ? "Mode: APPLY\n" : "Mode: DRY RUN\n";
    $counts = ordersPriorityRunAutomation($conn, $apply, $holidays, static function (array $row) use ($run): void {
        if ($run !== null) {
            $run->recordResult($row['result'], $row['order_id']);
        }
        if (in_array($row['result'], ['changed', 'due', 'missing_history'], true)) {
            echo json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        }
    });
    echo json_encode(['summary' => $counts], JSON_THROW_ON_ERROR), "\n";
    if ($run !== null) {
        $run->finish($counts['missing_history'] > 0 ? 'warning' : 'success', null, $counts);
    }
    $finished = true;
    exit(0);
} catch (Throwable $e) {
    if ($run !== null) {
        $run->finish('failed', CronHistoryRun::PRIORITIES_FAILED);
    }
    fwrite(STDERR, 'Priority automation failed: ' . $e->getMessage() . "\n");
    $finished = true;
    exit(1);
}
