<?php

declare(strict_types=1);

require_once __DIR__ . '/ApiValidationChecks.php';
require_once __DIR__ . '/ApiGenerator.php';
require_once __DIR__ . '/ApiEnumGenerator.php';
require_once __DIR__ . '/ApiValueNames.php';
require_once __DIR__ . '/ApiRelations.php';
require_once __DIR__ . '/ApiMapGenerator.php';
require_once __DIR__ . '/ApiDataGenerator.php';
require_once __DIR__ . '/ApiChildMethod.php';
require_once __DIR__ . '/ApiRewriterGenerator.php';

$root = dirname(__DIR__);
$files = (new ApiGenerator($root))->generate();
$formatter = $root . '/vendor/bin/phpcbf';
if (!is_file($formatter)) {
    fwrite(STDERR, "Install development dependencies before generating the checked-in AST API\n");
    exit(1);
}
$scratch = $root . '/_api-generated';
$scratchFiles = [];
foreach ($files as $file => $code) {
    $scratchFile = $scratch . substr($file, strlen($root));
    if (!is_dir(dirname($scratchFile))) {
        mkdir(dirname($scratchFile), 0777, true);
    }
    file_put_contents($scratchFile, $code);
    $scratchFiles[$file] = $scratchFile;
}
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($formatter)
    . ' --standard=' . escapeshellarg($root . '/phpcs.xml') . ' --parallel=4 '
    . implode(' ', array_map('escapeshellarg', array_values($scratchFiles)))
    . ' > ' . escapeshellarg($root . '/_api-format.out') . ' 2>&1';
exec($command, $output, $status);
if ($status > 2) {
    fwrite(STDERR, "AST formatting failed; see _api-format.out\n");
    exit(1);
}
foreach ($scratchFiles as $file => $scratchFile) {
    $files[$file] = (string) file_get_contents($scratchFile);
}
$check = in_array('--check', $argv, true);
$unexpected = [];
foreach ([$root . '/src/Ast/Node', $root . '/src/Ast/Value', $root . '/src/Ast/Enum'] as $directory) {
    foreach (glob($directory . '/*.php') ?: [] as $file) {
        if (!isset($files[$file])) {
            $unexpected[] = $file;
        }
    }
}
if ($unexpected !== []) {
    fwrite(STDERR, 'Unexpected generated API files: ' . implode(', ', $unexpected) . "\n");
    exit(1);
}
foreach ($files as $file => $code) {
    if ($check) {
        $current = is_file($file) ? (string) file_get_contents($file) : '';
        if ($current !== $code) {
            $have = explode("\n", $current);
            $want = explode("\n", $code);
            $line = 0;
            while (($have[$line] ?? null) === ($want[$line] ?? null)) {
                $line++;
            }
            fwrite(STDERR, "$file is out of date: run php scripts/generate-api.php\n"
                . 'First difference at line ' . ($line + 1) . "\n  checked in: " . ($have[$line] ?? '(end of file)')
                . "\n  generated:  " . ($want[$line] ?? '(end of file)') . "\n");
            exit(1);
        }
        continue;
    }
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $code);
}
echo $check ? "Generated AST API is current\n" : 'Wrote ' . count($files) . " generated AST files\n";
