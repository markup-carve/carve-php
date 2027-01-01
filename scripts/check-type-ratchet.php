<?php

declare(strict_types=1);

use MarkupCarve\Carve\Test\PublicApi\TypeRatchet;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Counts the source of a commit in a process of its own, because the counters reflect on loaded classes.
 *
 * @throws \RuntimeException
 *
 * @return array<string, array<string, int>>
 */
function countsOfCommit(string $root, string $commit): array
{
    $directory = sys_get_temp_dir() . '/type-ratchet-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $command = sprintf(
        // Not `git archive`: it leaves out `tests/`, which is marked export-ignore.
        'GIT_INDEX_FILE=%3$s/.index git -C %1$s --work-tree=%3$s checkout --quiet %2$s -- src tests/PublicApi'
            . ' && %4$s %5$s --count-tree=%3$s',
        escapeshellarg($root),
        escapeshellarg($commit),
        escapeshellarg($directory),
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__FILE__),
    );
    try {
        exec($command, $output, $status);
        if ($status !== 0) {
            throw new RuntimeException("Could not count the source of $commit");
        }

        return (new TypeRatchet())->decodeCounts(implode("\n", $output), true);
    } finally {
        exec('rm -rf -- ' . escapeshellarg($directory));
    }
}

$tree = getopt('', ['count-tree:'])['count-tree'] ?? null;
if (is_string($tree)) {
    foreach (['TypeRatchet', 'PublicSurface', 'KindCompareCounter'] as $name) {
        if (!is_file("$tree/tests/PublicApi/$name.php")) {
            throw new RuntimeException("The tree has no $name");
        }
    }
    // Before the autoloader of Composer, so that every project class comes from the tree.
    spl_autoload_register(static function (string $class) use ($tree): void {
        foreach (['MarkupCarve\\Carve\\Test\\' => 'tests', 'MarkupCarve\\Carve\\' => 'src'] as $prefix => $directory) {
            if (str_starts_with($class, $prefix)) {
                $file = "$tree/$directory/" . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
    }, true, true);
    $ratchet = new TypeRatchet();
    echo $ratchet->renderCounts($ratchet->count("$tree/src"));
    exit(0);
}

$root = dirname(__DIR__);
$baselinePath = $root . '/tests/PublicApi/type-ratchet-baseline.json';
$ratchet = new TypeRatchet();
$counts = $ratchet->count($root . '/src');
$currentPhpstanBaseline = (string)file_get_contents($root . '/tests/PublicApi/phpstan-max-baseline.neon');
$currentPhpstanEntries = $ratchet->phpstanBaselineEntries($currentPhpstanBaseline);
$baseline = is_file($baselinePath) ? $ratchet->decodeCounts((string)file_get_contents($baselinePath), true) : null;
$arguments = $_SERVER['argv'] ?? [];
if (!is_array($arguments)) {
    $arguments = [];
}
if (in_array('--write-baseline', $arguments, true)) {
    if ($baseline !== null) {
        foreach ($counts as $scope => $metrics) {
            foreach ($metrics as $metric => $count) {
                if (isset($baseline[$scope][$metric]) && $count > $baseline[$scope][$metric]) {
                    fwrite(STDERR, "$scope.$metric increased: {$baseline[$scope][$metric]} -> $count\n");
                    exit(1);
                }
            }
        }
    }
    file_put_contents($baselinePath, $ratchet->renderCounts($counts));
    echo $ratchet->renderCounts($counts);
    exit(0);
}
if ($baseline === null) {
    fwrite(STDERR, "Type ratchet baseline is missing\n");
    exit(1);
}
$baseRef = (string)getenv('TYPE_RATCHET_BASE_REF');
$previous = null;
if ($baseRef !== '') {
    exec(sprintf(
        'git -C %s show %s 2>/dev/null',
        escapeshellarg($root),
        escapeshellarg("$baseRef:tests/PublicApi/type-ratchet-baseline.json"),
    ), $previousLines, $status);
    $previous = $status === 0 ? $ratchet->decodeCounts(implode("\n", $previousLines), true) : null;
}
// Counting the base takes seconds, and it matters only where a count differs or the baseline rises. The old source may
// not even load beside new dependencies.
$rises = false;
foreach ($baseline as $scope => $metrics) {
    foreach ($metrics as $metric => $count) {
        $rises = $rises || $count > ($previous[$scope][$metric] ?? $count);
    }
}
$baseCounts = $previous !== null && ($counts !== $baseline || $rises) ? countsOfCommit($root, $baseRef) : null;
$own = $ratchet->ownDifferences($counts, $baseline, $previous, $baseCounts);
$warnOnly = getenv('TYPE_RATCHET_WARN') === '1';
foreach ($counts as $scope => $metrics) {
    foreach ($metrics as $metric => $count) {
        $expected = $baseline[$scope][$metric] ?? null;
        if ($count !== $expected) {
            $level = !$warnOnly && in_array("$scope.$metric", $own, true) ? 'error' : 'warning';
            $expected ??= 'no value';
            fwrite(STDERR, "::$level::Type ratchet: $scope.$metric is $count, the baseline has $expected\n");
        }
    }
}
if ($own !== [] && !$warnOnly) {
    fwrite(STDERR, "Lower the baseline with --write-baseline after reducing debt\n");
    fwrite(STDERR, 'observed: ' . $ratchet->renderCounts($counts));
    fwrite(STDERR, 'baseline: ' . $ratchet->renderCounts($baseline));
    exit(1);
}
if ($baseRef !== '') {
    $baseItems = [
        'tests/PublicApi/type-ratchet-baseline.json' => (string)file_get_contents($baselinePath),
        'tests/PublicApi/phpstan-max-baseline.neon' => $currentPhpstanBaseline,
    ];
    foreach ($baseItems as $path => $current) {
        $process = proc_open(['git', 'show', "$baseRef:$path"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not read base baseline');
        }
        $text = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0 && str_contains($error, 'exists on disk, but not in')) {
            continue;
        }
        if ($status !== 0) {
            fwrite(STDERR, "Could not read $baseRef:$path: $error\n");
            exit(1);
        }
        if (str_ends_with($path, '.neon')) {
            $previousEntries = $ratchet->phpstanBaselineEntries($text);
            foreach ($currentPhpstanEntries as $entry => $count) {
                if ($count > ($previousEntries[$entry] ?? 0)) {
                    fwrite(STDERR, "PHPStan max baseline has a new or increased diagnostic\n");
                    exit(1);
                }
            }

            continue;
        }
        $previous = $ratchet->decodeCounts($text, true);
        // The base may already count more than its file says; only a rise above both is new.
        $allowed = $ratchet->allowedRises($root, $baseRef);
        foreach ($baseline as $scope => $metrics) {
            foreach ($metrics as $metric => $count) {
                if (!isset($previous[$scope][$metric])) {
                    continue;
                }
                $before = max($previous[$scope][$metric], $baseCounts[$scope][$metric] ?? 0);
                if ($count > $before + ($allowed["$scope.$metric"] ?? 0)) {
                    fwrite(STDERR, "$scope.$metric baseline rose from $before to $count\n");
                    exit(1);
                }
            }
        }
    }
}
echo $ratchet->renderCounts($counts);
