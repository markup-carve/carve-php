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
$events = null;
if ($clover !== null) {
    // Compares the CPU time of two code paths, which line coverage slows down unequally.
    $timing = 'PlainLinesTest::testPlainLinesSkipTheScanner';
    array_push($command, '--coverage-clover', $clover, '--exclude-filter', $timing);
    // The progress dots do not name the test that a crash ends.
    $events = tempnam(sys_get_temp_dir(), 'ci-shard-events-');
    if ($events !== false) {
        array_push($command, '--log-teamcity', $events);
    }
    // With pcov, each PHP call takes C stack too, and trees nested thousands of levels overflow the usual 8 MB.
    $raise = 'ulimit -s 65520 || echo "Could not raise the stack limit: deeply nested tests may crash" >&2; exec "$@"';
    $command = ['sh', '-c', $raise, 'sh', ...$command];
    // PHPUnit runs in the root. A report of an earlier run must not pass for one of this run.
    chdir($root);
    if (is_file($clover) && !unlink($clover)) {
        fprintf(STDERR, "Shard %d/%d: cannot remove the earlier report %s\n", $shard, $count, $clover);
        exit(2);
    }
}
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $root);
if (!is_resource($process)) {
    exit(2);
}
// proc_close() does not tell a signal from an exit status.
while (($status = proc_get_status($process))['running']) {
    usleep(100000);
}
$exit = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
// A failed write can leave an empty or cut file.
$unreported = $clover !== null
    && (!is_file($clover) || !str_ends_with(rtrim((string)file_get_contents($clover, offset: max(0, filesize($clover) - 64))), '</coverage>'));
// PHPUnit itself ends with 0, 1 or 2.
if ($status['signaled'] || $exit > 2 || $unreported) {
    $how = $status['signaled'] ? sprintf('was killed by signal %d (exit status %d)', $status['termsig'], $exit) : "ended with exit status $exit";
    fprintf(STDERR, "\nShard %d/%d %s; %s\n", $shard, $count, $how, lastTest($events ?: null));
}
if (is_string($events)) {
    unlink($events);
}
// PHPUnit ends with 0 where it only could not write the report.
exit($unreported ? max($exit, 1) : $exit);

/**
 * Names the last test in a TeamCity log of PHPUnit and says whether it finished.
 */
function lastTest(?string $events): string
{
    $log = $events === null ? false : fopen($events, 'r');
    if ($log === false) {
        return 'the last test is not known';
    }
    $test = null;
    $finished = false;
    $started = <<<'REGEX'
        /^##teamcity\[testStarted name='((?:[^|']|\|.)*+)'(?: locationHint='php_qn:.*?::\\((?:[^|']|\|.)*+)')?/
        REGEX;
    while (($line = fgets($log)) !== false) {
        if (preg_match($started, $line, $match) === 1) {
            $test = strtr($match[2] ?? $match[1], ['||' => '|', "|'" => "'", '|n' => '\n', '|r' => '\r', '|[' => '[', '|]' => ']']);
            $finished = false;
        } elseif (str_starts_with($line, '##teamcity[testFinished ')) {
            $finished = true;
        }
    }
    fclose($log);
    if ($test === null) {
        return 'no test started';
    }

    return ($finished ? 'the last test, which finished, was ' : 'it died in the test ') . $test;
}
