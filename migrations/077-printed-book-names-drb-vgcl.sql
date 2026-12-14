-- 077: the Douay-Rheims (DRB) and the Clementine Vulgate (VGCL) name their books as they are printed, in "DRB_idx" and
-- "VGCL_idx" (fullname, abbrev).
--
-- Both indexes held modern names: DRB the NABRE's English ("1 Samuel", "Ezra", "Revelation"), VGCL the Nova Vulgata's
-- Latin ("I Samuelis", "Esdrae"). Both editions print the Vulgate's names, whose numbers are shifted: their 1-2 Kings
-- are 1-2 Samuel, their 3-4 Kings are 1-2 Kings, their 1-2 Esdras are Ezra and Nehemiah. book_names=edition reads a
-- book name first as the requested edition names its books, so with the modern names it could never read "3 Kings",
-- and "1 Kings" with DRB meant 1 Kings, not DRB's 1 Kings (1 Samuel). Without book_names=edition nothing changes: a
-- name means what the shared names say (biblebooks_fullname, biblebooks_abbr), where "1 Kings" and "I Regum" are
-- always book 11. Quote and search results carry these names (book, bookabbrev), as /metadata/versionindex does.
--
-- Sources:
--   DRB names: drbo.org's book list (https://www.drbo.org/index.htm), the Challoner text DRB was checked against
--   (migration 042), without its asterisks; 26 is its heading "Canticle of Canticles", 51 "Acts of the Apostles".
--   DRB abbreviations: the Catholic Encyclopedia (1913), which uses these Douay forms in its citations (Gen., Ex.,
--   Jos., I Par., I Esd., II Esd., Tob., Esth., I Mach., Eccles., Wis., Ecclus., Is., Ezech., Os., Mich., Soph., Agg.,
--   Zach., Apoc., ...), written as the index writes them: arabic numerals, no dots. It abbreviates no book of Kings,
--   Judges, Judith, Ruth, Canticles, Baruch, Abdias, Jonas, Nahum, Philemon or Jude: for these, "1Kgs".."4Kgs",
--   "Judg", "Jdt", "Ruth", "Cant", "Bar", "Abd", "Jon", "Nah", "Philem", "Jude".
--   VGCL names: the Clementine Vulgate Project's book list (vulsearch.sourceforge.net), the source of the VGCL text,
--   in its spelling (j, æ, ë), with the ordinal first, as the index wrote it ("I Regum", not the list's "Regum I"),
--   so that "I Regum" reads as the edition's I Regum (1 Samuel), and not, falling through to the shared names, as
--   III Regum. The printed headings agree (Hetzenauer 1914; the 1592 Vatican printing): "Liber primus Samuelis, quem
--   nos primum Regum dicimus", "Liber Regum tertius", "Liber Nehemiæ, qui et Esdræ secundus dicitur".
--   VGCL abbreviations: the project's own, its file names (1Rg .. 4Rg, 1Par, Esr, Apc, ...).
--
-- The test fixture holds only some of these books: each row is updated if it is there. Afterwards no two books of
-- one edition may share a name or an abbreviation (compared without spaces, case-insensitively), or the edition's
-- names would not read back to its books.
--
-- Run by Doctrine (src/Migrations/Version077PrintedBookNamesDrbVgcl.php): no BEGIN/COMMIT.

UPDATE "DRB_idx" AS i SET fullname = v.fullname, abbrev = v.abbrev
FROM (VALUES
    (1, 'Genesis', 'Gen'), (2, 'Exodus', 'Ex'), (3, 'Leviticus', 'Lev'), (4, 'Numbers', 'Num'),
    (5, 'Deuteronomy', 'Deut'), (6, 'Josue', 'Jos'), (7, 'Judges', 'Judg'), (8, 'Ruth', 'Ruth'),
    (9, '1 Kings', '1Kgs'), (10, '2 Kings', '2Kgs'), (11, '3 Kings', '3Kgs'), (12, '4 Kings', '4Kgs'),
    (13, '1 Paralipomenon', '1Par'), (14, '2 Paralipomenon', '2Par'), (15, '1 Esdras', '1Esd'),
    (16, '2 Esdras', '2Esd'), (17, 'Tobias', 'Tob'), (18, 'Judith', 'Jdt'), (19, 'Esther', 'Esth'),
    (20, '1 Machabees', '1Mach'), (21, '2 Machabees', '2Mach'), (22, 'Job', 'Job'), (23, 'Psalms', 'Ps'),
    (24, 'Proverbs', 'Prov'), (25, 'Ecclesiastes', 'Eccles'), (26, 'Canticle of Canticles', 'Cant'),
    (27, 'Wisdom', 'Wis'), (28, 'Ecclesiasticus', 'Ecclus'), (29, 'Isaias', 'Is'), (30, 'Jeremias', 'Jer'),
    (31, 'Lamentations', 'Lam'), (32, 'Baruch', 'Bar'), (33, 'Ezechiel', 'Ezech'), (34, 'Daniel', 'Dan'),
    (35, 'Osee', 'Os'), (36, 'Joel', 'Joel'), (37, 'Amos', 'Amos'), (38, 'Abdias', 'Abd'), (39, 'Jonas', 'Jon'),
    (40, 'Micheas', 'Mich'), (41, 'Nahum', 'Nah'), (42, 'Habacuc', 'Hab'), (43, 'Sophonias', 'Soph'),
    (44, 'Aggeus', 'Agg'), (45, 'Zacharias', 'Zach'), (46, 'Malachias', 'Mal'),
    (47, 'Matthew', 'Matt'), (48, 'Mark', 'Mark'), (49, 'Luke', 'Luke'), (50, 'John', 'John'),
    (51, 'Acts of the Apostles', 'Acts'), (52, 'Romans', 'Rom'), (53, '1 Corinthians', '1Cor'),
    (54, '2 Corinthians', '2Cor'), (55, 'Galatians', 'Gal'), (56, 'Ephesians', 'Eph'), (57, 'Philippians', 'Phil'),
    (58, 'Colossians', 'Col'), (59, '1 Thessalonians', '1Thess'), (60, '2 Thessalonians', '2Thess'),
    (61, '1 Timothy', '1Tim'), (62, '2 Timothy', '2Tim'), (63, 'Titus', 'Tit'), (64, 'Philemon', 'Philem'),
    (65, 'Hebrews', 'Heb'), (66, 'James', 'James'), (67, '1 Peter', '1Pet'), (68, '2 Peter', '2Pet'),
    (69, '1 John', '1John'), (70, '2 John', '2John'), (71, '3 John', '3John'), (72, 'Jude', 'Jude'),
    (73, 'Apocalypse', 'Apoc')
) AS v(book, fullname, abbrev)
WHERE i.book = v.book;

UPDATE "VGCL_idx" AS i SET fullname = v.fullname, abbrev = v.abbrev
FROM (VALUES
    (1, 'Genesis', 'Gn'), (2, 'Exodus', 'Ex'), (3, 'Leviticus', 'Lv'), (4, 'Numeri', 'Nm'),
    (5, 'Deuteronomium', 'Dt'), (6, 'Josue', 'Jos'), (7, 'Judicum', 'Jdc'), (8, 'Ruth', 'Rt'),
    (9, 'I Regum', '1Rg'), (10, 'II Regum', '2Rg'), (11, 'III Regum', '3Rg'), (12, 'IV Regum', '4Rg'),
    (13, 'I Paralipomenon', '1Par'), (14, 'II Paralipomenon', '2Par'), (15, 'Esdræ', 'Esr'), (16, 'Nehemiæ', 'Neh'),
    (17, 'Tobiæ', 'Tob'), (18, 'Judith', 'Jdt'), (19, 'Esther', 'Est'), (20, 'I Machabæorum', '1Mcc'),
    (21, 'II Machabæorum', '2Mcc'), (22, 'Job', 'Job'), (23, 'Psalmi', 'Ps'), (24, 'Proverbia', 'Pr'),
    (25, 'Ecclesiastes', 'Ecl'), (26, 'Canticum Canticorum', 'Ct'), (27, 'Sapientia', 'Sap'),
    (28, 'Ecclesiasticus', 'Sir'), (29, 'Isaias', 'Is'), (30, 'Jeremias', 'Jr'), (31, 'Lamentationes', 'Lam'),
    (32, 'Baruch', 'Bar'), (33, 'Ezechiel', 'Ez'), (34, 'Daniel', 'Dn'), (35, 'Osee', 'Os'), (36, 'Joël', 'Joel'),
    (37, 'Amos', 'Am'), (38, 'Abdias', 'Abd'), (39, 'Jonas', 'Jon'), (40, 'Michæa', 'Mch'), (41, 'Nahum', 'Nah'),
    (42, 'Habacuc', 'Hab'), (43, 'Sophonias', 'Soph'), (44, 'Aggæus', 'Agg'), (45, 'Zacharias', 'Zach'),
    (46, 'Malachias', 'Mal'), (47, 'Matthæus', 'Mt'), (48, 'Marcus', 'Mc'), (49, 'Lucas', 'Lc'),
    (50, 'Joannes', 'Jo'), (51, 'Actus Apostolorum', 'Act'), (52, 'ad Romanos', 'Rom'),
    (53, 'I ad Corinthios', '1Cor'), (54, 'II ad Corinthios', '2Cor'), (55, 'ad Galatas', 'Gal'),
    (56, 'ad Ephesios', 'Eph'), (57, 'ad Philippenses', 'Phlp'), (58, 'ad Colossenses', 'Col'),
    (59, 'I ad Thessalonicenses', '1Thes'), (60, 'II ad Thessalonicenses', '2Thes'), (61, 'I ad Timotheum', '1Tim'),
    (62, 'II ad Timotheum', '2Tim'), (63, 'ad Titum', 'Tit'), (64, 'ad Philemonem', 'Phlm'), (65, 'ad Hebræos', 'Hbr'),
    (66, 'Jacobi', 'Jac'), (67, 'I Petri', '1Ptr'), (68, 'II Petri', '2Ptr'), (69, 'I Joannis', '1Jo'),
    (70, 'II Joannis', '2Jo'), (71, 'III Joannis', '3Jo'), (72, 'Judæ', 'Jud'), (73, 'Apocalypsis', 'Apc')
) AS v(book, fullname, abbrev)
WHERE i.book = v.book;

DO $mig$
DECLARE
    tbl  TEXT;
    dup  TEXT;
BEGIN
    FOREACH tbl IN ARRAY ARRAY['DRB_idx', 'VGCL_idx'] LOOP
        EXECUTE format(
            'SELECT string_agg(token, '', '') FROM (
                 SELECT lower(replace(name, '' '', '''')) AS token
                   FROM (SELECT book, fullname AS name FROM %1$I UNION SELECT book, abbrev FROM %1$I) AS n
                  GROUP BY 1 HAVING count(DISTINCT book) > 1
             ) AS d',
            tbl
        ) INTO dup;
        IF dup IS NOT NULL THEN
            RAISE EXCEPTION '077: in %, more than one book is named %', tbl, dup;
        END IF;
    END LOOP;
END
$mig$;
