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

        // A test edition: chapters 1 and 2 of book 1 have three verses each.
        $pdo->exec('CREATE TABLE "ZZSTAT" (book INT, chapter INT, verse INT)');
        $pdo->exec('INSERT INTO "ZZSTAT" VALUES (1,1,1),(1,1,2),(1,1,3),(1,2,1),(1,2,2),(1,2,3)');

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
            ['source' => 'client', 'application_id' => $this->clientApp, 'version' => 'NOSUCH', 'book' => 2, 'chapter' => 1, 'verse' => 0, 'explicit_hits' => 1, 'chapter_hits' => 0],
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
}
