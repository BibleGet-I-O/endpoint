<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Handlers;

use BibleGet\Api\Auth\Credential;
use BibleGet\Api\Auth\CredentialType;
use BibleGet\Api\Handlers\KeywordSearchHandler;
use BibleGet\Api\Http\Enum\AcceptHeader;
use BibleGet\Api\Http\Enum\RequestContentType;
use BibleGet\Api\Http\Enum\RequestMethod;
use BibleGet\Api\Http\Exception\ValidationException;
use BibleGet\Tests\Integration\DatabaseTestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

class KeywordSearchHandlerTest extends DatabaseTestCase
{
    private function createHandler(): KeywordSearchHandler
    {
        $handler = new KeywordSearchHandler(new Psr17Factory());
        $handler->setAllowedRequestMethods([RequestMethod::GET, RequestMethod::POST, RequestMethod::OPTIONS])
            ->setAllowedRequestContentTypes([RequestContentType::JSON, RequestContentType::FORMDATA])
            ->setAllowedAcceptHeaders([AcceptHeader::JSON, AcceptHeader::XML, AcceptHeader::HTML]);
        return $handler;
    }

    protected function setUp(): void
    {
        parent::setUp();
        KeywordSearchHandler::resetCache();

        $pdo = $this->getConnection();
        try {
            $pdo->query('SELECT 1 FROM "TEST1" LIMIT 1');
            $pdo->query('SELECT 1 FROM "VGCL" LIMIT 1');
        } catch (\PDOException $e) {
            self::markTestSkipped('Required test tables not available: ' . $e->getMessage());
        }
    }

    // ── Fulltext mode (default) with stemming ───────────────

    public function testFulltextSearchReturnsResults(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
    }

    public function testFulltextStemmingMatchesInflectedForms(): void
    {
        $handler = $this->createHandler();
        // "create" should match "created" with English stemmer
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'create', 'version' => 'TEST1', 'match' => 'fulltext']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results'], 'English stemmer should match "created" when searching "create"');

        foreach ($body['results'] as $verse) {
            self::assertStringContainsString('created', strtolower($verse['text']));
        }
    }

    // ── Accents, diaereses and ligatures are ignored (#196) ──

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function foldedKeywords(): array
    {
        return [
            'Israel finds Israël (fulltext)'  => ['Israel', 'VGCL', 'fulltext', 'Israël'],
            'Israël finds Israël (fulltext)'  => ['Israël', 'VGCL', 'fulltext', 'Israël'],
            'caelum finds cælum (fulltext)'   => ['caelum', 'VGCL', 'fulltext', 'cælum'],
            'Israel finds Israël (exact)'     => ['Israel', 'VGCL', 'exact', 'Israël'],
            'caelum finds cælum (exact)'      => ['caelum', 'VGCL', 'exact', 'cælum'],
            'Israel & Dominus (boolean)'      => ['Israel & Dominus', 'VGCL', 'boolean', 'Israël'],
            'créated finds created (stemmed)' => ['créated', 'TEST1', 'fulltext', 'created'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foldedKeywords')]
    public function testSearchIgnoresAccentsAndLigatures(string $keyword, string $version, string $mode, string $expected): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => $keyword, 'version' => $version, 'match' => $mode]);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results'], "'$keyword' should match '$expected' in $version ($mode)");
        foreach ($body['results'] as $verse) {
            // The text comes back as the edition spells it.
            self::assertStringContainsString($expected, $verse['text']);
        }
    }

    public function testExactModeKeepsFoldedRegexCharactersLiteral(): void
    {
        // unaccent folds '×' to '*': escaped before folding, 'God×' would become the
        // regex 'God*' and match every 'God'.
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'God×', 'version' => 'TEST1', 'match' => 'exact']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame([], $body['results'] ?? [], (string) $response->getBody());
    }

    public function testFulltextSimpleFallbackNoStemming(): void
    {
        $handler = $this->createHandler();
        // VGCL uses 'simple' (Latin) — "miserere" should match exactly but not stem
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'miserere', 'version' => 'VGCL', 'match' => 'fulltext']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results'], 'Simple dictionary should still match exact tokens');
    }

    public function testDefaultMatchModeIsFulltext(): void
    {
        $handler = $this->createHandler();
        // No match param → should default to fulltext with stemming
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'create', 'version' => 'TEST1']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results'], 'Default mode should use fulltext with stemming');
    }

    // ── Exact match mode ────────────────────────────────────

    public function testExactMatchSearch(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'God', 'version' => 'TEST1', 'match' => 'exact']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
    }

    public function testExactMatchDoesNotStem(): void
    {
        $handler = $this->createHandler();
        // "create" should NOT match "created" in exact mode
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'create', 'version' => 'TEST1', 'match' => 'exact']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertEmpty($body['results'], 'Exact mode should not stem: "create" should not match "created"');
    }

    // ── Search runs on text_plain, not on markup (#123) ─────

    /**
     * @return array<string, array{string}>
     */
    public static function allMatchModes(): array
    {
        return ['fulltext' => ['fulltext'], 'exact' => ['exact'], 'boolean' => ['boolean']];
    }

    /**
     * Gen 3:1 in TEST1 is stored as NABRE-style markup with "L<sm>ORD</sm>":
     * the word LORD only exists in text_plain.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('allMatchModes')]
    public function testSearchMatchesWordsSplitByMarkup(string $mode): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'LORD', 'version' => 'TEST1', 'match' => $mode]);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        $hits = array_values(array_filter(
            $body['results'],
            static fn(array $v): bool => $v['chapter'] === 3 && $v['verse'] === 1
        ));
        self::assertCount(1, $hits, 'the marked-up verse must be found via text_plain (' . $mode . ')');
        self::assertStringContainsString('<sm>', $hits[0]['text'], 'text keeps the markup');
        self::assertSame(
            'Now the serpent was the most cunning of all the animals that the LORD God had made.',
            $hits[0]['text_plain']
        );
    }

    public function testSearchDoesNotMatchMarkupTokens(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'pof', 'version' => 'TEST1', 'match' => 'exact']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertEmpty($body['results'], 'tag names must not be searchable');
    }

    // ── Boolean mode ────────────────────────────────────────

    public function testBooleanSearchAndOperator(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light & good', 'version' => 'TEST1', 'match' => 'boolean']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);

        foreach ($body['results'] as $verse) {
            $text = strtolower($verse['text']);
            self::assertStringContainsString('light', $text);
            self::assertStringContainsString('good', $text);
        }
    }

    // ── Legacy backward compatibility ───────────────────────

    public function testLegacyExactmatchParamMapsToExactMode(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'God', 'version' => 'TEST1', 'exactmatch' => 'true']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
    }

    public function testMatchParamOverridesExactmatch(): void
    {
        $handler = $this->createHandler();
        // match=fulltext should take precedence over exactmatch=true
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'create', 'version' => 'TEST1', 'match' => 'fulltext', 'exactmatch' => 'true']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        // fulltext with stemming should match "created"
        self::assertNotEmpty($body['results'], 'match param should override legacy exactmatch');
    }

    // ── Validation errors ──────────────────────────────────

    public function testMissingKeywordThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('keyword');
        $request = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['version' => 'TEST1']);
        $handler->handle($request);
    }

    public function testMissingVersionThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('version');
        $request = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light']);
        $handler->handle($request);
    }

    public function testInvalidVersionThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $request = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'FAKE']);
        $handler->handle($request);
    }

    public function testInvalidMatchModeThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid match mode');
        $request = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1', 'match' => 'fuzzy']);
        $handler->handle($request);
    }

    public function testShortKeywordFulltextThrows(): void
    {
        $handler = $this->createHandler();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('4 characters');
        $request = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'God', 'version' => 'TEST1', 'match' => 'fulltext']);
        $handler->handle($request);
    }

    public function testShortKeywordExactModeAllowed(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'God', 'version' => 'TEST1', 'match' => 'exact']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
    }

    // ── Response format ─────────────────────────────────────

    public function testResultStructure(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
        $verse = $body['results'][0];

        self::assertArrayHasKey('book', $verse);
        self::assertArrayHasKey('chapter', $verse);
        self::assertArrayHasKey('verse', $verse);
        self::assertArrayHasKey('text', $verse);
        self::assertArrayHasKey('text_plain', $verse);
        self::assertArrayHasKey('version', $verse);
        self::assertArrayHasKey('bookabbrev', $verse);
        self::assertSame('TEST1', $verse['version']);
    }

    public function testInfoContainsEndpointVersion(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame(\BibleGet\Api\Util\AppVersion::current(), $body['info']['ENDPOINT_VERSION']);
    }

    public function testXmlResponse(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1', 'return' => 'xml']);
        $response = $handler->handle($request);

        self::assertStringContainsString('application/xml', $response->getHeaderLine('Content-Type'));
        $xml = (string) $response->getBody();
        self::assertStringContainsString('<?xml', $xml);
        self::assertStringContainsString('BibleGetSearch', $xml);
    }

    public function testOptionsReturns200(): void
    {
        $handler  = $this->createHandler();
        $response = $handler->handle(new ServerRequest('OPTIONS', '/v3/search/keyword'));

        self::assertSame(200, $response->getStatusCode());
    }

    // ── score field (issue #110) ────────────────────────────

    public function testFulltextScoreIsFloat(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1', 'match' => 'fulltext']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
        foreach ($body['results'] as $verse) {
            self::assertArrayHasKey('score', $verse);
            self::assertIsFloat($verse['score']);
            self::assertGreaterThanOrEqual(0.0, $verse['score']);
        }
    }

    public function testBooleanScoreIsFloat(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light & good', 'version' => 'TEST1', 'match' => 'boolean']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        if ($body['results'] === []) {
            self::markTestSkipped('No boolean matches in seed; field shape covered by fulltext test.');
        }
        foreach ($body['results'] as $verse) {
            self::assertArrayHasKey('score', $verse);
            self::assertIsFloat($verse['score']);
        }
    }

    public function testExactScoreIsNull(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'God', 'version' => 'TEST1', 'match' => 'exact']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);
        foreach ($body['results'] as $verse) {
            self::assertArrayHasKey('score', $verse);
            self::assertNull($verse['score'], 'match=exact has no relevance signal → score must be null');
        }
    }

    // ── canonical_order field (issue #110) ──────────────────

    public function testCanonicalOrderPresentAndMonotonic(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);

        $orders = [];
        foreach ($body['results'] as $verse) {
            self::assertArrayHasKey('canonical_order', $verse);
            self::assertIsInt($verse['canonical_order']);
            self::assertGreaterThanOrEqual(1, $verse['canonical_order']);
            $orders[] = $verse['canonical_order'];
        }

        $sorted = $orders;
        sort($sorted, SORT_NUMERIC);
        self::assertSame($sorted, $orders, 'canonical_order is monotonically increasing under default ORDER BY sort_order');

        // Single version → first row's canonical_order must be 1.
        self::assertSame(1, $body['results'][0]['canonical_order']);
    }

    public function testNoVerseIDLeak(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1']);
        $response = $handler->handle($request);

        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        foreach ($body['results'] as $verse) {
            self::assertArrayNotHasKey('sort_order', $verse, 'sort_order must never cross the API boundary');
        }
    }

    // ── Multi-version `version=A,B` (issue #110) ────────────

    public function testMultiVersionInterleaved(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1,TEST2']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertNotEmpty($body['results']);

        $versionsSeen = array_unique(array_column($body['results'], 'version'));
        sort($versionsSeen);
        self::assertSame(['TEST1', 'TEST2'], $versionsSeen);

        // Per-version partition: first row of each version must be canonical_order=1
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

    public function testMultiVersionDeduplicatesAndUppercases(): void
    {
        $handler  = $this->createHandler();
        $request  = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'test1, TEST2 ,test1']);
        $response = $handler->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        $versionsSeen = array_unique(array_column($body['results'], 'version'));
        sort($versionsSeen);
        self::assertSame(['TEST1', 'TEST2'], $versionsSeen);
    }

    public function testMixedTsLanguageRejected(): void
    {
        $handler = $this->createHandler();
        // TEST1 ts_language=english, VGCL ts_language=simple → must be rejected
        $request = ( new ServerRequest('GET', '/v3/search/keyword') )
            ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1,VGCL']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/ts_language/i');
        $handler->handle($request);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function commonWordSearches(): array
    {
        return [
            'one word'     => [['keyword' => 'these']],
            'several'      => [['keyword' => 'These with']],
            'a phrase'     => [['keyword' => '"these with"']],
            'one page'     => [['keyword' => 'these', 'limit' => '10']],
            'boolean mode' => [['keyword' => 'these & with', 'match' => 'boolean']],
        ];
    }

    /** @param array<string, string> $params */
    #[\PHPUnit\Framework\Attributes\DataProvider('commonWordSearches')]
    public function testOnlyCommonWordsOfTheLanguageAreRefused(array $params): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/common words.*match=exact/');
        $this->search([...$params, 'version' => 'TEST1']);
    }

    public function testCommonWordsAreIgnoredBesideOthersAndFoundByExact(): void
    {
        $light = $this->search(['keyword' => 'light', 'version' => 'TEST1']);
        self::assertNotEmpty($light['results']);
        self::assertSame($light['results'], $this->search(['keyword' => 'with light', 'version' => 'TEST1'])['results']);
        self::assertSame([], $this->search(['keyword' => 'zzzzz', 'version' => 'TEST1'])['results']);
        $this->search(['keyword' => 'these', 'version' => 'TEST1', 'match' => 'exact']);
        // An edition without a stemmer has no list of common words.
        $this->search(['keyword' => 'these', 'version' => 'VGCL']);
    }

    // ── The 30-verse copyright cap (TEST2 is copyrighted; "test2" matches 35 of its verses) ──

    /** @return array<string, mixed> */
    private function search(array $params, ?Credential $credential = null, string $accept = 'application/json'): array
    {
        $request = ( new ServerRequest('GET', '/v3/search/keyword', ['Accept' => $accept]) )->withQueryParams($params);
        if ($credential !== null) {
            $request = $request->withAttribute('credential', $credential);
        }
        $response = $this->createHandler()->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        return $body;
    }

    private static function reader(): Credential
    {
        return new Credential(CredentialType::Project, 'k1', 'reader', null, 'a1', null, null, true);
    }

    public function testVisitorGetsThirtyOfACopyrightedEdition(): void
    {
        $body = $this->search(['keyword' => 'test2', 'version' => 'TEST2']);
        self::assertCount(30, $body['results']);
        self::assertSame(['TEST2' => 35], $body['info']['CAPPED']);
    }

    public function testReaderCredentialOnAFullTextEditionGetsEverything(): void
    {
        $pdo = $this->getConnection();
        $pdo->exec("UPDATE versions_available SET reader_full_text = true WHERE sigla = 'TEST2'");
        try {
            $body = $this->search(['keyword' => 'test2', 'version' => 'TEST2'], self::reader());
        } finally {
            $pdo->exec("UPDATE versions_available SET reader_full_text = false WHERE sigla = 'TEST2'");
        }
        self::assertCount(35, $body['results']);
        self::assertArrayNotHasKey('CAPPED', $body['info']);
    }

    public function testReaderCredentialIsCappedWhereFullTextIsOff(): void
    {
        $body = $this->search(['keyword' => 'test2', 'version' => 'TEST2'], self::reader());
        self::assertCount(30, $body['results']);
        self::assertSame(['TEST2' => 35], $body['info']['CAPPED']);
    }

    public function testOnlyTheCopyrightedEditionIsCapped(): void
    {
        $alone = $this->search(['keyword' => 'light', 'version' => 'TEST1']);
        $both  = $this->search(['keyword' => 'light', 'version' => 'TEST1,TEST2']);
        $test1 = array_filter($both['results'], static fn (array $r): bool => $r['version'] === 'TEST1');
        self::assertCount(count($alone['results']), $test1);
        self::assertArrayNotHasKey('CAPPED', $both['info']);
    }

    public function testPublicDomainIsNeverCapped(): void
    {
        $body = $this->search(['keyword' => 'light', 'version' => 'TEST1']);
        self::assertArrayNotHasKey('CAPPED', $body['info']);
    }

    public function testXmlReportsTheCap(): void
    {
        $request  = ( new ServerRequest('GET', '/v3/search/keyword', ['Accept' => 'application/xml']) )
            ->withQueryParams(['keyword' => 'test2', 'version' => 'TEST2', 'return' => 'xml']);
        $response = $this->createHandler()->handle($request);
        $xml      = simplexml_load_string((string) $response->getBody());
        self::assertNotFalse($xml);
        self::assertCount(30, $xml->results->result);
        self::assertSame('TEST2', (string) $xml->info->capped['version']);
        self::assertSame('35', (string) $xml->info->capped['total']);
    }

    // ── Paging: limit and offset ──

    private function refused(array $params): void
    {
        $this->expectException(ValidationException::class);
        $this->createHandler()->handle(( new ServerRequest('GET', '/v3/search/keyword') )->withQueryParams($params));
    }

    public function testLimitAndOffsetReturnACanonicalWindow(): void
    {
        $all  = $this->search(['keyword' => 'light', 'version' => 'TEST1']);
        $page = $this->search(['keyword' => 'light', 'version' => 'TEST1', 'limit' => '1', 'offset' => '1']);
        self::assertGreaterThan(1, count($all['results']));
        self::assertCount(1, $page['results']);
        self::assertSame($all['results'][1]['text'], $page['results'][0]['text']);
        self::assertSame(count($all['results']), $page['info']['TOTAL']);
    }

    public function testCappedEditionWindowStopsAtThirty(): void
    {
        $first = $this->search(['keyword' => 'test2', 'version' => 'TEST2', 'limit' => '50', 'offset' => '0']);
        self::assertCount(30, $first['results']);
        self::assertSame(30, $first['info']['TOTAL']);
        self::assertSame(['TEST2' => 35], $first['info']['CAPPED']);

        $past = $this->search(['keyword' => 'test2', 'version' => 'TEST2', 'limit' => '50', 'offset' => '30']);
        self::assertSame([], $past['results']);
        self::assertSame(30, $past['info']['TOTAL']);
        self::assertSame(['TEST2' => 35], $past['info']['CAPPED']);

        $tail = $this->search(['keyword' => 'test2', 'version' => 'TEST2', 'limit' => '10', 'offset' => '25']);
        self::assertCount(5, $tail['results']);
    }

    public function testReaderOnAFullTextEditionPagesThroughEverything(): void
    {
        $pdo = $this->getConnection();
        $pdo->exec("UPDATE versions_available SET reader_full_text = true WHERE sigla = 'TEST2'");
        try {
            $body = $this->search(['keyword' => 'test2', 'version' => 'TEST2', 'limit' => '10', 'offset' => '30'], self::reader());
        } finally {
            $pdo->exec("UPDATE versions_available SET reader_full_text = false WHERE sigla = 'TEST2'");
        }
        self::assertCount(5, $body['results']);
        self::assertSame(35, $body['info']['TOTAL']);
        self::assertArrayNotHasKey('CAPPED', $body['info']);
    }

    public function testLimitWithSeveralVersionsIsRefused(): void
    {
        $this->refused(['keyword' => 'light', 'version' => 'TEST1,DRB', 'limit' => '10']);
    }

    public function testNegativeOffsetIsRefused(): void
    {
        $this->refused(['keyword' => 'light', 'version' => 'TEST1', 'limit' => '10', 'offset' => '-1']);
    }

    public function testNonNumericOffsetIsRefused(): void
    {
        $this->refused(['keyword' => 'light', 'version' => 'TEST1', 'limit' => '10', 'offset' => 'x']);
    }

    public function testWithoutLimitNothingChanges(): void
    {
        $body = $this->search(['keyword' => 'light', 'version' => 'TEST1']);
        self::assertArrayNotHasKey('TOTAL', $body['info']);
    }

    public function testExactModePagesToo(): void
    {
        $all  = $this->search(['keyword' => 'light', 'version' => 'TEST1', 'match' => 'exact']);
        $page = $this->search(['keyword' => 'light', 'version' => 'TEST1', 'match' => 'exact', 'limit' => '1', 'offset' => '0']);
        self::assertCount(1, $page['results']);
        self::assertSame($all['results'][0]['text'], $page['results'][0]['text']);
        self::assertSame(count($all['results']), $page['info']['TOTAL']);
    }

    public function testCanonicalOrderCountsFromTheStartOfTheMatchesNotThePage(): void
    {
        $all  = $this->search(['keyword' => 'light', 'version' => 'TEST1']);
        $page = $this->search(['keyword' => 'light', 'version' => 'TEST1', 'limit' => '1', 'offset' => '1']);
        self::assertSame($all['results'][1]['canonical_order'], $page['results'][0]['canonical_order']);
        self::assertSame(2, $page['results'][0]['canonical_order']);
    }

    public function testPagedXmlCarriesTheTotal(): void
    {
        foreach ([['TEST2', 'test2', '30'], ['TEST1', 'light', null]] as [$version, $keyword, $capped]) {
            $request = ( new ServerRequest('GET', '/v3/search/keyword', ['Accept' => 'application/xml']) )
                ->withQueryParams(['keyword' => $keyword, 'version' => $version, 'limit' => '10', 'return' => 'xml']);
            $xml     = simplexml_load_string((string) $this->createHandler()->handle($request)->getBody());
            self::assertNotFalse($xml);
            self::assertNotSame('', (string) $xml->info['TOTAL'], $version);
            if ($capped !== null) {
                self::assertSame($capped, (string) $xml->info['TOTAL']);
            }
        }
        $unpaged = simplexml_load_string((string) $this->createHandler()->handle(
            ( new ServerRequest('GET', '/v3/search/keyword', ['Accept' => 'application/xml']) )
                ->withQueryParams(['keyword' => 'light', 'version' => 'TEST1', 'return' => 'xml'])
        )->getBody());
        self::assertNotFalse($unpaged);
        self::assertSame('', (string) $unpaged->info['TOTAL']);
    }
}
