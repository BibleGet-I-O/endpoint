<?php

declare(strict_types=1);

namespace BibleGet\Api\Handlers\Ops;

use BibleGet\Api\Database\Connection;
use BibleGet\Api\Services\RequestStats\RequestStatsDistiller;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The monthly statistics job, for the server's cron (bin/ is not deployed, and the deploy user cannot reach the
 * database over SSH; the PHP serving the API already has its credentials).
 *
 *   POST /_ops/request-stats?months=<n>&retention=<months>
 *        distils the complete months not yet distilled (at most `months`, default 12), then purges request-log
 *        rows older than `retention` months (default REQUEST_LOG_RETENTION_MONTHS, else 12)
 *   GET  /_ops/request-stats/status   the last month distilled and the table sizes
 *
 * DeployTokenMiddleware, piped before it by the Router, authenticates the request. A run holds a PostgreSQL
 * advisory lock, so a second one answers 409. The answer is JSON.
 */
final class RequestStatsHandler implements RequestHandlerInterface
{
    /** The advisory lock a run holds. */
    public const int LOCK_KEY = 4_220_073;

    public function __construct(private readonly bool $status, private readonly ?\PDO $pdo = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $allowed = $this->status ? 'GET' : 'POST';
        if ($request->getMethod() !== $allowed) {
            return self::json(405, ['error' => 'Method Not Allowed'], ['Allow' => $allowed]);
        }
        $pdo = $this->pdo ?? Connection::getConnection();
        $d   = new RequestStatsDistiller($pdo);
        if ($this->status) {
            return self::json(200, ['last_month' => $d->lastMonth(), 'rows' => self::sizes($pdo)]);
        }

        $q         = $request->getQueryParams();
        $months    = self::bounded($q['months'] ?? null, 12, 1, 120);
        $retention = self::bounded($q['retention'] ?? null, self::defaultRetention(), 1, 240);
        if ($months === null || $retention === null) {
            return self::json(400, ['error' => 'months must be 1-120 and retention 1-240.']);
        }
        $lock = $pdo->query('SELECT pg_try_advisory_lock(' . self::LOCK_KEY . ')');
        if ($lock === false || $lock->fetchColumn() !== true) {
            return self::json(409, ['error' => 'Another request-stats run is in progress.']);
        }
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            return self::json(200, [
                'distilled'   => $d->distilPending($now, $months),
                'purged_rows' => $d->purge($now, $retention),
                'last_month'  => $d->lastMonth(),
                'retention'   => $retention,
            ]);
        } finally {
            $pdo->exec('SELECT pg_advisory_unlock(' . self::LOCK_KEY . ')');
        }
    }

    private static function defaultRetention(): int
    {
        $env = $_ENV['REQUEST_LOG_RETENTION_MONTHS'] ?? null;
        return is_string($env) && ctype_digit($env) && (int) $env > 0 ? (int) $env : RequestStatsDistiller::DEFAULT_RETENTION_MONTHS;
    }

    private static function bounded(mixed $raw, int $default, int $min, int $max): ?int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_string($raw) || !ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
            return null;
        }
        return (int) $raw;
    }

    /**
     * @return array<string, int>
     */
    private static function sizes(\PDO $pdo): array
    {
        $out = [];
        foreach (['stats_requests_monthly', 'stats_quarter_hourly', 'stats_verse_yearly', 'stats_domains_yearly', 'stats_countries_monthly'] as $t) {
            $stmt    = $pdo->query("SELECT count(*) FROM $t");
            $out[$t] = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private static function json(int $status, array $body, array $headers = []): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body, JSON_UNESCAPED_UNICODE) . "\n");
    }
}
