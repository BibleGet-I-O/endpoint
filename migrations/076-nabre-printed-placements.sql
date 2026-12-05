-- 076: three more NABRE verses printed under another chapter's heading (placement columns from 044; the first four
-- cases are in 045).
--
-- A scan of every verse element in the publisher's SCML (the private NABRE-source repo) for one that comes after the
-- heading of a chapter other than its own finds six: the three 045 records (Job 10:1, Wis 12:1, John 7:53) and
--   Nm 25:19  "After the plague", printed under CHAPTER 26, opening its first paragraph ("The Second Census."), before
--             26:1 "the LORD said to Moses ..." which completes the sentence;
--   Tb 6:1    "Then she stopped weeping.", printed at the end of chapter 5, before "IV. TOBIAH'S JOURNEY TO MEDIA"
--             and CHAPTER 6;
--   Dn 11:1   "and in the first year of Darius the Mede ...", printed at the end of chapter 10.
-- (Esther's other hits are under the unnumbered "(CHAPTER 3)" / "(CHAPTER 8)" headings of its Greek additions: no
-- chapter of their own.)
-- Each row keeps its identity and reading order (sort_order already puts it where it is printed) and records the
-- chapter it is printed under. Unlike the 045 cases, the edition prints these with their bare number ("19", "1",
-- "1"), so verse_label stays NULL (044: NULL = the number); the reader prefixes the chapter, as for any verse
-- printed under another chapter.
--
-- printed_chapter is part of a row's identity (046), so the titles and citations that point at these rows follow:
-- book_outline's two titles on Nm 25:19 (069) and the NABRE introductions' citations of Nm 25:19 and Tb 6:1 (071).
-- Their private data halves (NABRE-source/migrations/069-nabre-outline.sql, 071-nabre-introductions.sql) carry the
-- same change. No note is anchored on or cites these verses.
--
-- Rows are found by key and md5(text). A database without NABRE's placement columns (the test database) has
-- nothing to move. Idempotent.
--
-- Run by Doctrine (src/Migrations/Version076NabrePrintedPlacements.php): no BEGIN/COMMIT.

-- Every citation start of book:chapter:verse (any segment) whose printed_chapter is null, given `pc`; the rest of the
-- document, the start's other keys included, as it was.
CREATE OR REPLACE FUNCTION pg_temp.place_076(j jsonb, b int, c int, v int, pc int) RETURNS jsonb LANGUAGE plpgsql AS $fn$
DECLARE
    out jsonb;
    k   text;
    x   jsonb;
BEGIN
    IF jsonb_typeof(j) = 'array' THEN
        SELECT coalesce(jsonb_agg(pg_temp.place_076(e, b, c, v, pc) ORDER BY i), '[]'::jsonb) INTO out
          FROM jsonb_array_elements(j) WITH ORDINALITY AS t (e, i);
        RETURN out;
    END IF;
    IF jsonb_typeof(j) <> 'object' THEN
        RETURN j;
    END IF;
    out := '{}'::jsonb;
    FOR k, x IN SELECT key, value FROM jsonb_each(j) LOOP
        IF k = 'start' AND jsonb_typeof(x) = 'object' AND x->'book' = to_jsonb(b) AND x->'chapter' = to_jsonb(c)
           AND x->'verse' = to_jsonb(v) AND x->'printed_chapter' = 'null'::jsonb THEN
            x := jsonb_set(x, '{printed_chapter}', to_jsonb(pc));
        ELSE
            x := pg_temp.place_076(x, b, c, v, pc);
        END IF;
        out := out || jsonb_build_object(k, x);
    END LOOP;
    RETURN out;
END
$fn$;

DO $mig$
DECLARE
    p RECORD;
    n INT;
BEGIN
    IF (SELECT count(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'NABRE'
          AND column_name = 'printed_chapter') = 0 THEN
        RAISE NOTICE 'NABRE: no placement columns, nothing to move';
        RETURN;
    END IF;

    FOR p IN SELECT * FROM (VALUES
        (4,  25, 19, 26, '61e541a2c1ae43b2b1620557dadf1bba'),
        (17,  6,  1,  5, 'c3b9c9f8fd4cf24e803b5b28402f8e91'),
        (34, 11,  1, 10, '9fe35458abe9ce82129aade86226b4da')
    ) AS t (book, chapter, verse, printed, digest) LOOP
        UPDATE "NABRE" SET printed_chapter = p.printed
         WHERE book = p.book AND chapter = p.chapter AND verse = p.verse AND printed_chapter IS NULL
           AND verse_label IS NULL AND md5(text) = p.digest;
        SELECT count(*) INTO n FROM "NABRE"
         WHERE book = p.book AND chapter = p.chapter AND verse = p.verse AND printed_chapter = p.printed
           AND verse_label IS NULL AND md5(text) = p.digest;
        IF n <> 1 THEN
            RAISE EXCEPTION 'NABRE %:%:% is not stored as expected (printed under chapter %, its text md5 %)',
                p.book, p.chapter, p.verse, p.printed, p.digest;
        END IF;
        IF (SELECT count(*) FROM "NABRE" WHERE book = p.book AND chapter = p.chapter AND verse = p.verse) <> 1 THEN
            RAISE EXCEPTION 'NABRE %:%:%: more than one row', p.book, p.chapter, p.verse;
        END IF;

        UPDATE book_outline SET printed_chapter = p.printed
         WHERE edition = 'NABRE' AND book = p.book AND chapter = p.chapter AND verse = p.verse AND printed_chapter IS NULL;
        UPDATE book_introduction
           SET blocks = pg_temp.place_076(blocks, p.book, p.chapter, p.verse, p.printed)
         WHERE edition = 'NABRE' AND jsonb_path_exists(blocks, 'strict $.**.start ? (@.book == $b && @.chapter == $c && @.verse == $v && @.printed_chapter == null)',
                                                       jsonb_build_object('b', p.book, 'c', p.chapter, 'v', p.verse));
    END LOOP;

    IF EXISTS (SELECT 1 FROM book_outline o WHERE o.edition = 'NABRE'
                 AND (o.book, o.chapter, o.verse) IN ((4, 25, 19), (17, 6, 1), (34, 11, 1)) AND o.printed_chapter IS NULL)
       OR EXISTS (SELECT 1 FROM book_introduction i WHERE i.edition = 'NABRE'
                 AND jsonb_path_exists(i.blocks, 'strict $.**.start ? (((@.book == 4 && @.chapter == 25 && @.verse == 19) || (@.book == 17 && @.chapter == 6 && @.verse == 1) || (@.book == 34 && @.chapter == 11 && @.verse == 1)) && @.printed_chapter == null)')) THEN
        RAISE EXCEPTION 'NABRE: a title or citation still points at a moved verse without its printed chapter';
    END IF;
END
$mig$;

DROP FUNCTION pg_temp.place_076(jsonb, int, int, int, int);
