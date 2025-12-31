<?php
declare(strict_types=1);

namespace BlackCat\Jobs;

use BlackCat\Core\Database;
use BlackCat\Database\Packages\SystemJobs\Criteria;
use BlackCat\Database\Packages\SystemJobs\Repository\SystemJobRepository;

final class SystemJobsQueue
{
    private readonly SystemJobRepository $jobs;

    public function __construct(
        private readonly Database $db,
        ?SystemJobRepository $jobs = null,
    ) {
        $this->jobs = $jobs ?? new SystemJobRepository($db);
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function enqueue(string $jobType, array $payload, int $delaySeconds = 0): int
    {
        $jobType = trim($jobType);
        if ($jobType === '') {
            throw new \InvalidArgumentException('jobType must not be empty');
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Unable to encode job payload');
        }

        $scheduledAt = null;
        if ($delaySeconds > 0) {
            $scheduledAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify('+' . $delaySeconds . ' seconds')
                ->format('Y-m-d H:i:s.u');
        }

        $this->jobs->insert([
            'job_type' => $jobType,
            'payload' => $json,
            'status' => 'pending',
            'retries' => 0,
            'scheduled_at' => $scheduledAt,
        ]);

        $id = $this->db->lastInsertId();
        if (!is_string($id) || !ctype_digit($id)) {
            return 0;
        }
        return (int)$id;
    }

    /**
     * Claim next eligible job using SKIP LOCKED.
     *
     * @return array<string,mixed>|null
     */
    public function claimNext(int $lockSeconds = 300, ?string $worker = null): ?array
    {
        $worker = is_string($worker) && trim($worker) !== '' ? trim($worker) : 'blackcat-jobs-worker';
        $lockSeconds = max(30, $lockSeconds);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d H:i:s.u');
        $lockUntil = $now->modify('+' . $lockSeconds . ' seconds')->format('Y-m-d H:i:s.u');

        return $this->db->transaction(function () use ($worker, $nowSql, $lockUntil): ?array {
            $crit = Criteria::fromDb($this->db)
                ->where('status', '=', 'pending')
                ->orderBy('created_at', 'ASC')
                ->setPerPage(50)
                ->setPage(1);

            // scheduled_at is NULL (immediate) OR <= now
            $crit->whereRaw('(scheduled_at IS NULL OR scheduled_at <= :now_sched)', ['now_sched' => $nowSql]);
            // lock expired OR empty
            $crit->whereRaw('(locked_until IS NULL OR locked_until <= :now_lock)', ['now_lock' => $nowSql]);

            $page = $this->jobs->paginate($crit);
            $items = is_array($page['items'] ?? null) ? (array)$page['items'] : [];
            if ($items === []) {
                return null;
            }

            foreach ($items as $row) {
                if (!is_array($row) || !isset($row['id'])) {
                    continue;
                }
                $id = (int)$row['id'];
                if ($id <= 0) {
                    continue;
                }

                $locked = $this->jobs->lockById($id, 'skip_locked');
                if (!is_array($locked)) {
                    continue;
                }

                $status = (string)($locked['status'] ?? '');
                if ($status !== 'pending') {
                    continue;
                }

                if (!$this->isEligibleNow($locked['scheduled_at'] ?? null, $nowSql)) {
                    continue;
                }
                if (!$this->isEligibleNow($locked['locked_until'] ?? null, $nowSql)) {
                    continue;
                }

                $updated = $this->jobs->updateById($id, [
                    'status' => 'processing',
                    'locked_by' => $worker,
                    'locked_until' => $lockUntil,
                    'started_at' => $locked['started_at'] ?? $nowSql,
                    'updated_at' => $nowSql,
                ]);
                if ($updated <= 0) {
                    continue;
                }

                $locked['status'] = 'processing';
                $locked['locked_by'] = $worker;
                $locked['locked_until'] = $lockUntil;
                $locked['started_at'] = $locked['started_at'] ?? $nowSql;
                $locked['updated_at'] = $nowSql;
                return $locked;
            }

            return null;
        });
    }

    public function markDone(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $this->jobs->updateById($id, [
            'status' => 'done',
            'finished_at' => $now,
            'locked_by' => null,
            'locked_until' => null,
            'updated_at' => $now,
        ]);
    }

    public function markFailed(int $id, string $error, int $retryDelaySeconds = 60, ?int $maxRetries = null): void
    {
        if ($id <= 0) {
            return;
        }

        $row = $this->jobs->getById($id, false);
        if (!is_array($row)) {
            return;
        }

        $retries = max(0, (int)($row['retries'] ?? 0));
        $retries++;
        $maxRetries = $maxRetries !== null ? max(0, $maxRetries) : null;

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d H:i:s.u');
        $next = $now->modify('+' . max(1, $retryDelaySeconds) . ' seconds')->format('Y-m-d H:i:s.u');

        $finalStatus = ($maxRetries !== null && $maxRetries > 0 && $retries >= $maxRetries) ? 'failed' : 'pending';

        $this->jobs->updateById($id, [
            'status' => $finalStatus,
            'retries' => $retries,
            'error' => substr($error, 0, 5000),
            'locked_by' => null,
            'locked_until' => null,
            'scheduled_at' => $finalStatus === 'pending' ? $next : ($row['scheduled_at'] ?? null),
            'updated_at' => $nowSql,
        ]);
    }

    private function isEligibleNow(mixed $value, string $nowSql): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s.u') <= $nowSql;
        }
        if (!is_string($value)) {
            return true;
        }
        return $value <= $nowSql;
    }
}
