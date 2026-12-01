<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Handlers;

use BibleGet\Api\Handlers\SemanticSearchHandler;
use BibleGet\Api\Http\Enum\AcceptHeader;
use BibleGet\Api\Http\Enum\RequestContentType;
use BibleGet\Api\Http\Enum\RequestMethod;
use BibleGet\Api\Http\Exception\ServiceUnavailableException;
use BibleGet\Api\Http\Exception\ValidationException;
use BibleGet\Api\Services\EmbeddingClient;
use BibleGet\Tests\Integration\DatabaseTestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

class SemanticSearchHandlerTest extends DatabaseTestCase
{
    private function createHandler(?EmbeddingClient $client = null): SemanticSearchHandler
    {
        $handler = new SemanticSearchHandler(new Psr17Factory(), [], $client);
        $handler->setAllowedRequestMethods([RequestMethod::GET, RequestMethod::POST, RequestMethod::OPTIONS])
            ->setAllowedRequestContentTypes([RequestContentType::JSON, RequestContentType::FORMDATA])
            ->setAllowedAcceptHeaders([AcceptHeader::JSON, AcceptHeader::XML, AcceptHeader::HTML]);
        return $handler;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->useExactVectorSearch();
        SemanticSearchHandler::resetCache();

        $pdo = $this->getConnection();
        try {
            $pdo->query('SELECT 1 FROM "TEST1" LIMIT 1');
        } catch (\PDOException $e) {
            self::markTestSkipped('Test table TEST1 not available: ' . $e->getMessage());
        }
    }

    // ── Validation ──────────────────────────────────────────

    public function testMissingQueryThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('query');
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['version' => 'TEST1']);
        $handler->handle($request);
    }

    public function testMissingVersionThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('version');
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'passages about creation']);
        $handler->handle($request);
    }

    public function testInvalidVersionThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'passages about creation', 'version' => 'FAKE']);
        $handler->handle($request);
    }

    public function testOptionsReturns200(): void
    {
        $handler  = $this->createHandler();
        $response = $handler->handle(new ServerRequest('OPTIONS', '/v3/search/semantic'));
        self::assertSame(200, $response->getStatusCode());
    }

    // ── Graceful fallback when embedding service is down ────

    public function testThrows503WithHelpfulMessageWhenServiceDown(): void
    {
        $mockClient = $this->createStub(EmbeddingClient::class);
        $mockClient->method('embed')
            ->willThrowException(new ServiceUnavailableException('Embedding service unavailable: connection refused'));

        $handler = $this->createHandler($mockClient);
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'passages about creation', 'version' => 'TEST1', 'model' => 'minilm']);

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('/v3/search/keyword');
        $handler->handle($request);
    }

    // ── With mock embedding client ──────────────────────────

    public function testSemanticSearchWithMockEmbedding(): void
    {
        // Create a mock that returns a non-zero vector (zero vectors cause NaN in cosine distance)
        $mockClient = $this->createStub(EmbeddingClient::class);
        $mockClient->method('embed')->willReturn(array_fill(0, 384, 0.1));

        $handler = $this->createHandler($mockClient);
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'passages about creation', 'version' => 'TEST1', 'model' => 'minilm']);

        $response = $handler->handle($request);
        self::assertSame(200, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertArrayHasKey('results', $body);
        self::assertArrayHasKey('info', $body);
        self::assertSame(\BibleGet\Api\Util\AppVersion::current(), $body['info']['ENDPOINT_VERSION']);
    }

    public function testSemanticSearchResultHasScoreField(): void
    {
        // Seed a known embedding into a verse so we get a real similarity result.
        // Use a non-zero vector to match against.
        $pdo = $this->getConnection();

        // Set a known embedding on verse 1 (Gen 1:1)
        $testVector = array_fill(0, 384, 0.1);
        $vectorStr  = '[' . implode(',', $testVector) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $vectorStr . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');

        $mockClient = $this->createStub(EmbeddingClient::class);
        $mockClient->method('embed')->willReturn($testVector);

        $handler = $this->createHandler($mockClient);
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'creation', 'version' => 'TEST1', 'limit' => '5', 'model' => 'minilm']);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results'], 'Should find at least the verse with a matching embedding');

        $first = $body['results'][0];
        self::assertArrayHasKey('score', $first);
        self::assertArrayNotHasKey('similarity', $first, 'similarity field renamed to score (issue #110)');
        self::assertGreaterThan(0.0, $first['score']);
        self::assertArrayHasKey('text', $first);
        self::assertArrayHasKey('text_plain', $first);
        self::assertArrayHasKey('version', $first);
        self::assertArrayHasKey('canonical_order', $first);
        self::assertIsInt($first['canonical_order']);
        self::assertGreaterThanOrEqual(1, $first['canonical_order']);
        self::assertArrayNotHasKey('sort_order', $first, 'sort_order must never cross the API boundary');
    }

    public function testThresholdFiltersResults(): void
    {
        $pdo = $this->getConnection();

        // Set a known embedding on one verse
        $testVector = array_fill(0, 384, 0.1);
        $vectorStr  = '[' . implode(',', $testVector) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $vectorStr . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');

        $mockClient = $this->createStub(EmbeddingClient::class);
        $mockClient->method('embed')->willReturn($testVector);

        // With threshold=0.999, the identical vector should still match (similarity ≈ 1.0)
        $handler  = $this->createHandler($mockClient);
        $request  = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'creation', 'version' => 'TEST1', 'threshold' => '0.999', 'model' => 'minilm']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
    }

    // ── Multi-version `version=A,B` (issue #110) ────────────

    public function testMultiVersionInterleaved(): void
    {
        $pdo = $this->getConnection();

        // Seed the same vector on Gen 1:1 of both TEST1 and TEST2
        $testVector = array_fill(0, 384, 0.1);
        $vectorStr  = '[' . implode(',', $testVector) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $vectorStr . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');
        $pdo->exec('UPDATE "TEST2" SET embedding = \'' . $vectorStr . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');

        $mockClient = $this->createStub(EmbeddingClient::class);
        $mockClient->method('embed')->willReturn($testVector);

        $handler  = $this->createHandler($mockClient);
        $request  = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'creation', 'version' => 'TEST1,TEST2', 'limit' => '10', 'model' => 'minilm']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);

        $versionsSeen = array_unique(array_column($body['results'], 'version'));
        sort($versionsSeen);
        self::assertSame(['TEST1', 'TEST2'], $versionsSeen);

        // Per-version partition: each version's first row must have canonical_order=1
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

    public function testCanonicalOrderRanksByVerseIDNotByScore(): void
    {
        $pdo = $this->getConnection();

        // Wipe any embeddings other tests have left behind on TEST1, then
        // seed exactly two verses with known scores so we control the result
        // set entirely.
        $pdo->exec('UPDATE "TEST1" SET embedding = NULL');

        // Higher-similarity verse on a LATER canonical position (book 2),
        // weak verse on the EARLIEST canonical position (book 1, ch 1, v 1).
        // Use distinct directions (not uniform vectors) so cosine similarity
        // actually differs — uniform vectors are direction-identical regardless
        // of magnitude.
        $matchVector   = array_fill(0, 384, 0.5);
        $matchStr      = '[' . implode(',', $matchVector) . ']';
        $weakVector    = array_fill(0, 384, 0.5);
        $weakVector[0] = -0.5;
        $weakStr       = '[' . implode(',', $weakVector) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $matchStr . '\' WHERE book = 2 AND chapter = 1 AND verse = 1');
        $pdo->exec('UPDATE "TEST1" SET embedding = \'' . $weakStr  . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');

        $mockClient = $this->createStub(EmbeddingClient::class);
        $mockClient->method('embed')->willReturn($matchVector);

        $handler = $this->createHandler($mockClient);
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'creation', 'version' => 'TEST1', 'limit' => '10', 'model' => 'minilm']);

        $response = $handler->handle($request);
        $body     = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertCount(2, $body['results']);

        // Array is in similarity-desc order (book 2 first, book 1 second),
        // but canonical_order tracks sort_order — so the second-array-position
        // row (book 1, smaller sort_order) has canonical_order = 1, and the
        // first row (book 2, larger sort_order) has canonical_order = 2.
        self::assertSame(2, $body['results'][0]['canonical_order']);
        self::assertSame(1, $body['results'][1]['canonical_order']);
        self::assertGreaterThan(
            $body['results'][1]['score'],
            $body['results'][0]['score'],
            'Array ordering remains similarity-desc'
        );
    }


    // ── Model parameter ─────────────────────────────────────

    public function testInvalidModelRejected(): void
    {
        $handler = $this->createHandler($this->createStub(EmbeddingClient::class));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid model');
        $request = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'creation', 'version' => 'TEST1', 'model' => 'gpt-x']);
        $handler->handle($request);
    }

    public function testDefaultModelIsLabseAndReadsLabseColumn(): void
    {
        $pdo = $this->getConnection();
        // Seed *both* columns so we can prove the handler reads from the LaBSE
        // one by default: MiniLM column gets a vector orthogonal to the query,
        // LaBSE column gets the matching vector. If routing were wrong, the
        // MiniLM seed would surface as the top result.
        $matchLabse  = array_fill(0, 768, 0.1);
        $matchLabseS = '[' . implode(',', $matchLabse) . ']';
        $orth384     = array_fill(0, 384, 0.0);
        $orth384[0]  = 1.0;
        $orth384S    = '[' . implode(',', $orth384) . ']';
        $pdo->exec('UPDATE "TEST1" SET embedding = NULL, embedding_labse = NULL');
        $pdo->exec('UPDATE "TEST1" SET embedding_labse = \'' . $matchLabseS . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');
        $pdo->exec('UPDATE "TEST1" SET embedding         = \'' . $orth384S    . '\' WHERE book = 1 AND chapter = 1 AND verse = 1');

        $mock = $this->createStub(EmbeddingClient::class);
        $mock->method('embed')->willReturn($matchLabse);

        $handler  = $this->createHandler($mock);
        $request  = ( new ServerRequest('GET', '/v3/search/semantic') )
            ->withQueryParams(['query' => 'creation', 'version' => 'TEST1', 'limit' => '5']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame('labse', $body['info']['model']);
        self::assertNotEmpty($body['results']);
        self::assertGreaterThan(0.99, $body['results'][0]['score']);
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
            $client = $this->createStub(EmbeddingClient::class);
            $client->method('embed')->willReturn(array_fill(0, 384, 0.1));
            $response = $this->createHandler($client)->handle(
                ( new ServerRequest('GET', '/v3/search/semantic') )
                    ->withQueryParams(['query' => 'anything at all', 'version' => 'TEST2', 'model' => 'minilm', 'limit' => '40'])
            );
        } finally {
            $this->clearTest2();
        }
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertCount(30, $body['results']);
        self::assertSame(['TEST2' => 40], $body['info']['CAPPED']);
    }

    public function testTheCapLeavesRoomForTheOtherEditions(): void
    {
        // TEST2 (copyrighted) matches best, TEST1 less well: the cap keeps 30 TEST2 rows and the limit fills with TEST1.
        $this->embedAllOfTest2();
        $this->getConnection()->exec('UPDATE "TEST1" SET embedding = \'' . '[' . implode(',', array_merge(array_fill(0, 192, 0.1), array_fill(0, 192, 0.02))) . ']' . '\'');
        try {
            $client = $this->createStub(EmbeddingClient::class);
            $client->method('embed')->willReturn(array_fill(0, 384, 0.1));
            $response = $this->createHandler($client)->handle(
                ( new ServerRequest('GET', '/v3/search/semantic') )
                    ->withQueryParams(['query' => 'anything at all', 'version' => 'TEST2,TEST1', 'model' => 'minilm', 'limit' => '40'])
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
