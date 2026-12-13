<?php
declare(strict_types=1);
require_once __DIR__ . '/cron_run_history.php';

function appRenderCronHistory(string $environment): void
{
    global $pdo;
    $jobs = cronHistoryJobs();
    $job = is_string($_GET['job'] ?? null) ? $_GET['job'] : '';
    $job = isset($jobs[$job]) ? $job : '';
    $before = filter_var($_GET['before'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $params = ['environment' => $environment];
    $where = 'environment = :environment';
    if ($job !== '') {
        $where .= ' AND job_key = :job';
        $params['job'] = $job;
    }
    if ($before !== false) {
        $where .= ' AND id < :before';
        $params['before'] = $before;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM cron_run_history WHERE $where ORDER BY id DESC LIMIT 51");
        $stmt->execute($params);
        $runs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT job_key, MAX(finished_at) FROM cron_run_history
            WHERE environment = ? AND run_mode = 'apply' AND status = 'success' GROUP BY job_key");
        $stmt->execute([$environment]);
        $lastSuccess = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        echo '<div class="alert alert-warning">Cron run history is unavailable. Check that db/cron_run_history.sql has been imported and that the database account has access.</div>';
        return;
    }

    $hasOlder = count($runs) > 50;
    if ($hasOlder) {
        array_pop($runs);
    }
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $formatTime = static function (?string $value): string {
        if ($value === null) {
            return '–';
        }
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d.m.Y H:i:s');
    };
    $statuses = [
        'running' => ['Started, no result yet', 'info'],
        'success' => ['Succeeded', 'success'],
        'warning' => ['Completed with warnings', 'warning'],
        'failed' => ['Failed', 'danger'],
        'skipped' => ['Skipped', 'secondary'],
    ];
    $legacyMessages = [
        'Beh sa ukončil bez výsledku.' => CronHistoryRun::INTERRUPTED,
        'Automatizácia priorít zlyhala. Podrobnosti sú v logu cronu.' => CronHistoryRun::PRIORITIES_FAILED,
        'Automatizácia stavov zlyhala. Podrobnosti sú v logu cronu.' => CronHistoryRun::CUSTOM_STATUSES_FAILED,
        'FedEx integrácia je pre toto prostredie vypnutá.' => CronHistoryRun::FEDEX_DISABLED,
        'Synchronizácia FedEx zlyhala. Podrobnosti sú v logu cronu.' => CronHistoryRun::FEDEX_FAILED,
    ];
    $results = [
        'checked_tracking_numbers' => 'Tracking numbers checked', 'checked_rows' => 'Rows checked',
        'delivered_orders' => 'Orders marked delivered', 'updated_tracking_rows' => 'Tracking rows updated',
        'errors' => 'Errors', 'tracking_error' => 'No tracking result returned',
        'delivered' => 'Marked as delivered', 'changed' => 'Updated',
        'due' => 'Due for update', 'not_due' => 'Not due yet',
        'missing_history' => 'Missing status history', 'preserved_priority' => 'Existing priority kept',
        'no_items' => 'No eligible items', 'excluded' => 'Excluded', 'ineligible' => 'Ineligible',
    ];
    $filterUrl = 'index.php?' . http_build_query(['page' => 'app_settings', 'section' => 'cron', 'job' => $job]);
    $canSeeOrders = auth_can('orders.view');
    $canSeeCustomOrders = auth_can('custom_orders.view');
    $orderReferences = [];
    if ($canSeeOrders) {
        foreach ($runs as $entry) {
            if ($entry['job_key'] === 'custom_order_statuses') {
                continue;
            }
            $details = json_decode((string) $entry['details_json'], true);
            foreach ($details['rows'] ?? [] as $detail) {
                $orderReferences[(int) $detail['order_id']] = '';
            }
        }
        if ($orderReferences) {
            $placeholders = implode(',', array_fill(0, count($orderReferences), '?'));
            try {
                $stmt = $pdo->prepare("SELECT id, COALESCE(NULLIF(order_number, ''), external_order_id)
                    FROM orders WHERE id IN ($placeholders)");
                $stmt->execute(array_keys($orderReferences));
                $orderReferences = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (Throwable $e) {
                $orderReferences = [];
            }
        }
    }
    ?>
    <h3 class="mb-3">Last Successful Live Run</h3>
    <dl class="row mb-3">
      <?php foreach ($jobs as $key => $label): ?>
        <dt class="col-sm-6"><?= $h($label) ?></dt>
        <dd class="col-sm-6"><?= isset($lastSuccess[$key]) ? $h($formatTime($lastSuccess[$key])) : 'No successful run yet' ?></dd>
      <?php endforeach; ?>
    </dl>
    <form method="get" class="d-flex flex-wrap align-items-center mb-3">
      <input type="hidden" name="page" value="app_settings">
      <input type="hidden" name="section" value="cron">
      <label for="cron-history-job" class="mr-2 mb-0">Job</label>
      <select class="form-control form-control-sm w-auto mr-2" id="cron-history-job" name="job">
        <option value="">All jobs</option>
        <?php foreach ($jobs as $key => $label): ?>
          <option value="<?= $h($key) ?>" <?= $job === $key ? 'selected' : '' ?>><?= $h($label) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-sm btn-outline-info" type="submit">Apply filter</button>
    </form>
    <?php if (!$runs): ?>
      <p class="as-meta">No runs have been recorded for this selection.</p>
    <?php else: ?>
      <div class="as-table-scroll">
        <table class="table table-sm">
          <thead><tr><th>Started</th><th>Duration</th><th>Job</th><th>Mode</th><th>Status</th><th>Result</th></tr></thead>
          <tbody>
          <?php foreach ($runs as $entry):
              [$statusLabel, $badge] = $statuses[$entry['status']] ?? $statuses['running'];
              $details = json_decode((string) $entry['details_json'], true);
              $counters = json_decode((string) $entry['counters_json'], true) ?: [];
              $duration = $entry['finished_at'] === null ? null : max(0,
                  strtotime($entry['finished_at'] . ' UTC') - strtotime($entry['started_at'] . ' UTC'));
              $isCustom = $entry['job_key'] === 'custom_order_statuses';
          ?>
            <tr>
              <td class="text-nowrap"><?= $h($formatTime($entry['started_at'])) ?></td>
              <td><?= $duration === null ? '–' : $duration . ' s' ?></td>
              <td><?= $h($jobs[$entry['job_key']] ?? $entry['job_key']) ?></td>
              <td class="text-nowrap"><?= $entry['run_mode'] === 'dry_run' ? 'Dry run' : 'Live run' ?></td>
              <td><span class="badge badge-<?= $badge ?>"><?= $statusLabel ?></span></td>
              <td>
                <?php if ($entry['message'] !== null): ?><div><?= $h($legacyMessages[$entry['message']] ?? $entry['message']) ?></div><?php endif; ?>
                <?php foreach ($counters as $key => $count): ?>
                  <span class="badge badge-secondary"><?= $h($results[$key] ?? $key) ?> <?= (int) $count ?></span>
                <?php endforeach; ?>
                <?php if (!empty($details['rows']) && ($isCustom ? $canSeeCustomOrders : $canSeeOrders)): ?>
                  <details class="mt-1">
                    <summary>Orders (<?= count($details['rows']) ?> of <?= (int) $details['total'] ?>)</summary>
                    <ul class="mb-0 pl-4">
                      <?php foreach ($details['rows'] as $detail):
                          $id = (int) $detail['order_id'];
                          $reference = (string) ($orderReferences[$id] ?? '');
                          $url = $isCustom ? 'index.php?page=custom_orders&custom_order_id=' . $id
                              : ($reference !== '' ? 'index.php?page=orders&q=' . rawurlencode($reference) . '#order-' . $id : '');
                      ?>
                        <li>
                          <?php if ($url !== ''): ?><a href="<?= $h($url) ?>">#<?= $id ?></a><?php else: ?>#<?= $id ?><?php endif; ?>
                          · <?= $h($results[$detail['result']] ?? $detail['result']) ?>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  </details>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <?php if ($before !== false): ?><a class="btn btn-sm btn-outline-info" href="<?= $h($filterUrl) ?>">Latest runs</a><?php endif; ?>
    <?php if ($hasOlder): ?><a class="btn btn-sm btn-outline-info" href="<?= $h($filterUrl . '&before=' . end($runs)['id']) ?>">Older runs</a><?php endif; ?>
    <?php
}
