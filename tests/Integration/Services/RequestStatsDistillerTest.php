<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Services;

use BibleGet\Api\Services\RequestStats\RequestStatsDistiller;
use BibleGet\Tests\Integration\DatabaseTestCase;

/**
 * The distillation against the PostgreSQL test database: a small, fully known request log of February 2026
 * (the test year's table), distilled with a fixed "now" so that the month is complete.
 */
final class RequestStatsDistillerTest extends DatabaseTestCase
{
    private const NIL = '00000000-0000-0000-0000-000000000000';

    private string $clientApp  = '';
    private string $readerApp  = '';
    private string $clientKey  = '';
    private string $installKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->getConnection();
        if (!str_starts_with((string) $pdo->query('SELECT current_database()')?->fetchColumn(), 'bibleget_')) {
            self::markTestSkipped('Unexpected database.');
        }
        $this->cleanUp();

        // A test edition: chapters 1 to 3 of book 1 have three verses each.
        $pdo->exec('CREATE TABLE "ZZSTAT" (book INT, chapter INT, verse INT)');
        $pdo->exec('INSERT INTO "ZZSTAT" VALUES (1,1,1),(1,1,2),(1,1,3),(1,2,1),(1,2,2),(1,2,3),(1,3,1),(1,3,2),(1,3,3)');

        $this->clientApp = $this->insertApplication('stats test client', 'https://Example.ORG/path', false);
        $this->readerApp = $this->insertApplication('stats test reader', null, true);
        $this->clientKey = $this->insertApiKey($this->clientApp);
        $readerKey       = $this->insertApiKey($this->readerApp);

        $ck = $pdo->query("INSERT INTO client_keys (plugin, key_hash, key_prefix) VALUES ('wordpress', encode(sha256(random()::text::bytea), 'hex'), 'bgclient_x') RETURNING id");
        self::assertNotFalse($ck);
        $clientKeyId = (string) $ck->fetchColumn();
        $inst        = $pdo->query(
            "INSERT INTO installations (client_key_id, install_id, token_hash, token_prefix, site_url)
             VALUES ('$clientKeyId', gen_random_uuid(), encode(sha256(random()::text::bytea), 'hex'), 'bginst_x', 'https://blog.example.net/')
             RETURNING id"
        );
        self::assertNotFalse($inst);
        $this->installKey = (string) $inst->fetchColumn();

        $v = static fn (string $where): string => 'SELECT * FROM "ZZSTAT" WHERE book = 1 AND ' . $where . ' ORDER BY sort_order';
        $this->log('2026-02-03 10:07:00', $v('( chapter = 1 AND verse >= 1 AND verse <= 2 )'), 'project', $this->clientKey);
        $this->log('2026-02-03 10:14:59', $v('( chapter = 1 AND verse >= 1 AND verse <= 2 )'), 'project', $this->clientKey);
        $this->log('2026-02-03 10:20:00', $v('( chapter = 2 )'), 'project', $readerKey);
        $this->log('2026-02-03 11:00:00', $v('( chapter = 1 AND verse = 3 )'), 'installation', $this->installKey);
        $this->log('2026-02-03 11:01:00', 'garbage', null, null);
        $this->log('2026-02-03 12:00:00', 'SELECT * FROM "NOSUCH" WHERE book = 2 AND ( chapter = 1 AND verse = 1 ) ORDER BY sort_order', 'project', $this->clientKey);
    }

    protected function tearDown(): void
    {
        if (!$this->status()->isSkipped()) {
            $this->cleanUp();
        }
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $pdo = $this->getConnection();
        $pdo->exec('DROP TABLE IF EXISTS "ZZSTAT"');
        // The fixtures' table, whatever the current year (DatabaseTestCase empties only the current year's)
        $pdo->exec('DELETE FROM requests_log__2026');
        $pdo->exec("DELETE FROM installations WHERE site_url = 'https://blog.example.net/'");
        $pdo->exec("DELETE FROM client_keys WHERE key_prefix = 'bgclient_x'");
        $pdo->exec("DELETE FROM applications WHERE name IN ('stats test client', 'stats test reader')");
        $pdo->exec('TRUNCATE stats_requests_monthly, stats_quarter_hourly, stats_verse_yearly, stats_domains_yearly, stats_countries_monthly, stats_state');
    }

    private function insertApplication(string $name, ?string $website, bool $system): string
    {
        $stmt = $this->getConnection()->prepare(
            "INSERT INTO applications (zitadel_user_id, name, website, status, is_system) VALUES ('stats-test', ?, ?, 'approved', ?) RETURNING id"
        );
        $stmt->execute([$name, $website, $system ? 't' : 'f']);
        return (string) $stmt->fetchColumn();
    }

    private function insertApiKey(string $application): string
    {
        $stmt = $this->getConnection()->prepare(
            "INSERT INTO api_keys (application_id, key_hash, key_prefix, name) VALUES (?, encode(sha256(random()::text::bytea), 'hex'), 'bibleget_x', 'k') RETURNING id"
        );
        $stmt->execute([$application]);
        return (string) $stmt->fetchColumn();
    }

    private function log(string $when, string $query, ?string $type, ?string $credential): void
    {
        $this->getConnection()->prepare(
            'INSERT INTO requests_log__2026 ("WHO_WHEN", "QUERY", credential_type, credential_id) VALUES (?, ?, ?, ?)'
        )->execute([$when, $query, $type, $credential]);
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

    public function testDistilsAMonthIntoRequestsQuartersDomainsAndVerses(): void
    {
        $now  = new \DateTimeImmutable('2026-04-10 00:00:00');
        $done = ( new RequestStatsDistiller($this->getConnection()) )->distilPending($now, 12, new \DateTimeImmutable('2026-02-01'));
        self::assertSame([['month' => '2026-02-01', 'requests' => 6, 'parsed' => 5, 'unparsed' => 1]], array_slice($done, 0, 1));

        $monthly = $this->rows("SELECT source, application_id, client, requests FROM stats_requests_monthly WHERE month = '2026-02-01' ORDER BY source, application_id, client");
        self::assertEquals([
            ['source' => 'anonymous', 'application_id' => self::NIL, 'client' => '', 'requests' => 1],
            ['source' => 'client', 'application_id' => self::NIL, 'client' => 'wordpress', 'requests' => 1],
            ['source' => 'client', 'application_id' => $this->clientApp, 'client' => '', 'requests' => 3],
            ['source' => 'reader', 'application_id' => $this->readerApp, 'client' => '', 'requests' => 1],
        ], $monthly);

        $quarters = $this->rows("SELECT to_char(ts, 'HH24:MI') AS t, source, requests FROM stats_quarter_hourly ORDER BY ts, source");
        self::assertEquals([
            ['t' => '10:00', 'source' => 'client', 'requests' => 2],
            ['t' => '10:15', 'source' => 'reader', 'requests' => 1],
            ['t' => '11:00', 'source' => 'anonymous', 'requests' => 1],
            ['t' => '11:00', 'source' => 'client', 'requests' => 1],
            ['t' => '12:00', 'source' => 'client', 'requests' => 1],
        ], $quarters);

        // The domain is the host of the registered website or the installation's site; anonymous requests and
        // applications without a website have none.
        $domains = $this->rows('SELECT year, application_id, domain, requests FROM stats_domains_yearly ORDER BY domain');
        self::assertEquals([
            ['year' => 2026, 'application_id' => self::NIL, 'domain' => 'blog.example.net', 'requests' => 1],
            ['year' => 2026, 'application_id' => $this->clientApp, 'domain' => 'example.org', 'requests' => 3],
        ], $domains);

        $verses = $this->rows(
            'SELECT source, application_id, version, book, chapter, verse, explicit_hits, chapter_hits FROM stats_verse_yearly
             ORDER BY source, application_id, version, book, chapter, verse'
        );
        self::assertEquals([
            ['source' => 'client', 'application_id' => self::NIL, 'version' => 'ZZSTAT', 'book' => 1, 'chapter' => 1, 'verse' => 3, 'explicit_hits' => 1, 'chapter_hits' => 0],
            ['source' => 'client', 'application_id' => $this->clientApp, 'version' => 'NOSUCH', 'book' => 2, 'chapter' => 1, 'verse' => 1, 'explicit_hits' => 1, 'chapter_hits' => 0],
            ['source' => 'client', 'application_id' => $this->clientApp, 'version' => 'ZZSTAT', 'book' => 1, 'chapter' => 1, 'verse' => 1, 'explicit_hits' => 2, 'chapter_hits' => 0],
            ['source' => 'client', 'application_id' => $this->clientApp, 'version' => 'ZZSTAT', 'book' => 1, 'chapter' => 1, 'verse' => 2, 'explicit_hits' => 2, 'chapter_hits' => 0],
            ['source' => 'reader', 'application_id' => $this->readerApp, 'version' => 'ZZSTAT', 'book' => 1, 'chapter' => 2, 'verse' => 1, 'explicit_hits' => 0, 'chapter_hits' => 1],
            ['source' => 'reader', 'application_id' => $this->readerApp, 'version' => 'ZZSTAT', 'book' => 1, 'chapter' => 2, 'verse' => 2, 'explicit_hits' => 0, 'chapter_hits' => 1],
            ['source' => 'reader', 'application_id' => $this->readerApp, 'version' => 'ZZSTAT', 'book' => 1, 'chapter' => 2, 'verse' => 3, 'explicit_hits' => 0, 'chapter_hits' => 1],
        ], $verses);
    }

    public function testAMonthIsDistilledOnlyOnce(): void
    {
        $distiller = new RequestStatsDistiller($this->getConnection());
        $now       = new \DateTimeImmutable('2026-03-10 00:00:00');
        $first     = $distiller->distilPending($now, 12, new \DateTimeImmutable('2026-02-01'));
        self::assertCount(1, $first);
        self::assertSame('2026-02-01', $distiller->lastMonth());
        self::assertSame([], $distiller->distilPending($now, 12, new \DateTimeImmutable('2026-02-01')));

        $total = $this->rows('SELECT sum(requests) AS n FROM stats_requests_monthly');
        self::assertEquals(6, $total[0]['n']);
    }

    public function testTheCurrentMonthIsNotDistilled(): void
    {
        $distiller = new RequestStatsDistiller($this->getConnection());
        self::assertSame([], $distiller->distilPending(new \DateTimeImmutable('2026-02-20 00:00:00'), 12, new \DateTimeImmutable('2026-02-01')));
        self::assertNull($distiller->lastMonth());
    }

    public function testAPurgeWithNoRetentionIsRefused(): void
    {
        $distiller = new RequestStatsDistiller($this->getConnection());
        $distiller->distilPending(new \DateTimeImmutable('2026-03-10 00:00:00'), 12, new \DateTimeImmutable('2026-02-01'));
        try {
            $distiller->purge(new \DateTimeImmutable('2026-03-10'), 0);
            self::fail('A retention of 0 months was accepted');
        } catch (\InvalidArgumentException) {
            self::assertEquals(6, $this->rows('SELECT count(*) AS n FROM requests_log__2026')[0]['n']);
        }
    }

    /**
     * The CLI refuses a retention or a month count that is not a whole number of at least 1 (or is empty), a
     * --from that is not a month, an option it does not take or an unknown command, with exit code 2, before it
     * connects to the database.
     */
    public function testTheCliRefusesABadRetention(): void
    {
        $refusals = [
            'purge --retention=abc'   => 'must be a whole number of at least 1',
            'purge --retention=0'     => 'must be a whole number of at least 1',
            'purge --retention='      => 'must be a whole number of at least 1',
            'run --retention=-3'      => 'must be a whole number of at least 1',
            'distil --max-months=abc' => 'must be a whole number of at least 1',
            'distil --max-months='    => 'must be a whole number of at least 1',
            'distil --from='          => 'must be a month',
            'distil --from=2026-13'   => 'must be a month',
            'run --retention 24'      => 'Unknown or malformed argument: --retention',
            'purge --retension=24'    => 'Unknown or malformed argument: --retension=24',
            'purge2'                  => 'Unknown command: purge2',
        ];
        foreach ($refusals as $args => $message) {
            $out  = [];
            $code = 0;
            exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/bin/request-stats') . ' ' . $args . ' 2>&1', $out, $code);
            self::assertSame(2, $code, $args . ': ' . implode("\n", $out));
            self::assertStringContainsString($message, implode("\n", $out), $args);
        }
        self::assertEquals(6, $this->rows('SELECT count(*) AS n FROM requests_log__2026')[0]['n']);
    }

    public function testPurgeKeepsUndistilledMonthsAndRecentRows(): void
    {
        $distiller = new RequestStatsDistiller($this->getConnection());
        // Nothing is distilled yet: nothing may be deleted, however old.
        self::assertSame(0, $distiller->purge(new \DateTimeImmutable('2030-01-01'), 12));
        self::assertEquals(6, $this->rows('SELECT count(*) AS n FROM requests_log__2026')[0]['n']);

        $distiller->distilPending(new \DateTimeImmutable('2026-03-10 00:00:00'), 12, new \DateTimeImmutable('2026-02-01'));
        $this->log('2026-03-02 09:00:00', 'garbage', null, null);

        // Retention 12 months at 2026-06-01: the cutoff (2025-06-01) is before the log, so nothing goes.
        self::assertSame(0, $distiller->purge(new \DateTimeImmutable('2026-06-01'), 12));
        // At 2027-06-01 the cutoff 2026-06-01 is after the distilled month's end (2026-03-01), which caps it:
        // February goes, March (not distilled) stays.
        self::assertSame(6, $distiller->purge(new \DateTimeImmutable('2027-06-01'), 12));
        self::assertEquals(1, $this->rows('SELECT count(*) AS n FROM requests_log__2026')[0]['n']);
    }

    /**
     * The distiller starts at the first credentialed month: an earlier month of anonymous requests only was never
     * distilled, so it is kept, unless the v3 import covers it.
     */
    public function testPurgeKeepsTheMonthsBeforeTheFirstDistilled(): void
    {
        $this->log('2026-01-15 09:00:00', 'garbage', null, null);
        $distiller = new RequestStatsDistiller($this->getConnection());
        $done      = $distiller->distilPending(new \DateTimeImmutable('2026-03-10 00:00:00'));
        self::assertSame(['2026-02-01'], array_column($done, 'month'));

        self::assertSame(6, $distiller->purge(new \DateTimeImmutable('2027-06-01'), 12));
        self::assertEquals(
            [['t' => '2026-01-15 09:00:00']],
            $this->rows("SELECT to_char(\"WHO_WHEN\", 'YYYY-MM-DD HH24:MI:SS') AS t FROM requests_log__2026")
        );

        $this->getConnection()->exec("INSERT INTO stats_state (k, v) VALUES ('" . RequestStatsDistiller::V3_LAST_MONTH . "', '2026-01-01')");
        self::assertSame(1, $distiller->purge(new \DateTimeImmutable('2027-06-01'), 12));
    }

    /**
     * A month that is not the one after the last distilled is not written: an overlapping run that read an older
     * last_month cannot leave an undistilled month between the first and the last, which purge() would delete.
     */
    public function testAMonthAfterAGapIsNotWritten(): void
    {
        $this->log('2026-01-15 09:00:00', self::ref('( chapter = 1 AND verse = 1 )'), 'project', $this->clientKey);
        $this->log('2026-03-15 09:00:00', self::ref('( chapter = 1 AND verse = 1 )'), 'project', $this->clientKey);
        $distiller = new RequestStatsDistiller($this->getConnection());
        self::assertNotNull($distiller->distilMonth(new \DateTimeImmutable('2026-01-01')));
        self::assertNull($distiller->distilMonth(new \DateTimeImmutable('2026-03-01')));
        self::assertSame('2026-01-01', $distiller->lastMonth());
        self::assertEquals([], $this->rows("SELECT month FROM stats_requests_monthly WHERE month = '2026-03-01'"));

        // The run from January carries on through February and March
        $done = $distiller->distilPending(new \DateTimeImmutable('2026-04-10'));
        self::assertSame(['2026-02-01', '2026-03-01'], array_column($done, 'month'));
        // January, February (the 6 fixture rows) and March are all distilled now: their 8 log rows may go
        self::assertSame(8, $distiller->purge(new \DateTimeImmutable('2027-06-01'), 12));
    }

    /** A month's lock is released whether the month is written or skipped. */
    public function testTheWriteLockIsReleased(): void
    {
        $distiller = new RequestStatsDistiller($this->getConnection());
        $distiller->distilMonth(new \DateTimeImmutable('2026-02-01'));
        self::assertNull($distiller->distilMonth(new \DateTimeImmutable('2026-02-01')));
        $held = $this->rows("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()");
        self::assertEquals(0, $held[0]['n']);
        self::assertFalse($this->getConnection()->inTransaction());
    }

    private static function ref(string $where): string
    {
        return 'SELECT * FROM "ZZSTAT" WHERE book = 1 AND ' . $where . ' ORDER BY sort_order';
    }

    /**
     * @return array<string, array{0: int, 1: int}> "chapter:verse" => [explicit, chapter] hits of the client application
     */
    private function clientHits(): array
    {
        $out = [];
        foreach (
            $this->rows(
                "SELECT chapter, verse, explicit_hits, chapter_hits FROM stats_verse_yearly
                 WHERE application_id = '{$this->clientApp}' AND version = 'ZZSTAT' ORDER BY chapter, verse"
            ) as $r
        ) {
            $out[$r['chapter'] . ':' . $r['verse']] = [(int) $r['explicit_hits'], (int) $r['chapter_hits']];
        }
        return $out;
    }

    public function testMonthBoundariesAndConsecutiveMonthsAccumulateInTheYear(): void
    {
        // The last second of January and the first of March fall outside February's [from, to).
        $this->log('2026-01-31 23:59:59', self::ref('( chapter = 1 AND verse = 1 )'), 'project', $this->clientKey);
        $this->log('2026-03-01 00:00:00', self::ref('( chapter = 1 AND verse = 1 )'), 'project', $this->clientKey);

        $distiller = new RequestStatsDistiller($this->getConnection());
        $done      = $distiller->distilPending(new \DateTimeImmutable('2026-04-10'), 12, new \DateTimeImmutable('2026-01-01'));
        self::assertSame(
            [['2026-01-01', 1], ['2026-02-01', 6], ['2026-03-01', 1]],
            array_map(static fn (array $m): array => [$m['month'], $m['requests']], $done)
        );
        self::assertSame('2026-03-01', $distiller->lastMonth());
        self::assertEquals(
            [['month' => '2026-01-01', 'n' => 1], ['month' => '2026-02-01', 'n' => 6], ['month' => '2026-03-01', 'n' => 1]],
            $this->rows('SELECT month, sum(requests) AS n FROM stats_requests_monthly GROUP BY month ORDER BY month')
        );
        // Gen 1:1 twice in February, once in January and once in March: one row for the year
        self::assertSame([4, 0], $this->clientHits()['1:1']);
        self::assertEquals([['requests' => 5]], $this->rows("SELECT requests FROM stats_domains_yearly WHERE domain = 'example.org'"));
    }

    public function testAVersePastTheChapterEndIsNoVerse(): void
    {
        $this->getConnection()->exec('DELETE FROM requests_log__2026');
        $this->log('2026-02-04 09:00:00', self::ref('( chapter = 1 AND verse = 40 )'), 'project', $this->clientKey);
        $this->log('2026-02-04 09:01:00', self::ref('( chapter = 1 AND verse >= 3 AND verse <= 9 )'), 'project', $this->clientKey);

        ( new RequestStatsDistiller($this->getConnection()) )->distilPending(new \DateTimeImmutable('2026-03-10'), 12, new \DateTimeImmutable('2026-02-01'));
        self::assertSame(['1:3' => [1, 0]], $this->clientHits());
    }

    /**
     * A chapter the edition does not have is no verse. In an edition whose table is gone the sizes are unknown: a
     * bounded range keeps its verse numbers, a whole chapter (or a range open at one end) is verse 0.
     */
    public function testAChapterTheEditionLacksAndAnEditionWithNoTable(): void
    {
        $pdo = $this->getConnection();
        $pdo->exec('DELETE FROM requests_log__2026');
        $this->log('2026-02-04 09:00:00', self::ref('( chapter = 9 AND verse = 1 )'), 'project', $this->clientKey);
        $gone = static fn (string $where): string => 'SELECT * FROM "NOSUCH" WHERE book = 2 AND ' . $where . ' ORDER BY sort_order';
        $this->log('2026-02-04 09:01:00', $gone('( chapter = 1 AND verse >= 3 AND verse <= 5 )'), 'project', $this->clientKey);
        $this->log('2026-02-04 09:02:00', $gone('( chapter = 2 )'), 'project', $this->clientKey);
        $this->log('2026-02-04 09:03:00', $gone('( chapter = 3 AND verse >= 4 )'), 'project', $this->clientKey);

        ( new RequestStatsDistiller($pdo) )->distilPending(new \DateTimeImmutable('2026-03-10'), 12, new \DateTimeImmutable('2026-02-01'));
        self::assertSame([], $this->clientHits());
        self::assertEquals(
            [
                ['chapter' => 1, 'verse' => 3, 'explicit_hits' => 1, 'chapter_hits' => 0],
                ['chapter' => 1, 'verse' => 4, 'explicit_hits' => 1, 'chapter_hits' => 0],
                ['chapter' => 1, 'verse' => 5, 'explicit_hits' => 1, 'chapter_hits' => 0],
                ['chapter' => 2, 'verse' => 0, 'explicit_hits' => 0, 'chapter_hits' => 1],
                ['chapter' => 3, 'verse' => 0, 'explicit_hits' => 1, 'chapter_hits' => 0],
            ],
            $this->rows("SELECT chapter, verse, explicit_hits, chapter_hits FROM stats_verse_yearly WHERE version = 'NOSUCH' ORDER BY chapter, verse")
        );
    }

    /**
     * An edition with an empty table has no chapters, unlike one with no table. In an edition with no table, a
     * book, chapter or verse number past 176 is no verse: one could not even be stored (SMALLINT) and would stop
     * the month from being distilled.
     */
    public function testAnEmptyTableAndNumbersPastAnyBible(): void
    {
        $pdo = $this->getConnection();
        $pdo->exec('DELETE FROM requests_log__2026');
        $pdo->exec('DROP TABLE IF EXISTS "ZZEMPTY"');
        $pdo->exec('CREATE TABLE "ZZEMPTY" (book INT, chapter INT, verse INT)');
        try {
            $q = static fn (string $version, int $book, string $where): string
                => "SELECT * FROM \"$version\" WHERE book = $book AND $where ORDER BY sort_order";
            $this->log('2026-02-04 09:00:00', $q('ZZEMPTY', 1, '( chapter = 1 AND verse = 1 )'), 'project', $this->clientKey);
            $this->log('2026-02-04 09:01:00', $q('NOSUCH', 2, '( chapter = 1 AND verse = 40000 )'), 'project', $this->clientKey);
            $this->log('2026-02-04 09:02:00', $q('NOSUCH', 2, '( chapter = 1 AND verse >= 170 AND verse <= 177 )'), 'project', $this->clientKey);
            $this->log('2026-02-04 09:03:00', $q('NOSUCH', 2, '( chapter = 40000 AND verse = 1 )'), 'project', $this->clientKey);
            $this->log('2026-02-04 09:04:00', $q('NOSUCH', 40000, '( chapter = 1 AND verse = 1 )'), 'project', $this->clientKey);
            $this->log('2026-02-04 09:05:00', $q('NOSUCH', 2, '( chapter = 1 AND verse >= 175 AND verse <= 176 )'), 'project', $this->clientKey);

            $done = ( new RequestStatsDistiller($pdo) )->distilPending(new \DateTimeImmutable('2026-03-10'), 12, new \DateTimeImmutable('2026-02-01'));
            self::assertSame([['month' => '2026-02-01', 'requests' => 6, 'parsed' => 6, 'unparsed' => 0]], $done);
            self::assertEquals(
                [
                    ['version' => 'NOSUCH', 'chapter' => 1, 'verse' => 0, 'explicit_hits' => 2, 'chapter_hits' => 0],
                    ['version' => 'NOSUCH', 'chapter' => 1, 'verse' => 175, 'explicit_hits' => 1, 'chapter_hits' => 0],
                    ['version' => 'NOSUCH', 'chapter' => 1, 'verse' => 176, 'explicit_hits' => 1, 'chapter_hits' => 0],
                ],
                $this->rows('SELECT version, chapter, verse, explicit_hits, chapter_hits FROM stats_verse_yearly ORDER BY version, chapter, verse')
            );
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS "ZZEMPTY"');
        }
    }

    public function testAWholeChapterAtTheEdgeOfAVerseSpanIsAChapterHit(): void
    {
        $this->getConnection()->exec('DELETE FROM requests_log__2026');
        // Gen 1-2:2 (chapter 1 whole, then to 2:2), and Gen 1:3-3:1 (chapter 2 lies inside the verse range)
        $this->log('2026-02-04 09:00:00', self::ref('( ( chapter = 1 ) OR ( chapter = 2 AND verse <= 2 ) )'), 'project', $this->clientKey);
        $this->log('2026-02-04 09:01:00', self::ref('( ( chapter = 1 AND verse >= 3 ) OR ( chapter = 2 ) OR ( chapter = 3 AND verse <= 1 ) )'), 'project', $this->clientKey);

        ( new RequestStatsDistiller($this->getConnection()) )->distilPending(new \DateTimeImmutable('2026-03-10'), 12, new \DateTimeImmutable('2026-02-01'));
        self::assertSame([
            '1:1' => [0, 1],
            '1:2' => [0, 1],
            '1:3' => [1, 1],
            '2:1' => [2, 0],
            '2:2' => [2, 0],
            '2:3' => [1, 0],
            '3:1' => [1, 0],
        ], $this->clientHits());
    }

    public function testDistillingAMonthAgainDoesNothing(): void
    {
        $distiller = new RequestStatsDistiller($this->getConnection());
        self::assertNotNull($distiller->distilMonth(new \DateTimeImmutable('2026-02-01')));
        // A second run that read the state before the first one committed calls distilMonth for the same month.
        self::assertNull($distiller->distilMonth(new \DateTimeImmutable('2026-02-01')));
        self::assertEquals(6, $this->rows('SELECT sum(requests) AS n FROM stats_requests_monthly')[0]['n']);
        self::assertEquals(3, $this->rows("SELECT requests FROM stats_domains_yearly WHERE domain = 'example.org'")[0]['requests']);
    }

    public function testTheMonthsOfTheV3ImportAreNotDistilled(): void
    {
        $pdo = $this->getConnection();
        $pdo->exec("INSERT INTO stats_state (k, v) VALUES ('" . RequestStatsDistiller::V3_LAST_MONTH . "', '2026-02-01')");
        $pdo->exec("INSERT INTO stats_requests_monthly (month, source, client, requests) VALUES ('2026-02-01', 'client', 'wordpress', 40)");
        $pdo->exec("INSERT INTO stats_quarter_hourly (ts, source, requests) VALUES ('2026-02-03 10:00', 'client', 40)");
        $this->log('2026-03-02 09:00:00', 'garbage', null, null);

        $distiller = new RequestStatsDistiller($pdo);
        $done      = $distiller->distilPending(new \DateTimeImmutable('2026-04-10'), 12, new \DateTimeImmutable('2026-02-01'));
        self::assertSame(['2026-03-01'], array_column($done, 'month'));
        self::assertNull($distiller->distilMonth(new \DateTimeImmutable('2026-02-01')));
        // February keeps the import's figures
        self::assertEquals(
            [['month' => '2026-02-01', 'n' => 40], ['month' => '2026-03-01', 'n' => 1]],
            $this->rows('SELECT month, sum(requests) AS n FROM stats_requests_monthly GROUP BY month ORDER BY month')
        );
        self::assertEquals([['requests' => 40]], $this->rows("SELECT requests FROM stats_quarter_hourly WHERE ts < '2026-03-01'"));
    }
}
