<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Database;

use BibleGet\Api\Services\KeywordSearchService;
use BibleGet\Tests\Integration\DatabaseTestCase;
use Psr\Log\NullLogger;

/**
 * Migration 079: editions whose language is a code get their search language, and what depends on it. The live editions
 * have codes, the fixtures names: each test puts TEST1 in the state the live editions were in, and rolls back.
 */
final class SearchLanguageMigrationTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->getConnection();
        $pdo->beginTransaction();
        $pdo->exec("UPDATE versions_available SET language = 'en', ts_language = 'simple' WHERE sigla = 'TEST1'");
        $pdo->exec("UPDATE versions_available SET language = 'la' WHERE sigla = 'VGCL'");
        $pdo->exec("SELECT refresh_search_vocabulary('TEST1')");
        $pdo->exec('INSERT INTO "TEST1" (testament, section, book, chapter, verse, text, sort_order)
                    VALUES (1, 1, 1, 3, 901, \'They praised the one who created these\', 990001)');
        KeywordSearchService::resetCache();
    }

    protected function tearDown(): void
    {
        if (!$this->status()->isSkipped()) {
            $pdo = $this->getConnection();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        KeywordSearchService::resetCache();
        parent::tearDown();
    }

    private function migrate(): void
    {
        $this->getConnection()->exec((string) file_get_contents(__DIR__ . '/../../../migrations/079-search-language-from-code.sql'));
        KeywordSearchService::resetCache();
    }

    /** Whether a full-text search finds the verse that says "created" and "praised". */
    private function finds(string $keyword): bool
    {
        $service                 = new KeywordSearchService($this->getConnection(), new NullLogger());
        [$versions, $tsLanguage] = $service->validateVersions(['TEST1'], '/search/keyword');
        $rows                    = $service->executeSearch($versions[0], $keyword, 'fulltext', $tsLanguage)->fetchAll(\PDO::FETCH_ASSOC);
        return in_array(901, array_map(static fn(array $row): int => (int) $row['verse'], $rows), true);
    }

    private function scalar(string $sql): string
    {
        return (string) $this->getConnection()->query($sql)?->fetchColumn();
    }

    public function testAKeywordFindsTheOtherFormsOfTheWord(): void
    {
        self::assertFalse($this->finds('create'));
        $this->migrate();
        self::assertTrue($this->finds('create'));
        self::assertTrue($this->finds('praises'));
    }

    public function testTheIndexAndTheSuggestedWordsFollowTheLanguage(): void
    {
        $words = "SELECT count(*) FROM search_vocabulary WHERE sigla = 'TEST1' AND word = 'these'";
        $this->scalar("SELECT refresh_search_vocabulary('TEST1')");
        self::assertSame('1', $this->scalar($words));
        $this->migrate();
        self::assertStringContainsString('bibleget_english', $this->scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'TEST1_text_plain_fts'"));
        self::assertSame('0', $this->scalar("SELECT count(*) FROM pg_indexes WHERE indexname LIKE '%fts_079'"));
        self::assertSame('0', $this->scalar($words), 'a stop word is not searchable, so it is not suggested');
    }

    public function testALanguageWithoutAStemmerKeepsSimpleAndASecondRunChangesNothing(): void
    {
        $this->migrate();
        $state = "SELECT string_agg(sigla || '=' || ts_language, ',' ORDER BY sigla) FROM versions_available";
        $first = $this->scalar($state);
        self::assertStringContainsString('TEST1=english', $first);
        self::assertStringContainsString('VGCL=simple', $first);
        $this->migrate();
        self::assertSame($first, $this->scalar($state));
    }
}
