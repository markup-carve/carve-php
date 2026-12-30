<?php

declare(strict_types=1);

// Imports Djot with league/commonmark out of the autoloader's reach.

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
foreach (["# Hi\n\n{.a}\nText *b*\n", "- a\n- b\n", "- a\n\n- b\n", "x[^n]\n\n[^n]: note\n"] as $source) {
    try {
        $report[] = Carve::importDocument($source, null, new PhpImport(ImportFormat::Djot))->source;
    } catch (Throwable $e) {
        $report[] = get_class($e) . ': ' . $e->getMessage();
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
