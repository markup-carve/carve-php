<?php

declare(strict_types=1);

/**
 * Reading a tree the caller built: what an export of a ProseMirror bridge tree or a decoded AST costs.
 *   php -n -d extension=ctype -d extension=mbstring -d extension=intl -d extension=dom bench/bench-tree-read.php [--runs 15]
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;

$at = array_search('--runs', $argv, true);
$runs = $at !== false && isset($argv[$at + 1]) ? (int)$argv[$at + 1] : 15;

$docs = [];
foreach (['lists-tables', 'prose', 'reference-heavy'] as $name) {
    $docs[$name] = (string)file_get_contents(__DIR__ . '/fixtures/' . $name . '.crv');
}

$time = static function (callable $fn) use ($runs): float {
    $fn();
    $times = [];
    for ($i = 0; $i < $runs; $i++) {
        $start = hrtime(true);
        $fn();
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);

    return $times[intdiv(count($times), 2)];
};

printf("%-16s %7s %10s %10s %10s %10s %10s\n", 'document', 'nodes', 'read', 'plain', 'markdown', 'pm-plain', 'parse+plain');
foreach ($docs as $name => $source) {
    $parsed = Carve::parse($source);
    $json = Carve::encodeTree($parsed);
    $tree = json_decode($json, true);
    $pm = (new ProseMirrorRenderer())->render($parsed);
    $bridge = new ProseMirrorToCarve();
    printf(
        "%-16s %7d %8.2fms %8.2fms %8.2fms %8.2fms %8.2fms\n",
        $name,
        substr_count($json, '"type"'),
        $time(static fn () => TreeReader::read($json)),
        $time(static fn () => (new PlainTextExporter())->export($tree)),
        $time(static fn () => (new MarkdownExporter())->export($tree)),
        $time(static fn () => (new PlainTextExporter())->export($bridge->toTree($pm))),
        $time(static fn () => (new PlainTextExporter())->export(Carve::parse($source))),
    );
}
