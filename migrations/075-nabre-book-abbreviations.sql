-- 075: the New American Bible's own abbreviations for Proverbs (24) "Prv", Zephaniah (43) "Zep" and Titus (63) "Ti",
-- in biblebooks_abbr ENGLISH.
--
-- A book name means what the shared names say unless the request asks for book_names=edition; NABRE prints these
-- three, and its answers return them as bookabbrev, but the shared names held only "Prov | Pr", "Zeph" and "Tt", so a
-- client quoting NABRE's abbreviation back got no book. Each was checked against every token of both tables, in every
-- language, compared without spaces, case or accents: no book holds it. NABRE's other abbreviations that the shared
-- names lack belong there to another book ("Hb" is Hebrews; CEI2008 and Luzzi's "Gn" for Jonah is Genesis) and stay
-- reachable only through book_names=edition.
-- tests/Integration/Pipeline/BibleBooksIntegrityTest guards that no stored token resolves to another book;
-- LocalizedBookAbbreviationsTest pins them.
--
-- Appended only when the cell does not hold it yet (compared without spaces, case-insensitively), so rerunning
-- changes nothing.
--
-- Run by Doctrine (src/Migrations/Version075NabreBookAbbreviations.php): no BEGIN/COMMIT.

DO $mig$
DECLARE
    r       RECORD;
    token   TEXT;
    cell    TEXT;
    have    TEXT[];
BEGIN
    FOR r IN
        SELECT * FROM (VALUES
            ('biblebooks_abbr', 'ENGLISH', 24, 'Prv'),
            ('biblebooks_abbr', 'ENGLISH', 43, 'Zep'),
            ('biblebooks_abbr', 'ENGLISH', 63, 'Ti')
        ) AS t(tbl, lang, book, tokens)
    LOOP
        EXECUTE format('SELECT %I FROM %I WHERE "BOOK" = $1', r.lang, r.tbl) INTO cell USING r.book;
        IF cell IS NULL THEN
            RAISE EXCEPTION '075: % has no % cell for book %', r.tbl, r.lang, r.book;
        END IF;
        FOREACH token IN ARRAY string_to_array(r.tokens, ' | ') LOOP
            SELECT array_agg(lower(replace(x, ' ', ''))) INTO have
              FROM unnest(string_to_array(cell, ' | ')) AS x;
            IF NOT lower(replace(token, ' ', '')) = ANY (coalesce(have, '{}')) THEN
                cell := CASE WHEN cell = '' THEN token ELSE cell || ' | ' || token END;
            END IF;
        END LOOP;
        EXECUTE format('UPDATE %I SET %I = $1 WHERE "BOOK" = $2', r.tbl, r.lang) USING cell, r.book;
    END LOOP;
END
$mig$;
