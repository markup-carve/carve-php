<?php

declare(strict_types=1);

use MarkupCarve\Carve\Test\PublicApi\PublicSurface;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

$fix = ($argv[1] ?? null) === '--fix';
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$declared = [];
$missing = [];
$publicInternal = [];
$edits = 0;

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src')) as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $source = (string)file_get_contents($file->getPathname());
    $nodes = $parser->parse($source);
    if ($nodes === null) {
        continue;
    }
    $traverser = new NodeTraverser(new NameResolver());
    $nodes = $traverser->traverse($nodes);
    $changes = [];
    foreach ($finder->findInstanceOf($nodes, PhpParser\Node\Stmt\ClassLike::class) as $node) {
        if ($node->name === null) {
            continue;
        }
        $name = $node->namespacedName->toString();
        $declared[$name] = true;
        $doc = $node->getDocComment();
        $internal = $doc !== null && preg_match('~(?:^|\s)@internal\b~', $doc->getText()) === 1;
        if (isset(PublicSurface::CLASSES[$name])) {
            if ($internal) {
                $publicInternal[] = $name;
            }
            continue;
        }
        if ($internal) {
            continue;
        }
        $missing[] = $name;
        if (!$fix) {
            continue;
        }
        if ($doc !== null) {
            $old = $doc->getText();
            if (preg_match('~\n([ \t]*)\* @[a-z]~i', $old, $tag, PREG_OFFSET_CAPTURE) === 1) {
                $new = substr($old, 0, $tag[0][1]) . "\n" . $tag[1][0] . '* @internal' . substr($old, $tag[0][1]);
            } else {
                $new = preg_replace('~\n([ \t]*)\*/$~', "\n$1*\n$1* @internal\n$1*/", $old);
            }
            if ($new === null || $new === $old) {
                $summary = trim(substr($old, 3, -2));
                $new = "/**\n * " . ($summary === '' ? 'Internal engine type.' : $summary) . "\n *\n * @internal\n */";
            }
            $changes[] = [$doc->getStartFilePos(), $doc->getEndFilePos() + 1, $new];
        } else {
            $at = $node->getStartFilePos();
            $lineStart = strrpos(substr($source, 0, $at), "\n");
            $indent = substr($source, ($lineStart === false ? -1 : $lineStart) + 1, $at - ($lineStart === false ? -1 : $lineStart) - 1);
            $changes[] = [$at, $at, "/**\n" . $indent . " * Internal engine type.\n" . $indent . " *\n"
                . $indent . " * @internal\n" . $indent . " */\n" . $indent];
        }
    }
    if ($changes !== []) {
        usort($changes, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($changes as [$start, $end, $replacement]) {
            $source = substr_replace($source, $replacement, $start, $end - $start);
            $edits++;
        }
        file_put_contents($file->getPathname(), $source);
    }
}

$undocumented = array_diff(array_keys(PublicSurface::CLASSES), array_keys($declared));
if ($publicInternal !== [] || $undocumented !== [] || (!$fix && $missing !== [])) {
    foreach ($publicInternal as $name) {
        fwrite(STDERR, "Documented type marked @internal: $name\n");
    }
    foreach ($undocumented as $name) {
        fwrite(STDERR, "Documented type missing from src: $name\n");
    }
    foreach ($fix ? [] : $missing as $name) {
        fwrite(STDERR, "Unmarked hidden type: $name\n");
    }
    exit(1);
}

echo count($declared) . ' engine types checked; ' . count(PublicSurface::CLASSES) . " documented; $edits annotated\n";
