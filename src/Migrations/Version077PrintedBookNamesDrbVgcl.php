<?php

declare(strict_types=1);

namespace BibleGet\Api\Migrations;

use BibleGet\Api\Database\SqlFileMigration;

/**
 * The Douay-Rheims and the Clementine Vulgate name their books as they are printed ("1 Kings" for 1 Samuel,
 * "3 Kings", "I Regum", "1 Esdras", ...), so that book_names=edition reads them (see the SQL file).
 */
final class Version077PrintedBookNamesDrbVgcl extends SqlFileMigration
{
    public function getDescription(): string
    {
        return 'DRB_idx, VGCL_idx: the printed book names and abbreviations (1-4 Kings, I-IV Regum, 1-2 Esdras, ...)';
    }

    protected function file(): string
    {
        return '077-printed-book-names-drb-vgcl.sql';
    }
}
