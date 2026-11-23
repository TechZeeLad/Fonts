<?php
/**
 * Drop-in font import. Scans data/import/ for font folders and .zip files and adds them to the library.
 * The container runs this every 30 seconds; you can also run it by hand:
 *
 *   docker compose exec -u www-data tzl-fonts php bin/import.php            (only new or changed folders)
 *   docker compose exec -u www-data tzl-fonts php bin/import.php --force    (re-import everything)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/Tzl/Kit.php';
require __DIR__ . '/../src/Store.php';
Tzl\Kit::boot(['root' => dirname(__DIR__), 'service' => 'fonts', 'name' => 'TechZeeLand Fonts', 'defaults' => App\Store::DEFAULTS]);
App\App::init();
$force = in_array('--force', $argv ?? [], true);
foreach (App\Importer::run($force) as $line) {
    fwrite(STDOUT, '[import] ' . $line . "\n");
}
