<?php

declare(strict_types=1);

namespace BibleGet\Tests\Unit\Services;

use BibleGet\Api\Services\RequestStats\SqlQueryParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlQueryParserTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: ?array{0: string, 1: int, 2: list<array{0: int, 1: ?int, 2: ?int}>, 3: bool}}>
     */
    public static function queryProvider(): array
    {
        return [
            'v3 one verse'                       => ['SELECT * FROM NABRE WHERE book = 47 AND chapter = 17 AND verse = 1 ORDER BY verseID LIMIT 30', ['NABRE', 47, [[17, 1, 1]], true]],
            'v3 range in a chapter'              => ['SELECT * FROM NABRE WHERE book = 47 AND chapter >= 17 AND verse >= 1 AND chapter <= 17 AND verse <= 9 ORDER BY verseID', ['NABRE', 47, [[17, 1, 9]], true]],
            'v3 whole chapter'                   => ['SELECT * FROM BLPD WHERE book = 5 AND chapter = 3 ORDER BY verseID', ['BLPD', 5, [[3, null, null]], false]],
            'v3 chapters'                        => ['SELECT * FROM DRB WHERE book = 5 AND chapter >= 3 AND chapter <= 5 ORDER BY verseID', ['DRB', 5, [[3, null, null], [4, null, null], [5, null, null]], false]],
            'v3 range written 7-9'               => ['SELECT * FROM DRB WHERE book = 5 AND chapter = 3 AND verse = 7-9 ORDER BY verseID', ['DRB', 5, [[3, 7, 9]], true]],
            'v3 span across chapters'            => ['SELECT * FROM DRB WHERE book = 5 AND chapter >= 3 AND verse >= 4 AND chapter <= 5 AND verse <= 2 ORDER BY verseID LIMIT 100', ['DRB', 5, [[3, 4, null], [4, null, null], [5, null, 2]], true]],
            'v3 greek filter'                    => ["SELECT * FROM CEI2008 WHERE book = 5 AND chapter = 3 AND verse = 4 AND verseorigin = 'GREEK' ORDER BY book,chapter,verse,versedescr LIMIT 5", ['CEI2008', 5, [[3, 4, 4]], true]],
            'v4 one verse'                       => ['SELECT * FROM "NVBSE" WHERE book = 33 AND ( chapter = 40 AND verse = 1 ) ORDER BY sort_order LIMIT 31', ['NVBSE', 33, [[40, 1, 1]], true]],
            'v4 whole chapter'                   => ['SELECT * FROM "NVBSE" WHERE book = 33 AND ( chapter = 40 ) ORDER BY sort_order', ['NVBSE', 33, [[40, null, null]], false]],
            'v4 verse range'                     => ['SELECT * FROM "NABRE" WHERE book = 5 AND ( chapter = 3 AND verse >= 4 AND verse <= 6 ) ORDER BY sort_order LIMIT 31', ['NABRE', 5, [[3, 4, 6]], true]],
            'v4 span'                            => ['SELECT * FROM "NABRE" WHERE book = 5 AND ( chapter >= 3 AND verse >= 4 ) AND ( chapter <= 3 AND verse <= 6 ) ORDER BY sort_order', ['NABRE', 5, [[3, 4, 6]], true]],
            'v4 three chapters with OR'          => ['SELECT * FROM "DRB" WHERE book = 5 AND ( ( chapter = 3 AND verse >= 4 ) OR ( chapter = 4 ) OR ( chapter = 5 AND verse <= 2 ) ) ORDER BY sort_order', ['DRB', 5, [[3, 4, null], [4, null, null], [5, null, 2]], true]],
            'v4 text tradition'                  => ["SELECT * FROM \"CEI2008\" WHERE book = 19 AND ( chapter = 3 AND verse = 4 ) AND text_tradition = 'GREEK' AND verse_segment IS NULL ORDER BY chapter, verse, sort_order", ['CEI2008', 19, [[3, 4, 4]], true]],
            'injection is not a quote'           => ["SELECT * FROM CEIN WHERE book = 1 AND chapter >= 1 AND verse >= 1 AND chapter <= 1 AND verse <= 1%'AndN=Nand'%'=' ORDER BY verseID", null],
            'verse = 4+5 is not a verse'         => ['SELECT * FROM NVBSE WHERE book = 1 AND ( chapter = 3 AND verse = 4+5 ) ORDER BY verseID', null],
            'negative chapter'                   => ['SELECT * FROM CEIN WHERE book = 1 AND chapter = -3 ORDER BY verseID LIMIT 1', null],
            'a range of chapters read backwards' => ['SELECT * FROM DRB WHERE book = 1 AND chapter >= 9 AND chapter <= 3', null],
            'garbage'                            => ['garbage', null],
            'empty'                              => ['', null],
            'no body'                            => ['SELECT * FROM DRB WHERE book = 1', null],
        ];
    }

    /**
     * @param ?array{0: string, 1: int, 2: list<array{0: int, 1: ?int, 2: ?int}>, 3: bool} $expected
     */
    #[DataProvider('queryProvider')]
    public function testParse(string $sql, ?array $expected): void
    {
        $parsed = SqlQueryParser::parse($sql);
        if ($expected === null) {
            self::assertNull($parsed);
            return;
        }
        self::assertNotNull($parsed);
        self::assertSame($expected[0], $parsed->version);
        self::assertSame($expected[1], $parsed->book);
        self::assertSame($expected[2], $parsed->segments);
        self::assertSame($expected[3], $parsed->hasVerse);
    }
}
