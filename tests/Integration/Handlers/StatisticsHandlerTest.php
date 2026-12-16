<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Handlers;

use BibleGet\Api\Handlers\StatisticsHandler;
use BibleGet\Api\Http\Enum\AcceptHeader;
use BibleGet\Api\Http\Enum\RequestContentType;
use BibleGet\Api\Http\Enum\RequestMethod;
use BibleGet\Api\Http\Exception\BadRequestException;
use BibleGet\Api\Http\Exception\NotFoundException;
use BibleGet\Tests\Integration\DatabaseTestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

/**
 * GET /statistics against the PostgreSQL test database, from hand-made stats_* rows.
 */
final class StatisticsHandlerTest extends DatabaseTestCase
{
    private const NIL = '00000000-0000-0000-0000-000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->wipe();
        $pdo = $this->getConnection();
        $pdo->exec(
            "INSERT INTO stats_requests_monthly (month, source, requests) VALUES
                ('2026-01-01', 'client', 100), ('2026-01-01', 'anonymous', 10), ('2026-01-01', 'reader', 40), ('2026-01-01', 'probe', 500),
                ('2026-02-01', 'client', 30)"
        );
        $pdo->exec(
            "INSERT INTO stats_quarter_hourly (ts, source, requests) VALUES
                ('2026-02-10 10:00:00', 'client', 4), ('2026-02-10 10:00:00', 'reader', 9), ('2026-02-10 10:15:00', 'anonymous', 1),
                ('2026-01-01 10:00:00', 'client', 7)"
        );
        // 2025: John 3:16 asked for by number by clients; 2026: Genesis 1:1, and the reader opens the whole of John 3
        $pdo->exec(
            "INSERT INTO stats_verse_yearly (year, source, application_id, version, book, chapter, verse, explicit_hits, chapter_hits) VALUES
                (2025, 'client', '" . self::NIL . "', 'NABRE', 51, 3, 16, 6, 0),
                (2026, 'client', '" . self::NIL . "', 'NABRE', 51, 3, 16, 2, 0),
                (2026, 'anonymous', '" . self::NIL . "', 'DRB', 1, 1, 1, 5, 0),
                (2026, 'reader', '" . self::NIL . "', 'NABRE', 51, 3, 16, 100, 0),
                (2026, 'probe', '" . self::NIL . "', 'NABRE', 40, 1, 1, 900, 0),
                (2026, 'client', '" . self::NIL . "', 'NABRE', 51, 3, 17, 0, 4),
                (2026, 'client', '" . self::NIL . "', 'NABRE', 2, 1, 0, 3, 0)"
        );
        $pdo->exec("INSERT INTO stats_countries_monthly (month, country, requests) VALUES ('2020-01-01', 'US', 7), ('2020-02-01', 'IT', 9), ('2020-03-01', 'US', 5)");
    }

    protected function tearDown(): void
    {
        if (!$this->status()->isSkipped()) {
            $this->wipe();
        }
        parent::tearDown();
    }

    private function wipe(): void
    {
        $this->getConnection()->exec('TRUNCATE stats_requests_monthly, stats_quarter_hourly, stats_verse_yearly, stats_domains_yearly, stats_countries_monthly, stats_state');
    }

    private function handler(array $path = []): StatisticsHandler
    {
        $handler = new StatisticsHandler(new Psr17Factory(), $path);
        $handler->setAllowedRequestMethods([RequestMethod::GET, RequestMethod::OPTIONS])
            ->setAllowedRequestContentTypes([RequestContentType::JSON])
            ->setAllowedAcceptHeaders([AcceptHeader::JSON]);
        return $handler;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri = '/v3/statistics'): array
    {
        $response = $this->handler()->handle(new ServerRequest('GET', $uri));
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        return $body;
    }

    public function testMonthlyCountsRealUseAndReportsTheReaderApart(): void
    {
        $body = $this->get();
        // client + anonymous are real use; the probe's 500 is left out, the reader is reported on its own
        self::assertSame([
            ['month' => '2026-01', 'requests' => 110, 'reader' => 40],
            ['month' => '2026-02', 'requests' => 30, 'reader' => 0],
        ], $body['requests']['monthly']);
    }

    public function testQuarterHourlyCoversTheLastSevenDaysOfData(): void
    {
        $body = $this->get();
        // relative to the newest sample (2026-02-10): January 1 is older than a week, the reader's 9 is not real use
        self::assertSame([
            ['ts' => '2026-02-10T10:00:00Z', 'requests' => 4],
            ['ts' => '2026-02-10T10:15:00Z', 'requests' => 1],
        ], $body['requests']['quarter_hourly']);
    }

    /** The window ends at the latest quarter hour of real use, not at a later one of the reader or a probe only. */
    public function testQuarterHourlyEndsAtTheLatestRealUse(): void
    {
        $this->getConnection()->exec("INSERT INTO stats_quarter_hourly (ts, source, requests) VALUES ('2026-02-20 10:00:00', 'reader', 3), ('2026-02-25 10:00:00', 'probe', 8)");
        self::assertSame([
            ['ts' => '2026-02-10T10:00:00Z', 'requests' => 4],
            ['ts' => '2026-02-10T10:15:00Z', 'requests' => 1],
        ], $this->get()['requests']['quarter_hourly']);
    }

    public function testVersesLeaveOutTheReaderAndProbesAndCountOnlyVersesAskedForByNumber(): void
    {
        $body = $this->get();
        self::assertSame([
            ['book' => 51, 'chapter' => 3, 'verse' => 16, 'hits' => 8],
            ['book' => 1, 'chapter' => 1, 'verse' => 1, 'hits' => 5],
        ], $body['verses']['all_time']);
        self::assertSame([['book' => 51, 'chapter' => 3, 'verse' => 16, 'hits' => 6]], $body['verses']['by_year']['2025']);
        self::assertSame(['book' => 1, 'chapter' => 1, 'verse' => 1, 'hits' => 5], $body['verses']['by_year']['2026'][0]);
    }

    public function testTopLimitsTheRankings(): void
    {
        $body = $this->get('/v3/statistics?top=1');
        self::assertCount(1, $body['verses']['all_time']);
        self::assertCount(1, $body['verses']['by_year']['2026']);
        self::assertCount(1, $body['countries']);
    }

    public function testEditionsAndCountries(): void
    {
        $body = $this->get();
        // NABRE: 6 + 2 verses of John 3:16; the 3 hits of a chapter the edition cannot expand (verse 0) are no verses
        self::assertSame([['version' => 'NABRE', 'verses' => 8], ['version' => 'DRB', 'verses' => 5]], $body['editions']);
        self::assertSame([['country' => 'US', 'requests' => 12], ['country' => 'IT', 'requests' => 9]], $body['countries']);
        self::assertArrayHasKey('applications', $body['community']);
        self::assertArrayHasKey('installations_active_30d', $body['community']);
    }

    /**
     * The community figures count what others run: our own applications (is_system, is_internal) are left out, a plugin
     * with a client key is listed even with no installation, and only installations seen in the last 30 days count.
     */
    public function testTheCommunityCountsInstallationsPerPluginAndLeavesOutOurOwnApplications(): void
    {
        $pdo = $this->getConnection();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM installations');
            $pdo->exec('DELETE FROM client_keys');
            $pdo->exec('DELETE FROM applications');
            $pdo->exec(
                "INSERT INTO applications (zitadel_user_id, name, status, is_system, is_internal) VALUES
                    ('1', 'A developer', 'approved', FALSE, FALSE), ('1', 'Not reviewed', 'pending', FALSE, FALSE),
                    ('x', 'The website', 'approved', TRUE, FALSE), ('y', 'Live tests', 'approved', FALSE, TRUE)"
            );
            $pdo->exec(
                "INSERT INTO client_keys (plugin, plugin_version, key_hash, key_prefix, is_active) VALUES
                    ('wordpress', '9', 'w9', 'p', TRUE), ('wordpress', '8', 'w8', 'p', FALSE), ('mediawiki', '2', 'm2', 'p', TRUE),
                    ('google-docs', '52', 'g', 'p', TRUE), ('msword', '1', 'r', 'p', FALSE), ('webword', '1', 'q', 'p', FALSE)"
            );
            $install = $pdo->prepare(
                "INSERT INTO installations (client_key_id, install_id, token_hash, token_prefix, is_active, last_seen_at)
                 SELECT id, gen_random_uuid(), md5(random()::text), 'p', ?::boolean, now() - ?::interval FROM client_keys WHERE key_hash = ?"
            );
            foreach ([['t', '1 day', 'm2'], ['t', '1 day', 'w9'], ['t', '29 days', 'w8'], ['t', '31 days', 'w9'], ['f', '1 day', 'w9'], ['t', '2 days', 'q']] as $row) {
                $install->execute($row);
            }
            self::assertSame([
                'applications'             => 1,
                'installations_active_30d' => 4,
                'installations_by_plugin'  => [
                    ['plugin' => 'wordpress', 'active_30d' => 2],
                    ['plugin' => 'mediawiki', 'active_30d' => 1],
                    ['plugin' => 'webword', 'active_30d' => 1],   // its key is revoked, its installation still works
                    ['plugin' => 'google-docs', 'active_30d' => 0],
                ],
            ], $this->get()['community']);
        } finally {
            $pdo->rollBack();
        }
    }

    public function testABadTopIsRefused(): void
    {
        foreach (['0', '51', 'x', '-1'] as $bad) {
            try {
                $this->handler()->handle(new ServerRequest('GET', '/v3/statistics?top=' . $bad));
                self::fail("top=$bad was accepted");
            } catch (BadRequestException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testASubPathIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->handler(['nothing'])->handle(new ServerRequest('GET', '/v3/statistics/nothing'));
    }

    public function testEmptyStatisticsKeepTheirShape(): void
    {
        $this->wipe();
        $response = $this->handler()->handle(new ServerRequest('GET', '/v3/statistics'));
        $body     = json_decode((string) $response->getBody());
        self::assertInstanceOf(\stdClass::class, $body);
        // by_year is an object (year => verses), so with no year it is {} and not []
        self::assertSame('{}', json_encode($body->verses->by_year));
        self::assertSame([], $body->verses->all_time);
        self::assertSame([], $body->requests->monthly);
    }
}
