<?php

declare(strict_types=1);

namespace BibleGet\Api\Migrations;

use BibleGet\Api\Database\SqlFileMigration;

/**
 * "Prv", "Zep" and "Ti", the New American Bible's abbreviations for Proverbs, Zephaniah and Titus, in biblebooks_abbr
 * ENGLISH (see the SQL file).
 */
final class Version075NabreBookAbbreviations extends SqlFileMigration
{
    public function getDescription(): string
    {
        return 'biblebooks_abbr: Prv, Zep, Ti (en) for Proverbs, Zephaniah, Titus';
    }

    protected function file(): string
    {
        return '075-nabre-book-abbreviations.sql';
    }
}
