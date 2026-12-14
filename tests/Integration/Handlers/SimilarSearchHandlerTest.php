<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Handlers;

use BibleGet\Api\Handlers\SimilarSearchHandler;
use BibleGet\Api\Http\Enum\AcceptHeader;
use BibleGet\Api\Http\Enum\RequestContentType;
use BibleGet\Api\Http\Enum\RequestMethod;
use BibleGet\Api\Http\Exception\NotFoundException;
use BibleGet\Api\Http\Exception\ValidationException;
use BibleGet\Tests\Integration\DatabaseTestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

class SimilarSearchHandlerTest extends DatabaseTestCase
{
    private function createHandler(): SimilarSearchHandler
    {
        $handler = new SimilarSearchHandler(new Psr17Factory());
        $handler->setAllowedRequestMethods([RequestMethod::GET, RequestMethod::POST, RequestMethod::OPTIONS])
            ->setAllowedRequestContentTypes([RequestContentType::JSON, RequestContentType::FORMDATA])
            ->setAllowedAcceptHeaders([AcceptHeader::JSON, AcceptHeader::XML, AcceptHeader::HTML]);
        return $handler;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->useExactVectorSearch();
        SimilarSearchHandler::resetCache();

        $pdo = $this->getConnection();
        try {
            $pdo->query('SELECT 1 FROM "TEST1" LIMIT 1');
        } catch (\PDOException $e) {
            self::markTestSkipped('Test table TEST1 not available: ' . $e->getMessage());
        }

        // Seed embeddings on a few test verses
        $v1 = '[' . implode(',', array_fill(0, 384, 0.1)) . ']';
        $v2 = '[' . implode(',', array_fill(0, 384, 0.2)) . ']';
        $v3 = '[' . implode(',', array_fill(0, 384, -0.1)) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $v1 . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $v2 . '\' WHERE book = 1 AND chapter = 1 AND verse = 2');
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $v3 . '\' WHERE book = 1 AND chapter = 1 AND verse = 3');
    }

    // ── Validation ──────────────────────────────────────────

    public function testMissingReferenceThrows(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('reference');
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['version' => 'TEST1']);
        $handler->handle($request);
    }

    public function testMissingVersionThrows(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('version');
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1']);
        $handler->handle($request);
    }

    public function testInvalidReferenceFormatThrows(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid reference format');
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'invalid', 'version' => 'TEST1', 'model' => 'minilm']);
        $handler->handle($request);
    }

    public function testUnknownBookThrows(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown book');
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Xyz1:1', 'version' => 'TEST1', 'model' => 'minilm']);
        $handler->handle($request);
    }

    public function testAnAccentedBookNameIsParsed(): void
    {
        // An edition's own names may be accented ("Esdræ", VGCL, migration 077): parsed, then looked up (TEST1 has none).
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown book abbreviation: Esdræ');
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Esdræ1:1', 'version' => 'TEST1', 'model' => 'minilm']);
        $handler->handle($request);
    }

    public function testAnAccentedBookNameResolvesWhateverItsCase(): void
    {
        $resolve = new \ReflectionMethod(SimilarSearchHandler::class, 'resolveBookNumber');
        $index   = ['abbreviations' => ['Esr', 'Neh'], 'books' => ['Esdræ', 'Nehemiæ'], 'book_num' => ['15', '16']];
        self::assertSame(15, $resolve->invoke($this->createHandler(), 'ESDRÆ', $index));
        self::assertSame(16, $resolve->invoke($this->createHandler(), 'nehemiæ', $index));
        self::assertSame(15, $resolve->invoke($this->createHandler(), 'esr', $index));
    }

    public function testVerseWithoutEmbeddingThrows(): void
    {
        // Verse 10 should exist but have no embedding
        $this->expectException(NotFoundException::class);
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:10', 'version' => 'TEST1', 'model' => 'minilm']);
        $handler->handle($request);
    }

    public function testOptionsReturns200(): void
    {
        $handler  = $this->createHandler();
        $response = $handler->handle(new ServerRequest('OPTIONS', '/v3/search/similar'));
        self::assertSame(200, $response->getStatusCode());
    }

    // ── Successful search ───────────────────────────────────

    public function testSimilarSearchReturnsResults(): void
    {
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1', 'limit' => '5', 'model' => 'minilm']);

        $response = $handler->handle($request);
        self::assertSame(200, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertArrayHasKey('results', $body);
        self::assertNotEmpty($body['results']);
    }

    public function testSimilarSearchExcludesSourceVerse(): void
    {
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1', 'model' => 'minilm']);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);

        // The source verse (Gen 1:1, book=1, chapter=1, verse=1) should not appear
        foreach ($body['results'] as $result) {
            $isSame = ( $result['chapter'] === 1 && $result['verse'] === 1 && $result['univbooknum'] == 1 );
            self::assertFalse($isSame, 'Source verse should be excluded from similar results');
        }
    }

    public function testSimilarSearchResultHasScoreField(): void
    {
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1', 'model' => 'minilm']);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);

        $first = $body['results'][0];
        self::assertArrayHasKey('score', $first);
        self::assertArrayNotHasKey('similarity', $first, 'similarity field renamed to score (issue #110)');
        self::assertIsNumeric($first['score']);
        self::assertArrayHasKey('text', $first);
        self::assertArrayHasKey('text_plain', $first);
        self::assertArrayHasKey('canonical_order', $first);
        self::assertIsInt($first['canonical_order']);
        self::assertGreaterThanOrEqual(1, $first['canonical_order']);
        self::assertArrayNotHasKey('sort_order', $first, 'sort_order must never cross the API boundary');
    }

    public function testInfoContainsEndpointVersion(): void
    {
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1', 'model' => 'minilm']);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame(\BibleGet\Api\Util\AppVersion::current(), $body['info']['ENDPOINT_VERSION']);
    }

    // ── Multi-version `version=A,B` (issue #110) ────────────

    public function testMultiVersionSearchesAllListedVersions(): void
    {
        // Seed a couple of TEST2 verses with embeddings so the query can
        // return non-empty results across both versions.
        $pdo = $this->getConnection();
        $v1  = '[' . implode(',', array_fill(0, 384, 0.15)) . ']';
        $v2  = '[' . implode(',', array_fill(0, 384, -0.05)) . ']';
        $pdo->exec('UPDATE "TEST2" SET embedding = \'' . $v1 . '\' WHERE book = 1 AND chapter = 1 AND verse = 2');
        $pdo->exec('UPDATE "TEST2" SET embedding = \'' . $v2 . '\' WHERE book = 1 AND chapter = 1 AND verse = 3');

        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1,TEST2', 'limit' => '20', 'model' => 'minilm']);

        $response = $handler->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);

        $versionsSeen = array_unique(array_column($body['results'], 'version'));
        sort($versionsSeen);
        self::assertSame(['TEST1', 'TEST2'], $versionsSeen);

        // Per-version partition: each version's first row gets canonical_order=1
        foreach (['TEST1', 'TEST2'] as $v) {
            $perVersion = array_values(array_filter(
                $body['results'],
                static fn(array $r): bool => $r['version'] === $v
            ));
            self::assertNotEmpty($perVersion);
            $orders = array_column($perVersion, 'canonical_order');
            self::assertSame(1, min($orders), "First canonical_order for {$v} should be 1");
        }
    }

    public function testCrossversionParamHasNoEffect(): void
    {
        // crossversion=true was removed (issue #110). Passing it should not
        // expand the search beyond the explicitly-listed version.
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams([
                'reference'    => 'Gen1:1',
                'version'      => 'TEST1',
                'crossversion' => 'true',
                'limit'        => '20',
                'model'        => 'minilm',
            ]);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        $versionsSeen = array_unique(array_column($body['results'], 'version'));
        self::assertSame(['TEST1'], array_values($versionsSeen));
    }


    // ── Model parameter ─────────────────────────────────────

    public function testInvalidModelRejected(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid model');
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1', 'model' => 'gpt-x']);
        $handler->handle($request);
    }

    public function testDefaultModelIsLabseAndReadsLabseColumn(): void
    {
        $pdo = $this->getConnection();
        // Isolate the fixture so the test fails if routing reads `embedding`
        // instead of `embedding_labse`: setUp() seeds the MiniLM column on
        // the same verses 1/2/3, so without this clear, a misrouted read
        // would silently return rows and the test would pass.
        $pdo->exec('UPDATE "TEST1" SET embedding = NULL');

        // Seed embedding_labse on three verses so the source-verse lookup
        // succeeds, the target column has rows to compare, and exclusion of
        // the source row can be observed.
        $v1 = '[' . implode(',', array_fill(0, 768, 0.1)) . ']';
        $v2 = '[' . implode(',', array_fill(0, 768, 0.2)) . ']';
        $v3 = '[' . implode(',', array_fill(0, 768, -0.1)) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding_labse = \'' . $v1 . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');
        $pdo->exec('UPDATE "TEST1" SET embedding_labse = \'' . $v2 . '\' WHERE book = 1 AND chapter = 1 AND verse = 2');
        $pdo->exec('UPDATE "TEST1" SET embedding_labse = \'' . $v3 . '\' WHERE book = 1 AND chapter = 1 AND verse = 3');

        $handler = $this->createHandler();
        // No model param → default labse → reads embedding_labse column.
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1', 'limit' => '5']);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame('labse', $body['info']['model']);
        self::assertNotEmpty($body['results']);
    }

    public function testLabseDefaultThrowsNotFoundWhenSourceColumnEmpty(): void
    {
        // setUp() only seeds the `embedding` (MiniLM) column. With the
        // default model=labse, the source verse's embedding_labse is NULL,
        // so getVerseEmbedding should yield a 404.
        $pdo = $this->getConnection();
        $pdo->exec('UPDATE "TEST1" SET embedding_labse = NULL');

        $this->expectException(NotFoundException::class);
        $handler = $this->createHandler();
        $request = ( new ServerRequest('GET', '/v3/search/similar') )
            ->withQueryParams(['reference' => 'Gen1:1', 'version' => 'TEST1']);
        $handler->handle($request);
    }

    // ── The 30-verse copyright cap (TEST2 is copyrighted; every TEST2 verse gets the same embedding) ──

    private function embedAllOfTest2(): void
    {
        $this->getConnection()->exec('UPDATE "TEST2" SET embedding = \'' . '[' . implode(',', array_fill(0, 384, 0.1)) . ']' . '\'');
    }

    private function clearTest2(): void
    {
        $this->getConnection()->exec('UPDATE "TEST2" SET embedding = NULL');
    }

    public function testCopyrightedEditionIsCappedAtThirty(): void
    {
        $this->embedAllOfTest2();
        try {
            $response = $this->createHandler()->handle(
                ( new ServerRequest('GET', '/v3/search/similar') )
                    ->withQueryParams(['reference' => 'Gen3:1', 'version' => 'TEST2', 'model' => 'minilm', 'limit' => '40'])
            );
        } finally {
            $this->clearTest2();
        }
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body, (string) $response->getBody());
        self::assertCount(30, $body['results']);
        self::assertSame(['TEST2' => 40], $body['info']['CAPPED']);
    }

    public function testTheCapLeavesRoomForTheOtherEditions(): void
    {
        // TEST2 (copyrighted) matches best, TEST1 less well: the cap keeps 30 TEST2 rows and the limit fills with TEST1.
        $this->embedAllOfTest2();
        $this->getConnection()->exec('UPDATE "TEST1" SET embedding = \'' . '[' . implode(',', array_merge(array_fill(0, 192, 0.1), array_fill(0, 192, 0.02))) . ']' . '\'');
        try {
            $response = $this->createHandler()->handle(
                ( new ServerRequest('GET', '/v3/search/similar') )
                    ->withQueryParams(['reference' => 'Gen3:1', 'version' => 'TEST2,TEST1', 'model' => 'minilm', 'limit' => '40'])
            );
        } finally {
            $this->clearTest2();
            $this->getConnection()->exec('UPDATE "TEST1" SET embedding = NULL');
        }
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body, (string) $response->getBody());
        $by = array_count_values(array_column($body['results'], 'version'));
        self::assertSame(30, $by['TEST2'] ?? 0);
        self::assertSame(10, $by['TEST1'] ?? 0);
        self::assertArrayHasKey('TEST2', $body['info']['CAPPED']);
    }
}
