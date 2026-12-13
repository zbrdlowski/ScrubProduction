<?php
declare(strict_types=1);

// Server cron entry point. No session or public HTTP trigger.
if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit('CLI only.');
}
$args = array_slice($argv, 1);
if ($args === ['--help']) {
  echo "Usage: php scripts/custom_orders/advance_statuses.php [--dry-run|--apply]\n";
  echo "Default: preview only. --apply writes status changes and activity history.\n";
  exit(0);
}
if ($args && $args !== ['--dry-run'] && $args !== ['--apply']) {
  fwrite(STDERR, "Invalid arguments. Use --help.\n");
  exit(2);
}
$apply = $args === ['--apply'];
require_once __DIR__ . '/status_automation.php';
require_once dirname(__DIR__, 2) . '/includes/cron_run_history.php';
$run = null;

// conn.php exits on a connection failure. Ensure cron receives a nonzero exit
// instead of reporting a successful run when that legacy connector exits early.
$finished = false;
register_shutdown_function(static function () use (&$finished, &$run): void {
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
  $run = CronHistoryRun::start($pdo, appSettingsStore()->environment(), 'custom_order_statuses', $apply);
  echo $apply ? "Mode: APPLY\n" : "Mode: DRY RUN\n";
  $counts = customOrdersRunStatusAutomation($conn, $apply, static function (array $row) use ($run): void {
    if ($run !== null) {
      $run->recordResult($row['result'], $row['id']);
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
    $run->finish('failed', CronHistoryRun::CUSTOM_STATUSES_FAILED);
  }
  fwrite(STDERR, 'Status automation failed: ' . $e->getMessage() . "\n");
  $finished = true;
  exit(1);
}
