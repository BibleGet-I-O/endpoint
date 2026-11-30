<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Handlers\Ops;

use BibleGet\Api\Handlers\Ops\RequestStatsHandler;
use BibleGet\Tests\Integration\DatabaseTestCase;
use Nyholm\Psr7\ServerRequest;

/**
 * POST /_ops/request-stats and GET /_ops/request-stats/status against the PostgreSQL test database.
 */
final class RequestStatsHandlerTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->wipe();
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

    /**
     * @return array<string, mixed>
     */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        return $body;
    }

    public function testStatusReportsNoMonthYet(): void
    {
        $response = ( new RequestStatsHandler(true, $this->getConnection()) )->handle(new ServerRequest('GET', '/_ops/request-stats/status'));
        self::assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        self::assertNull($body['last_month']);
        self::assertSame(0, $body['rows']['stats_requests_monthly']);
    }

    public function testPostWithNothingToDoSucceeds(): void
    {
        $response = ( new RequestStatsHandler(false, $this->getConnection()) )->handle(new ServerRequest('POST', '/_ops/request-stats'));
        self::assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame(0, $body['purged_rows']);
        self::assertSame(12, $body['retention']);
    }

    public function testTheWrongMethodIsRefused(): void
    {
        self::assertSame(405, ( new RequestStatsHandler(false, $this->getConnection()) )->handle(new ServerRequest('GET', '/_ops/request-stats'))->getStatusCode());
        self::assertSame(405, ( new RequestStatsHandler(true, $this->getConnection()) )->handle(new ServerRequest('POST', '/_ops/request-stats/status'))->getStatusCode());
    }

    public function testBadParametersAreRefused(): void
    {
        foreach (['months=0', 'months=999', 'retention=x', 'retention=0'] as $query) {
            $request  = ( new ServerRequest('POST', '/_ops/request-stats?' . $query) )->withQueryParams(self::parse($query));
            $response = ( new RequestStatsHandler(false, $this->getConnection()) )->handle($request);
            self::assertSame(400, $response->getStatusCode(), $query);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function parse(string $query): array
    {
        parse_str($query, $out);
        return array_map('strval', $out);
    }
}
