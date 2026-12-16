# Changelog

All notable changes to the BibleGet I/O endpoint are recorded here.
Entries are grouped by the development branch they landed on. Format
loosely follows Keep-a-Changelog: each release lists Added / Changed /
Deprecated / Fixed / Removed / Security where applicable.

## Unreleased (`development`)

### Fixed: keyword search finds the other forms of a word (migration 079)

- `/search/keyword` (`match=fulltext` and `boolean`) and the keyword leg of `/search/hybrid` matched whole words only:
  in NABRE "create" found 8 verses and none of the 62 with "created". Migration 002 chose each edition's search
  language by the name of its language ("English"), but the editions have codes ("en"), so all were left without one.
- **Migration 079** sets `ts_language` from the code or the name, and rebuilds the full-text index and the
  `/search/suggest` words of each edition it changes. Latin keeps `simple`: PostgreSQL has no Latin stemmer.
- As documented, common words of the language ("these", "with") are no longer searchable on their own or suggested, and
  editions with different search languages in one keyword or hybrid request (`NABRE,CEI2008`) are refused (422). Both
  were accepted until now because every edition had the same setting. `match=exact` still finds common words.
- A keyword search with only common words is a 422 that says so, instead of an empty result; so is `/search/hybrid`
  with `semantic_weight=0`. Beside other words they are ignored.

### Added: plugin installations per plugin in `/statistics` (migration 078)

- `community.installations_by_plugin` gives the installations seen in the last 30 days per plugin, most first. A plugin
  with an active client key is listed even with no installation. `installations_active_30d` is still their total.
- **Migration 078** adds `applications.is_internal` for the project's own tools (the live test suite, Claude Code's
  development key). `community.applications` no longer counts them. Unlike `is_system`, it does not lift rate limits.

### Added: lettered psalm numbers, as liturgical books print them (#303)

- `/quote` reads the half of a psalm that lectionaries name by a letter, with or without a space and in either
  position of a two-number citation: `Sal 113B (115), 3-4`, `Ps 113 B, 3-4. 5-6` (*Ordo Lectionum Missae*),
  `Ps 147 (147B), 12-13` (AELF), `Psalm 115 (113B)`. 9A and 9B are Hebrew 9 and 10, 113A and 113B Hebrew 114 and
  115, 147A and 147B Hebrew 147:1-11 and 147:12-20; the verses are the Hebrew psalm's, so `113B,3` is Hebrew 115:3
  (VGCL 113:11). A whole half of 147 is its verses (`Ps147B` is 147:12-20). The letter names the same psalm in both
  numberings, so `numbering=edition` reads it the same way (a range's unlettered end keeps the edition's own number:
  `Ps9B,3-22,1` runs to VGCL 22:1). A range may run from one half to the other (`Ps113A,1-113B,3`). Any other letter,
  or A/B on any other psalm or book (`Ps9C`, `Ps21B`), a second number that is neither the half's Hebrew nor its
  Vulgate number (`113B (114)`), a letter on both numbers (`9A (9C)`), or a verse outside the half named (`9A,25`,
  `147A,15`) is an error that names the reference. Before, the letter was a notation error, and clients had to
  drop it and send the Hebrew number.

### Fixed: DRB and VGCL name their books as they are printed (migration 077)

- **Migration 077** gives `"DRB_idx"` and `"VGCL_idx"` the names and abbreviations their editions print. DRB held the
  NABRE's English names (`1 Samuel`, `Ezra`, `Revelation`), VGCL the Nova Vulgata's (`I Samuelis`, `Esdrae`); both
  print the Vulgate's names, whose numbers are shifted: their 1-2 Kings are 1-2 Samuel, 3-4 Kings are 1-2 Kings, 1-2
  Esdras are Ezra and Nehemiah. DRB now follows drbo.org (`1 Kings`, `3 Kings`, `1 Paralipomenon`, `Tobias`,
  `Isaias`, `Apocalypse`; abbreviations in the Catholic Encyclopedia's forms, `1Kgs`, `1Par`, `Ecclus`, `Apoc`), VGCL
  the Clementine Vulgate Project (`I Regum`, `III Regum`, `Esdræ`, `Nehemiæ`, `Psalmi`; its abbreviations, `1Rg`,
  `3Rg`, `Esr`, `Apc`). With `book_names=edition`, `1 Kings` in DRB and `I Regum` in VGCL are now 1 Samuel and
  `3 Kings` / `III Regum` 1 Kings, as the editions print them; before, `book_names=edition` could not read them. By
  the shared names (the default) nothing changes: `1 Kings` and `I Regum` are always 1 Kings.
- Quote and search answers in DRB and VGCL carry the new names (`book`, `bookabbrev`), as `/metadata/versionindex`
  does. The website's reader builds its URLs from these names, so a DRB or VGCL book's URL changes with it.
- The migration fails if two books of one edition would share a name or an abbreviation. `PrintedBookNamesTest`
  pins the shifted names both ways.
- `/search/similar` reads a `reference` whose book name has accents or letters beyond ASCII (`Esdræ1:1`, `Giosuè1:1`),
  and matches an edition's names whatever their case (`ESDRÆ`); it took only `[A-Za-z]` names before.

### Changed: the two citation notations are called colon notation and comma notation

- The human-readable names of the notations change: "English notation" is now **colon notation** (`Jn 3:16,18`:
  colon between chapter and verse, comma between verses), "European" or "International notation" is now **comma
  notation** (`Jn 3,16.18`: comma between chapter and verse, dot between verses). The `/quote` error for a mixed
  notation now reads "Mixed notations have been detected, please use either colon notation (Jn 3:16) or comma
  notation (Jn 3,16)."; `openapi.json` and the README describe the notations by the new names, and the README links
  to the wiki page [Citation Notation](https://github.com/BibleGet-I-O/endpoint/wiki/Citation-Notation).
- The API's values do not change: `detectedNotation` is still `ENGLISH`, `EUROPEAN` or `MIXED`.

### Changed: migration 049 applied to staging; the request log archived before the first purge

- **Migration 049** (personal columns of the request log emptied, `*_ip_when` indexes dropped) moves from
  `docs/future-migrations/` into `migrations/`: it was applied to staging by hand on 2026-12-05 (no
  personal value is left in any `requests_log*` table; `VACUUM FULL` brought them from 984 MB to 343 MB). It
  is still to be applied to the production copy of the database before go-live.
- Before that, and before the statistics cron's first purge (2027-01-01, which deletes the request log of
  2014-2025 on staging, the only copy left: v3's MariaDB keeps none of it), the log of 2014 to November 2026
  was archived off-server on the backup host (`/uploads/bibleget-archive/`), as a restorable SQL file with the
  personal columns emptied and `DOMAIN` emptied where it was an IP address: 940,213 rows, checked by a test
  restore. It keeps the raw rows of those months (time, query, origin, `APP_ID`, `DOMAIN`, `PLUGINVERSION`)
  for a statistic the distiller does not compute yet. `RequestStatsDistiller` itself cannot replay them: it skips
  the months the v3 import owns, and it classifies a row by its credential, which v3 rows lack (each would be
  `anonymous`, with no domain), so it would not reproduce the imported client and probe breakdowns. Such a
  statistic needs its own script that reads v3's columns.

### Fixed: NABRE Nm 25:19, Tb 6:1 and Dn 11:1 printed where the edition prints them

- **Migration 076** records three more NABRE verses printed under another chapter's heading, found by scanning the
  publisher's SCML for every verse that follows a heading other than its own chapter's: Nm 25:19 opens chapter 26,
  Tb 6:1 closes chapter 5, Dn 11:1 closes chapter 10. Each row keeps its identity and gets `printed_chapter` (26, 5,
  10); NABRE prints their bare number, so `verse_label` stays empty. The outline titles on Nm 25:19 and the
  introductions' citations of Nm 25:19 and Tb 6:1 carry the printed chapter too. The scan found no other case besides
  045's Job 10:1, Wis 12:1 and John 7:53.

### Added: `book_names=edition`, a book named as the requested edition names it

- **`book_names`** (`/quote`, GET or POST): `shared` (the default) reads the book in `query` by the shared names of
  every language only, so a name always means the same book; `edition` reads it first as the requested editions name
  their books (each edition's own full name, then its abbreviation, ignoring case and spaces, as v3's QueryFormulator
  did), then by the shared names. Some editions give an abbreviation that the shared names give to another book:
  NABRE Habakkuk is `Hb` (Hebrews in the shared names), CEI2008 and Luzzi Jonah are `Gn` (Genesis). With `edition`
  they are that edition's book; without it, the shared book. With several editions, a name they give to different
  books is refused with an error naming each edition's book. The website's reader, which quotes each chapter by the
  edition's own abbreviation, sends `book_names=edition`.
- **Migration 075** adds NABRE's `Prv` (Proverbs), `Zep` (Zephaniah) and `Ti` (Titus) to the shared English
  abbreviations: no book in any language held them, and without them NABRE's own abbreviations for those books were no
  book at all (the reader answered 404).

### Added: request statistics distilled from the log, kept after the log is purged

- **Migration 074** adds `stats_*` tables: requests per month, source and application (`stats_requests_monthly`),
  per quarter hour (`stats_quarter_hourly`), hits per verse, year, edition, source and application
  (`stats_verse_yearly`), requests per registered domain (`stats_domains_yearly`), and per country for the imported
  v3 history (`stats_countries_monthly`). None holds a query, IP address, header or per-request row.
- **Sources**: `client` (a developer project or a plugin installation), `reader` (an `is_system` application: the
  website's own reader and read keys, which show whole chapters of every edition and so are not "quoting"),
  `anonymous` (no credential) and `probe` (uptime monitors, imported v3 history only). The verse rankings and request
  counts of `/statistics` leave out `reader` and `probe`. A verse counts when asked for by number (a single verse or a
  range), not as part of a whole chapter.
- **`RequestStatsDistiller`** distils each complete month once (`stats_state.last_month` moves in the month's own
  transaction) and then purges `requests_log__YYYY` rows older than 12 months (`REQUEST_LOG_RETENTION_MONTHS`), only
  in the months the statistics cover (from the first month distilled to the last, or the v3 import's): a month after
  the last distilled, or before the first (anonymous requests only, before the first credentialed one), is kept. A
  month is written in one REPEATABLE READ transaction under an advisory lock, so its totals agree with each other. `SqlQueryParser` reads the reference back from the logged SQL: every shape v3 and
  v4 emitted, and anything else (a hand-made request, an injection attempt) is counted as unparsed, not guessed.
- **`bin/request-stats run`** is the server's monthly cron (deployed; `bin/.htaccess` denies `bin/` to the web, and
  `bin/doctrine-migrations` stays undeployed). **`POST /_ops/request-stats`** (deploy token, like `/_ops/migrate`)
  does the same over HTTP; `GET /_ops/request-stats/status` reports the last month.
- **`GET /statistics`** (an API key, like the other data routes) returns the aggregates for the website's statistics
  page: requests per month (and the reader's apart), requests per quarter hour over the seven days up to the latest
  quarter hour stored (months are distilled once complete, and only quarter hours with requests are stored, so how
  recent it is depends on the distillation and on traffic), the most quoted verses of all time and per year,
  editions, countries (v3 history) and the community's size. Documented in `openapi.json`.
- **`scripts/import-v3-stats.php`** loads the statistics distilled from v3's log into a v4 database, so the series
  continue across the cutover without importing v3's log itself (which holds IPs and geolocation). Run it before the
  first distillation of the months it covers: each month has one writer, so the distiller skips the months the import
  loaded (`stats_state.v3_last_month`), and the import refuses months the distiller has written. Yearly verse and
  domain rows add up across both.

### Fixed: CEI 2008 notes' citations and labels hidden in HTML comments

- **`notes_cei2008.py`** dropped every HTML comment, and bibbiaedu.it comments
  out some of its own links (and a few bare numbers, "v. 27"), so the site and
  our notes alike show a gap where the note on Is 42:19 cites Is 42:1, and
  four empty citations in the one on At 13:47. The importer now restores them
  as citations: 28 in 24 notes, all resolved.
- **Labels**: a commented label repeating the note's own at the start of the
  body is dropped, with the dash it left ("- Heading", 54 notes, whose heading
  now becomes the title); elsewhere it is restored, like the site's intact ones
  ("9,26 …" on a later line, 118; "4,15a …", 13). A range's end alone at a
  line's start ("-9,44 …", 112) starts at the note's first verse, with the
  letter the note prints it with ("1,15b"). 298 notes change; the data half
  (`CEI2008-bibbiaedu`) is regenerated, and its one hand correction these made
  unneeded is removed.

### Added: book introductions (`/metadata/introduction`, migration 071)

- **`GET /metadata/introduction?version=NABRE&book=10`**, for the `reader` key
  only: the book's introduction as printed (headings, paragraphs, outline items
  and table rows, with their citations resolved to verses) and the general
  introductions that cover it; `?id=pentateuch` gives one of those.
  `/metadata/outline` names the book's introduction to the `reader` key.
- **`book_introduction`** (migration `071`) ships empty;
  `scripts/introductions.py nabre` writes NABRE's private data half (71 books'
  introductions, one serving 1-2 Samuel and one 1-2 Kings, and 9 general ones).
  Verified misprints stay as printed and are noted (`sic`), as the Martyrology
  project records them; wrong link ids are corrected from a curated list.
- **`scripts/introductions.py cei2008`** writes CEI 2008's data half: its 73
  introductions from the bibbiaedu.it archive, with the site's inverted italics
  put right and the citations read from the text, since about one site link in
  five names the wrong book.

### Fixed: NABRE notes lost, misplaced or overwritten

- **`notes_nabre.py`** took a marker printed right after a run-in heading for
  one in the text: 206 notes at a chapter's opening were dropped (reported as
  "introduction"), and about 420 sat at the end of the verse before their
  heading. They are on the heading now.
- **Ids**: the publisher numbers Galatians' cross-references as Ephesians' and
  Hebrews' as Philemon's, so 28 ids were used twice and the second note replaced
  the first. Each note takes its own book's number; an id used twice now stops
  the import, and an unpaired marker or note is reported.
- **Obadiah's three headings** (migration `070`), missed by `029`.

### Added: titles with their levels (`/metadata/outline`, migration 069)

- **`GET /metadata/outline?version=NABRE&book=1`**: a book's titles in reading
  order, each with its level and verse. CEI 2008 prints headings in few books;
  elsewhere the titles of its commentary serve, for the `reader` key only.
- **`book_outline`** (migration `069`) ships empty; `scripts/outline.py` writes
  the private data halves for NABRE and CEI 2008.

### Fixed: garbled "œ" in the Vulgate

- **VGCL** stored the control character U+009C for "œ" (925 times in 879
  verses: "fœderis", "cœpit"), which also split those words for the search.
  Migration `068` restores it and refreshes the search vocabulary.

### Fixed: garbled ellipses in NABRE, and wrong citation links in the notes (#267)

- **Ellipses**: the SCML's Windows-1252 ellipsis was read as UTF-8, leaving
  U+FFFD in 12 NABRE verses (migration `067`) and in hundreds of notes
  (`notes_nabre.py` now decodes it; the data half is regenerated).
- **Citations**: both import scripts take `--citations`, a private TSV of
  citations checked by hand. NABRE: 39 unresolved ones, 31 now linked, 8 left as
  text (verses NABRE omits, or whose target cannot be determined). CEI 2008: 121
  corrections. bibbiaedu.it gives a bare "22,53" the last book named before it
  even where the note's own book is meant, so about 80 citations linked to the
  wrong passage; measures ("6,5 kg") were linked as verses. None is left
  unresolved, and a line of the file that matches nothing is reported.

### Added: citations into another edition (migration 066)

- **`note_ref.edition`** (migration `066`): a note's citation may point into
  another edition; NULL, as for every NABRE citation, means the note's own.
  CEI 2008's notes give the Nova Vulgata's readings of Sirach, Esther and Tobit
  at the Nova Vulgata's own numbers ("24,1a NVg (24,1b) aggiunge: ..."):
  `notes_cei2008.py --nvbse-dump` now resolves those 157 citations against
  NVBSE's verses. bibbiaedu.it links them as CEI verses, and 137 of them used to
  resolve to the CEI verse with the same number, the wrong passage.
- **`/v3/quote?footnotes=full`**: such a citation carries `edition` (`NVBSE`);
  the others are unchanged.

### Added: CEI 2008's notes (import script)

- **`scripts/notes_cei2008.py`** turns the bibbiaedu.it archive (private
  `CEI2008-bibbiaedu`) into the data half
  `CEI2008-bibbiaedu/migrations/064-cei2008-notes.sql`: 5,708 notes, each a
  footnote with no marker, anchored to the first verse of its range as a whole
  (the reader marks the verse number), the range's last verse recorded, Esther's
  on the Greek text. A leading bold line is the note's title (850 notes are
  only a title: the commentary's section headings). 5,829 citations link to
  their verse; 63 do not resolve (verses of Sirach's longer text that the table
  does not store, and links the site gives the wrong book) and are reported. HTML
  comments, some holding a commented-out link, are dropped first.
- **`scripts/notes_sql.py`**: the data half's SQL, now shared by
  `notes_nabre.py` (whose output is unchanged, byte for byte) and
  `notes_cei2008.py`; it writes the anchors' `last_*` columns when an edition
  records ranges.

### Added: notes in `/v3/quote` (`footnotes`)

- **`footnotes=none|markers|full`** on `/v3/quote` (footnotes design, Part 3).
  `markers`: each row gains `notes`, its markers (`{id, kind, marker, field,
  position}`, by field, then position, the verse as a whole first); `full`:
  also the top-level `notes`, each note's body and citations once, keyed by
  id (`{EDITION}:{source id}`). Only notes anchored to the verses returned,
  matched by verse identity. Without the parameter, or with `none`, the
  response is unchanged and the note tables are not read.
- **Reader key only, JSON only**: any credential but the `reader` scope gets
  403 ("Notes are available only with the BibleGet website's reader key"),
  and `return=xml|html` 400. Checked before the query runs.

### Added: Sirach's prologue as chapter 0 (#264)

- **`Sir 0` (or `Sir 0:1`, `Sir 0-1`, `Sir Prol`, `Sir Prologo`…) is Sirach's
  prologue**, one verse, in the editions that print it (migration `065`). No
  edition served it before: five had no row, and VGCL had it glued onto 1:1
  (one 1,708-character row headed "Prologus"); `065` splits VGCL's off, so
  1:1 is verse 1 again. The copyrighted editions' prologues (NABRE, CEI2008,
  NVBSE) come from private data halves calling `bibleget_insert_prologue()`;
  BLPD and DRB have none in our sources.
- **Chapter 0 is data-driven**: every `_idx` table has `prologue_verses`
  (0 = none), the validator accepts chapter 0 only where it is not 0 ("The
  book has no prologue (chapter 0) in the requested version X" otherwise),
  and `/metadata/versionindex` reports it as `prologue`. The tokenizer reads a
  word for the prologue after a book name (`Prol`, `Prologue`, `Prologo`,
  `Prologus`, `Prólogo`, `Prolog`) as chapter 0.
- After applying: embeddings for the new rows, and
  `refresh_search_vocabulary()` for each edition that got a prologue.

### Added: tables for the editions' notes (migration 064)

- **`note`, `note_anchor` and `note_ref`** (migration `064`), for the
  footnotes and cross-references of the printed editions (design:
  `docs/superpowers/specs/2026-11-23-footnotes-design.md`). A note's anchor
  keys its verse by identity (migration `046`'s columns) and places its
  marker in code points into `text` or a `title*` field, as
  `title_position` does; `field = 'chapter'` holds notes on a chapter
  heading (each psalm's introductory note), and a NULL position the verse as
  a whole. `note_ref` holds each passage a note cites, resolved to a stored
  verse, with the span of the body that prints it. The tables ship empty:
  the notes are copyrighted and come from private data halves, applied with
  psql after this migration. The API does not serve them yet.

### Fixed: NVBSE omitted verses as rows of their own (#230 follow-up)

- **The 33 verses the Nova Vulgata omits are rows with `omitted = true`**
  (migration `055`), as in the other editions since `045`. The Nova
  Vulgata prints their numbers in parentheses after the verse before
  ("(21)", "(10. 11)", "(16 17)", "( 6 )"); NVBSE kept that marker at the
  end of the verse before ("... gaudium dabit.(19)") and had no row, as
  `045` had decided for it alone. Now the marker leaves the text, and each
  verse gets a row with empty text (no embedding; the client shows the
  number with "[]" or the like). 1 Reg 15:6's "( 6 )" and Sir 29:15's
  "(16 17)" are among them. The rows are changed by the private archive's
  data half (`NVBSE-vatican/migrations/055-nvbse-omitted-verses.sql`,
  applied with psql FIRST); the public migration checks its md5 and that
  exactly the 33 empty rows are omitted, and recounts `NVBSE_idx` (the
  omitted verses count, as elsewhere). `054`'s check also accepts `055`'s
  result, for a database that gets both data halves before one deploy.
  Case `nvbse-omitted-verses` now expects the chapters whole. Re-embed
  NVBSE afterwards (the 31 verses that lost their marker).

### Fixed: NVBSE verses behind a bracketed number (#230)

- **Sir 1:20, Ez 40:15 and Act 24:8 are rows of their own** (migration
  `054`). vatican.va prints the number of a verse the Nova Vulgata omits in
  parentheses, then the next verse with its own number. In these three
  places the 2015 import kept that next verse in the row before, after the
  bracketed number; `042`'s scan for inline numbers missed them because each
  sits behind a bracket. The bracketed number stays at the end of the verse
  before, as NVBSE keeps it for its other omitted verses (Mt 17:20 "…
  (21)"). Sir 1:20 drops the stray "(" of vatican.va's "(20 Plenitudo".
  **Ez 40:42-43** are stored in printed order, 42a, 43a, 42b, 43b (new case
  `nvbse-ez-40-42-43`). The rows are changed by the private archive's data
  half (`NVBSE-vatican/migrations/054-nvbse-bracketed-verses.sql`, applied
  with psql FIRST); the public migration checks its md5 and recounts
  `NVBSE_idx` (Sir 1, Ez 40 and Act 24 gain a verse each). Found while
  seeding CatholicOS/cbtudr from NVBSE's verse structure. Re-embed NVBSE
  afterwards (6 rows).

### Added: local Zitadel stack

- `docker compose --profile zitadel` runs Zitadel v4.15.0 (as in production),
  the v2 login UI and Mailpit behind one origin, `http://localhost:8095`;
  `scripts/setup-zitadel-local.sh` provisions the BibleGet Org, Project,
  `bibleget_admin` role and website app through cdcf-infra's provisioner and
  writes `ZITADEL_ISSUER` / `ZITADEL_AUDIENCE` into `.env.local`.

### Fixed: verified email from userinfo

- Zitadel puts no `email` / `email_verified` in access tokens, so every real
  developer got `403` on `POST /applications`. When the token lacks
  `email_verified: true`, the endpoint now asks the issuer's
  `/oidc/v1/userinfo` with the same token (same `sub` required; Zitadel
  unreachable → `503`, token rejected → `401`).

### Fixed: process environment wins over `.env*` files

- Under the CLI server the process environment is not mirrored into `$_ENV`,
  so a value in `.env.local` silently beat one set in the environment (the
  test servers' `ZITADEL_ISSUER`, for one). `.env*` loading now goes through
  `EnvLoader`, which first copies the process environment into `$_ENV` /
  `$_SERVER` (so code reading `$_ENV` directly, like the Router's
  `API_BASE_PATH`, sees it too).

### Added: API keys and plugin installations (#97)

Every v4 request is now attributable to a registered developer project or a
registered plugin installation (design:
`docs/superpowers/specs/2026-11-17-api-keys-installations-design.md`;
migration `048`).

- **Credentials required.** `/quote`, `/metadata/*` and `/search/*` need an
  `X-Api-Key` header (no query-string form). Always enforced when
  `APP_ENV=production`; elsewhere `REQUIRE_CREDENTIALS=true` turns it on, and
  unkeyed requests are otherwise served without a rate limit. A missing or
  invalid credential is a `401` problem+json with `WWW-Authenticate` and a link
  to the developer pages; a client key on a data route is a `403`.
- **Three credential types**: project keys (`bibleget_{live|test}_…`, secret,
  issued to approved developer projects), client keys (`bgclient_…`, public,
  one per plugin release, can only register installations) and installation
  tokens (`bginst_…`, secret, one per plugin installation). Stored as a
  SHA-256 hash plus a prefix; shown once.
- **Installation registration**: `POST /installations` (client key) returns a
  token and re-registering the same `install_id` replaces it; `PATCH
  /installations/self` updates version, site URL and contact email, and counts
  against the installation's hourly limit. Registrations are capped per client
  key per hour (default 200, `429` with `Retry-After`). `install_id` must be a
  random (version 4) UUID, and acts as a secret (the plugin contract is in the
  OpenAPI description of `POST /installations`).
- **Developer routes** (Zitadel Bearer token): `/applications` and
  `/applications/{id}[/resubmit|/keys[/{keyId}[/rotate]]]`.
  There is no cap on projects per developer; each one needs approval. A new
  name or website on an approved project moves it to `changes_pending` until an
  admin approves, rejects or revokes the change: its keys keep working (and can
  be rotated) meanwhile, but no new keys are issued.
- **Admin routes** (Bearer token, role `bibleget_admin`): approve, reject and
  revoke applications, view one application (system ones included) with its
  keys and revoke a single key (`GET /admin/applications/{id}`,
  `POST /admin/api-keys/{id}/revoke`), client keys, installations (including a batch revoke
  by registration window), per-key and per-installation limits and
  `GET /admin/stats`. On `/admin/stats` a date-only `to` covers that whole
  day; on `revoke-batch` and the `registered_to` filter the window is
  half-open, `[from, to)`.
- **Rate limiting per credential**: sliding one-hour window, project keys
  1000/hour, installation tokens 300/hour, with `X-RateLimit-Limit`,
  `X-RateLimit-Remaining` and `X-RateLimit-Reset` (also on the `429`); the
  system key is exempt. In production, `_test_` credentials are refused.
  Limits are 1 to 100000 per hour: the admin routes enforce both bounds; the
  repositories and a `CHECK` in `048` refuse anything below 1. Every response exposes the rate-limit
  headers to browsers (`Access-Control-Expose-Headers`), preflights allow
  `Authorization` (for the Bearer routes), and responses to credentialed
  requests are `Cache-Control: private`, so a shared cache never serves one
  caller's response (or the reader scope's full text) to another.
- **`reader` scope** for the first-party frontend (key minted by
  `scripts/mint-reader-key.php`): whole chapters of editions flagged
  `versions_available.reader_full_text`. `scripts/mint-client-key.php` mints a
  client key from the command line. The scripts are not deployed: run them
  from a local checkout through an SSH tunnel
  (`ssh -L 15432:127.0.0.1:5432 ubuntu@catholicdigitalcommons.org`, then
  `DB_HOST=127.0.0.1 DB_PORT=15432`, the target's `DB_*` and its `APP_ENV`;
  see CLAUDE.md, "Minting keys"). They print `APP_ENV` and `DB_NAME` before
  minting.
- OpenAPI: `ApiKey`, `ClientKey` and `BearerAuth` security schemes, the
  `401`/`403`/`429` responses with their headers, and the new paths. The Live
  suite sends `BIBLEGET_LIVE_API_KEY` (deploy workflow secret) when set.
- New environment variables: `REQUIRE_CREDENTIALS`, `RATE_LIMIT_STORAGE_PATH`,
  `ZITADEL_ISSUER`, `ZITADEL_AUDIENCE`, `JWKS_CACHE_PATH` (see `.env.example`).
  The JWKS cache's directory (`logs/` by default) must be writable: workers
  coordinate refetches through it. `WHITELISTED_DOMAINS_IPS` is gone (it only
  served the removed IP rate limiter), with quote error codes 10-12.

### Changed: no personal data in v4

- The IP rate limiter and the IPinfo geolocation lookup are removed.
- The request log records `credential_type` and `credential_id` instead of
  IP addresses, geolocation and `HTTP_*`/`REMOTE_ADDR` headers (those columns
  stay, NULL).
- The `forceversion` and `forcecopyright` request parameters are removed (the
  `reader` scope replaces them), and `appid`, `domain` and `pluginversion` are
  no longer read (plugin and version come from the credential).

### Deferred: 049

- `docs/future-migrations/049-strip-personal-data-from-request-logs.sql`
  nulls the personal columns of the imported v3 history in `requests_log` and
  every `requests_log__YYYY`, drops the `*_ip_when` indexes and removes that
  index from `create_yearly_log_table()`. Destructive: apply on staging and on
  the production copy before go-live, then `VACUUM FULL` those tables.

### Fixed

- **Embedding metadata for vectors copied in from elsewhere.**
  `sync_labse_to_live.sh` copied LaBSE vectors without their
  `embedding_metadata` row, and `compute_embeddings.py` never created a
  missing one when there was nothing to embed. LUZZI, VGCL and DIVCOM had
  no LaBSE row, so every semantic search on them logged "No embedding
  metadata found" and could not check the model or staleness of their
  vectors (the vectors themselves were current LaBSE: re-embedded samples
  matched exactly). The sync now copies the row with the vectors; the
  script records a missing row (model, dimensions, and the content
  checksum for the hash-tracked column), only when run with the column's
  own model, and with an empty model version since it did not compute
  those vectors. The three rows were recorded on
  staging.

- **NABRE Greek Esther** (migration `047`): Addition E:21 (8:12v) was
  stored in chapter 9, so a Greek quote of Est 8:12 missed it and one of
  9:12 returned it; it is now at 8:12v, as in CEI 2008 and VGCL. 10:3e,
  labelled F:4 (the label of 10:3d), is now F:5. Found by the
  versification snapshot regenerated after `046`; snapshots updated.

### Changed

- **Verse-identity fields renamed and sorted by what they hold** (#184,
  migration `046`). Responses (quotes and search, JSON/XML/HTML) no longer
  carry `verseequiv`, `versedescr`, `verseorigin`; they carry:
  - `verse_segment`: the printed letter only (`a` for 2:4a; was `'4a'` in
    `verseequiv`);
  - `alt_ref`: the position in another numbering (CEI 2008's Greek psalm
    number `(9,22)`, the Hebrew number of Dan 3:91-100, DRB/VGCL's Vulgate
    position of Greek Esther `11:2`);
  - `acrostic`: the Hebrew letter an acrostic verse falls under, in the
    edition's spelling, in CEI 2008, BLPD, LUZZI, NABRE and VGCL (the
    letter headings stay as they are);
  - `text_tradition`: `HEBREW` / `GREEK` (was `verseorigin`).
  Search rows (keyword, semantic, similar, hybrid) carry the same four.
  The quote parameter `preferorigin` is now `text_tradition` (same values,
  HEBREW / GREEK, default GREEK), matching the field.
  NABRE's printed Esther labels (`A:1` …) are now in `verse_label`.
  `verseID` is `sort_order` internally (never returned). Each edition table
  gets a unique key on (book, chapter, verse, verse_segment, text_tradition,
  printed_chapter). `/metadata/biblebooks` adds `codes`: the USFM and OSIS
  code of each book (new table `biblebooks_codes`; in XML, a `codes`
  attribute on `results`). No client reads `/dev`;
  the frozen v3 API is unchanged. Apply `046` and deploy together.

- **Keyword search ignores accents, diaereses and ligatures** (#196,
  migration `043`). "Israel" now finds VGCL's "Israël", "caelum" finds
  "cælum", "perche" finds CEI 2008's "perché", "Josue" finds "Josué"; an
  accented keyword still matches. Migration `043` installs the `unaccent`
  extension and creates `bibleget_<cfg>` text search configurations (each
  built-in configuration with `unaccent` in front of its dictionary), then
  rebuilds every edition's `*_text_plain_fts` index on them;
  `/search/keyword` (all three modes) and the hybrid search's keyword leg
  query them. The returned text keeps the edition's spelling. Apply `043`
  before deploying this code.

- **Complexity gates.** `phpcs.xml` now fails any PHP function with
  cyclomatic complexity above 20 (largest today: 18) or nesting deeper
  than 5, so `composer lint`, the pre-commit hook and CI enforce it. Python
  code (`scripts/`, `services/embedding/`) is checked by xenon at the same
  limit: `composer lint:python` (via `uvx`), a pre-push hook action
  (skipped with a notice when `uv` isn't installed) and a new
  `Python complexity (xenon)` CI job.
- **Psalm superscriptions left out of embeddings** (migration `022`).
  `scripts/compute_embeddings.py` now embeds
  `bibleget_embedding_text(book, text)`: `text_plain`, except that a
  Psalms verse whose superscription stands on its own line before the
  poem (NABRE, LUZZI, VGCL) is embedded without it. "the LORD is my
  shepherd" ranked NABRE Ps 23:1 11th (LaBSE) / 6th (MiniLM); it is now
  1st in both. Quotes and keyword search still include the
  superscription. 022 marks the 256 affected rows stale (NABRE 60,
  LUZZI 114, VGCL 82).

- **Minimum PHP raised to 8.4.1; PHPUnit 11 → 13.** Production already
  runs Plesk PHP 8.4. PHPUnit 13 requires PHP ≥ 8.4.1, which is why
  Dependabot's bump (#170) failed on the 8.2/8.3 CI jobs. CI now runs
  PHPCS, PHPStan and coverage on 8.4 and tests on 8.4 and 8.5. Mocks
  without expectations in `SemanticSearchHandlerTest` became stubs
  (PHPUnit 13 notice).

- **LaBSE embedding infrastructure added alongside MiniLM** (cutover
  deferred). Driven by discussion #107: the existing
  `paraphrase-multilingual-MiniLM-L12-v2` model produced surface-token
  matches on Latin (NVBSE) — e.g. *"Ego sum panis vitae"* would return
  *"Respice in me et miserere mei"* because both share the token `me`.
  Across a 20-concept × 3-language probe set:
  - **Latin:** LaBSE +7 of 20 (10/20 → 17/20). Top-K is now thematically
    coherent (e.g. a Latin Beatitudes query returns *Beati X* verses, not
    a random Genesis verse with token overlap).
  - **Italian:** LaBSE +2.5 of 20.
  - **English:** roughly neutral (LaBSE recovers MiniLM's token-noise
    misses; loses a small number of highly-compressed metaphorical verses).

  The evaluation is convincing but not yet enacted as a cutover. This PR
  adds a parallel `embedding_labse vector(768)` column to every version
  table and ships the tooling to populate it (`compute_embeddings.py
  --column embedding_labse`, `sync_labse_to_live.sh`). The original
  `embedding vector(384)` MiniLM column stays untouched, fully populated,
  and queryable. The destructive cutover that would drop the MiniLM
  column lives as a *future* migration at
  `docs/future-migrations/014-cutover-embedding-to-labse.sql`; promoting
  it back into `migrations/` is an explicit decision deferred until the
  comparison UI ([BibleGet-I-O/bibleget-search-ui](https://github.com/BibleGet-I-O/bibleget-search-ui))
  validates LaBSE in the wild and the API gains a `model=` parameter.

- **Score distribution under LaBSE is wider.** MiniLM concentrated top-1
  hits in `[0.85, 0.97]`; LaBSE uses `[0.45, 0.98]` with median ~0.72.
  Clients passing a `threshold=` value calibrated for MiniLM (e.g. 0.6+)
  will see fewer results under LaBSE and should re-tune. A useful quality
  filter under LaBSE is in the `0.3–0.5` range. The default `threshold=0.0`
  is unchanged — no behavior change for clients omitting the parameter.

- **Embedding model revision pinned** (closes #71). The Hugging Face Hub
  commit for `sentence-transformers/LaBSE` is pinned in both the embedding
  microservice and `scripts/compute_embeddings.py` via the
  `EMBEDDING_MODEL_REVISION` environment variable. A `docker compose build`
  now produces deterministic embeddings unless the pinned revision is
  changed explicitly. The current pin is
  `836121a0533e5664b21c7aacc5d22951f2b8b25b` (LaBSE main, March 2025).

- **Local Postgres tracks production PG version.** `docker-compose.yml`
  bumped from `pgvector/pgvector:pg16` to `pgvector/pgvector:pg18`. Live
  is on PG 18 and the version drift was breaking cross-version `pg_dump`
  streams. The mount changed accordingly from
  `/var/lib/postgresql/data` to `/var/lib/postgresql` for the PG 18
  entrypoint convention. The CI `test` job's Postgres service container
  was bumped to `pgvector/pgvector:pg18` as well, so tests run against
  the same major version as live.

- **GPU passthrough on the embedding service.** `docker-compose.yml` now
  reserves an NVIDIA GPU for the embedding container (`deploy.resources.
  reservations.devices`). On a CPU-only host the embedding service won't
  start with the default compose; either remove the deploy block locally
  or bring up only `postgres` + `app`. LaBSE inference on a 4070-class
  GPU is ~10× faster than CPU.

### Added

- **Placement fields and omitted verses** (step 2 of the verse-rendering
  plan, #184 in part, #180; migrations `044`, `045`). Every row is stored at
  its identity (book, chapter, verse); how the edition prints it is recorded
  in three new columns, returned on every row of `/quote` and `/search*`:
  `printed_chapter` (the chapter it is printed under, when not its own),
  `verse_label` (the label printed beside it, when not simply the number;
  `""` = printed without a number) and `omitted` (the number is printed
  without text). NABRE's Wis 12:1 and the first part of Job 10:1 move from
  11:26 / 9:35 to 12:1 / 10:1 (their `verseequiv` labels `12:1` / `10:1a`
  are cleared), John 7:53 is recorded as printed under chapter 8;
  `PrintedLabel`'s parsing of `verseequiv` is gone. Omitted verses, which
  each edition stored differently (`]`, `[]`, blank, nothing), are rows with
  empty text and `omitted: true`: CEI 2008 (16, Acts 8:37 included: CEI 2008
  prints only the number), NABRE (17), LUZZI (16), BLPD (1 Kgs 15:6, 15:32,
  which had "6i"/"32ii" left in the verse before). They are never embedded
  or searched; `/search/similar` from one answers 404. A reference that asks
  only for omitted verses gets a `VERSE_OMITTED` entry in the new `notices`
  array of `/quote` (JSON, XML; in HTML only in a hidden input, so pages that
  embed the HTML show nothing new). XML writes `omitted` as `true`/`false`;
  HTML marks the verse number with `data-printed-chapter`, `data-verse-label`,
  `data-omitted`. Snapshots show the printed layout (`·` for a part printed
  without a number). NABRE Rom 16:24's placeholder held the heading
  "Doxology" and 16:25's opening bracket: both moved to 16:25.
  `compute_embeddings.py` skips omitted rows and records the content
  checksum even when nothing needs embedding.

- **BLPD section headings and Psalm 119's stanza letters** (migration
  `040`). From vatican.va: 1,296 headings (higher-level and section
  headings) and Psalm 119's 22 stanza letters (stored like NABRE's and CEI
  2008's, without brackets) on 1,245 verses, in `title1`-`title3` in
  printed order; 23 headings that interrupt a verse get a `title_position`.
  vatican.va's misprints in headings are corrected ("ombre", "Elseo",
  "vicoria", ...), and proper names a heading accents differently from the
  verse text take the text's spelling ("Abrám" -> "Abram"). As
  for 039, the data half is in the private BLPD-vatican archive and the
  public `040` checks the result. No re-embedding (headings aren't part of
  the embedded text).

- **Live test suite against staging.** `tests/Live` queries a deployed API
  (`BIBLEGET_LIVE_URL`, skipped when unset) with the real data, checking
  structure and an md5 of the text only (copyrighted editions' text stays
  out of the repo). `composer test:live` runs it; `composer test` and
  `test:quick` leave it out. The deploy workflow runs it after every
  staging deploy (`live-tests` job).
- **`verseequiv` in search results.** Keyword, semantic, similar and
  hybrid results now carry it, as quote results do; `openapi.json`
  documents it as a string (it was listed as an integer) and explains the
  `chapter:verse` labels.

- **Verse-structure snapshots and versification test cases.**
  `scripts/versification_snapshot.py` writes each edition's verse labels
  in reading order, without text, to
  `tests/fixtures/versification/<EDITION>.txt`; `--check` compares a
  database with them, so run it after any migration that touches verse
  rows. `tests/fixtures/versification/cases.json` documents 45 cases
  (verses across chapter boundaries such as Gen 31:55 / 32:1, NABRE's
  Wis 12:1 and Job 10:1a printed at the end of the previous chapter,
  Joel's and Malachi's chapter counts, verses printed split or out of
  order such as CEI 2008's Is 10:17, 18a, 19, 18b), and
  `tests/Unit/Data/VersificationCasesTest.php` checks them against the
  snapshots in CI. Three cases are data defects verified against the
  sources (NABRE Sir 33, Sir 41; CEI2008 Est 8:2, 9:30) and are
  reported as incomplete until fixed (#185). See the wiki page
  *Versification Differences*.
- **`/v3/search/hybrid` — keyword + semantic search fused with Reciprocal
  Rank Fusion** (#112). One request runs the keyword leg (`match=fulltext`)
  and the semantic leg on the same `query=` and fuses the two ranked lists:
  `score = Σ w_i / (k + rank_i)`.
  - Parameters: `query`, `version` (comma-separated; same single-`ts_language`
    constraint as `/search/keyword`), `limit` (default 20, max 100), `k`
    (default 60, positive integer), `keyword_weight` / `semantic_weight`
    (default 1.0, non-negative, not both 0; a weight of 0 skips that leg),
    plus `/search/semantic`'s `model` (default `labse`) and `threshold`.
  - Each leg fetches `min(300, max(limit × 3, 50))` candidates, ranked
    globally across versions; the fused list is trimmed to `limit`. Ties
    break on best per-leg rank, then requested version order, then
    canonical order.
  - Global leg ranks are assigned on the unrounded scores. The same applies
    to the merged multi-version lists of `/search/semantic` and
    `/search/similar`: two scores that round to the same 4 decimals are
    ordered by their real values (`score` itself is still rounded).
  - Rows keep the sibling shape (`text`, `text_plain`, per-version
    `canonical_order`); `score` is the raw RRF sum, and a new `components`
    object gives each leg's `{rank, score}` (or `null` when that leg did not
    retrieve the row). `info` echoes `model`, `k`, the weights, the
    candidate depth and the `legs` that ran.
  - A query shorter than the keyword leg's 4-character minimum runs the
    semantic leg only. An unavailable embedding service is a 503, as on
    `/search/semantic`; `semantic_weight=0` gives an explicit keyword-only
    request that needs no embedding service.
  - Internally, the keyword and semantic query logic moved out of their
    handlers into `KeywordSearchService` and `SemanticSearchService`, shared
    with the new handler. The existing endpoints' behaviour is unchanged.

- **`text_plain` and `title_position` on every edition table** (#123,
  `migrations/019-add-text-plain-and-title-position.sql`).
  - `text` stays the formatted, markup-bearing text for rendering.
    `text_plain` is derived from it by the new `bibleget_plain_text()`, a
    whitelist normalizer. It removes inline tags (`L<sm>ORD</sm>` → `LORD`),
    turns line/block tags and `<br/>` into spaces, collapses whitespace, and
    leaves unknown angle-bracket content (VGCL's `<Aleph>`) alone.
  - The `text_hash` trigger now sets `text_plain` and hashes it, so the two
    columns cannot drift. It also fires on a direct write to `text_plain` or
    `text_hash`, which is recomputed from `text`.
  - Keyword search (all three modes) now matches against `text_plain`, with a
    new `<T>_text_plain_fts` index. Words split by markup are now found, and
    tag names are no longer searchable.
  - `compute_embeddings.py` embeds `text_plain`.
  - Keyword, semantic and similar search results gain a `text_plain` field.
    Quote results gain `text_plain` and `title_position`.
  - `title_position` places a verse's headings inside the verse: a 0-based
    character offset into `text` (tags count), or NULL for before the verse.
    A `<T>_title_position_check` constraint (`bibleget_title_position_ok()`)
    keeps it on a token boundary: never splitting a word (judged on the
    visible characters, so `L<sm>|ORD</sm>` is rejected), never inside a
    tag, never at either end.
  - Embedding freshness carries over where `text` and `text_plain` differ
    only in whitespace. MiniLM and LaBSE produce bit-identical vectors for
    those, as verified. Only rows whose markup changes the words go stale,
    in practice NABRE's tagged verses.
- **HTML quote output renders formatted text.** `return=html` used to
  escape the whole verse, so NABRE's (and now LUZZI's and CEI2008's)
  `<pof>`, `<sm>` and other tags showed literally. Production v3 did the
  same. `FormattedText::toHtml()` now escapes the text, then turns matched
  pairs of the known tags back into markup: line tags and `<sm>` become
  `<span class="…">`, `<i>` and `<sup>` are kept, and line breaks become
  `<br>`. Unknown or unmatched tags stay escaped.
- **LUZZI formatted text** (`migrations/020-luzzi-formatted-text.sql`,
  2,847 verses). `luzzi.txt`'s line breaks and `<i>` are restored into
  `text` in the NABRE tag set the clients already render. Only the Psalms
  are laid out line by line in the source, so only they get
  `<pof>`/`<po>`/`<pol>` lines (joined by `\n`, with untagged
  superscriptions and lead-ins). Elsewhere the source is laid out in prose
  paragraphs: a trailing `<br />` only ends a paragraph and is dropped, and
  the ~40 inner `<br />` (lead-ins, the end of a quoted song: Josh 10:13,
  Lk 1:46) become untagged line breaks. The 4 mid-verse headings get their
  `title_position`. Every UPDATE asserts that
  the formatted text normalizes back to exactly the current plain text, so
  LUZZI's `text_plain`, hashes and embeddings are unchanged.
- `scripts/compute_embeddings.py` is now column-aware via a `--column` flag
  (default `embedding_labse`), and the column picks its model and pinned
  revision (`--column embedding` loads MiniLM) unless `EMBEDDING_MODEL` /
  `EMBEDDING_MODEL_REVISION` override it, so the same script can fill an A/B column without
  touching the primary one. Stale-row detection (text_hash watermarking)
  only applies to the primary column; non-primary columns recompute on
  NULL or `--force`.
- `scripts/dump_versions_to_local.sh` — pg_dump three version tables from
  a live PG into the local Docker container; truncates first so re-runs
  are clean.
- `scripts/evaluate_labse_vs_minilm.py` — loads two `SentenceTransformer`
  models in-process and prints side-by-side top-K rankings for each probe
  in a JSON probe file.
- `scripts/probe_queries.json` (20 concepts × 3 languages) and
  `scripts/probe_queries_liturgical_followup.json` (10 English-only
  Christological probes) — the seed probe sets that drove the LaBSE
  decision. Extend locally for further validation.
- `migrations/012-add-embedding-labse-columns.sql` — adds
  `embedding_labse vector(768)` to NABRE, CEI2008, NVBSE for the A/B
  evaluation; widens `embedding_metadata` PK to `(version_sigla, column_name)`.
- `migrations/013-add-embedding-labse-remaining-versions.sql` — extends
  the column to BLPD, DIVCOM, DRB, LUZZI, VGCL so every version table
  has a LaBSE column available alongside MiniLM.
- `scripts/sync_labse_to_live.sh` — pushes locally-computed LaBSE
  vectors up to the live PG via SSH+psql. Per-table transaction with
  COPY into a temp table then UPDATE, SSH keepalives + compression so
  long-running remote UPDATEs don't get TCP-dropped, idempotent across
  retries.
- `docs/future-migrations/014-cutover-embedding-to-labse.sql` —
  drafted-but-deferred destructive cutover that drops the MiniLM
  column. Kept outside the active migration chain so applying
  migrations doesn't accidentally retire MiniLM. See
  `docs/future-migrations/README.md` for the promotion-back procedure.

### Fixed

- **`/search/similar` found no source verse outside Esther** (404 "Verse
  not found or has no embedding"). Since the printed-label work (#188) the
  source embedding is averaged over the rows of one `verseorigin`, chosen
  with `verseorigin = (…)`; in production `verseorigin` is NULL for every
  verse outside Esther, and NULL = NULL is never true. It now compares
  with `IS NOT DISTINCT FROM`. The test fixtures declared `verseorigin NOT
  NULL DEFAULT ''`, which hid it; they now use production's definition
  (`DEFAULT NULL CHECK (verseorigin IN ('GREEK', 'HEBREW'))`). Found by the
  staging deploy's live tests.

- **Verses merged into the verse before, split out** (migration `042`,
  #185). Reviewing #185's remaining items against each edition's source
  turned up verses stored inside the previous verse's row. vatican.va
  prints some verse numbers inline, before a lowercase word ("... ad bella
  procedere, 46 sescenta ..."), so the archive comparisons of 039/041 saw
  the same merge on both sides; a scan of every edition for the next
  verse's number found them all. NVBSE: Num 1:46, 2 Reg 9:31, Esd 1:11 and
  2:5, Neh 12:29, 2 Macc 14:36, Ps 130:6, Ps 140:10, Is 30:16, Ez 13:16,
  Act 4:30, Act 15:18, Rom 14:8, plus 1 Par 11:40 stored as verse 0
  (vatican.va prints "0"). BLPD: Esd 1:11, Act 28:2. DRB, checked against
  drbo.org wherever its numbering differs from VGCL's: Prov 28:25, Mal 3:12
  (the existing `mal-chapters` case had recorded the gap as expected) and
  Wis 18:25, numbered 26. Only the rows concerned change, so BLPD's
  headings and the other embeddings stay. The rest of #185's list is as the
  editions print it and is now documented as cases (`nabre-omitted-verses`,
  `nvbse-omitted-verses`, `blpd-omitted-verses`, `verse-0-superscription`,
  `drb-psalm-115-147`; new case kinds `omitted-verse` and
  `superscription`).

- **NVBSE checked against vatican.va and corrected** (migration `041`,
  #185, #187). The Nova Vulgata was compared verse by verse with
  vatican.va in the private archive `BibleGet-I-O/NVBSE-vatican`. 21
  verses the 2015 import had merged into the verse before are rows of their
  own again (Num 3:10, Mt 17:22, Mc 9:45 and 47, Act 8:38, ...): most of
  the "gaps" #185 listed. 314 words split by a space, dashes rendered as
  "C", a few typos and the empty Deut 32:27 are repaired. NVBSE adopts
  vatican.va's spelling conventions: ae/oe spelled out instead of the æ/œ
  ligatures the import had applied mechanically ("Isræl" 2,584 times, so a
  keyword search for "Israel" found nothing), curly quotation marks, em
  dashes, and 309 parenthetical dashes both copies had lost. Daniel
  3:91-100's Hebrew numbers move from the text into `verseequiv`, as in
  BLPD. As for BLPD, the data half is in the private archive; the public
  `041` checks the result and rebuilds `NVBSE_idx`, which also fixes the
  NVBSE counts in #187.

- **BLPD checked against vatican.va and corrected** (migration `039`, #185).
  BLPD was compared verse by verse with vatican.va (archive/ESL0506), the
  source it was imported from, in the private archive
  `BibleGet-I-O/BLPD-vatican`, where every decision is recorded with its
  reason. 300 verses take vatican.va's wording (typos, agreement, dropped or
  duplicated words, verses cut short in the 2015 import); 18 chapters follow
  its verse division and printed displacements (lettered half-lines such as
  Gen 47:5a, 6b, 5b and Ps 37:14c, 34b, 40b); Job 42, Isaiah 65-66 and
  Jeremiah 51-52, missing since the import, are added; and BLPD gains a
  Greek text of Esther stored like NABRE and NVBSE (1:1a-1r, 3:13a-g, 4:8b,
  4:17a-ff, 5:1-2 with 5:1a-1k and 5:2a-2d, 8:12a-v, 10:3a-l). vatican.va's
  own errors (leaked parallel-passage references, displacement markers,
  misplaced speaker labels) are not copied. The text is licensed, not
  public, so the data half of 039 is in the private archive; the public
  `039` checks the result (row count and md5) and rebuilds `BLPD_idx`.
  Open: Mk 8:29 (#191), and the order of Job 24/26/29/31 and Is 38, which
  vatican.va doesn't confirm (#192).
- **CEI 2008 Esther repaired** (migration `038`, #185). 11 rows were
  damaged on import (cut short, mostly right before an accented letter such
  as "Purìm"; 1:5 HEBREW carried 1:6's text too, 7:4 GREEK was spliced with
  7:5, 8:1 GREEK held 8:2's text), 1:3 GREEK had a stray word ("dei
  Persiani e i dei Medi"; bibbiaedu.it prints "e dei Medi"), and 8:2 (both
  texts) and Hebrew 9:30 were missing. 038, generated by
  `scripts/repair_cei2008_esther.py` from the bibbiaedu.it archive, sets the
  12 rows to the site's text, inserts the 3 verses, rebuilds CEI2008 in
  reading order and fixes Esther's index. After it,
  `format_cei2008_from_source.py --books Est` matches all 421 Esther verses
  and the versification cases have no known issue left. Re-embed CEI2008
  (both columns) after applying.

- **NABRE Sir 33:20-21 and 41:14-15 in printed order** (migration `037`,
  #185). NABRE prints 33:20a, 21, 20b and 41:14b, 15, 14a; the rows were
  stored in numeric order. Checked against the publisher's SCML (each row
  already had the right text for its label); 037 hands the rows' own
  `"verseID"`s out in printed order, found by label so it works on any
  copy of NABRE. The two versification cases no longer carry a
  `known_issue`.

- **References select verses by the number the edition prints, on every
  endpoint.** NABRE prints Wis 12:1 at the end of chapter 11 and the first
  words of Job 10:1 at the end of chapter 9; the rows stay where they are
  printed, with the label in `verseequiv` (`12:1`, `10:1a`). `Wis12:1` used
  to return nothing and `Job10:1` only the second part; now a reference
  matches such a row by its label and leaves it out of the chapter where it
  is stored (`Wis11:26` and `Job9:35` return one row each), and results
  report its own chapter and verse (12, 1) while `verseequiv` keeps the
  label. The same rule applies to keyword, semantic, hybrid and similar
  search; `/search/similar` from a verse split across rows starts from the
  average of its parts and excludes them all. One helper,
  `src/Util/PrintedLabel.php`, holds the rule. See
  `docs/superpowers/specs/2026-11-15-printed-label-queries-design.md`.
- **Request log `"QUERY"` widened to `TEXT`** (migration `036`). The log
  stores each quote's compiled SQL, which since the printed-label rule is
  longer than 255 characters even for one verse; the INSERT would have
  failed every request that isn't whitelisted. 036 widens the column on
  all `requests_log*` tables and in `create_yearly_log_table()` (also in
  `production-schema.sql`); CI and docker-compose apply it after the
  fixtures, which create the log table in production's old shape. Apply it
  before deploying this change.
- **`Wis11:26` and `John7:53` in NABRE no longer fail as out of bounds**
  (migration `035`). `NABRE_idx` stored `12:1` as Wis 11's last verse
  (read as 12) and counted John 7:53 under chapter 8, where NABRE prints
  it. 035 recomputes NABRE's index by verse number (books 17, 22, 27, 28,
  50 change; Esther left alone) and aborts if any `*_idx` token is not a
  whole number; the API now logs such a token instead of silently using it
  as a bound. Other editions' counts are #187.

- **CEI 2008's variant signs restored in Esther** (migration `033`).
  CEI 2008 marks where the Nova Vulgata differs from the Greek text it
  translates: words between `⌈` and `⌉` are changed or left out there,
  `⊥` marks where it adds words. The 2015 import dropped them or wrote
  `[ ]` or `*`. `format_cei2008_from_source.py --adopt-signs` adopts the
  site's text for the 31 Esther rows whose wording differs only in these
  marks (and « » for the site's straight quotes, and spacing).
- **Variant signs left out of `text_plain`** (migration `034`).
  `bibleget_plain_text()` (and its Python mirrors) now drops `⌈ ⌉ ⊥`, so
  keyword search, `text_hash` and the embeddings work on the words alone;
  `text` keeps the signs for quotes. They had shifted short verses'
  vectors (cosine down to 0.84 under MiniLM) and broken exact-phrase
  matches across a sign. The 207 CEI2008 rows with signs are re-derived
  and marked stale. The CEI2008 generators compare wording on the visible
  text, signs included, so sign-only differences stay detectable.
- **CEI2008 Esther formatting** (migration `032`). bibbiaedu.it prints
  each Esther chapter twice under the same verse labels, Greek text first
  and then Hebrew, and `scripts/format_cei2008_from_source.py` kept only
  the last block, so 023 left Esther untouched (185 rows unaligned). It
  now splits the page where the numbering starts over and matches each
  block only to rows of that `verseorigin`; 11 of our rows still don't
  line up, all text damage from the 2015 import (truncated or spliced
  verses). Esther is prose, so only 4 rows change. New `--books` option
  limits a run to some books.
- **VGCL and DRB `verses_count`** (migration `031`). Both idx tables had
  `verses_count` NULL on staging because `migrate-mariadb-to-pgsql.sh`
  left the column out for them (fixed). Recomputed from the verse rows;
  identical to MariaDB for all 146 books.
- **Stale embeddings for 53 CEI2008 psalm verses** (migration `031`).
  023 put their superscriptions on their own line, which 022's rule
  leaves out of the embedding, but `text_hash` didn't change, so they were
  never re-embedded. 031 marks them stale.
- **Markup validator** (migration `030`). `bibleget_markup_ok(text)` checks
  each line of a verse's formatted text:
  - known tags only (the NABRE set), with no attributes and no
    self-closing tags;
  - pairs that match and nest within the line;
  - no line tag inside another.

  Every edition now has a `<T>_markup_check` constraint, added `NOT VALID`
  and then validated, so malformed text is rejected on insert or update.
  `scripts/markup.py` mirrors the check, and the data generators refuse
  malformed output. Before the constraint, 10 NABRE rows with a stray line
  break inside a tag pair were fixed: Gen 3:18, 9:27, 48:16; Ps 71:18, 81:8,
  86:2, 144:10; Sg 3:10; Lk 1:74; 2 Tm 3:9. Only whitespace moved, so their
  embeddings are unchanged.
- **NABRE section headings restored** (migration `029`, generated by
  `scripts/nabre_headings_from_scml.py` from the publisher's SCML files in
  the old server backup; they are not committed). The 2015 import had
  dropped every heading. 3,432 verses now carry them in `title1`-`title3`:
  - book divisions (`<bksect>`, e.g. "PREAMBLE. THE CREATION OF THE
    WORLD"), section headings (`<chsect>` and bold run-ins, e.g. "The
    Story of Creation"), psalm subtitles ("The Lord, Shepherd and Host"),
    psalm stanza numerals and acrostic letters;
  - 62 headings fall inside a verse and get a `title_position`, e.g.
    Tob 3:11 "Sarah's Prayer for Death" and Bar 4:9 "B. Jerusalem
    Addresses Neighbors";
  - in 41 psalms the stanza numeral that follows the superscription
    joins the headings before verse 1, since a verse has a single
    `title_position` (#177);
  - Esther's Greek additions (NAB chapters 41-46) are matched to NABRE's
    lettered sub-verses.

  Titles only: text and embeddings are unchanged.
- **NABRE Numbers 25:19 / 26:19** (migration `028`). The row "After the
  plague" (NAB 25:19, printed at the head of chapter 26) had been stored as
  26:19, and the real 26:19 ("The sons of Judah were Er and Onan…") was
  missing. The row is relabelled 25:19 and 26:19 is restored. NABRE is
  rebuilt in reading order, and `NABRE_idx` is recomputed for Numbers.
- **CEI2008 verses restored and wording corrected** (migrations `025`,
  `026`, generated by `scripts/repair_cei2008_from_source.py`).
  bibbiaedu.it is the only published digital CEI 2008; vatican.va and
  LaParola.net have the 1974 translation. vatican.va was used to confirm
  the structure (which verses exist and what each contains), the site for
  the wording.
  - **Missing or merged verses, restored:**
    - 1 Chr 1: 9 rows of fragments become the chapter's 54 verses;
    - Rev 22:21, the last verse of the Bible, was missing;
    - 1 Sam 2:17 had been appended to 1:17;
    - Num 25:19 "Dopo il flagello" had been stored as a `[25,19 …]`
      prefix of 26:1.
  - **CEI 2008's own reordered half-verses, stored as lettered rows in
    reading order:**
    - Is 10:17, 18a, 19, 18b;
    - Sir 28:24a, 25b, 24b, 25a;
    - Sir 43:17a, 16, 17b;
    - Job 31:38, 39, 40a, 35, 36, 37, 40b (renumbered; the import had
      numbered them 35–41 with "a"/"b" glued into the text).
  - **Boundaries and labels fixed:** Job 30:3/4, Jas 5:2/3 and
    Rom 9:11/12, where words had been attached to the neighbouring verse;
    Sir 17:9/10 swapped. The Letter of Jeremiah's superscription moves
    from Bar 5:9 into Bar 6:1's headings.
  - **Rebuilt in reading order** (`bibleget_rebuild_in_order()`, `024`):
    Ps 119:82–176, Rev 15:4 and Esther, which had been appended after
    Revelation, are back in place. `verseID` now runs 1–35,720.
    `CEI2008_idx` is recomputed for the affected books.
  - **Wording (`026`, 373 rows):** the site's words, editorial marks
    (`⌈ ⌉`, `⊥`), dashes and spacing are adopted, e.g. Iedaèl → Iediaèl,
    Chelem → Elem, Bersabea → Betsabea, "Elia ?" → "Elia?". Stress accents
    are kept where they are the only difference ("séminano"; "È" for a
    typed "E'"). Esther is left for a separate review. The site types
    Ps 25:5's acrostic letter "Vau" as a word of the verse; it is read as
    a letter instead, and dropped because the verse already has "He" as
    its heading (one heading position per verse, see #177).
- **Editions rebuilt in reading order** (`024`, `027`). A scan of every
  edition found blocks appended after Revelation:
  - NABRE, VGCL, NVBSE and DRB each had part of Esther there;
  - NVBSE also had Ezek 40:43b;
  - DRB also had Isaiah and Jeremiah.

  These are moved back into place. DRB keeps 1–2 Maccabees after Malachi,
  which is its own Douay order. LUZZI and BLPD were already in order but
  had gaps in `verseID`, so they are renumbered 1..n. Tables are rebuilt
  rather than renumbered in place, so the rows are also physically stored
  in reading order; embeddings and hashes are carried over unchanged.
- **CEI2008 formatted text and section headings** (migration `023`,
  generated by `scripts/format_cei2008_from_source.py` from the private
  bibbiaedu.it archive `BibleGet-I-O/CEI2008-bibbiaedu`). CEI2008 had
  been imported as flat text. 10,741 verses now carry the site's poetic
  layout in the NABRE tag set: `<po>`/`<poi>` by indentation, the
  `f`/`l` variants at stanza starts and ends, and untagged lead-ins and
  psalm superscriptions (a wholly italic first line is a superscription
  only in the Psalms; elsewhere, e.g. Sirach's Greek additions and the Old
  Testament quotations in the New, it is verse). 552 verses get section headings in
  `title1`-`title3`; the site has them for Gen, Ex, Lv, Nm and Psalms
  only, and psalm acrostic letters are included. Gen 2:4 gets a mid-verse
  `title_position`. Verses are lined up by chapter and label, so the
  site's "4a"/"4b" join into our "4". Where the site's wording differs
  slightly (spacing, stress accents, Sirach's `⊥`), its layout is put onto
  our wording, so no `text_plain` or embedding changes. 296 rows that
  don't line up (206 of ours, 90 of the site's) are listed for review in the archive's reports and left
  untouched: Esther, the truncated 1 Cr 1, a few merged or missing verses.
- **VGCL: Clementine Vulgate Project markup stored like the other
  editions** (migration `021`, generated from the
  [BibleGet-I-O/Clementine-Vulgate](https://github.com/BibleGet-I-O/Clementine-Vulgate)
  mirror by `scripts/format_vgcl_from_source.py`; PostgreSQL only).
  The source's `[`…`]` poetry delimiters were left in 943 verses as
  literal brackets. They are now NABRE line tags (`<pof>`/`<po>`/`<pol>`),
  with prose lead-ins kept as untagged lines. The other markers are
  stored as follows:
  - Song of Songs speakers (`<Sponsa>`, `<Chorus>`, …) are
    `<speaker>…</speaker>`.
  - Acrostic letters (Ps 118, Lam 1-4) and the headings `Prologus`,
    `Oratio Jeremiæ prophetæ` and `Exemplar epistolæ…` (Bar 6:1) are in
    `title1`: 157 verses. Ps 118:1 uses `title_position`.
  - **Sir 1:1** had been truncated at 900 characters, losing the end of
    the Prologue and all of verse 1. It is now complete, and `text`/`text_plain`
    are widened to `VARCHAR(2000)` in every edition.
  - Lam 1:1 keeps `Prologus` as its heading; its mid-verse `Aleph`
    can't be stored with a single `title_position`.

- **LUZZI verses truncated by the original import** (2,494 rows). The
  importer of the original source `luzzi.txt` split each verse on its
  `<br />` poetic line breaks and kept only the first segment, and where a
  verse did not end in `<br />` it dropped the tags without a space. Result:
  2,453 Psalm verses truncated or joined (Ps 1:1 kept one line of three;
  Ps 23:1 read only *"Salmo di Davide."*; *"m'accompagnerannotutti"*), plus
  41 verses in other books: 37 joined (*"disse:«Balak"*) and 4 truncated
  (Num 24:20, Prov 30:1, Prov 31:1, Amos 1:2, which read only *"Egli
  disse:"*). `migrations/015-restore-luzzi-verses-from-source.sql`, generated
  by `scripts/repair_luzzi_from_source.py`, rebuilds those rows from
  `luzzi.txt` using the importer's own conversion: drop the `^` heading,
  strip `<i>`, `<br />` → space, decode entities. That conversion reproduces
  every undamaged row exactly. Each UPDATE is guarded on a known damaged
  text, so the migration is idempotent. Applied on 2026-11-14 to live
  PostgreSQL (`bibleget_dev`) and the legacy v3 MariaDB. All 31,094 LUZZI
  rows in both now match the source, and on live PG the MiniLM and LaBSE
  embeddings of the changed rows were recomputed. On other databases, only
  the default column `embedding_labse` tracks `text_hash`; the MiniLM
  `embedding` column is only filled where it is NULL. So, *before*
  re-embedding, NULL `embedding` where `text_hash != embedded_text_hash`
  (the LaBSE run resets the hash). Then run `compute_embeddings.py --version
  LUZZI` (LaBSE: the stale rows) and `compute_embeddings.py --version LUZZI
  --column embedding` (MiniLM: the NULLed rows).
  The same importer also discarded everything before the `^` heading
  marker. In 4 verses where the heading falls mid-verse (2 Kgs 25:21,
  Neh 7:73, John 12:36, Acts 9:19), that was the first half of the verse,
  so 015 now covers 2,498 rows.
- **LUZZI section headings stored in `title1`–`title3`.** The 1,651 headings
  in `luzzi.txt` (e.g. *"La creazione"*, *"LIBRO PRIMO (Salmi 1 a 41)"*)
  were discarded by the 2015 import. `migrations/018-luzzi-section-headings.sql`
  stores them by level: each `<br />`-separated part is a level, outermost
  first, with a parenthetical range or parallel joined to its heading.
  1,639 are single-level and land in `title1`. `migrations/017-widen-title-columns.sql`
  widens `title1`–`title3` from `VARCHAR(100)` to `VARCHAR(255)` on every
  edition table (the longest LUZZI heading is 203 characters), and
  `production-schema.sql` is updated to match. No client reads the title
  fields yet; they are returned on every verse row.
- **LUZZI provenance recorded.** `luzzi.txt` turned out to be a dump of
  LaParola.net's "Luzzi/Riveduta" text, which follows the Società Biblica
  Britannica e Forestiera printing (1925) as reproduced in the Libreria Sacre
  Scritture edition (Roma 1990, ISBN 88-237-1051-0).
  `migrations/016-luzzi-provenance-notes.sql` fills the previously empty
  `versions_available.notes` for LUZZI. It is applied to live PG and the v3
  MariaDB.

### Known edge cases under LaBSE

These verses are known to rank correctly under MiniLM but lose the `#1`
slot under LaBSE in the evaluation. None of them disappear entirely —
each is still in the top-5, just not first. The pattern across them is
*highly compressed Pauline / Johannine theological metaphor*:

- **John 1:14** (`And the Word became flesh and dwelt among us` / `E il Verbo
  si fece carne`): LaBSE picks 3 John 1:2 (`propter veritatem quae permanet
  in nobis`) in English and Italian; in Latin John 1:14 is at `#2`.
- **Phil 2:8** (`He humbled himself, becoming obedient to death`): LaBSE
  picks Maccabean martyrdom passages instead.
- **John 1:29 English** (`Behold, the Lamb of God`): LaBSE picks Ps 82:8
  (`Arise, O God, judge the earth`). Latin LaBSE gets it right.
- **Matt 6:9 English** (`Our Father in heaven`): LaBSE picks 2 Sam 7:16
  (`Your house and your kingdom`). Italian and Latin LaBSE get it right.

These are documented for users hitting the regressions and for future
work; an investigation of 10 additional English Christological / liturgical
probes found *no* systematic class-level weakness — LaBSE actually
out-performs MiniLM on that probe set 4–1.

### Operator procedure: populate `embedding_labse` on live (side-by-side state)

The live server is CPU-only and LaBSE re-embedding ~250k verses on CPU
would take many hours. The supported flow precomputes embeddings on a
GPU-equipped local box and syncs them back. After this procedure runs,
live has both `embedding` (vector(384) MiniLM, untouched) and
`embedding_labse` (vector(768) LaBSE, freshly populated) on every
version table — comparison-ready, no cutover yet.

```sh
# ── LOCAL GPU BOX ────────────────────────────────────────────────────
# 1. Local schema mirrors live's pre-LaBSE state plus migrations 012+013.
docker compose up -d postgres
docker compose exec -T postgres psql ... -f migrations/production-schema.sql
docker compose exec -T postgres psql ... \
    -c "INSERT INTO versions_available (sigla) VALUES \
        ('BLPD'),('CEI2008'),('DIVCOM'),('DRB'), \
        ('LUZZI'),('NABRE'),('NVBSE'),('VGCL');"
for m in 003 004 005 012 013; do
    docker compose exec -T postgres psql ... -f migrations/${m}-*.sql
done

# 2. Pull verse text from live → local for all 8 versions.
LIVE_DB_HOST=... LIVE_DB_NAME=... LIVE_DB_USER=... LIVE_DB_PASS=... \
    VERSIONS="NABRE CEI2008 NVBSE BLPD DIVCOM DRB LUZZI VGCL" \
    ./scripts/dump_versions_to_local.sh

# 3. Build the LaBSE-pinned embedding image. The defaults in
#    docker-compose.yml + the Dockerfile already pin LaBSE @
#    836121a0533e5664b21c7aacc5d22951f2b8b25b, so a bare build works.
docker compose build embedding

# 4. Compute LaBSE for all 8 versions on the local GPU. Expect ~25 min
#    wall time on a 4070-class GPU at batch size 128.
docker run --rm --gpus all --network endpoint_default --user root \
    -e DB_HOST=postgres -e DB_NAME=bibleget \
    -e DB_USER=bibleget -e DB_PASS=bibleget \
    -e EMBEDDING_MODEL=sentence-transformers/LaBSE \
    -v "$(pwd)/scripts:/app/scripts:ro" \
    endpoint-embedding \
    bash -c "pip install --quiet --break-system-packages psycopg2-binary python-dotenv \
        && python /app/scripts/compute_embeddings.py --column embedding_labse --batch-size 128"

# ── LIVE SERVER ──────────────────────────────────────────────────────
# 5. Live PG: add the LaBSE column on all 8 version tables. Empty
#    column — purely additive, nothing destructive.
psql ... -f migrations/012-add-embedding-labse-columns.sql
psql ... -f migrations/013-add-embedding-labse-remaining-versions.sql

# ── BACK ON THE GPU BOX ──────────────────────────────────────────────
# 6. Push the locally-computed vectors up to live, table by table.
#    SSH keepalives + compression keep the long-running remote UPDATEs
#    from dropping. Per-table transaction; safe to retry.
LIVE_SSH_HOST=ubuntu@catholicdigitalcommons.org \
    ./scripts/sync_labse_to_live.sh
```

After step 6, live carries both embedding columns on every verse table
and `embedding_metadata` records both `(version_sigla, 'embedding')` and
`(version_sigla, 'embedding_labse')` rows. The API still queries the
`embedding` column (MiniLM); LaBSE waits for a follow-up that wires a
`model=` parameter into `/v3/search/semantic` and
`/v3/search/similar` plus a parallel embedding service on live.

The eventual cutover step — drop the MiniLM column, rename
`embedding_labse → embedding` — is drafted at
`docs/future-migrations/014-cutover-embedding-to-labse.sql`. Apply only
when there's an explicit decision to retire MiniLM (the comparison UI
results from search.bibleget.io are likely the deciding signal).
