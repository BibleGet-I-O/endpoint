-- 079: the search language of editions whose language is an ISO 639-1 code.
--
-- Migration 002 set versions_available.ts_language by comparing `language` with names ("English", "italiano"), but the
-- editions have codes ("en", "it"). They all kept 'simple', so /search/keyword and the keyword leg of /search/hybrid
-- matched whole words only ("create" did not find "created"), and accepted editions of different languages together.
--
-- Sets ts_language from the code or the name, then, for each edition it changes, rebuilds what depends on it: the
-- full-text index (as 043 did: it must be on the configuration that the query uses) and the words that
-- /search/suggest lists (058: the stop words of the language are not searchable). A language that PostgreSQL has no
-- stemmer for, such as Latin, keeps 'simple'. Idempotent.
--
-- Run by Doctrine (src/Migrations/Version079SearchLanguageFromCode.php): no BEGIN/COMMIT.

DO $mig$
DECLARE
    rec     RECORD;
    edition TEXT;
    rebuilt TEXT[] := '{}';
BEGIN
    FOR rec IN
        SELECT v.sigla, v.type, l.config
          FROM versions_available v
          JOIN (VALUES
                ('english',    ARRAY['en', 'english']),
                ('french',     ARRAY['fr', 'french', 'français']),
                ('italian',    ARRAY['it', 'italian', 'italiano']),
                ('german',     ARRAY['de', 'german', 'deutsch']),
                ('spanish',    ARRAY['es', 'spanish', 'español']),
                ('portuguese', ARRAY['pt', 'portuguese', 'português']),
                ('romanian',   ARRAY['ro', 'romanian', 'română']),
                ('hungarian',  ARRAY['hu', 'hungarian', 'magyar']),
                ('finnish',    ARRAY['fi', 'finnish']),
                ('dutch',      ARRAY['nl', 'dutch']),
                ('danish',     ARRAY['da', 'danish']),
                ('norwegian',  ARRAY['no', 'nb', 'nn', 'norwegian']),
                ('swedish',    ARRAY['sv', 'swedish']),
                ('russian',    ARRAY['ru', 'russian']),
                ('turkish',    ARRAY['tr', 'turkish'])
               ) AS l (config, names) ON lower(trim(v.language)) = ANY (l.names)
         WHERE v.ts_language IS DISTINCT FROM l.config
         ORDER BY v.sigla
    LOOP
        UPDATE versions_available SET ts_language = rec.config WHERE sigla = rec.sigla;
        CONTINUE WHEN to_regclass(format('public.%I', rec.sigla)) IS NULL;
        EXECUTE format('DROP INDEX IF EXISTS public.%I', rec.sigla || '_text_plain_fts_079');
        EXECUTE format('CREATE INDEX %I ON public.%I USING gin (to_tsvector(%L::regconfig, text_plain))',
                       rec.sigla || '_text_plain_fts_079', rec.sigla, 'bibleget_' || rec.config);
        IF rec.type = 'BIBLE' THEN
            PERFORM refresh_search_vocabulary(rec.sigla);
        END IF;
        rebuilt := rebuilt || rec.sigla::text;
    END LOOP;

    -- Last, because dropping an index blocks the edition's readers until the transaction ends (as in 043).
    FOREACH edition IN ARRAY rebuilt LOOP
        EXECUTE format('DROP INDEX IF EXISTS public.%I', edition || '_text_plain_fts');
        EXECUTE format('ALTER INDEX public.%I RENAME TO %I', edition || '_text_plain_fts_079', edition || '_text_plain_fts');
    END LOOP;
END
$mig$;
