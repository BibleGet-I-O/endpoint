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
 *
 * Each month has one writer. The months V3StatsImporter loaded (through stats_state.v3_last_month) belong to the
 * import, and the distiller skips them, so a cutover month keeps v3's figures rather than mixing in or deleting them.
 */
class RequestStatsDistiller
{
    public const DEFAULT_RETENTION_MONTHS = 12;

    /** stats_state key: the last month the v3 import covers (YYYY-MM-01). */
    public const V3_LAST_MONTH = 'v3_last_month';

    /** stats_state key: the first month the distiller wrote (YYYY-MM-01); the log before it is not purged. */
    public const FIRST_MONTH = 'first_month';

    /**
     * The advisory lock that serializes the writing of months and the v3 import. The distiller holds it at
     * session level around each month's transaction (taken before the REPEATABLE READ snapshot, so the month's
     * checks see what the previous holder committed); the import holds it for its transaction.
     */
    public const WRITE_LOCK = "hashtext('bibleget.request-stats.write')";

    private const NIL_UUID = '00000000-0000-0000-0000-000000000000';

    /**
     * The highest book, chapter or verse number kept when an edition's table is gone and its sizes are unknown: no
     * edition numbers past the 176th verse of Psalm 119. A larger number (a typo or a probe) is no verse, and could
     * not be stored (the columns are SMALLINT).
     */
    private const MAX_UNSIZED_NUMBER = 176;

    /** @var array<string, array<string, int>|null> edition => "book:chapter" => number of verses; null when the edition has no table */
    private array $chapterSizes = [];

    public function __construct(private readonly \PDO $db)
    {
    }

    /** The configured retention: REQUEST_LOG_RETENTION_MONTHS when it is a positive number, else the default. */
    public static function configuredRetention(): int
    {
        $env = $_ENV['REQUEST_LOG_RETENTION_MONTHS'] ?? getenv('REQUEST_LOG_RETENTION_MONTHS');
        return is_string($env) && ctype_digit($env) && (int) $env > 0 ? (int) $env : self::DEFAULT_RETENTION_MONTHS;
    }

    /** The last month distilled, as YYYY-MM-01, or null when none has been. */
    public function lastMonth(): ?string
    {
        return $this->state('last_month');
    }

    private function state(string $key): ?string
    {
        $stmt = $this->db->prepare('SELECT v FROM stats_state WHERE k = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Distils every complete month after the last one, at most $maxMonths of them. The first month, when none has
     * been distilled yet, is $firstMonth, or else the first month with a credentialed request; never one the v3
     * import covers.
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
        $v3      = $this->state(self::V3_LAST_MONTH);
        if ($month !== null && $v3 !== null) {
            $month = max($month, self::monthStart(new \DateTimeImmutable($v3))->modify('+1 month'));
        }
        $done = [];
        while ($month !== null && $month < $current && count($done) < $maxMonths) {
            $result = $this->distilMonth($month);
            if ($result !== null) {
                $done[] = $result;
            }
            $month = $month->modify('+1 month');
        }
        return $done;
    }

    /**
     * Distils one month, or does nothing and returns null when the month is already distilled, belongs to the v3
     * import, or is not the month after the last one distilled (the distilled months stay contiguous). The check
     * runs under the write lock, in the month's transaction, so two overlapping runs (the monthly cron and
     * bin/request-stats) cannot count a month twice or leave a gap.
     *
     * @return array{month: string, requests: int, parsed: int, unparsed: int}|null
     */
    public function distilMonth(\DateTimeImmutable $month): ?array
    {
        $from = self::monthStart($month);
        $to   = $from->modify('+1 month');

        $this->db->query('SELECT pg_advisory_lock(' . self::WRITE_LOCK . ')');
        try {
            $this->db->beginTransaction();
            try {
                // One snapshot for every statement: the monthly, domain and verse totals see the same credentials
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $result = $this->writeMonth($from, $to);
                if ($result === null) {
                    $this->db->rollBack();
                } else {
                    $this->db->commit();
                }
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } finally {
            $this->db->query('SELECT pg_advisory_unlock(' . self::WRITE_LOCK . ')');
        }
        return $result;
    }

    /**
     * The writes of distilMonth, inside its transaction; null, writing nothing, when the month is already owned
     * or is not the one after the last month distilled.
     *
     * @return array{month: string, requests: int, parsed: int, unparsed: int}|null
     */
    private function writeMonth(\DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        $log  = $this->classifiedLog($from, $to);
        $day  = $from->format('Y-m-d');
        $last = $this->lastMonth();
        foreach ([$last, $this->state(self::V3_LAST_MONTH)] as $owned) {
            if ($owned !== null && $owned >= $day) {
                return null;
            }
        }
        // Months are written one after the other: a later month, from a run that read an older last_month (or was
        // given --from), would leave a gap inside first_month..last_month, which purge() takes as distilled
        if ($last !== null && self::monthStart(new \DateTimeImmutable($last))->modify('+1 month')->format('Y-m-d') !== $day) {
            return null;
        }
        if ($last === null) {
            $this->db->prepare("INSERT INTO stats_state (k, v) VALUES ('" . self::FIRST_MONTH . "', ?) ON CONFLICT (k) DO NOTHING")
                ->execute([$day]);
        }
        $this->db->exec("DELETE FROM stats_requests_monthly WHERE month = '$day'");
        $this->db->exec(
            "INSERT INTO stats_requests_monthly (month, source, application_id, client, requests)
             $log SELECT DATE '$day', source, application_id, client, count(*) FROM classified GROUP BY 2, 3, 4"
        );
        $this->db->exec("DELETE FROM stats_quarter_hourly WHERE ts >= '$day' AND ts < '{$to->format('Y-m-d')}'");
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
        $this->db->prepare("INSERT INTO stats_state (k, v) VALUES ('last_month', ?) ON CONFLICT (k) DO UPDATE SET v = EXCLUDED.v")
            ->execute([$day]);
        return ['month' => $day, 'requests' => $total, 'parsed' => $parsed, 'unparsed' => $total - $parsed];
    }

    /**
     * Deletes log rows older than the retention, but only those of months the statistics cover: from the first
     * month distilled to the last, or up to the end of the v3 import. A month before the first one distilled (one
     * of anonymous requests only, before the first credentialed request) or after the last is kept.
     *
     * @return int rows deleted
     * @throws \InvalidArgumentException when the retention is under a month (it would delete every distilled month)
     */
    public function purge(\DateTimeImmutable $now, int $retentionMonths = self::DEFAULT_RETENTION_MONTHS): int
    {
        if ($retentionMonths < 1) {
            throw new \InvalidArgumentException('The retention must be at least one month.');
        }
        $last = $this->lastMonth();
        if ($last === null) {
            return 0;
        }
        $distilledUntil = self::monthStart(new \DateTimeImmutable($last))->modify('+1 month');
        $byRetention    = $now->modify("-$retentionMonths months");
        $cutoff         = min($byRetention, $distilledUntil)->format('Y-m-d H:i:s');
        $covered        = "\"WHO_WHEN\" >= '" . ( $this->state(self::FIRST_MONTH) ?? $last ) . "'";
        $v3             = $this->state(self::V3_LAST_MONTH);
        if ($v3 !== null) {
            $v3Until  = self::monthStart(new \DateTimeImmutable($v3))->modify('+1 month')->format('Y-m-d');
            $covered .= " OR \"WHO_WHEN\" < '$v3Until'";
        }
        $deleted = 0;
        foreach ($this->logTables() as $table) {
            do {
                $n        = $this->db->exec(
                    "DELETE FROM \"$table\" WHERE ctid IN (SELECT ctid FROM \"$table\" WHERE \"WHO_WHEN\" < '$cutoff' AND ($covered) LIMIT 10000)"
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
        // Real traffic repeats the same queries: each distinct one is parsed once, weighted by how often it came.
        $stmt = $this->db->query("$log SELECT q, source, application_id, count(*) FROM classified GROUP BY 1, 2, 3");
        if ($stmt === false) {
            return [0, 0];
        }
        $hits   = [];
        $total  = 0;
        $parsed = 0;
        while (( $row = $stmt->fetch(\PDO::FETCH_NUM) ) !== false) {
            if (!is_array($row)) {
                continue;
            }
            $n      = Cast::int($row[3] ?? 0);
            $total += $n;
            $query  = SqlQueryParser::parse(Cast::string($row[0] ?? ''));
            if ($query === null) {
                continue;
            }
            $parsed += $n;
            $this->countHits($hits, $query, Cast::string($row[1] ?? ''), Cast::string($row[2] ?? ''), $n);
        }
        $this->writeHits($hits, $year);
        return [$total, $parsed];
    }

    /**
     * @param array<string, array{0: int, 1: int}> $hits key "source|application|version|book|chapter|verse" => [explicit, chapter]
     */
    private function countHits(array &$hits, ParsedQuery $query, string $source, string $application, int $weight): void
    {
        $sizes = $this->sizesOf($query->version);
        foreach ($query->segments as $i => [$chapter, $first, $last]) {
            if ($sizes === null && max($query->book, $chapter) > self::MAX_UNSIZED_NUMBER) {
                continue;
            }
            $max  = $sizes === null ? null : $sizes[$query->book . ':' . $chapter] ?? null;
            $kind = $query->isExplicit($i) ? 0 : 1;
            foreach (self::verses($max, $sizes !== null, $first, $last) as $verse) {
                $key                = implode('|', [$source, $application, $query->version, $query->book, $chapter, $verse]);
                $hits[$key]       ??= [0, 0];
                $hits[$key][$kind] += $weight;
            }
        }
    }

    /**
     * The verses a segment covers. In an edition whose table is gone the chapter's size is unknown: a range with
     * both bounds, up to verse MAX_UNSIZED_NUMBER, keeps its numbers, and verse 0 stands for anything else (a whole
     * chapter, or a range open at one end). In an edition that has a table (even an empty one), a chapter it does
     * not have, or a range that starts past the chapter's last verse, covers none (a typo or a probe, not a verse
     * to rank).
     *
     * @return list<int>
     */
    private static function verses(?int $max, bool $sized, ?int $first, ?int $last): array
    {
        if (!$sized) {
            return $first !== null && $last !== null && $first >= 1 && $last >= $first && $last <= self::MAX_UNSIZED_NUMBER
                ? range($first, $last)
                : [0];
        }
        if ($max === null) {
            return [];
        }
        $start = max(1, $first ?? 1);
        if ($start > $max) {
            return [];
        }
        return range($start, max($start, min($last ?? $max, $max)));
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
     * An edition's verses per chapter; null when the edition has no table (it was removed, or the name is not one).
     *
     * @return array<string, int>|null
     */
    private function sizesOf(string $version): ?array
    {
        if (array_key_exists($version, $this->chapterSizes)) {
            return $this->chapterSizes[$version];
        }
        if (preg_match('/^[A-Z0-9_]+$/', $version) !== 1 || !$this->tableExists($version)) {
            return $this->chapterSizes[$version] = null;
        }
        $sizes = [];
        $rows  = $this->db->query("SELECT book, chapter, max(verse) AS n FROM \"$version\" GROUP BY book, chapter");
        foreach ($rows === false ? [] : Cast::rows($rows->fetchAll()) as $r) {
            $sizes[Cast::int($r['book']) . ':' . Cast::int($r['chapter'])] = Cast::int($r['n']);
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
