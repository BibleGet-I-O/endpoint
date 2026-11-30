<?php

declare(strict_types=1);

namespace BibleGet\Api\Services\RequestStats;

use BibleGet\Api\Repositories\Cast;

/**
 * Distils the request log into the stats_* tables (migration 074), then purges old log rows.
 *
 * A month is distilled once, when it is complete: stats_state.last_month moves in the same transaction as the
 * month's rows, so a rerun cannot count a month twice, and the purge never deletes rows of a month that has not
 * been distilled. Retention is a number of months of raw log (default 12; v4 stores no IP address or
 * geolocation, the log holds a query and a credential id).
 */
class RequestStatsDistiller
{
    public const DEFAULT_RETENTION_MONTHS = 12;

    private const NIL_UUID = '00000000-0000-0000-0000-000000000000';

    /** @var array<string, array<string, int>> edition => "book:chapter" => number of verses; empty when the edition has no table */
    private array $chapterSizes = [];

    public function __construct(private readonly \PDO $db)
    {
    }

    /** The last month distilled, as YYYY-MM-01, or null when none has been. */
    public function lastMonth(): ?string
    {
        $stmt = $this->db->query("SELECT v FROM stats_state WHERE k = 'last_month'");
        $v    = $stmt === false ? false : $stmt->fetchColumn();
        return is_string($v) ? $v : null;
    }

    /**
     * Distils every complete month after the last one, at most $maxMonths of them. The first month, when none has
     * been distilled yet, is $firstMonth, or else the first month with a credentialed request.
     *
     * @return list<array{month: string, requests: int, parsed: int, unparsed: int}>
     */
    public function distilPending(\DateTimeImmutable $now, int $maxMonths = 12, ?\DateTimeImmutable $firstMonth = null): array
    {
        $current = self::monthStart($now);
        $last    = $this->lastMonth();
        $month   = $last !== null
            ? self::monthStart(new \DateTimeImmutable($last))->modify('+1 month')
            : ( $firstMonth !== null ? self::monthStart($firstMonth) : $this->firstCredentialedMonth() );
        $done    = [];
        while ($month !== null && $month < $current && count($done) < $maxMonths) {
            $done[] = $this->distilMonth($month);
            $month  = $month->modify('+1 month');
        }
        return $done;
    }

    /**
     * @return array{month: string, requests: int, parsed: int, unparsed: int}
     */
    public function distilMonth(\DateTimeImmutable $month): array
    {
        $from = self::monthStart($month);
        $to   = $from->modify('+1 month');
        $log  = $this->classifiedLog($from, $to);
        $day  = $from->format('Y-m-d');

        $this->db->beginTransaction();
        try {
            $this->db->exec("DELETE FROM stats_requests_monthly WHERE month = '$day'");
            $this->db->exec(
                "INSERT INTO stats_requests_monthly (month, source, application_id, client, requests)
                 $log SELECT DATE '$day', source, application_id, client, count(*) FROM classified GROUP BY 2, 3, 4"
            );
            $this->db->exec("DELETE FROM stats_quarter_hourly WHERE ts >= '{$from->format('Y-m-d')}' AND ts < '{$to->format('Y-m-d')}'");
            $this->db->exec(
                "INSERT INTO stats_quarter_hourly (ts, source, requests)
                 $log SELECT date_bin('15 minutes', ts, TIMESTAMP '2000-01-01'), source, count(*) FROM classified GROUP BY 1, 2"
            );
            $this->db->exec(
                "INSERT INTO stats_domains_yearly (year, application_id, domain, requests)
                 $log SELECT {$from->format('Y')}, application_id, domain, count(*) FROM classified
                 WHERE domain <> '' AND source <> 'anonymous' GROUP BY 2, 3
                 ON CONFLICT (year, application_id, domain) DO UPDATE SET requests = stats_domains_yearly.requests + EXCLUDED.requests"
            );
            [$total, $parsed] = $this->distilVerses($log, (int) $from->format('Y'));
            $stmt             = $this->db->prepare(
                "INSERT INTO stats_state (k, v) VALUES ('last_month', ?) ON CONFLICT (k) DO UPDATE SET v = EXCLUDED.v"
            );
            $stmt->execute([$day]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['month' => $day, 'requests' => $total, 'parsed' => $parsed, 'unparsed' => $total - $parsed];
    }

    /**
     * Deletes log rows older than the retention, but never those of a month not yet distilled.
     *
     * @return int rows deleted
     */
    public function purge(\DateTimeImmutable $now, int $retentionMonths = self::DEFAULT_RETENTION_MONTHS): int
    {
        $last = $this->lastMonth();
        if ($last === null) {
            return 0;
        }
        $distilledUntil = self::monthStart(new \DateTimeImmutable($last))->modify('+1 month');
        $byRetention    = $now->modify("-$retentionMonths months");
        $cutoff         = min($byRetention, $distilledUntil)->format('Y-m-d H:i:s');
        $deleted        = 0;
        foreach ($this->logTables() as $table) {
            do {
                $n        = $this->db->exec(
                    "DELETE FROM \"$table\" WHERE ctid IN (SELECT ctid FROM \"$table\" WHERE \"WHO_WHEN\" < '$cutoff' LIMIT 10000)"
                );
                $n        = $n === false ? 0 : $n;
                $deleted += $n;
            } while ($n > 0);
        }
        return $deleted;
    }

    /**
     * The WITH clause that reads [from, to) of every year table and classifies each row. source: reader (an
     * is_system application: the website's own keys), client (a project or a plugin installation), anonymous
     * (no credential). domain: the host of the application's registered website, or of the installation's site.
     */
    private function classifiedLog(\DateTimeImmutable $from, \DateTimeImmutable $to): string
    {
        $parts = [];
        foreach ($this->logTables((int) $from->format('Y') - 1, (int) $to->format('Y')) as $table) {
            $parts[] = "SELECT \"WHO_WHEN\" AS ts, \"QUERY\" AS q, credential_type, credential_id FROM \"$table\""
                . " WHERE \"WHO_WHEN\" >= '{$from->format('Y-m-d H:i:s')}' AND \"WHO_WHEN\" < '{$to->format('Y-m-d H:i:s')}'";
        }
        $union = $parts === [] ? 'SELECT NULL::timestamp AS ts, NULL::text AS q, NULL::text AS credential_type, NULL::uuid AS credential_id WHERE false' : implode(' UNION ALL ', $parts);
        $nil   = self::NIL_UUID;
        return "WITH log AS ($union), classified AS (
            SELECT l.ts, l.q,
                   CASE WHEN l.credential_type IS NULL OR l.credential_type = 'none' THEN 'anonymous'
                        WHEN a.is_system THEN 'reader' ELSE 'client' END AS source,
                   COALESCE(a.id, '$nil'::uuid) AS application_id,
                   COALESCE(ck.plugin, '') AS client,
                   COALESCE(substring(lower(COALESCE(a.website, i.site_url)) from '^(?:[a-z]+://)?([^/:?#]+)'), '') AS domain
            FROM log l
            LEFT JOIN api_keys k ON l.credential_type = 'project' AND k.id = l.credential_id
            LEFT JOIN applications a ON a.id = k.application_id
            LEFT JOIN installations i ON l.credential_type = 'installation' AND i.id = l.credential_id
            LEFT JOIN client_keys ck ON ck.id = i.client_key_id
        )";
    }

    /**
     * Counts the verses the month's quotes asked for.
     *
     * @return array{0: int, 1: int} rows read, rows whose query was understood
     */
    private function distilVerses(string $log, int $year): array
    {
        $stmt = $this->db->query("$log SELECT q, source, application_id FROM classified");
        if ($stmt === false) {
            return [0, 0];
        }
        $hits   = [];
        $total  = 0;
        $parsed = 0;
        while (( $row = $stmt->fetch(\PDO::FETCH_NUM) ) !== false) {
            ++$total;
            $query = is_array($row) ? SqlQueryParser::parse(Cast::string($row[0] ?? '')) : null;
            if ($query === null) {
                continue;
            }
            ++$parsed;
            $this->countHits($hits, $query, Cast::string($row[1] ?? ''), Cast::string($row[2] ?? ''));
        }
        $this->writeHits($hits, $year);
        return [$total, $parsed];
    }

    /**
     * @param array<string, array{0: int, 1: int}> $hits key "source|application|version|book|chapter|verse" => [explicit, chapter]
     */
    private function countHits(array &$hits, ParsedQuery $query, string $source, string $application): void
    {
        $sizes = $this->sizesOf($query->version);
        foreach ($query->segments as [$chapter, $first, $last]) {
            $max = $sizes[$query->book . ':' . $chapter] ?? null;
            foreach (self::verses($max, $first, $last) as $verse) {
                $key          = implode('|', [$source, $application, $query->version, $query->book, $chapter, $verse]);
                $hits[$key] ??= [0, 0];
                $hits[$key][$query->hasVerse ? 0 : 1]++;
            }
        }
    }

    /**
     * The verses a segment covers; verse 0 stands for a chapter the edition cannot expand.
     *
     * @return list<int>
     */
    private static function verses(?int $max, ?int $first, ?int $last): array
    {
        if ($max === null) {
            return [0];
        }
        $start = max(1, $first ?? 1);
        $end   = max($start, min($last ?? $max, $max));
        return range($start, min($end, max($start, $max)));
    }

    /**
     * @param array<string, array{0: int, 1: int}> $hits
     */
    private function writeHits(array $hits, int $year): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO stats_verse_yearly (year, source, application_id, version, book, chapter, verse, explicit_hits, chapter_hits)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (year, source, application_id, version, book, chapter, verse) DO UPDATE SET
                 explicit_hits = stats_verse_yearly.explicit_hits + EXCLUDED.explicit_hits,
                 chapter_hits  = stats_verse_yearly.chapter_hits + EXCLUDED.chapter_hits'
        );
        foreach ($hits as $key => [$explicit, $chapterHits]) {
            [$source, $application, $version, $book, $chapter, $verse] = explode('|', $key);
            $stmt->execute([$year, $source, $application, $version, (int) $book, (int) $chapter, (int) $verse, $explicit, $chapterHits]);
        }
    }

    /**
     * An edition's verses per chapter; empty when the edition has no table (it was removed, or the name is not one).
     *
     * @return array<string, int>
     */
    private function sizesOf(string $version): array
    {
        if (isset($this->chapterSizes[$version])) {
            return $this->chapterSizes[$version];
        }
        $sizes = [];
        if (preg_match('/^[A-Z0-9_]+$/', $version) === 1 && $this->tableExists($version)) {
            $rows = $this->db->query("SELECT book, chapter, max(verse) AS n FROM \"$version\" GROUP BY book, chapter");
            foreach ($rows === false ? [] : Cast::rows($rows->fetchAll()) as $r) {
                $sizes[Cast::int($r['book']) . ':' . Cast::int($r['chapter'])] = Cast::int($r['n']);
            }
        }
        return $this->chapterSizes[$version] = $sizes;
    }

    private function tableExists(string $name): bool
    {
        $stmt = $this->db->query("SELECT to_regclass('public.\"$name\"') IS NOT NULL");
        return $stmt !== false && Cast::bool($stmt->fetchColumn());
    }

    private function firstCredentialedMonth(): ?\DateTimeImmutable
    {
        $first = null;
        foreach ($this->logTables() as $table) {
            $stmt = $this->db->query("SELECT min(\"WHO_WHEN\") FROM \"$table\" WHERE credential_type IS NOT NULL");
            $v    = $stmt === false ? false : $stmt->fetchColumn();
            if (is_string($v) && ( $first === null || $v < $first )) {
                $first = $v;
            }
        }
        return $first === null ? null : self::monthStart(new \DateTimeImmutable($first));
    }

    /**
     * The request-log tables that exist, optionally only those of years from..to.
     *
     * @return list<string>
     */
    private function logTables(int $fromYear = 0, int $toYear = 9999): array
    {
        $stmt   = $this->db->query(
            "SELECT tablename FROM pg_tables WHERE schemaname = current_schema() AND tablename ~ '^requests_log__[0-9]{4}$' ORDER BY tablename"
        );
        $tables = [];
        foreach ($stmt === false ? [] : Cast::rows($stmt->fetchAll()) as $r) {
            $name = Cast::string($r['tablename']);
            $year = (int) substr($name, -4);
            if ($year >= $fromYear && $year <= $toYear) {
                $tables[] = $name;
            }
        }
        return $tables;
    }

    private static function monthStart(\DateTimeImmutable $d): \DateTimeImmutable
    {
        return $d->setTime(0, 0)->modify('first day of this month');
    }
}
