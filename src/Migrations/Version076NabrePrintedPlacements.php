<?php

declare(strict_types=1);

namespace BibleGet\Api\Migrations;

use BibleGet\Api\Database\SqlFileMigration;

/**
 * NABRE Nm 25:19, Tb 6:1 and Dn 11:1, printed under the heading of another chapter (26, 5, 10): their rows record it
 * in printed_chapter, and the outline titles and introduction citations that point at them follow (see the SQL file).
 */
final class Version076NabrePrintedPlacements extends SqlFileMigration
{
    public function getDescription(): string
    {
        return 'NABRE: Nm 25:19, Tb 6:1, Dn 11:1 printed under chapters 26, 5, 10';
    }

    protected function file(): string
    {
        return '076-nabre-printed-placements.sql';
    }
}
