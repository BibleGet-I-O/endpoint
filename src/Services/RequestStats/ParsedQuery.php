<?php

declare(strict_types=1);

namespace BibleGet\Api\Services\RequestStats;

/**
 * What a logged quote query asked for: the edition, the universal book, and the
 * chapters and verses, as segments [chapter, firstVerse, lastVerse]. A null
 * firstVerse starts at the chapter's first verse, a null lastVerse runs to its end.
 * hasVerse is false when the query names no verse at all (a whole chapter or chapters).
 */
final readonly class ParsedQuery
{
    /**
     * @param list<array{0: int, 1: ?int, 2: ?int}> $segments
     */
    public function __construct(
        public string $version,
        public int $book,
        public array $segments,
        public bool $hasVerse,
    ) {
    }

    /**
     * Whether the verses of segment $i were asked for by number. A segment with its own verse bound was; a whole
     * chapter at either edge of the reference was not ("Gen 3-4:5" asks for chapter 3 whole); a chapter between
     * the edges of a span that has a verse bound is part of that verse range ("Gen 3:4-5:2" covers chapter 4 by
     * number).
     */
    public function isExplicit(int $i): bool
    {
        $segment = $this->segments[$i] ?? null;
        if ($segment === null || !$this->hasVerse) {
            return false;
        }
        if ($segment[1] !== null || $segment[2] !== null) {
            return true;
        }
        return $i > 0 && $i < count($this->segments) - 1;
    }
}
