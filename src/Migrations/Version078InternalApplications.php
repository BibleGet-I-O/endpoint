<?php

declare(strict_types=1);

namespace BibleGet\Api\Migrations;

use BibleGet\Api\Database\SqlFileMigration;

/**
 * applications.is_internal marks this project's own tools, which the public statistics do not count as developer
 * projects (see the SQL file).
 */
final class Version078InternalApplications extends SqlFileMigration
{
    public function getDescription(): string
    {
        return "applications.is_internal: this project's own tools, left out of the public count of developer projects";
    }

    protected function file(): string
    {
        return '078-internal-applications.sql';
    }
}
