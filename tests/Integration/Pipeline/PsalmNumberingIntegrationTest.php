<?php

declare(strict_types=1);

namespace BibleGet\Tests\Integration\Pipeline;

use BibleGet\Api\Pipeline\QuoteContext;
use BibleGet\Api\Pipeline\QueryValidator;
use BibleGet\Api\Pipeline\QueryFormulator;
use BibleGet\Api\Pipeline\QueryExecutor;
use BibleGet\Tests\Integration\DatabaseTestCase;

/**
 * Integration tests for issues #46 and #210: Psalm numbers are Hebrew by default,
 * and of two numbers the larger is the Hebrew one, whichever is in parentheses.
 *
 * Verifies that "Psalm51(50),3", "Psalm50(51),3" and "Psalm51,3" all query
 * chapter 50 in VGCL/DRB (Vulgate) and chapter 51 in TEST1 (Hebrew).
 */
class PsalmNumberingIntegrationTest extends DatabaseTestCase
{
    private function executePipeline(string $query, string $version, string $numbering = ''): QuoteContext
    {
        $ctx = new QuoteContext(['query' => $query, 'version' => $version, 'numbering' => $numbering]);
        $ctx->initialize();
        $ctx->queryStrClean();

        $validator = new QueryValidator($ctx);
        $validator->validateQueries();

        if (!empty($ctx->validatedQueries)) {
            $formulator = new QueryFormulator($ctx);
            $formulator->formulateSQLQueries();

            $executor = new QueryExecutor($ctx);
            $executor->executeSQLQueries();
        }

        return $ctx;
    }

    /**
     * Psalm51(50),3 with VGCL → should query chapter 50, return Latin "Miserere mei".
     */
    public function testPsalmDualNumberingVgclUsesAlternateChapter(): void
    {
        $ctx = $this->executePipeline('Psalm51(50),3', 'VGCL');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(50, $ctx->results[0]['chapter']);
        self::assertEquals(3, $ctx->results[0]['verse']);
        self::assertStringContainsString('Miserere', $ctx->results[0]['text']);
    }

    /**
     * Psalm51(50),3 with DRB → should query chapter 50, return English "Have mercy".
     */
    public function testPsalmDualNumberingDrbUsesAlternateChapter(): void
    {
        $ctx = $this->executePipeline('Psalm51(50),3', 'DRB');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(50, $ctx->results[0]['chapter']);
        self::assertStringContainsString('mercy', $ctx->results[0]['text']);
    }

    /**
     * Psalm51(50),1 with TEST1 → should query chapter 51 (Hebrew numbering, no swap).
     */
    public function testPsalmDualNumberingTest1UsesPrimaryChapter(): void
    {
        $ctx = $this->executePipeline('Psalm51(50),1', 'TEST1');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(51, $ctx->results[0]['chapter']);
        self::assertEquals(1, $ctx->results[0]['verse']);
    }

    /**
     * Psalm51,3 (no alternate) with VGCL → a bare number is Hebrew: Vulgate 50,
     * "Miserere", not VGCL's own chapter 51 ("Quid gloriaris", Hebrew 52).
     */
    public function testBarePsalmNumberIsHebrew(): void
    {
        $ctx = $this->executePipeline('Psalm51,3', 'VGCL');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(50, $ctx->results[0]['chapter']);
        self::assertStringContainsString('Miserere', $ctx->results[0]['text']);
    }

    /**
     * Psalm50(51),3 — the Vulgate number first, as CEI, AELF and the Latin
     * lectionary print it — is the same psalm as Psalm51(50),3.
     */
    public function testVulgateFirstCitationFindsTheSamePsalm(): void
    {
        $ctx = $this->executePipeline('Psalm50(51),3', 'VGCL,DRB,TEST1');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        $chapters = [];
        foreach ($ctx->results as $r) {
            $chapters[$r['version']] = (int) $r['chapter'];
        }
        self::assertSame(['VGCL' => 50, 'DRB' => 50, 'TEST1' => 51], $chapters);
    }

    /**
     * Psalm50(51),3.5 — the verse after the dot belongs to the same dual-numbered
     * psalm, so TEST1 returns Hebrew 51:3 and 51:5, not 51:3 and 50:5.
     */
    public function testVersesAfterADotStayInTheSamePsalm(): void
    {
        $ctx = $this->executePipeline('Psalm50(51),3.5', 'TEST1');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertSame(
            ['51:3', '51:5'],
            array_map(static fn(array $r): string => $r['chapter'] . ':' . $r['verse'], $ctx->results)
        );
    }

    /**
     * Psalm51(50),3-5 range with VGCL → should return VGCL chapter 50 verses 3-5.
     */
    public function testPsalmDualNumberingRangeWithVgcl(): void
    {
        $ctx = $this->executePipeline('Psalm51(50),3-5', 'VGCL');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(3, $ctx->results);
        self::assertEquals(50, $ctx->results[0]['chapter']);
        self::assertEquals(3, $ctx->results[0]['verse']);
        self::assertEquals(5, $ctx->results[2]['verse']);
    }

    /**
     * Multi-version: Psalm51(50),3 with VGCL,TEST1 → VGCL returns ch50 v3,
     * TEST1 returns ch51 v3.
     */
    public function testPsalmDualNumberingMultiVersion(): void
    {
        $ctx = $this->executePipeline('Psalm51(50),3', 'VGCL,TEST1');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(2, $ctx->results);

        // Results are ordered by version iteration: VGCL first, then TEST1
        $vgclResult  = null;
        $test1Result = null;
        foreach ($ctx->results as $r) {
            if ($r['version'] === 'VGCL') {
                $vgclResult = $r;
            } elseif ($r['version'] === 'TEST1') {
                $test1Result = $r;
            }
        }

        self::assertNotNull($vgclResult, 'VGCL result expected');
        self::assertNotNull($test1Result, 'TEST1 result expected');
        self::assertEquals(50, $vgclResult['chapter']);
        self::assertEquals(51, $test1Result['chapter']);
    }

    /**
     * #303: "Ps 9 B, 3", as a lectionary prints it, is Hebrew 10:3, which the Clementine numbers 9:24.
     */
    public function testALetteredHalfIsReadAsTheHebrewPsalm(): void
    {
        $ctx = $this->executePipeline('Ps 9 B, 3', 'VGCL');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(9, $ctx->results[0]['chapter']);
        self::assertEquals(24, $ctx->results[0]['verse']);
    }

    /**
     * #303: a whole half, "Ps 9B", is the whole Hebrew psalm 10: VGCL 9:22-39.
     */
    public function testAWholeLetteredHalfIsTheWholeHebrewPsalm(): void
    {
        $ctx = $this->executePipeline('Ps9B', 'VGCL');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(18, $ctx->results);
        self::assertEquals(22, $ctx->results[0]['verse']);
        self::assertEquals(39, $ctx->results[17]['verse']);
    }

    /**
     * #303: the gloss may be written either way round: "Ps 10 (9B), 3" is the same verse.
     */
    public function testALetteredGlossIsReadAsTheHalf(): void
    {
        $ctx = $this->executePipeline('Ps10(9B),3', 'VGCL');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(24, $ctx->results[0]['verse']);
    }

    /**
     * #303: a lettered number names one psalm in both numberings, so numbering=edition reads it the same.
     */
    public function testALetteredHalfIsTheSameWithEditionNumbering(): void
    {
        $ctx = $this->executePipeline('Ps9B,3', 'VGCL', 'edition');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        self::assertCount(1, $ctx->results);
        self::assertEquals(9, $ctx->results[0]['chapter']);
        self::assertEquals(24, $ctx->results[0]['verse']);
    }

    /**
     * #303: only 9, 113 and 147 are cited by halves; any other lettered psalm is an error that names it.
     */
    public function testALetterOnAnotherPsalmIsAnError(): void
    {
        $ctx = $this->executePipeline('Ps21B,1', 'VGCL');

        self::assertEmpty($ctx->results);
        self::assertStringContainsString('Psalm 21B', print_r($ctx->errors, true));
    }

    /**
     * #303 review: with numbering=edition only the lettered end is read as Hebrew; "22,1" stays VGCL's own 22:1.
     */
    public function testAnUnletteredRangeEndKeepsEditionNumbering(): void
    {
        $ctx = $this->executePipeline('Ps9B,3-22,1', 'VGCL', 'edition');

        self::assertEmpty($ctx->errors, 'Expected no errors: ' . print_r($ctx->errors, true));
        $first = $ctx->results[0];
        $last  = $ctx->results[count($ctx->results) - 1];
        self::assertEquals([9, 24], [(int) $first['chapter'], (int) $first['verse']]);
        self::assertEquals([22, 1], [(int) $last['chapter'], (int) $last['verse']]);
    }

    /**
     * #303 review: a letter that names no half is refused by name, not as a notation error.
     */
    public function testALetterThatNamesNoHalfIsAnErrorNamingIt(): void
    {
        $ctx = $this->executePipeline('Ps9C,1', 'VGCL');

        self::assertEmpty($ctx->results);
        self::assertStringContainsString('Psalm 9C', print_r($ctx->errors, true));
    }

    /**
     * #303 review: two lettered numbers are refused by name, not as a notation error.
     */
    public function testTwoLetteredNumbersAreAnErrorNamingThem(): void
    {
        $ctx = $this->executePipeline('Ps9A(9C),1', 'VGCL');

        self::assertEmpty($ctx->results);
        self::assertStringContainsString('9A (9C)', print_r($ctx->errors, true));
    }
}
