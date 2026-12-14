<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Pipeline;

use BibleGet\Api\Pipeline\Parser\ReferenceParser;
use BibleGet\Api\Pipeline\QuoteContext;
use BibleGet\Api\Pipeline\Tokenizer\ReferenceTokenizer;
use BibleGet\Api\Pipeline\Validator\AstValidator;
use BibleGet\Api\Util\StringUtils;
use BibleGet\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Migration 077: the Douay-Rheims and the Clementine Vulgate name their books as they are printed, whose numbers are
 * shifted (their 1-2 Kings are 1-2 Samuel, their 3-4 Kings 1-2 Kings). With book_names=edition a name is read as the
 * edition names its books; without it, by the shared names, where "1 Kings" and "I Regum" are always book 11.
 */
final class PrintedBookNamesTest extends DatabaseTestCase
{
    public function testTheIndexesHoldThePrintedNames(): void
    {
        $pdo  = $this->getConnection();
        $rows = [];
        foreach (['DRB', 'VGCL'] as $sigla) {
            $stmt = $pdo->query('SELECT book, fullname, abbrev FROM "' . $sigla . '_idx" WHERE book IN (9, 11) ORDER BY book');
            self::assertNotFalse($stmt);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $rows[$sigla][(int) $row['book']] = [$row['fullname'], $row['abbrev']];
            }
        }
        self::assertSame([9 => ['1 Kings', '1Kgs'], 11 => ['3 Kings', '3Kgs']], $rows['DRB']);
        self::assertSame([9 => ['I Regum', '1Rg'], 11 => ['III Regum', '3Rg']], $rows['VGCL']);
    }

    /**
     * @return array<string, array{string, string, bool, int}> edition, citation, book_names=edition, book number
     */
    public static function citations(): array
    {
        return [
            'DRB 1 Kings is 1 Samuel'               => ['DRB', '1 Kings 1,1', true, 9],
            'DRB 1Kgs is 1 Samuel'                  => ['DRB', '1Kgs 1,1', true, 9],
            'DRB 3 Kings is 1 Kings'                => ['DRB', '3 Kings 2,1', true, 11],
            'DRB 3Kgs is 1 Kings'                   => ['DRB', '3Kgs 2,1', true, 11],
            'DRB 1 Samuel falls back to the shared' => ['DRB', '1 Samuel 1,1', true, 9],
            'VGCL I Regum is 1 Samuel'              => ['VGCL', 'I Regum 1,1', true, 9],
            'VGCL 1Rg is 1 Samuel'                  => ['VGCL', '1Rg 1,1', true, 9],
            'VGCL III Regum is 1 Kings'             => ['VGCL', 'III Regum 2,1', true, 11],
            'VGCL 3Rg is 1 Kings'                   => ['VGCL', '3Rg 2,1', true, 11],
            'shared names: DRB 1 Kings is 1 Kings'  => ['DRB', '1 Kings 2,1', false, 11],
            'shared names: VGCL I Regum is 1 Kings' => ['VGCL', 'I Regum 2,1', false, 11],
        ];
    }

    #[DataProvider('citations')]
    public function testTheCitationResolvesToItsBook(string $sigla, string $citation, bool $editionBookNames, int $book): void
    {
        $ctx = new QuoteContext(['query' => 'Genesis1,1', 'version' => $sigla]);
        $ctx->initialize();
        self::assertArrayHasKey($sigla, $ctx->INDEXES);

        $validator = new AstValidator($ctx->BIBLEBOOKS, $ctx->INDEXES, [$sigla], false, $editionBookNames);

        // What queryStrClean() hands the tokenizer: whitespace removed, proper-cased.
        $query  = StringUtils::toProperCase((string) preg_replace('/\s+/u', '', $citation));
        $tokens = ( new ReferenceTokenizer() )->tokenize($query);
        $result = $validator->validate(( new ReferenceParser() )->parse($tokens), $tokens);

        self::assertNotNull($result, $citation . ': ' . implode('; ', array_map(static fn($e) => $e->message, $validator->getErrors())));
        self::assertSame($book, $result->book, $citation);
    }
}
