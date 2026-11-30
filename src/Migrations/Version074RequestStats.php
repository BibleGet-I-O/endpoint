<?php

declare(strict_types=1);

namespace BibleGet\Api\Migrations;

use BibleGet\Api\Database\SqlFileMigration;

/**
 * Statistics distilled from the request log (see the SQL file).
 */
final class Version074RequestStats extends SqlFileMigration
{
    public function getDescription(): string
    {
        return 'stats_*: request statistics distilled from the request log';
    }

    protected function file(): string
    {
        return '074-request-stats.sql';
    }
}
