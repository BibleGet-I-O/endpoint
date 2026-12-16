<?php

declare(strict_types=1);

namespace BibleGet\Api\Migrations;

use BibleGet\Api\Database\SqlFileMigration;

/**
 * Sets the search language of the editions whose language is a code ("en"), which migration 002 missed: without it,
 * keyword search matched whole words only (see the SQL file).
 */
final class Version079SearchLanguageFromCode extends SqlFileMigration
{
    public function getDescription(): string
    {
        return 'ts_language from language codes: keyword search finds the other forms of a word';
    }

    protected function file(): string
    {
        return '079-search-language-from-code.sql';
    }
}
