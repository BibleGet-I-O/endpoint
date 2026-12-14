<?php

declare(strict_types=1);

namespace BibleGet\Api\Pipeline\Ast;

final class VerseRef
{
    /**
     * @param int     $position Byte offset in the original input string for error reporting
     * @param ?string $half     The half of a psalm that $chapter names, "A" or "B", as liturgical books letter
     *                          9, 113 and 147 (#303), or both letters when both numbers carry one ("AC" for
     *                          "9A (9C)", an error); after PsalmNumbering::readHalves, it marks a reference
     *                          read from such a letter, whose chapter and verse are then Hebrew.
     */
    public function __construct(
        public readonly int $book,
        public readonly int $chapter,
        public readonly ?int $alternateChapter = null,
        public readonly ?int $verse = null,
        public readonly ?string $partialSuffix = null,
        public readonly int $position = -1,
        public readonly ?string $half = null,
    ) {
    }
}
