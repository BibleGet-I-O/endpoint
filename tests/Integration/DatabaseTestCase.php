<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration;

use BibleGet\Api\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Base class for integration tests that require a database connection.
 *
 * Database credentials are loaded from .env.test by the test bootstrap.
 * Resets Connection singleton between tests and cleans transient data
 * (counter, request logs) after each test.
 */
abstract class DatabaseTestCase extends TestCase
{
    private string $testYear;

    protected function setUp(): void
    {
        $this->testYear = date('Y');

        // Reset singleton so each test starts fresh
        Connection::reset();

        // Verify DB is reachable
        try {
            Connection::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Test database not available: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        // Clean transient tables using the year captured at setUp
        try {
            $pdo = Connection::getConnection();
            $pdo->exec('UPDATE counter SET good = 0, bad = 0');
            $pdo->exec('DELETE FROM requests_log__' . $this->testYear);
            $pdo->exec('DELETE FROM curl_error');
        } catch (\Throwable) {
            // DB not available (test was skipped), nothing to clean
        }

        Connection::reset();
    }

    protected function getConnection(): \PDO
    {
        return Connection::getConnection();
    }

    /**
     * Makes nearest-neighbour queries on this test's connection exact. The tests give many verses one identical
     * embedding, and an HNSW index scan over identical vectors returns fewer rows than its LIMIT, a different number
     * on each run. The handlers share this connection (Connection is a singleton, reset between tests).
     */
    protected function useExactVectorSearch(): void
    {
        try {
            $this->getConnection()->exec('SET enable_indexscan = off');
        } catch (\Throwable) {
            // DB not available: setUp has already skipped the test
        }
    }
}
