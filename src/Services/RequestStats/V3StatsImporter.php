<?php

declare(strict_types=1);

namespace BibleGet\Api\Services\RequestStats;

/**
 * Loads the statistics distilled from v3's request log (MariaDB `biblegetio`, no personal data) into the stats_*
 * tables of a v4 database, so the series continue across the cutover without importing the v3 log itself.
 *
 * Input: five tab-separated files without a header, exported from v3's stats_* tables and usage_counter:
 *
 *   monthly.tsv   month, app_id, plugin_version, country, requests     (stats_requests_monthly)
 *   verses.tsv    year, probe, version, book, chapter, verse, explicit_hits, chapter_hits
 *   domains.tsv   year, domain, requests
 *   quarter.tsv   ts, requests, probe_requests                         (stats_quarter_hourly, rebuilt from the log)
 *   counter.tsv   datetime, quarthourcount                             (usage_counter, to 2026-05-09)
 *
 * v3 has no applications: every row is source 'client', except uptime-monitor traffic (app_id monitor.us, probe = 1),
 * which is 'probe'. app_id becomes the client label; plugin_version is dropped; countries go to their own table
 * (v4 has none). A domain loses its scheme. The old quarter-hour counter fills the quarters the rebuilt table
 * does not cover, and counted everything (probes included): its rows are 'client'. Run once: the import refuses
 * to run again (stats_state.v3_imported) unless the caller clears that key.
 */
class V3StatsImporter
{
    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * @return array<string, int> rows read per file
     */
    public function import(string $dir): array
    {
        $done = $this->db->query("SELECT 1 FROM stats_state WHERE k = 'v3_imported'");
        if ($done !== false && $done->fetchColumn() !== false) {
            throw new \RuntimeException('The v3 statistics are already imported (stats_state.v3_imported).');
        }
        $counts = [];
        $this->db->beginTransaction();
        try {
            $this->db->exec(
                'CREATE TEMP TABLE v3_monthly (month DATE, app_id TEXT, plugin_version TEXT, country TEXT, requests INT) ON COMMIT DROP;
                 CREATE TEMP TABLE v3_verses (year SMALLINT, probe SMALLINT, version TEXT, book SMALLINT, chapter SMALLINT, verse SMALLINT, explicit_hits INT, chapter_hits INT) ON COMMIT DROP;
                 CREATE TEMP TABLE v3_domains (year SMALLINT, domain TEXT, requests INT) ON COMMIT DROP;
                 CREATE TEMP TABLE v3_quarter (ts TIMESTAMP, requests INT, probe_requests INT) ON COMMIT DROP;
                 CREATE TEMP TABLE v3_counter (ts TIMESTAMP, quarthourcount INT) ON COMMIT DROP'
            );
            foreach (['monthly', 'verses', 'domains', 'quarter', 'counter'] as $name) {
                $counts[$name] = $this->load($dir . '/' . $name . '.tsv', 'v3_' . $name);
            }
            $this->transform();
            $this->db->exec("INSERT INTO stats_state (k, v) VALUES ('v3_imported', now()::text)");
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $counts;
    }

    private function load(string $file, string $table): int
    {
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($lines === false) {
            throw new \RuntimeException("Cannot read $file");
        }
        foreach (array_chunk($lines, 20000) as $chunk) {
            $this->db->pgsqlCopyFromArray($table, $chunk, "\t");
        }
        return count($lines);
    }

    private function transform(): void
    {
        $nil = '00000000-0000-0000-0000-000000000000';
        $this->db->exec(
            "INSERT INTO stats_requests_monthly (month, source, application_id, client, requests)
             SELECT month, CASE WHEN app_id = 'monitor.us' THEN 'probe' ELSE 'client' END, '$nil'::uuid, app_id, sum(requests)
             FROM v3_monthly GROUP BY 1, 2, 4;
             INSERT INTO stats_countries_monthly (month, country, requests)
             SELECT month, upper(country), sum(requests) FROM v3_monthly WHERE country <> '' GROUP BY 1, 2;
             INSERT INTO stats_verse_yearly (year, source, application_id, version, book, chapter, verse, explicit_hits, chapter_hits)
             SELECT year, CASE WHEN probe = 1 THEN 'probe' ELSE 'client' END, '$nil'::uuid, version, book, chapter, verse, sum(explicit_hits), sum(chapter_hits)
             FROM v3_verses GROUP BY 1, 2, 4, 5, 6, 7;
             INSERT INTO stats_domains_yearly (year, application_id, domain, requests)
             SELECT year, '$nil'::uuid, regexp_replace(lower(domain), '^[a-z]+://', ''), sum(requests)
             FROM v3_domains WHERE domain <> '' GROUP BY 1, 3;
             INSERT INTO stats_quarter_hourly (ts, source, requests)
             SELECT ts, 'client', requests - probe_requests FROM v3_quarter WHERE requests - probe_requests > 0;
             INSERT INTO stats_quarter_hourly (ts, source, requests)
             SELECT ts, 'probe', probe_requests FROM v3_quarter WHERE probe_requests > 0;
             INSERT INTO stats_quarter_hourly (ts, source, requests)
             SELECT date_bin('15 minutes', ts, TIMESTAMP '2000-01-01'), 'client', sum(quarthourcount)
             FROM v3_counter WHERE quarthourcount > 0 GROUP BY 1
             ON CONFLICT (ts, source) DO NOTHING"
        );
    }
}
