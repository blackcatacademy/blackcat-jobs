<?php
declare(strict_types=1);

namespace BlackCat\Jobs\Tests\Integration;

use BlackCat\Core\Database;
use BlackCat\Database\Packages\SystemJobs\SystemJobsModule;
use BlackCat\Jobs\SystemJobsQueue;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Requires a real DB (MySQL/Postgres); fails if a DB is not reachable.
 */
#[RunClassInSeparateProcess]
#[PreserveGlobalState(false)]
final class SystemJobsQueueIntegrationTest extends TestCase
{
    public function testEnqueueClaimDone(): void
    {
        $db = $this->initDbOrFail();
        $dialect = $db->dialect();

        (new SystemJobsModule())->install($db, $dialect);
        $this->wipeTables($db, ['system_jobs']);

        $q = new SystemJobsQueue($db);
        $id = $q->enqueue('test', ['x' => 1], delaySeconds: 0);
        self::assertGreaterThan(0, $id);

        $job = $q->claimNext(lockSeconds: 120, worker: 'phpunit');
        self::assertIsArray($job);
        self::assertSame('processing', (string)($job['status'] ?? ''));

        $q->markDone((int)($job['id'] ?? 0));
    }

    private function initDbOrFail(): Database
    {
        $dsn = (string)(getenv('DB_DSN') ?: '');
        if ($dsn === '') {
            self::fail('Integration tests require a real DB. Set DB_DSN/DB_USER/DB_PASSWORD (use a disposable test database).');
        }

        Database::init([
            'dsn' => $dsn,
            'user' => getenv('DB_USER') ?: null,
            'pass' => getenv('DB_PASSWORD') ?: null,
        ]);

        return Database::getInstance();
    }

    /**
     * @param list<string> $tables
     */
    private function wipeTables(Database $db, array $tables): void
    {
        foreach ($tables as $table) {
            $table = trim($table);
            if ($table === '') {
                continue;
            }
            try {
                $db->exec('DELETE FROM ' . $table);
            } catch (\Throwable) {
            }
        }
    }
}
