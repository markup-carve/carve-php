<?php

declare(strict_types=1);

/**
 * Writes docs/api.md from the public classes of the 0.2 engine; `--check` fails when the file is stale.
 */

use MarkupCarve\Carve\Test\PublicApi\PublicSignatureSnapshot;
use MarkupCarve\Carve\Test\PublicApi\PublicSurface;

require dirname(__DIR__) . '/vendor/autoload.php';

$path = dirname(__DIR__) . '/docs/api.md';
$snapshotPath = dirname(__DIR__) . '/tests/PublicApi/public-surface.json';
$text = PublicSurface::reference();
$snapshot = (new PublicSignatureSnapshot())->render();
$arguments = $_SERVER['argv'] ?? [];
if (!is_array($arguments)) {
    $arguments = [];
}
if (in_array('--check', $arguments, true)) {
    if (!is_file($path) || file_get_contents($path) !== $text) {
        fwrite(STDERR, "docs/api.md is stale: run php scripts/api-reference.php\n");
        exit(1);
    }
    if (!is_file($snapshotPath) || file_get_contents($snapshotPath) !== $snapshot) {
        fwrite(STDERR, "Public reflection snapshot is stale: run php scripts/api-reference.php --write-snapshot\n");
        exit(1);
    }
    exit(0);
}
if (in_array('--write-snapshot', $arguments, true)) {
    file_put_contents($snapshotPath, $snapshot);
    exit(0);
}
if (!is_dir(dirname($path))) {
    mkdir(dirname($path), 0777, true);
}
file_put_contents($path, $text);
file_put_contents($snapshotPath, $snapshot);
