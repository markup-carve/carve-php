<?php

declare(strict_types=1);

/**
 * Generates src/Generated/Tables.php from the normative data files in spec/data.
 *
 * Run: php scripts/generate-tables.php [--check]
 * With --check it exits 1 when the checked-in file differs (the drift test runs the same code).
 */

$root = dirname(__DIR__);
$target = $root . '/src/Generated/Tables.php';

require_once $root . '/scripts/TableGenerator.php';
require_once $root . '/scripts/ImportTableGenerator.php';
require_once $root . '/scripts/WriterTableGenerator.php';
require_once $root . '/scripts/WriterSyntaxGenerator.php';
require_once $root . '/scripts/LintRuleGenerator.php';
require_once $root . '/scripts/CharacterTableGenerator.php';

$writerSyntax = new WriterSyntaxGenerator($root . '/spec/data');
$lintFiles = LintRuleGenerator::generateFiles($root . '/spec/data');
$files = [
    $target => TableGenerator::generate($root . '/spec/data'),
    $root . '/src/Generated/UnicodeTables.php' => TableGenerator::generateUnicode($root . '/spec/data'),
    $root . '/src/Generated/CharacterTables.php' => CharacterTableGenerator::generate(),
    $root . '/src/Generated/ImportTables.php' => ImportTableGenerator::generate($root . '/spec/data'),
    $root . '/src/Generated/WriterTables.php' => WriterTableGenerator::generate($root . '/spec/data'),
    $root . '/src/Generated/WriterDelimiters.php' => $writerSyntax->delimiters(),
    $root . '/src/Generated/WriterInline.php' => $writerSyntax->inline(),
    $root . '/src/Generated/WriterBlocks.php' => $writerSyntax->blocks(),
    $root . '/src/Generated/WriterPositions.php' => $writerSyntax->positions(),
    ...array_combine(
        array_map(static fn (string $path): string => $root . '/' . $path, array_keys($lintFiles)),
        array_values($lintFiles),
    ),
];
$generatedDirectory = $root . '/resources/generated/lint-rules';
$unexpected = array_diff(glob($generatedDirectory . '/*.php') ?: [], array_keys($files));
if ($unexpected !== []) {
    fwrite(STDERR, 'Unexpected generated lint rule files: ' . implode(', ', $unexpected) . "\n");
    exit(1);
}
if (in_array('--check', $argv, true)) {
    foreach ($files as $file => $code) {
        $current = is_file($file) ? file_get_contents($file) : '';
        if ($current !== $code) {
            fwrite(STDERR, basename($file) . " is out of date: run php scripts/generate-tables.php\n");
            exit(1);
        }
        if (str_starts_with($file, $generatedDirectory . '/')) {
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $syntax, $status);
            if ($status !== 0) {
                fwrite(STDERR, implode("\n", $syntax) . "\n");
                exit(1);
            }
            $syntax = [];
        }
    }
    echo "Generated tables are current\n";
    exit(0);
}
foreach ($files as $file => $code) {
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $code);
    echo "wrote $file\n";
}
