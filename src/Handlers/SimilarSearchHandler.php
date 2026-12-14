<?php

declare(strict_types=1);

namespace BibleGet\Api\Handlers;

use BibleGet\Api\Util\AppVersion;
use BibleGet\Api\Services\CopyrightPolicy;
use BibleGet\Api\Auth\Credential;
use BibleGet\Api\Database\Connection;
use BibleGet\Api\Http\Exception\InternalServerErrorException;
use BibleGet\Api\Http\Exception\NotFoundException;
use BibleGet\Api\Http\Exception\ValidationException;
use BibleGet\Api\Http\Logs\LoggerFactory;
use BibleGet\Api\Util\SearchUtils;
use BibleGet\Api\Pipeline\Transform\PsalmNumbering;
use BibleGet\Api\Util\Placement;
use BibleGet\Api\Util\StringUtils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class SimilarSearchHandler extends AbstractHandler
{
    protected bool $carriesServiceNotices = true;

    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT     = 100;

    /** @var list<string>|null */
    private static ?array $cachedValidVersions = null;

    private LoggerInterface $logger;

    /**
     * Reset cached data (for testing only).
     */
    public static function resetCache(): void
    {
        self::$cachedValidVersions = null;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === 'OPTIONS') {
            $response = new \Nyholm\Psr7\Response(200, [], null, $request->getProtocolVersion(), 'OK');
            return $this->handlePreflightRequest($request, $response);
        }

        $this->validateRequestMethod($request);
        $this->validateRequestContentType($request);
        $this->logger = LoggerFactory::create('api');

        $params      = $this->getRequestParams($request);
        $contentType = $this->resolveResponseContentType($request, $params);
        $response    = $this->initResponse($request, $contentType);

        [$reference, $versions, $limit, $model] = $this->extractParams($params);
        $column                                 = SearchUtils::modelColumn($model);

        $pdo = Connection::getConnection();

        $validatedVersions = [];
        foreach ($versions as $v) {
            $validated = $this->validateVersion($pdo, $v);
            $this->assertValidVersionFormat($validated);
            $validatedVersions[] = $validated;
        }

        // The first version supplies the source verse's embedding; all listed
        // versions are then searched. The source verse is excluded from results
        // across every target version (verses share book/chapter/verse across
        // the canonical books).
        $sourceVersion = $validatedVersions[0];

        // Parse the reference into book abbreviation, chapter, and verse
        [$bookAbbrev, $chapter, $verse] = $this->parseReference($reference);

        // Resolve book number from the source version's index
        $sourceVersionIndex = $this->loadVersionIndex($pdo, $sourceVersion);
        $bookNum            = $this->resolveBookNumber($bookAbbrev, $sourceVersionIndex);

        // Look up the source verse's embedding (from the source version's
        // model-specific column).
        $sourceEmbedding = $this->getVerseEmbedding($pdo, $sourceVersion, $bookNum, $chapter, $verse, $column);

        // Reject mixed-model embeddings: skip target versions whose embeddings
        // were computed with a different model than the source's.
        $sourceModel = $this->getEmbeddingModel($pdo, $sourceVersion, $column);

        $allResults = [];
        foreach ($validatedVersions as $v) {
            if ($v !== $sourceVersion && $sourceModel !== '') {
                $vModel = $this->getEmbeddingModel($pdo, $v, $column);
                if ($vModel !== '' && $vModel !== $sourceModel) {
                    $this->logger->info(
                        'Skipping version ' . $v . ' in similar search: embedding model mismatch ('
                        . $vModel . ' vs ' . $sourceModel . ', column=' . $column . ')'
                    );
                    continue;
                }
            }

            $versionIndex = ( $v === $sourceVersion )
                ? $sourceVersionIndex
                : $this->loadVersionIndex($pdo, $v);

            array_push($allResults, ...$this->searchSimilar(
                $pdo,
                $v,
                $versionIndex,
                $sourceEmbedding,
                $limit,
                $bookNum,
                $chapter,
                $verse,
                $column
            ));
        }

        // Multi-version: sort globally by score DESC. Null scores (computation
        // failures) sort to the bottom so a genuine 0.0 still outranks them.
        if (count($validatedVersions) > 1) {
            SearchUtils::sortByScoreDesc($allResults);
        }

        $credential = $request->getAttribute('credential');
        $capped     = SearchUtils::applyCopyrightCapThenLimit(
            $allResults,
            CopyrightPolicy::fromDatabase($pdo),
            $credential instanceof Credential ? $credential : null,
            $limit
        );
        // The cap first, then the user's limit: a capped edition's extra rows leave room for the other editions'.
        $allResults = $capped['rows'];

        // Per-version 1-based canonical_order (subverse-aware), sort_order stripped.
        SearchUtils::assignCanonicalOrder($allResults);

        $body          = new \stdClass();
        $body->results = $allResults;
        $body->errors  = [];
        $body->info    = SearchUtils::withCapped(['ENDPOINT_VERSION' => AppVersion::current(), 'model' => $model], $capped['capped']);

        $response = $this->buildResponse($response, $contentType, $body, $allResults);
        return $this->withCacheHeaders($request, $response);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{string, list<string>, int, string}
     */
    private function extractParams(array $params): array
    {
        $referenceRaw = $params['reference'] ?? '';
        $reference    = is_string($referenceRaw) ? trim($referenceRaw) : '';

        $limitRaw = $params['limit'] ?? self::DEFAULT_LIMIT;
        $limit    = is_numeric($limitRaw) ? (int) $limitRaw : self::DEFAULT_LIMIT;
        $limit    = max(1, min($limit, self::MAX_LIMIT));

        if ($reference === '') {
            throw new ValidationException('The reference parameter is required.');
        }

        // Comma-separated `version=A,B,C` (single value still accepted). The
        // first version supplies the source verse's embedding; all listed
        // versions are then searched. Replaces the earlier `crossversion=true`
        // boolean (issue #110).
        $versions = SearchUtils::parseVersionsParam($params['version'] ?? '');

        // `model=labse|minilm` — default labse. The selected column must be
        // populated for the source verse, otherwise getVerseEmbedding throws
        // NotFound.
        $model = SearchUtils::parseModelParam($params['model'] ?? null);

        return [$reference, $versions, $limit, $model];
    }

    /**
     * Parse a simple Bible reference like "Gen1:1" or "Ps51:3" into components.
     *
     * @return array{string, int, int} [bookAbbrev, chapter, verse]
     */
    private function parseReference(string $reference): array
    {
        // Match patterns like "Gen1:1", "1Sam3:4", "2Kgs5:10", "Ps51:3", "Song of Songs 1:1", and book names in any
        // script with their accents: an edition's own names ("Esdræ", "Giosuè", "I ad Corinthios"; migration 077)
        if (!preg_match('/^(\d?\s*(?:\p{L}\p{M}*)+(?:\s+(?:\p{L}\p{M}*)+)*)\s*(\d+)\s*[:,.]\s*(\d+)$/u', $reference, $matches)) {
            throw new ValidationException(
                'Invalid reference format: ' . $reference . '. Expected format: Book Chapter:Verse (e.g., Gen1:1, Ps51:3)'
            );
        }

        $bookAbbrev = trim($matches[1]);
        $chapter    = (int) $matches[2];
        $verse      = (int) $matches[3];

        if ($chapter < 1 || $verse < 1) {
            throw new ValidationException('Chapter and verse must be positive integers.');
        }

        return [$bookAbbrev, $chapter, $verse];
    }

    /**
     * Resolve a book abbreviation to its book number using the version index.
     *
     * @param array{abbreviations: list<string>, books: list<string>, book_num: list<string>} $versionIndex
     */
    private function resolveBookNumber(string $bookAbbrev, array $versionIndex): int
    {
        $normalizedAbbrev = mb_strtolower($bookAbbrev);

        foreach ($versionIndex['abbreviations'] as $idx => $abbrev) {
            if (mb_strtolower($abbrev) === $normalizedAbbrev) {
                return (int) $versionIndex['book_num'][$idx];
            }
        }

        // Also try matching against full book names
        foreach ($versionIndex['books'] as $idx => $fullname) {
            if (mb_strtolower($fullname) === $normalizedAbbrev) {
                return (int) $versionIndex['book_num'][$idx];
            }
        }

        throw new ValidationException('Unknown book abbreviation: ' . $bookAbbrev);
    }

    /**
     * Get the embedding vector for a specific verse from a specific column.
     *
     * @param string $column pgvector column to read (one of SearchUtils::EMBEDDING_MODELS).
     * @return string The embedding as a pgvector string
     */
    private function getVerseEmbedding(\PDO $pdo, string $version, int $bookNum, int $chapter, int $verse, string $column): string
    {
        $this->assertValidColumn($column);

        // By number (rows are stored at their identity). A verse split across rows (NABRE
        // Job 10:1, printed partly after 9:35) starts from the average of
        // its parts' embeddings. Rows of different texts sharing the number
        // (Esther's Hebrew and Greek) are not blended: only one origin is
        // averaged, GREEK first as in quotes, then the first in reading order.
        // text_tradition is NULL outside Esther (production schema): compare with
        // IS NOT DISTINCT FROM, or a verse with no origin matches nothing.
        $this->assertNotOmitted($pdo, $version, $bookNum, $chapter, $verse);
        $match = 'book = ? AND chapter = ? AND verse = ? AND NOT omitted AND ' . $column . ' IS NOT NULL';
        $stmt  = $pdo->prepare(
            'SELECT avg(' . $column . ')::text AS embedding FROM "' . $version . '" '
            . 'WHERE ' . $match . ' AND text_tradition IS NOT DISTINCT FROM ('
            . 'SELECT text_tradition FROM "' . $version . '" WHERE ' . $match
            . ' ORDER BY (text_tradition = \'GREEK\') IS TRUE DESC, sort_order LIMIT 1)'
        );
        $stmt->execute([$bookNum, $chapter, $verse, $bookNum, $chapter, $verse]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row) || !isset($row['embedding'])) {
            throw new NotFoundException(
                'Verse not found or has no embedding (' . $column . '): '
                . $version . ' book=' . $bookNum
                . ' chapter=' . $chapter . ' verse=' . $verse
            );
        }

        return StringUtils::asString($row['embedding']);
    }

    /**
     * A verse the edition prints as a number without text (omitted, #180) has no
     * text to start from: 404, rather than "not found or has no embedding".
     *
     * @throws NotFoundException
     */
    private function assertNotOmitted(\PDO $pdo, string $version, int $bookNum, int $chapter, int $verse): void
    {
        $stmt = $pdo->prepare(
            'SELECT bool_and(omitted) FROM "' . $version . '" WHERE book = ? AND chapter = ? AND verse = ?'
        );
        $stmt->execute([$bookNum, $chapter, $verse]);
        if ($stmt->fetchColumn() === true) {
            throw new NotFoundException(
                'Verse omitted in this edition (printed as a number without text): '
                . $version . ' book=' . $bookNum . ' chapter=' . $chapter . ' verse=' . $verse
            );
        }
    }

    /**
     * @param array{abbreviations: list<string>, books: list<string>, book_num: list<string>} $versionIndex
     * @param string $column pgvector column to query (one of SearchUtils::EMBEDDING_MODELS).
     * @return array<int, array<string, mixed>>
     */
    private function searchSimilar(
        \PDO $pdo,
        string $version,
        array $versionIndex,
        string $sourceEmbedding,
        int $limit,
        int $excludeBook,
        int $excludeChapter,
        int $excludeVerse,
        string $column
    ): array {
        $this->assertValidColumn($column);

        $sql = 'SELECT *, 1 - (' . $column . ' <=> ?::vector) AS score '
             . 'FROM "' . $version . '" '
             . 'WHERE ' . $column . ' IS NOT NULL AND NOT omitted '
             . 'AND NOT (book = ? AND chapter = ? AND verse = ?) '
             . 'ORDER BY ' . $column . ' <=> ?::vector '
             . 'LIMIT ?';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sourceEmbedding, $excludeBook, $excludeChapter, $excludeVerse, $sourceEmbedding, $limit]);

        return $this->mapResults($stmt, $version, $versionIndex);
    }

    /**
     * @param array{abbreviations: list<string>, books: list<string>, book_num: list<string>} $versionIndex
     * @return array<int, array<string, mixed>>
     */
    private function mapResults(\PDOStatement $stmt, string $version, array $versionIndex): array
    {
        $results = [];
        while (is_array($row = $stmt->fetch(\PDO::FETCH_ASSOC))) {
            $bookidx = array_search($row['book'], $versionIndex['book_num']);

            // null (rather than 0.0) when the score can't be computed, so a
            // genuine score of 0.0 — orthogonal verses — is distinguishable
            // from "no score". Comparators that order results must treat
            // null as worse than any numeric score.
            // Unrounded score, carried as `score_exact` so cross-version sorts
            // (SearchUtils::sortByScoreDesc) do not tie on the rounded value.
            $exact     = isset($row['score']) && is_numeric($row['score']) && is_finite((float) $row['score'])
                ? (float) $row['score']
                : null;
            $entry     = [
                'version'     => $version,
                'testament'   => is_numeric($row['testament']) ? (int) $row['testament'] : 0,
                'text'        => StringUtils::asString($row['text'] ?? ''),
                'text_plain'  => StringUtils::asString($row['text_plain'] ?? ''),
                'bookabbrev'  => $bookidx !== false ? ( $versionIndex['abbreviations'][$bookidx] ?? '' ) : '',
                'booknum'     => $bookidx !== false ? (int) $bookidx : 0,
                'univbooknum' => $row['book'],
                'book'        => $bookidx !== false ? ( $versionIndex['books'][$bookidx] ?? '' ) : '',
                'section'     => is_numeric($row['section']) ? (int) $row['section'] : 0,
                // Verse identity and how the edition prints it (Placement).
                ...Placement::verseFields($row),
                // A psalm row's Hebrew chapter:verse, to align editions numbered differently.
                ...PsalmNumbering::hebrewField($row['book'] ?? null, $row['chapter'] ?? null, $row['verse'] ?? null, $version),
                'score'       => $exact === null ? null : round($exact, 4),
                'score_exact' => $exact,
                // Carried forward solely so SearchUtils::assignCanonicalOrder
                // can rank rows; unset before the row leaves the handler.
                'sort_order'  => is_numeric($row['sort_order'] ?? null) ? (int) $row['sort_order'] : 0,
            ];
            $results[] = $entry;
        }

        return $results;
    }

    private function validateVersion(\PDO $pdo, string $version): string
    {
        if (self::$cachedValidVersions === null) {
            self::$cachedValidVersions = [];
            $result                    = $pdo->query('SELECT sigla FROM versions_available');
            if ($result === false) {
                $this->logger->error('Failed to query versions_available');
                throw new InternalServerErrorException('An internal database error occurred.');
            }
            while (is_array($row = $result->fetch(\PDO::FETCH_ASSOC))) {
                self::$cachedValidVersions[] = StringUtils::asString($row['sigla']);
            }
        }
        $version = strtoupper($version);
        if (!in_array($version, self::$cachedValidVersions)) {
            throw new ValidationException('Not a valid version: ' . $version);
        }
        return $version;
    }

    private function assertValidVersionFormat(string $version): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $version)) {
            throw new ValidationException('Invalid version identifier format: ' . $version);
        }
    }

    /**
     * Defence-in-depth: the column name comes from a closed allowlist
     * (SearchUtils::EMBEDDING_MODELS) but we still verify the identifier
     * shape before concatenating it into raw SQL.
     */
    private function assertValidColumn(string $column): void
    {
        if (!preg_match('/^[a-z_]+$/', $column)) {
            throw new InternalServerErrorException('Invalid embedding column identifier.');
        }
    }

    /**
     * Get the embedding model name for a (version, column) pair from
     * embedding_metadata. Returns empty string if no metadata exists or the
     * table doesn't exist yet (e.g. migration 004 not applied).
     */
    private function getEmbeddingModel(\PDO $pdo, string $version, string $columnName): string
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT model_name FROM embedding_metadata '
                . 'WHERE version_sigla = ? AND column_name = ?'
            );
            $stmt->execute([$version, $columnName]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return is_array($row) ? StringUtils::asString($row['model_name'] ?? '') : '';
        } catch (\PDOException) {
            // embedding_metadata table may not exist yet
            return '';
        }
    }

    /**
     * @return array{abbreviations: list<string>, books: list<string>, book_num: list<string>}
     */
    private function loadVersionIndex(\PDO $pdo, string $version): array
    {
        $abbreviations = $books = $book_num = [];
        try {
            $idxResult = $pdo->query('SELECT * FROM "' . $version . '_idx"');
        } catch (\PDOException $e) {
            $this->logger->error('Failed to load index for version ' . $version . ': ' . $e->getMessage());
            throw new InternalServerErrorException('An internal database error occurred.');
        }
        if ($idxResult === false) {
            throw new InternalServerErrorException('An internal database error occurred.');
        }
        while (is_array($row = $idxResult->fetch(\PDO::FETCH_ASSOC))) {
            $abbreviations[] = StringUtils::asString($row['abbrev'] ?? '');
            $books[]         = StringUtils::asString($row['fullname'] ?? '');
            $book_num[]      = StringUtils::asString($row['book'] ?? '');
        }
        if (empty($abbreviations)) {
            throw new InternalServerErrorException('No index data found for version: ' . $version);
        }
        return ['abbreviations' => $abbreviations, 'books' => $books, 'book_num' => $book_num];
    }

    /**
     * @param array<int, array<string, mixed>> $results
     */
    private function buildResponse(ResponseInterface $response, string $contentType, \stdClass $body, array $results): ResponseInterface
    {
        if ($contentType === 'application/json') {
            return $this->jsonResponse($response, $body);
        }

        if ($contentType === 'application/xml') {
            $root = '<?xml version="1.0" encoding="UTF-8"?><BibleGetSimilarSearch/>';
            $xml  = new \SimpleXMLElement($root);
            $xml->addChild('errors');
            $xmlInfo    = $xml->addChild('info');
            $xmlResults = $xml->addChild('results');
            $xmlInfo->addAttribute('ENDPOINT_VERSION', AppVersion::current());
            SearchUtils::addCappedXml($xmlInfo, $body->info);

            foreach ($results as $row) {
                $resultNode = $xmlResults->addChild('result');
                foreach ($row as $key => $value) {
                    $resultNode[$key] = is_scalar($value) ? (string) $value : '';
                }
            }

            $xmlString = $xml->asXML();
            return $this->xmlResponse($response, $xmlString !== false ? $xmlString : '');
        }

        // HTML
        $json = json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        return $this->htmlResponse($response, '<pre>' . htmlspecialchars($json !== false ? $json : '{}') . '</pre>');
    }
}
