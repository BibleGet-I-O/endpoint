<?php

/**
 * Loads the statistics distilled from the v3 request log into a v4 database (see V3StatsImporter for the five
 * input files). Run once per environment, from a local checkout through an SSH tunnel like the other scripts
 * (scripts/ is not deployed):
 *
 *   ssh -N -L 15432:127.0.0.1:5432 ubuntu@catholicdigitalcommons.org &
 *   export DB_HOST=127.0.0.1 DB_PORT=15432 DB_NAME=... DB_USER=... DB_PASS=...
 *   php scripts/import-v3-stats.php <directory with monthly.tsv verses.tsv domains.tsv quarter.tsv counter.tsv>
 *
 * Migration 074 must be applied first. The database name is printed first; check it.
 */

declare(strict_types=1);

use BibleGet\Api\Database\Connection;
use BibleGet\Api\Services\RequestStats\V3StatsImporter;
use BibleGet\Api\Util\EnvLoader;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

EnvLoader::create($root)->safeLoad();

$dir = $argv[1] ?? '';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "Usage: php scripts/import-v3-stats.php <directory>\n");
    exit(2);
}

$pdo  = Connection::getConnection();
$name = $pdo->query('SELECT current_database()');
fwrite(STDERR, 'Database: ' . ( $name === false ? '?' : $name->fetchColumn() ) . "\n");

try {
    foreach (( new V3StatsImporter($pdo) )->import($dir) as $file => $rows) {
        printf("%-10s %d rows\n", $file, $rows);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
