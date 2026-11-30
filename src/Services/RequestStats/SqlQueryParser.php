<?php

declare(strict_types=1);

namespace BibleGet\Api\Services\RequestStats;

/**
 * Reads back the reference a logged SQL query asked for.
 *
 * The request log keeps the SQL SqlCompiler produced (and, for the imported v3
 * history, the older v3 shapes), not the reference the caller typed, so the
 * statistics recover book, chapters and verses from it. Every shape either
 * compiler emitted is understood:
 *
 *   book = 1 AND chapter = 3 AND verse = 4              (v3)
 *   book = 1 AND ( chapter = 3 AND verse >= 4 AND verse <= 6 )
 *   book = 1 AND ( chapter >= 3 AND verse >= 4 ) AND ( chapter <= 5 AND verse <= 2 )
 *   book = 1 AND ( ( chapter = 3 AND verse >= 4 ) OR ( chapter = 4 ) OR ( chapter = 5 AND verse <= 2 ) )
 *
 * followed by an optional text_tradition / verse_segment / verseorigin filter, an ORDER BY and a LIMIT,
 * which carry no reference. Anything else (a hand-made request, an injection attempt) returns null:
 * the caller counts those as unparsed instead of guessing.
 */
final class SqlQueryParser
{
    /** A range of chapters wider than this is not a Bible reference. */
    private const MAX_CHAPTERS = 200;

    private const HEAD = '/^SELECT \* FROM "?(\w+)"? WHERE book = (\d+)(?: AND (.*))?$/s';
    private const ATOM = '/^(chapter|verse) (=|>=|<=) (\d+)(?:-(\d+))?$/';

    public static function parse(string $sql): ?ParsedQuery
    {
        $sql = self::stripNonReferenceClauses(trim($sql));
        if (preg_match(self::HEAD, $sql, $m) !== 1 || ( $m[3] ?? '' ) === '') {
            return null;
        }
        $body = preg_replace('/\s+/', ' ', trim(str_replace(['(', ')'], ' ', $m[3])));
        if (!is_string($body) || $body === '') {
            return null;
        }
        $segments = [];
        $hasVerse = false;
        foreach (explode(' OR ', $body) as $term) {
            $parsed = self::parseTerm(trim($term));
            if ($parsed === null) {
                return null;
            }
            [$termSegments, $termHasVerse] = $parsed;
            $segments                      = [...$segments, ...$termSegments];
            $hasVerse                      = $hasVerse || $termHasVerse;
        }
        return new ParsedQuery(strtoupper($m[1]), (int) $m[2], $segments, $hasVerse);
    }

    private static function stripNonReferenceClauses(string $sql): string
    {
        $sql = preg_replace('/\s+LIMIT \d+$/', '', $sql) ?? $sql;
        $sql = preg_replace('/\s+ORDER BY [\w, ]+$/', '', $sql) ?? $sql;
        $sql = preg_replace("/ AND (?:text_tradition|verseorigin) = '[A-Z]+'/", '', $sql) ?? $sql;
        return preg_replace('/ AND verse_segment IS NULL/', '', $sql) ?? $sql;
    }

    /**
     * One OR-term: its bounds, then its segments.
     *
     * @return array{0: list<array{0: int, 1: ?int, 2: ?int}>, 1: bool}|null
     */
    private static function parseTerm(string $term): ?array
    {
        $bounds = self::termBounds($term);
        if ($bounds === null) {
            return null;
        }
        [$chapter, $verse] = $bounds;
        if ($chapter['='] !== null) {
            if ($chapter['>='] !== null || $chapter['<='] !== null) {
                return null;
            }
            $first = $last = $chapter['='];
        } elseif ($chapter['>='] !== null && $chapter['<='] !== null) {
            [$first, $last] = [$chapter['>='], $chapter['<=']];
        } else {
            return null;
        }
        if ($last < $first || $last - $first > self::MAX_CHAPTERS) {
            return null;
        }
        $hasVerse   = $verse['='] !== null || $verse['>='] !== null || $verse['<='] !== null;
        $firstVerse = $verse['='] ?? $verse['>='];
        $lastVerse  = $verse['='] ?? $verse['<='];

        return [self::segments($first, $last, $firstVerse, $lastVerse), $hasVerse];
    }

    /**
     * A span across chapters runs from (first, firstVerse) to (last, lastVerse); inside one chapter it is a plain range.
     *
     * @return list<array{0: int, 1: ?int, 2: ?int}>
     */
    private static function segments(int $first, int $last, ?int $firstVerse, ?int $lastVerse): array
    {
        if ($first === $last) {
            return [[$first, $firstVerse, $lastVerse]];
        }
        $segments = [[$first, $firstVerse, null]];
        for ($c = $first + 1; $c < $last; $c++) {
            $segments[] = [$c, null, null];
        }
        $segments[] = [$last, null, $lastVerse];
        return $segments;
    }

    /**
     * The chapter and verse comparisons of one term, by operator.
     *
     * @return array{0: array<string, ?int>, 1: array<string, ?int>}|null
     */
    private static function termBounds(string $term): ?array
    {
        $chapter = ['=' => null, '>=' => null, '<=' => null];
        $verse   = ['=' => null, '>=' => null, '<=' => null];
        foreach (explode(' AND ', $term) as $atom) {
            if (preg_match(self::ATOM, trim($atom), $m) !== 1) {
                return null;
            }
            $range = ( $m[4] ?? '' ) !== '';
            if ($m[1] === 'chapter' ? $range : ( $range && $m[2] !== '=' )) {
                return null;
            }
            if ($range) { // "verse = 7-9" is how some v3 callers wrote a range
                [$verse['>='], $verse['<=']] = [(int) $m[3], (int) $m[4]];
                continue;
            }
            if ($m[1] === 'chapter') {
                $chapter[$m[2]] = (int) $m[3];
            } else {
                $verse[$m[2]] = (int) $m[3];
            }
        }
        return [$chapter, $verse];
    }
}
