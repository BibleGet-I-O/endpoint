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
}
