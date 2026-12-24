<?php

declare(strict_types=1);

// Run every PHPUnit test file in exactly one of the requested CI shards.

$shard = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
$count = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
if ($shard === false || $count === false || $count < 1 || $shard < 0 || $shard >= $count) {
    fwrite(STDERR, "Usage: php scripts/ci-test-shard.php SHARD COUNT [CLOVER_FILE]\n");

    exit(2);
}

$root = dirname(__DIR__);
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests'));
foreach ($iterator as $entry) {
    if (!$entry->isFile() || !str_ends_with($entry->getFilename(), 'Test.php')) {
        continue;
    }
    $files[] = substr($entry->getPathname(), strlen($root) + 1);
}
sort($files, SORT_STRING);

$weights = json_decode((string)file_get_contents(__DIR__ . '/ci-test-weights.json'), true, flags: JSON_THROW_ON_ERROR);
$clover = $argv[3] ?? null;
if ($clover !== null) {
    // Coverage costs time per test: these thousands of short tests get the first shard to themselves.
    $weights['tests/Conformance/ImportFixturesTest.php'] = 1000;
}
usort($files, static function (string $a, string $b) use ($weights): int {
    return ($weights[$b] ?? 0.1) <=> ($weights[$a] ?? 0.1) ?: strcmp($a, $b);
});
$groups = array_fill(0, $count, []);
$totals = array_fill(0, $count, 0.0);
foreach ($files as $file) {
    $target = array_keys($totals, min($totals), true)[0];
    $groups[$target][] = $file;
    $totals[$target] += $weights[$file] ?? 0.1;
}

$config = new DOMDocument();
$config->load($root . '/phpunit.xml.dist');
$suites = $config->getElementsByTagName('testsuites')->item(0);
assert($suites instanceof DOMElement);
while ($suites->firstChild !== null) {
    $suites->removeChild($suites->firstChild);
}
$suite = $config->createElement('testsuite');
$suite->setAttribute('name', 'default');
foreach ($groups[$shard] as $file) {
    $suite->appendChild($config->createElement('file', $file));
}
$suites->appendChild($suite);
$path = tempnam($root, '_ci-shard-');
if ($path === false || $config->save($path) === false) {
    fwrite(STDERR, "Could not write PHPUnit shard configuration\n");

    exit(2);
}
printf("Shard %d/%d: %d of %d test files (estimated %.1f s)\n", $shard, $count, count($groups[$shard]), count($files), $totals[$shard]);
$settings = $clover === null ? ['-d', 'memory_limit=1G', '-d', 'pcov.enabled=0'] : ['-d', 'memory_limit=3G', '-d', 'pcov.enabled=1'];
$command = [PHP_BINARY, ...$settings, $root . '/vendor/bin/phpunit', '--configuration', $path];
if ($clover !== null) {
    // Compares the CPU time of two code paths, which line coverage slows down unequally.
    $timing = 'PlainLinesTest::testPlainLinesSkipTheScanner';
    array_push($command, '--coverage-clover', $clover, '--exclude-filter', $timing);
}
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $root);
exit(is_resource($process) ? proc_close($process) : 2);
