<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Services;

use BibleGet\Api\Services\RequestStats\V3StatsImporter;
use BibleGet\Tests\Integration\DatabaseTestCase;

final class V3StatsImporterTest extends DatabaseTestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->wipe();
        $this->dir = sys_get_temp_dir() . '/v3stats-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $files = [
            'monthly' => ["2020-01-01\twordpress\t8.0\tUS\t7", "2020-01-01\twordpress\t8.1\tIT\t3", "2020-01-01\tmonitor.us\t\tUS\t50", "2020-02-01\tunknown\t\t\t4"],
            'verses'  => ["2020\t0\tNABRE\t51\t3\t16\t5\t0", "2020\t1\tNABRE\t51\t3\t16\t99\t0"],
            'domains' => ["2020\thttps://Example.org\t12", "2020\thttp://example.org\t3", "2020\t\t9"],
            'quarter' => ["2026-09-01 00:15:00\t10\t4", "2026-09-01 00:30:00\t0\t0"],
            'counter' => ["2020-01-01 00:00:02\t6", "2020-01-01 00:15:01\t0", "2026-09-01 00:15:02\t99"],
        ];
        foreach ($files as $name => $lines) {
            file_put_contents($this->dir . '/' . $name . '.tsv', implode("\n", $lines) . "\n");
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        if (!$this->status()->isSkipped()) {
            $this->wipe();
        }
        parent::tearDown();
    }

    private function wipe(): void
    {
        $this->getConnection()->exec('TRUNCATE stats_requests_monthly, stats_quarter_hourly, stats_verse_yearly, stats_domains_yearly, stats_countries_monthly, stats_state');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $stmt = $this->getConnection()->query($sql);
        self::assertNotFalse($stmt);
        return $stmt->fetchAll();
    }

    public function testImportsTheV3HistoryOnce(): void
    {
        $counts = ( new V3StatsImporter($this->getConnection()) )->import($this->dir);
        self::assertSame(['monthly' => 4, 'verses' => 2, 'domains' => 3, 'quarter' => 2, 'counter' => 3], $counts);

        self::assertEquals([
            ['month' => '2020-01-01', 'source' => 'client', 'client' => 'wordpress', 'requests' => 10],
            ['month' => '2020-01-01', 'source' => 'probe', 'client' => 'monitor.us', 'requests' => 50],
            ['month' => '2020-02-01', 'source' => 'client', 'client' => 'unknown', 'requests' => 4],
        ], $this->rows('SELECT month, source, client, requests FROM stats_requests_monthly ORDER BY month, source'));
        self::assertEquals(
            [['country' => 'IT', 'requests' => 3], ['country' => 'US', 'requests' => 57]],
            $this->rows('SELECT country, requests FROM stats_countries_monthly ORDER BY country')
        );
        self::assertEquals(
            [['source' => 'client', 'explicit_hits' => 5], ['source' => 'probe', 'explicit_hits' => 99]],
            $this->rows('SELECT source, explicit_hits FROM stats_verse_yearly ORDER BY source')
        );
        self::assertEquals([['domain' => 'example.org', 'requests' => 15]], $this->rows('SELECT domain, requests FROM stats_domains_yearly'));
        // the rebuilt quarters win over the old counter's, which fills the rest
        self::assertEquals([
            ['t' => '2020-01-01 00:00', 'source' => 'client', 'requests' => 6],
            ['t' => '2026-09-01 00:15', 'source' => 'client', 'requests' => 6],
            ['t' => '2026-09-01 00:15', 'source' => 'probe', 'requests' => 4],
        ], $this->rows("SELECT to_char(ts, 'YYYY-MM-DD HH24:MI') AS t, source, requests FROM stats_quarter_hourly ORDER BY ts, source"));

        $this->expectException(\RuntimeException::class);
        ( new V3StatsImporter($this->getConnection()) )->import($this->dir);
    }

    public function testAMissingFileLeavesNothingBehind(): void
    {
        unlink($this->dir . '/counter.tsv');
        try {
            ( new V3StatsImporter($this->getConnection()) )->import($this->dir);
            self::fail('A missing file was accepted');
        } catch (\RuntimeException) {
            self::assertSame([], $this->rows('SELECT 1 FROM stats_state'));
            self::assertSame([], $this->rows('SELECT 1 FROM stats_requests_monthly'));
        }
    }
}
