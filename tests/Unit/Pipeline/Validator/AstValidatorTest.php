<?php

declare(strict_types=1);

namespace BibleGet\Tests\Unit\Pipeline\Validator;

use BibleGet\Api\Pipeline\Ast\BibleQuery;
use BibleGet\Api\Pipeline\Ast\VerseRange;
use BibleGet\Api\Pipeline\Ast\VerseRef;
use BibleGet\Api\Pipeline\Parser\ReferenceParser;
use BibleGet\Api\Pipeline\Tokenizer\ReferenceTokenizer;
use BibleGet\Api\Pipeline\Tokenizer\Token;
use BibleGet\Api\Pipeline\Validator\AstValidator;
use PHPUnit\Framework\TestCase;

final class AstValidatorTest extends TestCase
{
    private ReferenceTokenizer $tokenizer;
    private ReferenceParser $parser;

    /**
     * Minimal BIBLEBOOKS array: index 0 = Genesis (book_num 1), index 18 = Psalms (book_num 19).
     * Each entry: [language_idx => [fullname, abbreviation, ...normalized forms]]
     *
     * @var array<int, array<int, array<int, string>>>
     */
    private array $bibleBooks;

    /**
     * Minimal index for a single version "TST" (test).
     *
     * @var array<string, array{abbreviations: array<int, string>, biblebooks: array<int, string>, chapter_limit: array<int, int>, verse_limit: array<int, array<int, int>>, book_num: array<int, int>, prologue?: array<int, int>}>
     */
    private array $indexes;

    protected function setUp(): void
    {
        $this->tokenizer = new ReferenceTokenizer();
        $this->parser    = new ReferenceParser();

        // Genesis at index 0 (book_num = 1): 50 chapters, chapter 1 has 31 verses, chapter 2 has 25 verses
        // Psalms at index 18 (book_num = 19): 150 chapters
        $this->bibleBooks = [];
        for ($i = 0; $i < 73; $i++) {
            $this->bibleBooks[$i] = [];
        }
        $this->bibleBooks[0]  = [1 => ['Genesis', 'Gen', 'Genesis', 'Gen']];
        $this->bibleBooks[18] = [1 => ['Psalms', 'Ps', 'Psalms', 'Ps']];
        $this->bibleBooks[27] = [1 => ['Sirach', 'Sir', 'Sirach', 'Sir']];
        $this->bibleBooks[42] = [1 => ['John', 'Jn', 'John', 'Jn']];
        $this->bibleBooks[61] = [1 => ['1John', '1Jn', '1John', '1Jn']];

        $this->indexes = [
            'TST' => [
                'abbreviations' => ['Gen', 'Ps', 'Jn', '1Jn', 'Sir'],
                'biblebooks'    => ['Genesis', 'Psalms', 'John', '1John', 'Sirach'],
                'chapter_limit' => [50, 150, 21, 5, 51],
                'verse_limit'   => [
                    // Genesis: chapters 1-50, but we only fill first few for testing
                    array_merge([31, 25, 24], array_fill(0, 47, 30)),
                    // Psalms: 150 chapters
                    array_fill(0, 150, 20),
                    // John: 21 chapters
                    array_merge([51, 25, 36], array_fill(0, 18, 25)),
                    // 1John: 5 chapters
                    array_fill(0, 5, 21),
                    // Sirach: 51 chapters, and a prologue of one verse (prologue below)
                    array_fill(0, 51, 30),
                ],
                'book_num'      => [1, 19, 43, 62, 28],
                'prologue'      => [0, 0, 0, 0, 1],
            ],
        ];
    }

    private function createValidator(): AstValidator
    {
        return new AstValidator($this->bibleBooks, $this->indexes, ['TST']);
    }

    /**
     * @return array{BibleQuery, Token[]}
     */
    private function tokenizeAndParse(string $input): array
    {
        $tokens = $this->tokenizer->tokenize($input);
        $query  = $this->parser->parse($tokens);
        return [$query, $tokens];
    }

    // ── Valid references ──────────────────────────────────────────

    // ── Chapter 0: a book's prologue (Sirach), where the edition has one ─────────

    public function testThePrologueIsChapterZero(): void
    {
        foreach (['Sirach0', 'Sirach0,1', 'Sirach0-1', 'Sirach0,1-1,3', 'SirachProl', 'SirProl.1', 'SirPrologo-1'] as $ref) {
            $validator        = $this->createValidator();
            [$query, $tokens] = $this->tokenizeAndParse($ref);
            $this->assertNotNull($validator->validate($query, $tokens), $ref);
            $this->assertEmpty($validator->getErrors(), $ref);
        }
    }

    public function testThePrologueHasOnlyItsVerses(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Sirach0,2');
        $validator->validate($query, $tokens);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('no verse <2> at chapter <0>', $validator->getErrors()[0]->message);
    }

    public function testABookWithoutAPrologueHasNoChapterZero(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis0');
        $validator->validate($query, $tokens);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('has no prologue (chapter 0)', $validator->getErrors()[0]->message);
    }

    public function testValidWholeChapter(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1');
        $result           = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
        $this->assertCount(1, $result->segments);
        $this->assertEmpty($validator->getErrors());
    }

    public function testValidSingleVerse(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1,5');
        $result           = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
        $this->assertEmpty($validator->getErrors());
    }

    public function testValidVerseRange(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1,5-10');
        $result           = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertEmpty($validator->getErrors());
    }

    public function testValidCrossChapterRange(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1,5-2,3');
        $result           = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertEmpty($validator->getErrors());
    }

    public function testValidNumberedBook(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('1John3,16');
        $result           = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertSame(62, $result->book);
        $this->assertEmpty($validator->getErrors());
    }

    // ── Invalid book ──────────────────────────────────────────────

    public function testInvalidBookName(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Foobar1,1');
        $result           = $validator->validate($query, $tokens);

        $this->assertNull($result);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('not a valid Bible book', $validator->getErrors()[0]->message);
    }

    // ── Diacritic-folded fallback (#147) ──────────────────────────
    //
    // Inputs below are what the pipeline hands the validator *after*
    // queryStrClean() has proper-cased them (so "ΓΕΝΕΣΗ" arrives as "Γενεση").

    public function testUndiacriticizedGreekResolvesViaFallback(): void
    {
        $this->bibleBooks[0] = [1 => ['Γένεση', 'Γεν', 'Γένεση', 'Γεν']];
        $validator           = $this->createValidator();
        [$query, $tokens]    = $this->tokenizeAndParse('Γενεση1,1');
        $result              = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
        $this->assertEmpty($validator->getErrors());
    }

    public function testCyrillicStressMarkIsIgnoredViaFallback(): void
    {
        $this->bibleBooks[0] = [1 => ['Тови́та', 'Тов', 'Тови́та', 'Тов']];
        $validator           = $this->createValidator();
        [$query, $tokens]    = $this->tokenizeAndParse('Товита1,1');
        $result              = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
    }

    public function testExactMatchWinsOverFoldedMatch(): void
    {
        // Arabic: رو (Romans) vs رؤ (Revelation) differ only by a hamza mark.
        $this->bibleBooks[0]  = [1 => ['روما', 'رو', 'روما', 'رو']];
        $this->bibleBooks[18] = [1 => ['رؤيا', 'رؤ', 'رؤيا', 'رؤ']];
        $validator            = $this->createValidator();

        [$query, $tokens] = $this->tokenizeAndParse('رؤ1,1');
        $result           = $validator->validate($query, $tokens);
        $this->assertNotNull($result);
        $this->assertSame(19, $result->book);

        [$query, $tokens] = $this->tokenizeAndParse('رو1,1');
        $result           = $validator->validate($query, $tokens);
        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
    }

    public function testExactMatchOnLaterBookBeatsFoldedMatchOnEarlierBook(): void
    {
        // 'Ésa' folds to 'Esa', which an earlier book claims exactly; the exact
        // hit on the later book must still win, so the fold is never consulted.
        $this->bibleBooks[0]  = [1 => ['Esa', 'Esa', 'Esa', 'Esa']];
        $this->bibleBooks[18] = [1 => ['Ésa', 'Ésa', 'Ésa', 'Ésa']];
        $validator            = $this->createValidator();

        [$query, $tokens] = $this->tokenizeAndParse('Ésa1,1');
        $result           = $validator->validate($query, $tokens);
        $this->assertNotNull($result);
        $this->assertSame(19, $result->book);

        [$query, $tokens] = $this->tokenizeAndParse('Esa1,1');
        $result           = $validator->validate($query, $tokens);
        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
    }

    public function testFallbackDoesNotFoldPhonemicMarksOutsideLatinGreekCyrillic(): void
    {
        // Japanese ズ = ス + dakuten; folding it would merge Ezra and Esther.
        $this->bibleBooks[0] = [1 => ['エズラ', 'エズ', 'エズラ', 'エズ']];
        $validator           = $this->createValidator();
        [$query, $tokens]    = $this->tokenizeAndParse('エス1,1');
        $result              = $validator->validate($query, $tokens);

        $this->assertNull($result);
        $this->assertNotEmpty($validator->getErrors());
    }

    public function testFoldedFallbackPrefersLowestBookNumber(): void
    {
        $this->bibleBooks[0]  = [1 => ['Ésa', 'Ésa', 'Ésa', 'Ésa']];
        $this->bibleBooks[18] = [1 => ['Esá', 'Esá', 'Esá', 'Esá']];
        $validator            = $this->createValidator();
        [$query, $tokens]     = $this->tokenizeAndParse('Esa1,1');
        $result               = $validator->validate($query, $tokens);

        $this->assertNotNull($result);
        $this->assertSame(1, $result->book);
    }

    // ── Chapter out of bounds ─────────────────────────────────────

    public function testChapterOutOfBounds(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis99');
        $result           = $validator->validate($query, $tokens);

        $this->assertNull($result);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('chapter', $validator->getErrors()[0]->message);
        $this->assertStringContainsString('out of bounds', $validator->getErrors()[0]->message);
    }

    // ── Verse out of bounds ───────────────────────────────────────

    public function testVerseOutOfBounds(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1,99');
        $result           = $validator->validate($query, $tokens);

        $this->assertNull($result);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('verse', $validator->getErrors()[0]->message);
        $this->assertStringContainsString('out of bounds', $validator->getErrors()[0]->message);
    }

    // ── Range ordering ────────────────────────────────────────────

    public function testInvalidRangeVerseOrder(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1,10-5');
        $result           = $validator->validate($query, $tokens);

        $this->assertNull($result);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('start verse', $validator->getErrors()[0]->message);
    }

    public function testInvalidRangeChapterOrder(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis3,1-1,5');
        $result           = $validator->validate($query, $tokens);

        $this->assertNull($result);
        $this->assertNotEmpty($validator->getErrors());
        $this->assertStringContainsString('start chapter', $validator->getErrors()[0]->message);
    }

    // ── Validated variants ────────────────────────────────────────

    public function testValidatedVariantsPopulated(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Genesis1');
        $validator->validate($query, $tokens);

        $this->assertSame(['TST'], $validator->getValidatedVariants());
    }

    public function testValidatedVariantsEmptyForMissingBook(): void
    {
        $validator        = $this->createValidator();
        [$query, $tokens] = $this->tokenizeAndParse('Foobar1');
        $validator->validate($query, $tokens);

        $this->assertEmpty($validator->getValidatedVariants());
    }

    // ── book_names=edition: a book named as the requested edition names it (v3 QueryFormulator) ─────────

    /**
     * Shared names: Genesis "Gn", Jonah "Jon", Habakkuk "Hab", Hebrews "Hb"; Proverbs has no "Prv". The edition
     * "OWN" calls Jonah "Gn" (full name "Giona"), Habakkuk "Hb" and Proverbs "Prv"; "OTH" uses the shared
     * abbreviations.
     */
    private function editionsValidator(array $requested, bool $editionBookNames = true): AstValidator
    {
        $books     = array_fill(0, 73, []);
        $books[0]  = [1 => ['Genesis', 'Gen | Gn', 'Genesis', 'Gen', 'Gn']];
        $books[23] = [1 => ['Proverbs', 'Prov | Pr', 'Proverbs', 'Prov', 'Pr']];
        $books[38] = [1 => ['Jonah', 'Jon', 'Jonah', 'Jon']];
        $books[41] = [1 => ['Habakkuk', 'Hab', 'Habakkuk', 'Hab']];
        $books[64] = [1 => ['Hebrews', 'Heb | Hb', 'Hebrews', 'Heb', 'Hb']];
        $index     = static fn(array $abbrevs): array => [
            'abbreviations' => $abbrevs,
            'biblebooks'    => ['Genesis', 'Proverbs', 'Giona', 'Habakkuk', 'Hebrews'],
            'chapter_limit' => [50, 31, 4, 3, 13],
            'verse_limit'   => [array_fill(0, 50, 30), array_fill(0, 31, 30), array_fill(0, 4, 10), array_fill(0, 3, 19), array_fill(0, 13, 30)],
            'book_num'      => [1, 24, 39, 42, 65],
        ];
        $indexes   = [
            'OWN' => $index(['Gen', 'Prv', 'Gn', 'Hb', 'Heb']),
            'OTH' => $index(['Gn', 'Prov', 'Jon', 'Hab', 'Hb']),
        ];
        return new AstValidator($books, $indexes, $requested, false, $editionBookNames);
    }

    private function bookOf(AstValidator $validator, string $ref): ?int
    {
        [$query, $tokens] = $this->tokenizeAndParse($ref);
        return $validator->validate($query, $tokens)?->book;
    }

    public function testWithoutBookNamesEditionTheSharedNamesDecide(): void
    {
        // the default: a name means what the shared names say, whatever the edition calls its books
        $this->assertSame(65, $this->bookOf($this->editionsValidator(['OWN'], false), 'Hb1'));
        $this->assertSame(1, $this->bookOf($this->editionsValidator(['OWN'], false), 'Gn1'));
        $this->assertNull($this->bookOf($this->editionsValidator(['OWN'], false), 'Prv1'));
        $this->assertNull($this->bookOf($this->editionsValidator(['OWN'], false), 'Giona1'));
    }

    public function testAnAbbreviationOnlyTheEditionUsesIsItsBook(): void
    {
        $this->assertSame(24, $this->bookOf($this->editionsValidator(['OWN']), 'Prv1'));
        $this->assertSame(24, $this->bookOf($this->editionsValidator(['OWN']), 'prv 3,4'));
        $this->assertNull($this->bookOf($this->editionsValidator(['OTH']), 'Prv1'));
    }

    public function testTheEditionsOwnAbbreviationWinsOverAnotherBooksSharedOne(): void
    {
        // NABRE's "Hb" is Habakkuk and CEI2008's "Gn" is Jonah, though the shared names give them to Hebrews and Genesis
        $this->assertSame(42, $this->bookOf($this->editionsValidator(['OWN']), 'Hb1'));
        $this->assertSame(39, $this->bookOf($this->editionsValidator(['OWN']), 'Gn1'));
        // an edition that does not use them keeps the shared meaning
        $this->assertSame(65, $this->bookOf($this->editionsValidator(['OTH']), 'Hb1'));
        $this->assertSame(1, $this->bookOf($this->editionsValidator(['OTH']), 'Gn1'));
    }

    public function testTheEditionsOwnFullNameIsItsBook(): void
    {
        $this->assertSame(39, $this->bookOf($this->editionsValidator(['OWN']), 'Giona2'));
    }

    public function testEditionsThatGiveTheNameToDifferentBooksAreRefused(): void
    {
        foreach ([['OWN', 'OTH'], ['OTH', 'OWN']] as $requested) {
            $validator = $this->editionsValidator($requested);
            $this->assertNull($this->bookOf($validator, 'Gn1'));
            $errors = $validator->getErrors();
            $this->assertCount(1, $errors);
            $this->assertStringContainsString('The book Gn is not the same book in the requested editions', $errors[0]->message);
            $this->assertStringContainsString('OWN: Giona', $errors[0]->message);
            $this->assertStringContainsString('OTH: Genesis', $errors[0]->message);
        }
    }

    public function testEditionsThatAgreeOrOnlyOneNamesTheBookDecide(): void
    {
        // both call Genesis "Gen"
        $this->assertSame(1, $this->bookOf($this->editionsValidator(['OWN', 'OTH']), 'Gen1'));
        // "Prv" is named only by OWN, in either order
        $this->assertSame(24, $this->bookOf($this->editionsValidator(['OTH', 'OWN']), 'Prv1'));
        $this->assertSame(24, $this->bookOf($this->editionsValidator(['OWN', 'OTH']), 'Prv1'));
    }

    public function testANameNoEditionUsesFallsBackToTheSharedNames(): void
    {
        $this->assertSame(1, $this->bookOf($this->editionsValidator(['OWN']), 'Genesis1'));
        $this->assertSame(42, $this->bookOf($this->editionsValidator(['OWN']), 'Habakkuk1'));
        $this->assertSame(39, $this->bookOf($this->editionsValidator(['OWN']), 'Jonah1'));
    }
}
