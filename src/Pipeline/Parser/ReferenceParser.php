<?php

declare(strict_types=1);

namespace BibleGet\Api\Pipeline\Parser;

use BibleGet\Api\Pipeline\Ast\BibleQuery;
use BibleGet\Api\Pipeline\Ast\VerseRange;
use BibleGet\Api\Pipeline\Ast\VerseRef;
use BibleGet\Api\Pipeline\Tokenizer\Token;
use BibleGet\Api\Pipeline\Tokenizer\TokenType;

/**
 * Recursive-descent parser that converts a Token[] stream into AST nodes.
 *
 * Grammar (post-tokenization, numbers already classified):
 *
 *   query       → bookRef segments EOF
 *   bookRef     → BOOK_NUMERIC_PREFIX? BOOK_NAME
 *   segments    → segment (EXPLICIT_VERSE_SEPARATOR verseRef)*
 *   segment     → chapterRef (RANGE_SEPARATOR rangeTarget (RANGE_SEPARATOR verse)?)?
 *                 (the trailing "-verse" only after a rangeTarget that names its chapter and verse:
 *                 "1,1-2,1-2" is 1,1-2,2)
 *   chapterRef  → chapter (CHAPTER_VERSE_SEPARATOR verse)?
 *   rangeTarget → chapter (CHAPTER_VERSE_SEPARATOR verse)?
 *               | verse
 *   verseRef    → verse (RANGE_SEPARATOR verse)?
 *   verse       → VERSE_NUMBER PARTIAL_VERSE_SUFFIX?
 *   chapter     → CHAPTER_NUMBER CHAPTER_HALF? altChapter?
 *   altChapter  → OPEN_PARENTHESIS ALTERNATE_CHAPTER CHAPTER_HALF? CLOSE_PARENTHESIS
 *
 * A psalm half ("113B", "Psalm 115 (113B)", #303) is kept on the VerseRef with the number it
 * belongs to as the chapter, and the other number, if any, as the alternate chapter.
 */
final class ReferenceParser
{
    /** @var Token[] */
    private array $tokens;
    private int $pos;
    private int $book;

    /**
     * @param Token[] $tokens
     */
    public function parse(array $tokens): BibleQuery
    {
        $this->tokens = $tokens;
        $this->pos    = 0;
        $this->book   = 0;

        $this->parseBookRef();
        $segments = $this->parseSegments();

        // Reject trailing tokens that were not consumed by the grammar
        if (!$this->check(TokenType::EOF)) {
            $token = $this->current();
            throw new ParseException(
                sprintf('Unexpected token %s at position %d', $token->type->value, $token->position),
                $token->position
            );
        }

        return new BibleQuery($this->book, $segments);
    }

    private function parseBookRef(): void
    {
        // The book index is not resolved here — we store 0 as a placeholder.
        // The validator resolves the book name to its numeric index.
        if ($this->check(TokenType::BOOK_NUMERIC_PREFIX)) {
            $this->advance(); // consume prefix
        }

        if ($this->check(TokenType::BOOK_NAME)) {
            $this->advance();
        }
        // If no book name found, book stays at 0 (inherited from previous query)
    }

    /**
     * @return array<VerseRef|VerseRange>
     */
    private function parseSegments(): array
    {
        $segments = [];

        // First segment must start with a chapter number
        $segment = $this->parseSegment();
        if ($segment === null) {
            throw new ParseException(
                sprintf('Expected chapter number at position %d', $this->current()->position),
                $this->current()->position
            );
        }
        $segments[] = $segment;

        // Additional segments after EXPLICIT_VERSE_SEPARATOR
        while ($this->check(TokenType::EXPLICIT_VERSE_SEPARATOR)) {
            $dotPos = $this->current()->position;
            $this->advance(); // consume "."
            $verseOrRange = $this->parseVerseRef();
            if ($verseOrRange === null) {
                throw new ParseException(
                    sprintf('Expected verse number after verse separator at position %d', $dotPos),
                    $dotPos
                );
            }
            $segments[] = $verseOrRange;
        }

        return $segments;
    }

    private function parseSegment(): VerseRef|VerseRange|null
    {
        if (!$this->check(TokenType::CHAPTER_NUMBER)) {
            return null;
        }

        $chapterPos                          = $this->current()->position;
        [$chapter, $alternateChapter, $half] = $this->parseChapter();

        $verse       = null;
        $verseSuffix = null;

        if ($this->check(TokenType::CHAPTER_VERSE_SEPARATOR)) {
            $this->advance(); // consume ","
            if (!$this->check(TokenType::VERSE_NUMBER)) {
                throw new ParseException(
                    sprintf('Expected verse number after chapter-verse separator at position %d', $this->current()->position),
                    $this->current()->position
                );
            }
            [$verse, $verseSuffix] = $this->parseVerse();
        }

        $fromRef = new VerseRef($this->book, $chapter, $alternateChapter, $verse, $verseSuffix, $chapterPos, $half);

        // Check for range
        if ($this->check(TokenType::RANGE_SEPARATOR)) {
            $sepPos = $this->current()->position;
            $this->advance(); // consume "-"
            $namesChapter = $this->check(TokenType::CHAPTER_NUMBER);
            $toRef        = $this->parseRangeTarget($fromRef);
            if ($toRef === null) {
                throw new ParseException(
                    sprintf('Expected chapter or verse number after range separator at position %d', $sepPos),
                    $sepPos
                );
            }
            if ($namesChapter && $toRef->verse !== null && $toRef->verse >= 1) {
                $toRef = $this->extendRangeEnd($toRef);
            }
            return new VerseRange($fromRef, $toRef);
        }

        return $fromRef;
    }

    /**
     * A range that ends on a chapter and verse may carry on in that chapter: "1,1-2,1-2" ends on 2,2, as it is
     * written when the end of a passage is quoted by its own verses (Jonah 1:1–2:1-2). The verse must come after
     * the end it extends. Nothing else follows a range's end with "-", so no other reference changes meaning.
     */
    private function extendRangeEnd(VerseRef $end): VerseRef
    {
        if (!$this->check(TokenType::RANGE_SEPARATOR)) {
            return $end;
        }
        $sepPos = $this->current()->position;
        $this->advance(); // consume "-"
        if (!$this->check(TokenType::VERSE_NUMBER)) {
            throw new ParseException(
                sprintf('Expected a verse number after range separator at position %d', $sepPos),
                $sepPos
            );
        }
        $versePos              = $this->current()->position;
        [$verse, $verseSuffix] = $this->parseVerse();
        if ($verse <= (int) $end->verse) {
            throw new ParseException(
                sprintf('The verse after the range separator at position %d must come after verse %d', $sepPos, (int) $end->verse),
                $sepPos
            );
        }
        return new VerseRef($this->book, $end->chapter, $end->alternateChapter, $verse, $verseSuffix, $versePos, $end->half);
    }

    private function parseRangeTarget(VerseRef $from): ?VerseRef
    {
        // rangeTarget → chapter (CHAPTER_VERSE_SEPARATOR verse)? | verse
        if ($this->check(TokenType::CHAPTER_NUMBER)) {
            $chapterPos                          = $this->current()->position;
            [$chapter, $alternateChapter, $half] = $this->parseChapter();

            $verse       = null;
            $verseSuffix = null;

            if ($this->check(TokenType::CHAPTER_VERSE_SEPARATOR)) {
                $this->advance();
                if (!$this->check(TokenType::VERSE_NUMBER)) {
                    throw new ParseException(
                        sprintf('Expected verse number after chapter-verse separator at position %d', $this->current()->position),
                        $this->current()->position
                    );
                }
                [$verse, $verseSuffix] = $this->parseVerse();
            }

            return new VerseRef($this->book, $chapter, $alternateChapter, $verse, $verseSuffix, $chapterPos, $half);
        }

        if ($this->check(TokenType::VERSE_NUMBER)) {
            $versePos              = $this->current()->position;
            [$verse, $verseSuffix] = $this->parseVerse();
            // Same chapter as the "from" side
            return new VerseRef($this->book, $from->chapter, $from->alternateChapter, $verse, $verseSuffix, $versePos, $from->half);
        }

        return null;
    }

    /**
     * Parse a verse reference (after EXPLICIT_VERSE_SEPARATOR), which may itself be a range.
     */
    private function parseVerseRef(): VerseRef|VerseRange|null
    {
        if (!$this->check(TokenType::VERSE_NUMBER)) {
            return null;
        }

        // We need the current chapter context from the first segment.
        // The chapter is inherited from the last segment's chapter.
        [$chapter, $alternateChapter, $half] = $this->inferCurrentChapter();
        $versePos                            = $this->current()->position;

        [$verse, $verseSuffix] = $this->parseVerse();
        $fromRef               = new VerseRef($this->book, $chapter, $alternateChapter, $verse, $verseSuffix, $versePos, $half);

        if ($this->check(TokenType::RANGE_SEPARATOR)) {
            $sepPos = $this->current()->position;
            $this->advance();
            if (!$this->check(TokenType::VERSE_NUMBER)) {
                throw new ParseException(
                    sprintf('Expected verse number after range separator at position %d', $sepPos),
                    $sepPos
                );
            }
            $toPos                = $this->current()->position;
            [$toVerse, $toSuffix] = $this->parseVerse();
            $toRef                = new VerseRef($this->book, $chapter, $alternateChapter, $toVerse, $toSuffix, $toPos, $half);
            return new VerseRange($fromRef, $toRef);
        }

        return $fromRef;
    }

    /**
     * Parse a VERSE_NUMBER optionally followed by PARTIAL_VERSE_SUFFIX.
     *
     * @return array{int, ?string}
     */
    private function parseVerse(): array
    {
        $verse = (int) $this->current()->value;
        $this->advance();

        $suffix = null;
        if ($this->check(TokenType::PARTIAL_VERSE_SUFFIX)) {
            $suffix = $this->current()->value;
            $this->advance();
        }

        return [$verse, $suffix];
    }

    /**
     * chapter → CHAPTER_NUMBER CHAPTER_HALF? altChapter?, at a CHAPTER_NUMBER: the chapter, the alternate chapter
     * and the psalm half, with the lettered number as the chapter wherever it is written ("Psalm 115 (113B)" is
     * 113B glossed 115). Only one of the two numbers may carry a letter.
     *
     * @return array{int, ?int, ?string}
     */
    private function parseChapter(): array
    {
        $chapter = (int) $this->current()->value;
        $this->advance();
        $half = $this->parseHalf();

        [$alternate, $alternateHalf] = $this->parseAltChapter();
        if ($alternateHalf === null) {
            return [$chapter, $alternate, $half];
        }
        if ($half !== null) {
            throw new ParseException(
                sprintf('Only one of the two psalm numbers may name a half, at position %d', $this->current()->position),
                $this->current()->position
            );
        }
        return [(int) $alternate, $chapter, $alternateHalf];
    }

    private function parseHalf(): ?string
    {
        if (!$this->check(TokenType::CHAPTER_HALF)) {
            return null;
        }
        $half = $this->current()->value;
        $this->advance();
        return $half;
    }

    /**
     * @return array{?int, ?string} The alternate chapter and the half it names, if any.
     */
    private function parseAltChapter(): array
    {
        if (!$this->check(TokenType::OPEN_PARENTHESIS)) {
            return [null, null];
        }
        $openPos = $this->current()->position;
        $this->advance(); // consume "("

        if (!$this->check(TokenType::ALTERNATE_CHAPTER)) {
            throw new ParseException(
                sprintf('Expected alternate chapter number after opening parenthesis at position %d', $openPos),
                $openPos
            );
        }
        $alt = (int) $this->current()->value;
        $this->advance();
        $half = $this->parseHalf();

        if (!$this->check(TokenType::CLOSE_PARENTHESIS)) {
            throw new ParseException(
                sprintf('Expected closing parenthesis after alternate chapter number at position %d', $this->current()->position),
                $this->current()->position
            );
        }
        $this->advance(); // consume ")"

        return [$alt, $half];
    }

    /**
     * Infer the current chapter from previously parsed tokens.
     * Walks backward through the token stream to find the last CHAPTER_NUMBER,
     * together with the alternate chapter written right after it, if any: in
     * "Psalm 88 (89), 2-3.4" verse 4 belongs to 88 (89), not to a bare 88 (#210), and in "Ps 113 B, 3-4. 5-6"
     * verse 5 to 113B (#303). Those tokens were parsed already, so they are read again here, not checked.
     *
     * @return array{int, ?int, ?string}
     */
    private function inferCurrentChapter(): array
    {
        for ($i = $this->pos - 1; $i >= 0; $i--) {
            if ($this->tokens[$i]->type === TokenType::CHAPTER_NUMBER) {
                $resume    = $this->pos;
                $this->pos = $i;
                $chapter   = $this->parseChapter();
                $this->pos = $resume;
                return $chapter;
            }
        }
        return [1, null, null];
    }

    private function current(): Token
    {
        if ($this->pos >= count($this->tokens)) {
            throw new ParseException('Unexpected end of token stream', $this->pos);
        }
        return $this->tokens[$this->pos];
    }

    private function check(TokenType $type): bool
    {
        return $this->pos < count($this->tokens) && $this->tokens[$this->pos]->type === $type;
    }

    private function advance(): void
    {
        if ($this->pos < count($this->tokens)) {
            $this->pos++;
        }
    }
}
