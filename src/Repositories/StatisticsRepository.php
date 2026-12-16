<?php

declare(strict_types=1);

namespace BibleGet\Api\Repositories;

/**
 * Read-only aggregates for GET /statistics: only what stats_* holds, counted for real use (sources client and
 * anonymous). The website's own reader keys ('reader') and uptime probes ('probe') are kept out of the verse
 * rankings and the request counts; the reader's requests are reported on their own.
 */
class StatisticsRepository
{
    private const REAL = "('client', 'anonymous')";

    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * @return list<array{month: string, requests: int, reader: int}>
     */
    public function monthly(): array
    {
        $out  = [];
        $rows = $this->db->query(
            "SELECT to_char(month, 'YYYY-MM') AS month,
                    COALESCE(sum(requests) FILTER (WHERE source IN " . self::REAL . "), 0) AS requests,
                    COALESCE(sum(requests) FILTER (WHERE source = 'reader'), 0) AS reader
             FROM stats_requests_monthly GROUP BY month ORDER BY month"
        );
        foreach ($rows === false ? [] : Cast::rows($rows->fetchAll()) as $r) {
            $out[] = ['month' => Cast::string($r['month']), 'requests' => Cast::int($r['requests']), 'reader' => Cast::int($r['reader'])];
        }
        return $out;
    }

    /**
     * Requests per quarter hour (real use) over the $days days up to the latest quarter hour of real use, oldest first.
     * Months are distilled once complete and only quarter hours with requests are stored, so how recent the window
     * is depends on the distillation and on traffic.
     *
     * @return list<array{ts: string, requests: int}>
     */
    public function quarterHourly(int $days): array
    {
        $stmt = $this->db->prepare(
            "SELECT to_char(ts, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS ts, sum(requests) AS requests
             FROM stats_quarter_hourly
             WHERE source IN " . self::REAL . ' AND ts >= (SELECT max(ts) FROM stats_quarter_hourly WHERE source IN ' . self::REAL . ') - make_interval(days => ?)
             GROUP BY ts ORDER BY ts'
        );
        $stmt->execute([$days]);
        $out = [];
        foreach (Cast::rows($stmt->fetchAll()) as $r) {
            $out[] = ['ts' => Cast::string($r['ts']), 'requests' => Cast::int($r['requests'])];
        }
        return $out;
    }

    /**
     * The $top most quoted verses of all time (year null) or of one year; a verse counts when it was asked for by
     * number (a single verse or a range), not as part of a whole chapter.
     *
     * @return list<array{book: int, chapter: int, verse: int, hits: int}>
     */
    public function topVerses(int $top, ?int $year = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT book, chapter, verse, sum(explicit_hits) AS hits FROM stats_verse_yearly
             WHERE source IN ' . self::REAL . ' AND verse > 0 AND (?::int IS NULL OR year = ?::int)
             GROUP BY book, chapter, verse HAVING sum(explicit_hits) > 0
             ORDER BY hits DESC, book, chapter, verse LIMIT ?'
        );
        $stmt->execute([$year, $year, $top]);
        return self::verseRows(Cast::rows($stmt->fetchAll()));
    }

    /**
     * The most quoted verse and its runners-up for every year with data, as year => verses.
     *
     * @return array<int, list<array{book: int, chapter: int, verse: int, hits: int}>>
     */
    public function topVersesByYear(int $top): array
    {
        $stmt = $this->db->prepare(
            'SELECT year, book, chapter, verse, hits FROM (
                 SELECT year, book, chapter, verse, sum(explicit_hits) AS hits,
                        row_number() OVER (PARTITION BY year ORDER BY sum(explicit_hits) DESC, book, chapter, verse) AS rn
                 FROM stats_verse_yearly
                 WHERE source IN ' . self::REAL . ' AND verse > 0
                 GROUP BY year, book, chapter, verse HAVING sum(explicit_hits) > 0
             ) t WHERE rn <= ? ORDER BY year, hits DESC, book, chapter, verse'
        );
        $stmt->execute([$top]);
        $out = [];
        foreach (Cast::rows($stmt->fetchAll()) as $r) {
            $out[Cast::int($r['year'])][] = [
                'book'    => Cast::int($r['book']),
                'chapter' => Cast::int($r['chapter']),
                'verse'   => Cast::int($r['verse']),
                'hits'    => Cast::int($r['hits']),
            ];
        }
        return $out;
    }

    /**
     * Verses asked for by number, per edition, all time.
     *
     * @return list<array{version: string, verses: int}>
     */
    public function editions(): array
    {
        $rows = $this->db->query(
            'SELECT version, sum(explicit_hits) AS verses FROM stats_verse_yearly
             WHERE source IN ' . self::REAL . ' AND verse > 0 GROUP BY version HAVING sum(explicit_hits) > 0 ORDER BY verses DESC, version'
        );
        $out  = [];
        foreach ($rows === false ? [] : Cast::rows($rows->fetchAll()) as $r) {
            $out[] = ['version' => Cast::string($r['version']), 'verses' => Cast::int($r['verses'])];
        }
        return $out;
    }

    /**
     * Requests by country, all time. Only the imported v3 history has any: v4 stores no geolocation.
     *
     * @return list<array{country: string, requests: int}>
     */
    public function countries(int $top): array
    {
        $stmt = $this->db->prepare('SELECT country, sum(requests) AS requests FROM stats_countries_monthly GROUP BY country ORDER BY requests DESC, country LIMIT ?');
        $stmt->execute([$top]);
        $out = [];
        foreach (Cast::rows($stmt->fetchAll()) as $r) {
            $out[] = ['country' => trim(Cast::string($r['country'])), 'requests' => Cast::int($r['requests'])];
        }
        return $out;
    }

    /**
     * Who uses the API: developer projects, without this project's own (is_system, is_internal), and the plugin
     * installations seen in the last 30 days, in all and per plugin, most first. A plugin with an active client key is
     * listed even with no installation, so a newly released one shows 0.
     *
     * @return array{applications: int, installations_active_30d: int, installations_by_plugin: list<array{plugin: string, active_30d: int}>}
     */
    public function community(): array
    {
        $apps    = $this->db->query("SELECT count(*) FROM applications WHERE status = 'approved' AND is_active AND NOT is_system AND NOT is_internal");
        $rows    = $this->db->query(
            "SELECT c.plugin, count(i.id) AS active_30d
             FROM client_keys c
             LEFT JOIN installations i ON i.client_key_id = c.id AND i.is_active AND i.last_seen_at >= now() - interval '30 days'
             GROUP BY c.plugin
             HAVING bool_or(c.is_active) OR count(i.id) > 0
             ORDER BY active_30d DESC, c.plugin"
        );
        $plugins = [];
        foreach ($rows === false ? [] : Cast::rows($rows->fetchAll()) as $r) {
            $plugins[] = ['plugin' => Cast::string($r['plugin']), 'active_30d' => Cast::int($r['active_30d'])];
        }
        return [
            'applications'             => $apps === false ? 0 : Cast::int($apps->fetchColumn()),
            'installations_active_30d' => array_sum(array_column($plugins, 'active_30d')),
            'installations_by_plugin'  => $plugins,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{book: int, chapter: int, verse: int, hits: int}>
     */
    private static function verseRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'book'    => Cast::int($r['book']),
                'chapter' => Cast::int($r['chapter']),
                'verse'   => Cast::int($r['verse']),
                'hits'    => Cast::int($r['hits']),
            ];
        }
        return $out;
    }
}
