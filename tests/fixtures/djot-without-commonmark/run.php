<?php

declare(strict_types=1);

// Imports the Djot sources in the JSON list on stdin with league/commonmark out of the autoloader's reach.

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;

$root = dirname(__DIR__, 3);
$loader = require $root . '/vendor/autoload.php';
$loader->unregister();
spl_autoload_register(static function (string $class) use ($loader): void {
    if (!str_starts_with($class, 'League\\CommonMark\\')) {
        $loader->loadClass($class);
    }
});

$report = [];
foreach (json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $source) {
    try {
        $report[] = Carve::importDocument($source, null, new PhpImport(ImportFormat::Djot))->source;
    } catch (Throwable $e) {
        $report[] = get_class($e) . ': ' . $e->getMessage();
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
