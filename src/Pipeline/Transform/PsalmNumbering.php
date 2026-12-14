<?php

declare(strict_types=1);

namespace BibleGet\Api\Pipeline\Transform;

use BibleGet\Api\Pipeline\Ast\BibleQuery;
use BibleGet\Api\Pipeline\Ast\VerseRange;
use BibleGet\Api\Pipeline\Ast\VerseRef;

/**
 * Resolves a Psalm reference to the chapter and verse an edition stores it under (#46, #210).
 *
 * Psalm numbers are read as **Hebrew** numbers, the numbering the Nova Vulgata (NVBSE) and the
 * modern translations use. When a reference gives two numbers, "Psalm 89 (88)" or
 * "Salmo 88 (89)", the Hebrew number is the larger of the two, whichever is written inside the
 * parentheses: the Vulgate (Septuagint) number is never larger than the Hebrew one. So a
 * citation can be copied from a lectionary that prints the Vulgate number first (CEI, AELF, the
 * Latin lectionary) or the Hebrew number first (the Nova Vulgata, the Dutch lectionary).
 *
 * Hebrew-numbered editions are queried by the Hebrew number. Vulgate-numbered editions (VGCL,
 * DRB) are queried by its Vulgate equivalent, chapter AND verse, because where the two
 * numberings split or join a psalm the verses move as well:
 *
 *   | Hebrew          | Vulgate           |
 *   |-----------------|-------------------|
 *   | 1–8, 148–150    | same              |
 *   | 9:1-21          | 9:1-21            |
 *   | 10:1-18         | 9:22-39           |
 *   | 11–113          | chapter − 1       |
 *   | 114:1-8         | 113:1-8           |
 *   | 115:1-18        | 113:9-26          |
 *   | 116:1-9         | 114:1-9           |
 *   | 116:10-19       | 115:1-10 (VGCL)   |
 *   |                 | 115:10-19 (DRB)   |
 *   | 117–146         | chapter − 1       |
 *   | 147:1-11        | 146:1-11          |
 *   | 147:12-20       | 147:1-9 (VGCL)    |
 *   |                 | 147:12-20 (DRB)   |
 *
 * The Douay-Rheims keeps the Hebrew verse numbers in the second halves of 116 and 147, where
 * the Clementine Vulgate restarts at 1 (tests/fixtures/versification, case drb-psalm-115-147).
 * The table is checked against each edition's verse snapshot, and agrees with vatican.va's Nova
 * Vulgata headings ("PSALMUS 10 (Vg 9, 22-39)", "PSALMUS 116 (114, 1-9; 115)"). A whole psalm
 * in one of those zones becomes the verse span it occupies, e.g. Hebrew 116 → VGCL 114:1-115:10.
 *
 * Elsewhere the verse number is kept as it is. The Clementine versification differs from the
 * Hebrew one in places (its Ps 15 has 10 verses, where Hebrew 16 and the Nova Vulgata have 11),
 * and those differences are not mapped.
 *
 * With numbering=edition the reference is not resolved: it is each edition's own number.
 * A reference that gives two numbers is then read per edition (editionChapters): the larger
 * for a Hebrew-numbered edition, the smaller for a Vulgate-numbered one, so "Psalm 22 (23)"
 * is VGCL 22 and NABRE 23, as each edition prints it.
 * toHebrew() inverts the table for one stored verse, and every Psalms result row carries
 * its Hebrew reference (psalm_hebrew) so editions numbered differently can be aligned.
 *
 * Pure function of the AST: no database access, no SQL.
 */
final class PsalmNumbering
{
    public const PSALMS_BOOK_NUM = 23;

    /** Editions that store the Psalms under their Vulgate (Septuagint) numbers. */
    public const VULGATE_VERSIONS = ['VGCL', 'DRB'];

    /**
     * Hebrew psalms that the Vulgate splits or joins, as spans of Hebrew verses:
     * Hebrew chapter => list of [first Hebrew verse, last Hebrew verse, Vulgate chapter, verse offset].
     * As the Clementine Vulgate (VGCL) numbers them; DRB_SPANS overrides where the Douay-Rheims differs.
     */
    private const SPANS = [
        9   => [[1, 21, 9, 0]],
        10  => [[1, 18, 9, 21]],
        114 => [[1, 8, 113, 0]],
        115 => [[1, 18, 113, 8]],
        116 => [[1, 9, 114, 0], [10, 19, 115, -9]],
        147 => [[1, 11, 146, 0], [12, 20, 147, -11]],
    ];

    /** The Douay-Rheims keeps the Hebrew verse numbers of 116:10-19 and 147:12-20. */
    private const DRB_SPANS = [
        116 => [[1, 9, 114, 0], [10, 19, 115, 0]],
        147 => [[1, 11, 146, 0], [12, 20, 147, 0]],
    ];

    /**
     * The halves of a psalm that liturgical books cite by a letter (#303), by the number the letter is written on:
     * number => [letter => [Hebrew chapter, Vulgate chapter, first Hebrew verse, last Hebrew verse]].
     * 9 and 113 are Vulgate psalms that the Hebrew splits in two, so each half is a whole Hebrew psalm; 147 is a
     * Hebrew psalm that the Vulgate splits, so each half is a span of its verses. Either way the verses of a half are
     * numbered as in the Hebrew psalm: the Ordo's "Ps 113 B, 3-4" is Hebrew 115:3-4.
     */
    private const HALVES = [
        9   => ['A' => [9, 9, 1, 21], 'B' => [10, 9, 1, 18]],
        113 => ['A' => [114, 113, 1, 8], 'B' => [115, 113, 1, 18]],
        147 => ['A' => [147, 146, 1, 11], 'B' => [147, 147, 12, 20]],
    ];

    /**
     * Whether a reference of the query names a psalm half (#303), before or after readHalves.
     */
    public static function hasHalves(BibleQuery $query): bool
    {
        foreach (self::refs($query) as $ref) {
            if ($ref->half !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * What is wrong with the psalm halves of a query read by the parser: a letter on both numbers; a letter on
     * another book, or on a psalm
     * that is not cited by halves; a second number that is neither the Hebrew nor the Vulgate number of the half;
     * a verse outside the half that is named (the Hebrew psalm's verses: 9A,25 is past Hebrew 9, 147A,15 is in
     * 147B). One [message, position] per wrong reference.
     *
     * @return list<array{string, int}>
     */
    public static function halfErrors(BibleQuery $query): array
    {
        $errors = [];
        foreach (self::refs($query) as $ref) {
            if ($ref->half === null) {
                continue;
            }
            $named = $ref->chapter . $ref->half;
            $half  = $query->book === self::PSALMS_BOOK_NUM ? ( self::HALVES[$ref->chapter][$ref->half] ?? null ) : null;
            if (strlen($ref->half) > 1) {
                $message = sprintf(
                    'Psalm %d%s (%d%s): only one of the two numbers may name a half',
                    $ref->chapter,
                    $ref->half[0],
                    (int) $ref->alternateChapter,
                    substr($ref->half, 1)
                );
            } elseif ($query->book !== self::PSALMS_BOOK_NUM) {
                $message = sprintf('A chapter is cited by a half (%s), but only Psalms 9, 113 and 147 are: 9A, 9B, 113A, 113B, 147A, 147B', $named);
            } elseif ($half === null) {
                $message = sprintf('Psalm %s does not exist: only Psalms 9, 113 and 147 are cited by halves (9A, 9B, 113A, 113B, 147A, 147B)', $named);
            } elseif ($ref->alternateChapter !== null && !in_array($ref->alternateChapter, [$half[0], $half[1]], true)) {
                $message = sprintf('Psalm %s is Hebrew %d and Vulgate %d, not %d', $named, $half[0], $half[1], $ref->alternateChapter);
            } elseif ($ref->verse !== null && ( $ref->verse < $half[2] || $ref->verse > $half[3] )) {
                $message = sprintf('Psalm %s has the verses %d-%d of Hebrew %d, not verse %d', $named, $half[2], $half[3], $half[0], $ref->verse);
            } else {
                continue;
            }
            $errors[] = [$message, $ref->position];
        }
        return $errors;
    }

    /**
     * The query with every psalm half (#303) read as the Hebrew reference it names: the Hebrew chapter, the verse
     * as written, no alternate chapter; a whole half of 147 becomes the span of its verses ("147B" is 147:12-20).
     * The half stays on each reference as the mark of a lettered one (hasHalves). Check halfErrors first: a half
     * that names nothing is left as it is.
     */
    public function readHalves(BibleQuery $query): BibleQuery
    {
        if (!self::hasHalves($query)) {
            return $query;
        }

        $segments = [];
        foreach ($query->segments as $segment) {
            if ($segment instanceof VerseRange) {
                $segments[] = new VerseRange($this->readHalf($segment->from, true), $this->readHalf($segment->to, false));
                continue;
            }
            $segments[] = $segment->verse === null && $segment->half !== null && $segment->chapter === 147
                ? new VerseRange($this->readHalf($segment, true), $this->readHalf($segment, false))
                : $this->readHalf($segment, true);
        }

        return new BibleQuery($query->book, $segments);
    }

    /**
     * @param bool $isStart Whether $ref opens a span: a whole half of 147 then starts on its first verse, else ends
     *                      on its last.
     */
    private function readHalf(VerseRef $ref, bool $isStart): VerseRef
    {
        $half = self::HALVES[$ref->chapter][$ref->half ?? ''] ?? null;
        if ($half === null) {
            return $ref;
        }
        $verse = $ref->verse ?? ( $ref->chapter === 147 ? ( $isStart ? $half[2] : $half[3] ) : null );
        return new VerseRef($ref->book, $half[0], null, $verse, $ref->partialSuffix, $ref->position, $ref->half);
    }

    /**
     * @return list<VerseRef>
     */
    private static function refs(BibleQuery $query): array
    {
        $refs = [];
        foreach ($query->segments as $segment) {
            array_push($refs, ...( $segment instanceof VerseRange ? [$segment->from, $segment->to] : [$segment] ));
        }
        return $refs;
    }

    /**
     * The Hebrew number of a Psalm reference: its only number, or the larger of its two.
     */
    public static function hebrewChapter(VerseRef $ref): int
    {
        return $ref->alternateChapter === null
            ? $ref->chapter
            : max($ref->chapter, $ref->alternateChapter);
    }

    /**
     * The number $version gives a Psalm reference with numbering=edition: its only number, or of
     * its two the larger (Hebrew) for a Hebrew-numbered edition, the smaller (Vulgate) for VGCL
     * and DRB.
     */
    public static function editionChapter(VerseRef $ref, string $version): int
    {
        if ($ref->alternateChapter === null) {
            return $ref->chapter;
        }
        return self::isVulgateNumbered($version)
            ? min($ref->chapter, $ref->alternateChapter)
            : max($ref->chapter, $ref->alternateChapter);
    }

    /**
     * The query with numbering=edition: every Psalm reference keeps its verse and takes the
     * chapter $version numbers it by (editionChapter), with no alternate chapter left. A reference
     * read from a psalm half (readHalves, #303) names the same verses in either numbering, so it
     * is resolved from Hebrew as resolve() does, each end of a range on its own. Any other book
     * is returned unchanged.
     */
    public function editionChapters(BibleQuery $query, string $version): BibleQuery
    {
        if ($query->book !== self::PSALMS_BOOK_NUM) {
            return $query;
        }

        $vulgate  = self::isVulgateNumbered($version);
        $spans    = $this->spansOf($version);
        $segments = [];
        foreach ($query->segments as $segment) {
            if ($segment instanceof VerseRange) {
                $segments[] = new VerseRange(
                    $this->editionRef($segment->from, $version, $spans, true),
                    $this->editionRef($segment->to, $version, $spans, false),
                );
                continue;
            }
            $segments[] = $segment->half === null
                ? $this->editionRef($segment, $version, $spans, true)
                : $this->resolveSegment($segment, $vulgate, $spans);
        }

        return new BibleQuery($query->book, $segments);
    }

    /**
     * One end of a reference with numbering=edition: the edition's own number, or for a reference
     * read from a psalm half, the Hebrew reference resolved to $version.
     *
     * @param array<int, list<array{int, int, int, int}>> $spans The split zones of $version.
     */
    private function editionRef(VerseRef $ref, string $version, array $spans, bool $isStart): VerseRef
    {
        return $ref->half === null
            ? $this->ref($ref, self::editionChapter($ref, $version), $ref->verse)
            : $this->resolveRef($ref, self::isVulgateNumbered($version), $spans, $isStart);
    }

    /**
     * @return array<int, list<array{int, int, int, int}>> The split zones of $version.
     */
    private function spansOf(string $version): array
    {
        return $version === 'DRB' ? self::DRB_SPANS + self::SPANS : self::SPANS;
    }

    /**
     * The last verse of a Hebrew psalm that the Vulgate splits or joins (9, 10, 114, 115, 116,
     * 147), null for any other psalm. A verse past it does not exist in the Hebrew numbering,
     * and would otherwise map onto the next psalm's verses in VGCL and DRB (Hebrew 9:22 is not
     * Hebrew 10:1), so it is rejected before mapping; other psalms are bounds-checked per edition.
     */
    public static function hebrewVerseLimit(int $hebrew): ?int
    {
        $zone = self::SPANS[$hebrew] ?? null;
        return $zone === null ? null : $zone[count($zone) - 1][1];
    }

    public static function isVulgateNumbered(string $version): bool
    {
        return in_array($version, self::VULGATE_VERSIONS, true);
    }

    /**
     * The query with every Psalm reference resolved to the chapter and verse $version stores
     * it under, and no alternate chapter left. Any other book is returned unchanged.
     */
    public function resolve(BibleQuery $query, string $version): BibleQuery
    {
        if ($query->book !== self::PSALMS_BOOK_NUM) {
            return $query;
        }

        $vulgate  = self::isVulgateNumbered($version);
        $spans    = $this->spansOf($version);
        $segments = [];
        foreach ($query->segments as $segment) {
            $segments[] = $segment instanceof VerseRange
                ? new VerseRange(
                    $this->resolveRef($segment->from, $vulgate, $spans, true),
                    $this->resolveRef($segment->to, $vulgate, $spans, false),
                )
                : $this->resolveSegment($segment, $vulgate, $spans);
        }

        return new BibleQuery($query->book, $segments);
    }

    /**
     * A single Hebrew reference resolved to an edition: a whole psalm that the Vulgate splits or
     * joins becomes the verse span it occupies in a Vulgate-numbered edition.
     *
     * @param array<int, list<array{int, int, int, int}>> $spans The split zones of the edition.
     */
    private function resolveSegment(VerseRef $segment, bool $vulgate, array $spans): VerseRef|VerseRange
    {
        if ($vulgate && $segment->verse === null && isset($spans[self::hebrewChapter($segment)])) {
            return new VerseRange(
                $this->resolveRef($segment, true, $spans, true),
                $this->resolveRef($segment, true, $spans, false),
            );
        }
        return $this->resolveRef($segment, $vulgate, $spans, true);
    }

    /**
     * @param array<int, list<array{int, int, int, int}>> $spans The split zones of the edition.
     * @param bool $isStart Whether $ref opens a span; a whole chapter in a split zone then
     *                      maps to its first verse, otherwise to its last.
     */
    private function resolveRef(VerseRef $ref, bool $vulgate, array $spans, bool $isStart): VerseRef
    {
        $hebrew = self::hebrewChapter($ref);

        if (!$vulgate) {
            return $this->ref($ref, $hebrew, $ref->verse);
        }

        $zone = $spans[$hebrew] ?? null;
        if ($zone === null) {
            return $this->ref($ref, self::vulgateChapter($hebrew), $ref->verse);
        }

        $verse = $ref->verse ?? ( $isStart ? $zone[0][0] : $zone[count($zone) - 1][1] );
        $span  = $zone[count($zone) - 1];
        foreach ($zone as $candidate) {
            if ($verse <= $candidate[1]) {
                $span = $candidate;
                break;
            }
        }

        return $this->ref($ref, $span[2], $verse + $span[3]);
    }

    /**
     * The Hebrew chapter and verse of a psalm verse as $version stores it: the inverse of
     * resolve() for one verse. Hebrew-numbered editions are returned as they are; for VGCL and
     * DRB the split zones (SPANS, DRB_SPANS) and the chapter − 1 zones are inverted.
     *
     * @return array{int, int}
     */
    public static function toHebrew(int $chapter, int $verse, string $version): array
    {
        if (!self::isVulgateNumbered($version)) {
            return [$chapter, $verse];
        }

        $spans = $version === 'DRB' ? self::DRB_SPANS + self::SPANS : self::SPANS;
        foreach ($spans as $hebrew => $zone) {
            foreach ($zone as [$first, $last, $vulgate, $offset]) {
                $hebrewVerse = $verse - $offset;
                if ($vulgate === $chapter && $hebrewVerse >= $first && $hebrewVerse <= $last) {
                    return [$hebrew, $hebrewVerse];
                }
            }
        }

        // Outside the split zones: the Hebrew psalm whose Vulgate number is $chapter.
        $next = $chapter + 1;
        if (!isset($spans[$next]) && self::vulgateChapter($next) === $chapter) {
            return [$next, $verse];
        }
        return [$chapter, $verse];
    }

    /**
     * The `psalm_hebrew` field of a result row: its Hebrew "chapter:verse" (toHebrew) when the
     * row is a psalm verse, nothing for any other book. Row values come straight from the
     * database, so they are taken as they are fetched.
     *
     * @return array{psalm_hebrew?: string}
     */
    public static function hebrewField(mixed $book, mixed $chapter, mixed $verse, string $version): array
    {
        if (!is_numeric($book) || (int) $book !== self::PSALMS_BOOK_NUM || !is_numeric($chapter) || !is_numeric($verse)) {
            return [];
        }
        [$hebrewChapter, $hebrewVerse] = self::toHebrew((int) $chapter, (int) $verse, $version);
        return ['psalm_hebrew' => $hebrewChapter . ':' . $hebrewVerse];
    }

    /**
     * Vulgate number of a Hebrew psalm outside the split zones.
     */
    private static function vulgateChapter(int $hebrew): int
    {
        return ( $hebrew >= 11 && $hebrew <= 113 ) || ( $hebrew >= 117 && $hebrew <= 146 )
            ? $hebrew - 1
            : $hebrew;
    }

    private function ref(VerseRef $ref, int $chapter, ?int $verse): VerseRef
    {
        return new VerseRef($ref->book, $chapter, null, $verse, $ref->partialSuffix, $ref->position);
    }
}
