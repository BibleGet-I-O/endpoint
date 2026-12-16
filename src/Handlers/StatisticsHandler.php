<?php

declare(strict_types=1);

namespace BibleGet\Api\Handlers;

use BibleGet\Api\Database\Connection;
use BibleGet\Api\Http\Exception\BadRequestException;
use BibleGet\Api\Repositories\StatisticsRepository;
use BibleGet\Api\Util\AppVersion;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /statistics?top=10: how the API is used, from the distilled stats_* tables (migration 074), for the
 * website's statistics page. JSON only. Counts are real use: the website's own reader keys and uptime probes are
 * left out (the reader's requests are given on their own), and a verse counts when asked for by number.
 *
 *   requests.monthly        per month: requests, and reader requests (v4 only)
 *   requests.quarter_hourly per quarter hour, the 7 days up to the latest one stored (distilled months only)
 *   verses.all_time         the most quoted verses; verses.by_year the same, per year
 *   editions                verses asked for, per edition
 *   countries               requests per country (imported v3 history only)
 *   community               approved applications (not our own) and plugin installations seen in the last 30 days, also per plugin
 *
 * A verse is {book, chapter, verse, hits} with the universal book number: names come from /metadata/biblebooks.
 */
class StatisticsHandler extends AbstractHandler
{
    private const DEFAULT_TOP = 10;
    private const MAX_TOP     = 50;
    private const RECENT_DAYS = 7;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === 'OPTIONS') {
            $response = new \Nyholm\Psr7\Response(200, [], null, $request->getProtocolVersion(), 'OK');
            return $this->handlePreflightRequest($request, $response);
        }
        $this->validateRequestMethod($request);
        if ($this->requestPathParams !== []) {
            throw new \BibleGet\Api\Http\Exception\NotFoundException();
        }

        $params   = $this->getRequestParams($request);
        $top      = self::top($params['top'] ?? null);
        $response = $this->initResponse($request, 'application/json');
        $stats    = new StatisticsRepository(Connection::getConnection());

        $response = $this->jsonResponse($response, [
            'info'      => ['ENDPOINT_VERSION' => AppVersion::current()],
            'requests'  => ['monthly' => $stats->monthly(), 'quarter_hourly' => $stats->quarterHourly(self::RECENT_DAYS)],
            'verses'    => ['all_time' => $stats->topVerses($top), 'by_year' => (object) $stats->topVersesByYear($top)], // {} when empty, as the schema says,
            'editions'  => $stats->editions(),
            'countries' => $stats->countries($top),
            'community' => $stats->community(),
        ]);
        // The tables change once a month, so an hour is plenty
        return $this->withCacheHeaders($request, $response, 3600);
    }

    private static function top(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return self::DEFAULT_TOP;
        }
        if (!is_string($raw) || preg_match('/^[1-9]\d{0,2}$/', $raw) !== 1 || (int) $raw > self::MAX_TOP) {
            throw new BadRequestException('The top parameter must be a number from 1 to ' . self::MAX_TOP . '.');
        }
        return (int) $raw;
    }
}
