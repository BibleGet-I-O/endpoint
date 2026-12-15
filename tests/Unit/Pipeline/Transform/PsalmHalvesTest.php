<?php

declare(strict_types=1);

namespace BibleGet\Tests\Unit\Pipeline\Transform;

use BibleGet\Api\Pipeline\Ast\BibleQuery;
use BibleGet\Api\Pipeline\Ast\VerseRange;
use BibleGet\Api\Pipeline\Ast\VerseRef;
use BibleGet\Api\Pipeline\Transform\PsalmNumbering;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #303: lettered psalm numbers, as liturgical books print them (113A, 113B, 147B, 9A, 9B),
 * are read as the Hebrew psalm (and for 147 the Hebrew verses) that each names.
 */
final class PsalmHalvesTest extends TestCase
{
    private PsalmNumbering $numbering;

    protected function setUp(): void
    {
        $this->numbering = new PsalmNumbering();
    }

    private static function lettered(int $chapter, string $half, ?int $gloss = null, ?int $verse = null, int $book = 23): BibleQuery
    {
        return new BibleQuery($book, [new VerseRef($book, $chapter, $gloss, $verse, null, 7, $half)]);
    }

    /**
     * @return array<string, array{int, string, ?int, int}>
     */
    public static function versesOfAHalf(): array
    {
        return [
            '113A, 1 is Hebrew 114:1'   => [113, 'A', 1, 114],
            '113B, 3 is Hebrew 115:3'   => [113, 'B', 3, 115],
            '147A, 5 is Hebrew 147:5'   => [147, 'A', 5, 147],
            '147B, 12 is Hebrew 147:12' => [147, 'B', 12, 147],
            '9A, 3 is Hebrew 9:3'       => [9, 'A', 3, 9],
            '9B, 3 is Hebrew 10:3'      => [9, 'B', 3, 10],
        ];
    }

    #[DataProvider('versesOfAHalf')]
    public function testAVerseOfAHalfIsTheSameVerseOfTheHebrewPsalm(int $chapter, string $half, int $verse, int $hebrew): void
    {
        $read = $this->numbering->readHalves(self::lettered($chapter, $half, null, $verse));
        $ref  = $read->segments[0];

        $this->assertInstanceOf(VerseRef::class, $ref);
        $this->assertSame($hebrew, $ref->chapter);
        $this->assertNull($ref->alternateChapter);
        $this->assertSame($verse, $ref->verse);
        $this->assertSame(7, $ref->position);
    }

    public function testTheGlossIsDropped(): void
    {
        $ref = $this->numbering->readHalves(self::lettered(113, 'B', 115, 3))->segments[0];

        $this->assertInstanceOf(VerseRef::class, $ref);
        $this->assertSame(115, $ref->chapter);
        $this->assertNull($ref->alternateChapter);
    }

    /**
     * @return array<string, array{int, string, int}>
     */
    public static function wholeHalvesOfASplitPsalm(): array
    {
        return [
            '113A is Hebrew 114' => [113, 'A', 114],
            '113B is Hebrew 115' => [113, 'B', 115],
            '9A is Hebrew 9'     => [9, 'A', 9],
            '9B is Hebrew 10'    => [9, 'B', 10],
        ];
    }

    #[DataProvider('wholeHalvesOfASplitPsalm')]
    public function testAWholeHalfOf9Or113IsAWholeHebrewPsalm(int $chapter, string $half, int $hebrew): void
    {
        $ref = $this->numbering->readHalves(self::lettered($chapter, $half))->segments[0];

        $this->assertInstanceOf(VerseRef::class, $ref);
        $this->assertSame($hebrew, $ref->chapter);
        $this->assertNull($ref->verse);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function wholeHalvesOf147(): array
    {
        return [
            '147A is Hebrew 147:1-11'  => ['A', 1, 11],
            '147B is Hebrew 147:12-20' => ['B', 12, 20],
        ];
    }

    #[DataProvider('wholeHalvesOf147')]
    public function testAWholeHalfOf147IsItsHebrewVerses(string $half, int $first, int $last): void
    {
        $seg = $this->numbering->readHalves(self::lettered(147, $half))->segments[0];

        $this->assertInstanceOf(VerseRange::class, $seg);
        $this->assertSame([147, $first], [$seg->from->chapter, $seg->from->verse]);
        $this->assertSame([147, $last], [$seg->to->chapter, $seg->to->verse]);
    }

    public function testAWholeHalfOf147ResolvesToItsVulgatePsalm(): void
    {
        // 147B is VGCL 147:1-9; 147A is VGCL 146:1-11.
        $b = $this->numbering->resolve($this->numbering->readHalves(self::lettered(147, 'B')), 'VGCL')->segments[0];
        $a = $this->numbering->resolve($this->numbering->readHalves(self::lettered(147, 'A')), 'VGCL')->segments[0];

        $this->assertInstanceOf(VerseRange::class, $b);
        $this->assertSame([147, 1, 147, 9], [$b->from->chapter, $b->from->verse, $b->to->chapter, $b->to->verse]);
        $this->assertInstanceOf(VerseRange::class, $a);
        $this->assertSame([146, 1, 146, 11], [$a->from->chapter, $a->from->verse, $a->to->chapter, $a->to->verse]);
    }

    public function testAVerseOf113BResolvesToItsVulgateVerse(): void
    {
        // The Ordo's "Ps 113 B, 3" is Hebrew 115:3, which the Clementine numbers 113:11.
        $ref = $this->numbering->resolve($this->numbering->readHalves(self::lettered(113, 'B', null, 3)), 'VGCL')->segments[0];

        $this->assertInstanceOf(VerseRef::class, $ref);
        $this->assertSame([113, 11], [$ref->chapter, $ref->verse]);
    }

    public function testAQueryWithoutLettersIsUnchanged(): void
    {
        $query = new BibleQuery(23, [new VerseRef(23, 51, 50, 3)]);

        $this->assertSame($query, $this->numbering->readHalves($query));
        $this->assertFalse(PsalmNumbering::hasHalves($query));
    }

    public function testALetteredQueryHasHalvesBeforeAndAfterReading(): void
    {
        $query = self::lettered(113, 'B', null, 3);

        $this->assertTrue(PsalmNumbering::hasHalves($query));
        $this->assertTrue(PsalmNumbering::hasHalves($this->numbering->readHalves($query)));
    }

    /**
     * @return array<string, array{BibleQuery}>
     */
    public static function wellFormedHalves(): array
    {
        return [
            '113A'           => [self::lettered(113, 'A')],
            '113B (115)'     => [self::lettered(113, 'B', 115)],
            '113B (113)'     => [self::lettered(113, 'B', 113)],
            '147 (147B), 12' => [self::lettered(147, 'B', 147, 12)],
            '147A (146), 11' => [self::lettered(147, 'A', 146, 11)],
            '9B (10), 3'     => [self::lettered(9, 'B', 10, 3)],
        ];
    }

    #[DataProvider('wellFormedHalves')]
    public function testAWellFormedHalfHasNoError(BibleQuery $query): void
    {
        $this->assertSame([], PsalmNumbering::halfErrors($query));
    }

    /**
     * @return array<string, array{BibleQuery, string}>
     */
    public static function malformedHalves(): array
    {
        return [
            'a psalm that is not split'    => [self::lettered(23, 'B'), 'Psalm 23B'],
            'another book'                 => [self::lettered(1, 'A', null, null, 1), '1A'],
            'a gloss of another psalm'     => [self::lettered(113, 'B', 114), '113B'],
            'a verse of the other half'    => [self::lettered(147, 'A', null, 15), '147A'],
            'a verse of the other half, B' => [self::lettered(147, 'B', null, 3), '147B'],
            'a letter that names no half'  => [self::lettered(9, 'C', null, 1), 'Psalm 9C'],
            'a verse past the half'        => [self::lettered(9, 'A', null, 25), '9A'],
            'a verse past 113A'            => [self::lettered(113, 'A', null, 9), '113A'],
            'two lettered numbers'         => [self::lettered(9, 'AC', 9, 1), '9A (9C)'],
        ];
    }

    #[DataProvider('malformedHalves')]
    public function testAMalformedHalfIsAnErrorNamingTheReference(BibleQuery $query, string $named): void
    {
        $errors = PsalmNumbering::halfErrors($query);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString($named, $errors[0][0]);
        $this->assertSame(7, $errors[0][1]);
    }

    /**
     * Two lettered numbers on another book are a half cited outside the Psalms, not a psalm: Genesis 1A (1B), 1.
     */
    public function testTwoLetteredNumbersOnAnotherBookAreNotCalledAPsalm(): void
    {
        $errors = PsalmNumbering::halfErrors(self::lettered(1, 'AB', 1, 1, 1));

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Chapter 1A (1B) is cited by a half', $errors[0][0]);
        $this->assertStringNotContainsString('Psalm 1', $errors[0][0]);
    }

    /**
     * With numbering=edition a lettered end is read as the half names it, an unlettered one as the edition's own
     * number: "Ps 9B, 3 - 22, 1" in VGCL runs from VGCL 9:24 (Hebrew 10:3) to VGCL 22:1.
     */
    public function testEditionChaptersReadOnlyTheLetteredEndAsHebrew(): void
    {
        $range = new VerseRange(new VerseRef(23, 9, null, 3, null, -1, 'B'), new VerseRef(23, 22, null, 1));
        $query = new BibleQuery(23, [$range]);
        $range = $this->numbering->editionChapters($this->numbering->readHalves($query), 'VGCL')->segments[0];

        $this->assertInstanceOf(VerseRange::class, $range);
        $this->assertSame([9, 24], [$range->from->chapter, $range->from->verse]);
        $this->assertSame([22, 1], [$range->to->chapter, $range->to->verse]);
    }

    public function testEditionChaptersReadAWholeHalfAsItsVulgateSpan(): void
    {
        $seg = $this->numbering->editionChapters($this->numbering->readHalves(self::lettered(9, 'B')), 'VGCL')->segments[0];

        $this->assertInstanceOf(VerseRange::class, $seg);
        $this->assertSame([9, 22, 9, 39], [$seg->from->chapter, $seg->from->verse, $seg->to->chapter, $seg->to->verse]);
    }
}
