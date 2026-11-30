-- 074: statistics distilled from the request log (#97).
--
-- requests_log__YYYY is operational data: it serves debugging and abuse
-- handling, and bin/request-stats purges it after 12 months. What outlives it
-- is here, with no query text, IP address, header or per-request row:
--
--   stats_requests_monthly  requests per month, source, application and client
--   stats_quarter_hourly    requests per 15 minutes and source (growth and peaks)
--   stats_verse_yearly      hits per verse, per year, edition and source
--   stats_domains_yearly    requests per year by the domain an application registered
--   stats_countries_monthly requests per month by country (imported v3 history only:
--                           v4 stores no geolocation)
--   stats_state             bookkeeping (last_month = last month distilled)
--
-- source: 'client' = a developer project or a plugin installation, 'reader' =
-- an is_system application (the website's own reader and read keys: it shows
-- whole chapters of every edition, so it is not "quoting"), 'anonymous' = no
-- credential, 'probe' = uptime-monitor traffic (imported v3 history).
--
-- application_id is the nil UUID where there is no application (plugin
-- installations, anonymous requests, imported v3 history).

CREATE TABLE IF NOT EXISTS stats_state (
    k  TEXT PRIMARY KEY,
    v  TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS stats_requests_monthly (
    month           DATE NOT NULL,
    source          TEXT NOT NULL CHECK (source IN ('client', 'reader', 'anonymous', 'probe')),
    application_id  UUID NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000',
    client          TEXT NOT NULL DEFAULT '',
    requests        INTEGER NOT NULL CHECK (requests >= 0),
    PRIMARY KEY (month, source, application_id, client)
);

CREATE TABLE IF NOT EXISTS stats_quarter_hourly (
    ts        TIMESTAMP NOT NULL,
    source    TEXT NOT NULL CHECK (source IN ('client', 'reader', 'anonymous', 'probe')),
    requests  INTEGER NOT NULL CHECK (requests >= 0),
    PRIMARY KEY (ts, source)
);

CREATE TABLE IF NOT EXISTS stats_verse_yearly (
    year            SMALLINT NOT NULL,
    source          TEXT NOT NULL CHECK (source IN ('client', 'reader', 'anonymous', 'probe')),
    application_id  UUID NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000',
    version         TEXT NOT NULL,
    book            SMALLINT NOT NULL,
    chapter         SMALLINT NOT NULL,
    -- 0 where the edition's chapter could not be expanded to verses
    verse           SMALLINT NOT NULL,
    -- a verse asked for by number (a single verse or a range)
    explicit_hits   INTEGER NOT NULL DEFAULT 0 CHECK (explicit_hits >= 0),
    -- a verse inside a whole chapter that was asked for
    chapter_hits    INTEGER NOT NULL DEFAULT 0 CHECK (chapter_hits >= 0),
    PRIMARY KEY (year, source, application_id, version, book, chapter, verse)
);
CREATE INDEX IF NOT EXISTS stats_verse_yearly_top_idx ON stats_verse_yearly (source, year, explicit_hits DESC);

CREATE TABLE IF NOT EXISTS stats_domains_yearly (
    year            SMALLINT NOT NULL,
    application_id  UUID NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000',
    domain          TEXT NOT NULL,
    requests        INTEGER NOT NULL CHECK (requests >= 0),
    PRIMARY KEY (year, application_id, domain)
);

CREATE TABLE IF NOT EXISTS stats_countries_monthly (
    month     DATE NOT NULL,
    country   CHAR(2) NOT NULL,
    requests  INTEGER NOT NULL CHECK (requests >= 0),
    PRIMARY KEY (month, country)
);
