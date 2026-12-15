<?php

declare(strict_types=1);

namespace BibleGet\Api\Pipeline\Tokenizer;

use BibleGet\Api\Util\StringUtils;

/**
 * Converts a normalized Bible reference string into a stream of typed tokens.
 *
 * Operates on a single query (already split by ";") after notation normalization
 * (English→European), so ":" has already been replaced by ",".
 *
 * The tokenizer resolves CHAPTER_NUMBER vs VERSE_NUMBER based on a minimal
 * context flag (chapter_level vs verse_level) — see the plan document for
 * the full classification table.
 */
final class ReferenceTokenizer
{
    /**
     * Highest digit accepted as a numbered-book prefix (e.g. "1John", "5Mose").
     *
     * 1–3 John and 1–4 Kings (Vulgate) need 4; the Lutheran-derived
     * Pentateuch naming (German "5 Mose", Hungarian "5 Mózes") needs 5.
     * Shared with QueryValidator so the two grammars cannot drift.
     */
    public const MAX_BOOK_NUMERIC_PREFIX = 5;

    /**
     * A book name followed by a word for its prologue (spaces are gone by now: "Sir Prol" arrives as "SirProl"): the
     * prologue is chapter 0 (migration 065). English, Italian, Spanish, French, German, Portuguese and Latin forms,
     * any case; the book part must not be empty, so a book named "Prol..." is never split.
     */
    private const PROLOGUE_WORD = '/^(\p{L}[\p{L}\p{M}]*?)(prol(?:ogue|ogo|ogus|og)?|prólogo)$/iu';

    private string $input;
    private int $length;
    private int $pos = 0;

    /** @var Token[] */
    private array $tokens = [];

    private bool $atVerseLevel = false;

    /**
     * @return Token[]
     */
    public function tokenize(string $input): array
    {
        $this->input        = $input;
        $this->length       = strlen($input);
        $this->pos          = 0;
        $this->tokens       = [];
        $this->atVerseLevel = false;

        while ($this->pos < $this->length) {
            $this->readNextToken();
        }

        $this->tokens[] = new Token(TokenType::EOF, '', $this->pos);

        return $this->tokens;
    }

    private function readNextToken(): void
    {
        $ch = $this->input[$this->pos];

        if ($ch === ',') {
            $this->tokens[] = new Token(TokenType::CHAPTER_VERSE_SEPARATOR, ',', $this->pos);
            $this->pos++;
            $this->atVerseLevel = true;
            return;
        }

        if ($ch === '.') {
            $this->tokens[] = new Token(TokenType::EXPLICIT_VERSE_SEPARATOR, '.', $this->pos);
            $this->pos++;
            $this->atVerseLevel = true;
            return;
        }

        if ($ch === '-') {
            $this->tokens[] = new Token(TokenType::RANGE_SEPARATOR, '-', $this->pos);
            $this->pos++;
            // atVerseLevel is inherited — don't change it
            return;
        }

        if ($ch === ';') {
            $this->tokens[] = new Token(TokenType::QUERY_SEPARATOR, ';', $this->pos);
            $this->pos++;
            $this->atVerseLevel = false;
            return;
        }

        if ($ch === '(') {
            $this->tokens[] = new Token(TokenType::OPEN_PARENTHESIS, '(', $this->pos);
            $this->pos++;
            $this->readAlternateChapter();
            return;
        }

        if ($this->isDigit($ch)) {
            $this->readNumber();
            return;
        }

        // Must be a book name (possibly preceded by a numeric prefix already consumed,
        // or starting fresh). Try to read a book indicator.
        $this->readBookIndicator();
    }

    private function readBookIndicator(): void
    {
        $startPos = $this->pos;

        // Check for numeric prefix (1..MAX_BOOK_NUMERIC_PREFIX before a book name)
        if (
            $this->pos < $this->length
            && $this->isBookPrefixDigit($this->input[$this->pos])
            && $this->pos + 1 < $this->length
            && $this->isLetterStart($this->pos + 1)
        ) {
            $this->tokens[] = new Token(TokenType::BOOK_NUMERIC_PREFIX, $this->input[$this->pos], $this->pos);
            $this->pos++;
        }

        // Read the book name: Unicode letters (possibly with combining marks)
        $bookStart = $this->pos;
        $bookName  = $this->readUnicodeWord();

        if ($bookName === '') {
            // Unexpected character — skip it to avoid infinite loop
            $this->pos++;
            return;
        }

        if (preg_match(self::PROLOGUE_WORD, $bookName, $m) === 1) {
            $this->tokens[]     = new Token(TokenType::BOOK_NAME, $m[1], $bookStart);
            $this->tokens[]     = new Token(TokenType::CHAPTER_NUMBER, '0', $bookStart + strlen($m[1]));
            $this->atVerseLevel = false;
            return;
        }

        $this->tokens[]     = new Token(TokenType::BOOK_NAME, $bookName, $bookStart);
        $this->atVerseLevel = false;
    }

    private function readUnicodeWord(): string
    {
        $start = $this->pos;
        // Match Unicode letters and combining marks, allowing an inner hyphen
        // between letters ("Taga-Roma"). A hyphen followed by a letter can never
        // be the range operator, which is always followed by a digit.
        if (preg_match('/\G(\p{L}\p{M}*)+(?:-(\p{L}\p{M}*)+)*/u', $this->input, $matches, 0, $this->pos)) {
            $this->pos += strlen($matches[0]);
            return $matches[0];
        }
        return '';
    }

    private function readNumber(): void
    {
        $startPos = $this->pos;
        $numStr   = '';

        while ($this->pos < $this->length && $this->isDigit($this->input[$this->pos])) {
            $numStr .= $this->input[$this->pos];
            $this->pos++;
        }

        // Determine if this is a book numeric prefix: prefix digit followed by letter, no tokens yet or last was QUERY_SEPARATOR
        if ($this->isBookNumericPrefix($numStr)) {
            $this->tokens[] = new Token(TokenType::BOOK_NUMERIC_PREFIX, $numStr, $startPos);
            // Now read the book name
            $bookStart = $this->pos;
            $bookName  = $this->readUnicodeWord();
            if ($bookName !== '') {
                $this->tokens[]     = new Token(TokenType::BOOK_NAME, $bookName, $bookStart);
                $this->atVerseLevel = false;
            }
            return;
        }

        // Classify as CHAPTER_NUMBER or VERSE_NUMBER based on context
        $type           = $this->classifyNumber();
        $this->tokens[] = new Token($type, $numStr, $startPos);

        // After emitting a number, check for partial verse suffix (lowercase letter immediately after)
        if ($type === TokenType::VERSE_NUMBER) {
            $this->readPartialVerseSuffix();
        } else {
            $this->readChapterHalf();
        }
    }

    /**
     * Read the capital letter that names a half of a psalm, right after a chapter number (#303).
     *
     * Lectionaries that number the Psalter by the Vulgate name the parts of a psalm that one
     * numbering joins and the other splits: "113A", "113B", "147B", "9A". By now spaces are gone
     * and the query is in proper case, so "113 B" arrives as "113b": the letter is read in either
     * case, as one CHAPTER_HALF token, in capitals. Any lone Latin letter is read, not only A and
     * B, so that "9C" is refused by name once the book is known (PsalmNumbering::halfErrors); a
     * letter that starts a word ("9Bar") is left for the book-name reader. A verse letter follows
     * a verse number ("3b"), never a chapter number, so the two never meet.
     */
    private function readChapterHalf(): void
    {
        $half = $this->halfLetterAt($this->pos);
        if ($half === null) {
            return;
        }
        $this->tokens[] = new Token(TokenType::CHAPTER_HALF, $half, $this->pos);
        $this->pos++;
    }

    /**
     * The psalm-half letter at $pos, in capitals: a lone Latin letter, not followed by a further letter of any
     * script or by a combining mark. Null when there is none.
     */
    private function halfLetterAt(int $pos): ?string
    {
        if (preg_match('/\G[a-z](?![\p{L}\p{M}])/iu', $this->input, $m, 0, $pos) !== 1) {
            return null;
        }
        return strtoupper($m[0]);
    }

    private function isBookNumericPrefix(string $numStr): bool
    {
        // Must be a single prefix digit
        if (strlen($numStr) !== 1 || !$this->isBookPrefixDigit($numStr)) {
            return false;
        }

        // Must be followed by a letter (start of book name)
        if ($this->pos >= $this->length || !$this->isLetterStart($this->pos)) {
            return false;
        }

        // Must be at the start of a query: either no tokens yet, or last token is QUERY_SEPARATOR or BOOK_NAME-adjacent
        if (empty($this->tokens)) {
            return true;
        }

        $lastToken = $this->tokens[count($this->tokens) - 1];
        return $lastToken->type === TokenType::QUERY_SEPARATOR;
    }

    private function isBookPrefixDigit(string $char): bool
    {
        return $char >= '1' && $char <= (string) self::MAX_BOOK_NUMERIC_PREFIX;
    }

    private function classifyNumber(): TokenType
    {
        // Look at the preceding token
        $lastToken = $this->lastMeaningfulToken();

        // After a book name → always CHAPTER_NUMBER
        if ($lastToken !== null && $lastToken->type === TokenType::BOOK_NAME) {
            return TokenType::CHAPTER_NUMBER;
        }

        // After CHAPTER_VERSE_SEPARATOR → always VERSE_NUMBER
        if ($lastToken !== null && $lastToken->type === TokenType::CHAPTER_VERSE_SEPARATOR) {
            return TokenType::VERSE_NUMBER;
        }

        // After EXPLICIT_VERSE_SEPARATOR → always VERSE_NUMBER
        if ($lastToken !== null && $lastToken->type === TokenType::EXPLICIT_VERSE_SEPARATOR) {
            return TokenType::VERSE_NUMBER;
        }

        // After CLOSE_PARENTHESIS (dual Psalm numbering) — treat like after CHAPTER_NUMBER
        // Lookahead determines: if followed by CHAPTER_VERSE_SEPARATOR → CHAPTER_NUMBER (already is)
        // This case shouldn't produce a number directly, but handle defensively
        if ($lastToken !== null && $lastToken->type === TokenType::CLOSE_PARENTHESIS) {
            return $this->classifyByLookahead();
        }

        // After RANGE_SEPARATOR — lookahead determines classification
        if ($lastToken !== null && $lastToken->type === TokenType::RANGE_SEPARATOR) {
            return $this->classifyByLookahead();
        }

        // Default: use lookahead
        return $this->classifyByLookahead();
    }

    private function classifyByLookahead(): TokenType
    {
        // Past a psalm half ("113B,3" after a range separator, #303), the character after the letter decides.
        $next = $this->pos + ( $this->halfLetterAt($this->pos) === null ? 0 : 1 );

        // If the next character is ',' → this number is a CHAPTER_NUMBER
        if ($next < $this->length && $this->input[$next] === ',') {
            return TokenType::CHAPTER_NUMBER;
        }

        // If the next character is '(' → this number is a CHAPTER_NUMBER (Psalm dual numbering)
        if ($next < $this->length && $this->input[$next] === '(') {
            return TokenType::CHAPTER_NUMBER;
        }

        // Otherwise, inherit from context
        return $this->atVerseLevel ? TokenType::VERSE_NUMBER : TokenType::CHAPTER_NUMBER;
    }

    /**
     * Read the letters that name parts of a verse, right after a verse number (#42, #211).
     *
     * Liturgical books cite parts of a verse with lowercase letters: one part ("3a"), several
     * consecutive parts ("11ab", "3bc"), or a span of parts ("1b-e", verse 1 from part b to
     * part e). All three are one PARTIAL_VERSE_SUFFIX token, whose value is the letters as
     * written ("a", "ab", "b-e"); the verse itself is what is queried.
     *
     * The letters must run in alphabetical order without a gap ("ab", "bcd"), and a span must
     * end on a later letter than it starts. Anything else ("3ex") is left for the book-name
     * reader, as before, so a misplaced word is still reported as a notation error.
     */
    private function readPartialVerseSuffix(): void
    {
        $run = $this->verseLetterRunAt($this->pos);
        if ($run === null) {
            return;
        }

        $startPos = $this->pos;
        $suffix   = $run;
        $end      = $this->pos + strlen($run);

        // A span of parts within the same verse: "1b-e". A digit after the hyphen is a verse
        // range ("1b-2a") and is left to the range separator.
        if ($end < $this->length && $this->input[$end] === '-') {
            $to = $this->verseLetterRunAt($end + 1);
            if ($to !== null && strlen($to) === 1 && $to > $run[strlen($run) - 1]) {
                $suffix .= '-' . $to;
                $end    += 2;
            }
        }

        $this->tokens[] = new Token(TokenType::PARTIAL_VERSE_SUFFIX, $suffix, $startPos);
        $this->pos      = $end;
    }

    /**
     * The run of verse-part letters at $pos: lowercase ASCII letters in alphabetical order
     * without a gap ("a", "ab", "bcd"), not followed by a further letter of any script or by a
     * combining mark (a decomposed "abć" is a word, as the precomposed one is). Null when
     * there is none.
     */
    private function verseLetterRunAt(int $pos): ?string
    {
        if (preg_match('/\G[a-z]+/', $this->input, $m, 0, $pos) !== 1) {
            return null;
        }
        $run = $m[0];
        $end = $pos + strlen($run);
        if ($end < $this->length && preg_match('/\G[\p{L}\p{M}]/u', $this->input, $mark, 0, $end) === 1) {
            return null;
        }
        for ($i = 1, $n = strlen($run); $i < $n; $i++) {
            if (ord($run[$i]) !== ord($run[$i - 1]) + 1) {
                return null;
            }
        }
        return $run;
    }

    private function readAlternateChapter(): void
    {
        // We already consumed '(' — now read the number inside
        $startPos = $this->pos;
        $numStr   = '';

        while ($this->pos < $this->length && $this->isDigit($this->input[$this->pos])) {
            $numStr .= $this->input[$this->pos];
            $this->pos++;
        }

        if ($numStr !== '') {
            $this->tokens[] = new Token(TokenType::ALTERNATE_CHAPTER, $numStr, $startPos);
            $this->readChapterHalf();
        }

        // Consume closing parenthesis
        if ($this->pos < $this->length && $this->input[$this->pos] === ')') {
            $this->tokens[] = new Token(TokenType::CLOSE_PARENTHESIS, ')', $this->pos);
            $this->pos++;
        }
    }

    private function lastMeaningfulToken(): ?Token
    {
        for ($i = count($this->tokens) - 1; $i >= 0; $i--) {
            return $this->tokens[$i];
        }
        return null;
    }

    private function isDigit(string $ch): bool
    {
        return $ch >= '0' && $ch <= '9';
    }

    private function isLetterStart(int $pos): bool
    {
        // Use \G anchor at byte offset to match a single Unicode letter,
        // which correctly handles multibyte UTF-8 characters.
        return (bool) preg_match('/\G\p{L}/u', $this->input, matches: $m, offset: $pos);
    }
}
