-- 078: applications.is_internal marks this project's own tools.
--
-- GET /statistics reports how many approved developer projects there are. The live test suite (minted by
-- scripts/mint-live-test-key.php) and Claude Code's development key are ordinary projects to the rest of the API: their
-- keys are rate limited like a client's, so they cannot be is_system, which lifts the limits. is_internal only leaves
-- them out of the public count. Both have an owner id that is no Zitadel user. Idempotent.
--
-- Run by Doctrine (src/Migrations/Version078InternalApplications.php): no BEGIN/COMMIT.

ALTER TABLE applications ADD COLUMN IF NOT EXISTS is_internal BOOLEAN NOT NULL DEFAULT FALSE;

UPDATE applications SET is_internal = TRUE
WHERE zitadel_user_id IN ('bibleget-live-tests', 'claude-code-development') AND NOT is_internal;
