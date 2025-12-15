<?php
declare(strict_types=1);

namespace BlackCat\Jobs\CoreCompat;

use BlackCat\Core\Database;
use BlackCat\Jobs\SystemJobsQueue;
use BlackCat\Database\Packages\SystemJobs\Repository\SystemJobRepository;

/**
 * Backwards-compat class for legacy `JobQueue` (core-only apps).
 *
 * Maps legacy `job_queue` semantics to `system_jobs`.
 */
final class JobQueue
{
    private readonly SystemJobsQueue $queue;

    public function __construct(\PDO $db)
    {
        Database::initFromPdo($db);
        $this->queue = new SystemJobsQueue(Database::getInstance());
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function push(array $payload, int $delaySeconds = 0, int $maxAttempts = 5): int|string
    {
        $payload['_legacy_max_attempts'] = max(1, $maxAttempts);
        $payload['_legacy_type'] = $payload['_legacy_type'] ?? 'legacy';
        $id = $this->queue->enqueue((string)$payload['_legacy_type'], $payload, $delaySeconds);
        return $id > 0 ? (string)$id : '0';
    }

    /**
     * @return array<string,mixed>|null
     */
    public function fetchNext(): ?array
    {
        $job = $this->queue->claimNext();
        if (!is_array($job)) {
            return null;
        }

        $payload = $job['payload'] ?? null;
        $decoded = [];
        if (is_string($payload) && $payload !== '') {
            $decoded = json_decode($payload, true) ?: [];
        } elseif (is_array($payload)) {
            $decoded = $payload;
        }

        $job['payload'] = $decoded;
        // Legacy shape compatibility (best-effort)
        $job['attempts'] = (int)($job['retries'] ?? 0);
        $job['max_attempts'] = isset($decoded['_legacy_max_attempts']) ? (int)$decoded['_legacy_max_attempts'] : null;
        $job['run_after'] = $job['scheduled_at'] ?? null;
        return $job;
    }

    public function markSuccess(int|string $id): void
    {
        $id = (int)$id;
        $this->queue->markDone($id);
    }

    public function markFailed(int|string $id, string $errorMsg): void
    {
        $id = (int)$id;
        $maxRetries = null;
        try {
            $repo = new SystemJobRepository(Database::getInstance());
            $row = $repo->getById($id, false);
            if (is_array($row)) {
                $payload = $row['payload'] ?? null;
                $decoded = null;
                if (is_string($payload) && $payload !== '') {
                    $decoded = json_decode($payload, true);
                } elseif (is_array($payload)) {
                    $decoded = $payload;
                }
                if (is_array($decoded) && isset($decoded['_legacy_max_attempts'])) {
                    $maxRetries = max(0, (int)$decoded['_legacy_max_attempts']);
                }
            }
        } catch (\Throwable) {
            $maxRetries = null;
        }

        $this->queue->markFailed($id, $errorMsg, 60, $maxRetries);
    }
}
