<?php
declare(strict_types=1);

function cronHistoryJobs(): array
{
    return [
        'fedex_tracking' => 'FedEx tracking',
        'custom_order_statuses' => 'Custom order status automation',
        'order_priorities' => 'Production order priority automation',
    ];
}

final class CronHistoryRun
{
    public const INTERRUPTED = 'The run ended without reporting a result.';
    public const PRIORITIES_FAILED = 'Order priority automation failed. See the cron log for details.';
    public const CUSTOM_STATUSES_FAILED = 'Custom order status automation failed. See the cron log for details.';
    public const FEDEX_DISABLED = 'The FedEx integration is disabled for this environment.';
    public const FEDEX_FAILED = 'FedEx tracking sync failed. See the cron log for details.';

    private const DETAIL_LIMIT = 25;

    private PDO $pdo;
    private int $id;
    private array $counters = [];
    private array $details = [];
    private int $detailCount = 0;
    private bool $finished = false;

    private function __construct(PDO $pdo, int $id)
    {
        $this->pdo = $pdo;
        $this->id = $id;
    }

    public static function start(PDO $pdo, string $environment, string $job, bool $apply): ?self
    {
        try {
            $stmt = $pdo->prepare('INSERT INTO cron_run_history
                (environment, job_key, run_mode, started_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$environment, $job, $apply ? 'apply' : 'dry_run', gmdate('Y-m-d H:i:s')]);
            $run = new self($pdo, (int) $pdo->lastInsertId());
            register_shutdown_function(static function () use ($run): void {
                if (!$run->finished) {
                    $run->finish('failed', self::INTERRUPTED);
                }
            });
            return $run;
        } catch (Throwable $e) {
            fwrite(STDERR, "Cron history unavailable; check the migration and database access.\n");
            return null;
        }
    }

    public function recordResult(string $result, int $orderId): void
    {
        $this->counters[$result] = ($this->counters[$result] ?? 0) + 1;
        if (in_array($result, ['changed', 'due', 'missing_history'], true)) {
            $this->recordDetail($orderId, $result);
        }
    }

    public function recordDetail(int $orderId, string $result): void
    {
        $this->detailCount++;
        if (count($this->details) < self::DETAIL_LIMIT) {
            $this->details[] = ['order_id' => $orderId, 'result' => $result];
        }
    }

    public function finish(string $status, ?string $message = null, ?array $counters = null): void
    {
        if ($this->finished) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare('UPDATE cron_run_history
                SET status = ?, finished_at = ?, counters_json = ?, details_json = ?, message = ?
                WHERE id = ?');
            $stmt->execute([
                $status,
                gmdate('Y-m-d H:i:s'),
                json_encode($counters ?? $this->counters, JSON_THROW_ON_ERROR),
                json_encode(['rows' => $this->details, 'total' => $this->detailCount], JSON_THROW_ON_ERROR),
                $message,
                $this->id,
            ]);
            $this->finished = true;
        } catch (Throwable $e) {
            fwrite(STDERR, "Cron history result could not be saved.\n");
        }
    }
}
