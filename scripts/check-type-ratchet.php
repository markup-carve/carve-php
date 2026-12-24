<?php

declare(strict_types=1);

use MarkupCarve\Carve\Test\PublicApi\TypeRatchet;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @throws \RuntimeException
 *
 * @return array<string, array<string, int>>
 */
function countsOfCommit(string $root, string $commit): array
{
    $directory = sys_get_temp_dir() . '/type-ratchet-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $command = sprintf(
        'git -C %s archive %s src | tar -x -C %s',
        escapeshellarg($root),
        escapeshellarg($commit),
        escapeshellarg($directory),
    );
    exec('bash -o pipefail -c ' . escapeshellarg($command), $output, $status);
    if ($status !== 0) {
        throw new RuntimeException("Could not read src of $commit");
    }

    return (new TypeRatchet())->count($directory . '/src');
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
$baseCounts = null;
if ($counts !== $baseline) {
    // A difference that the base has too came with other merges: a pull request does not fail for it.
    $baseCounts = $baseRef === '' ? null : countsOfCommit($root, $baseRef);
    $warnOnly = getenv('TYPE_RATCHET_WARN') === '1';
    $failed = false;
    foreach ($counts as $scope => $metrics) {
        foreach ($metrics as $metric => $count) {
            $expected = $baseline[$scope][$metric] ?? null;
            if ($count === $expected) {
                continue;
            }
            $inherited = $baseCounts !== null && $count === ($baseCounts[$scope][$metric] ?? null);
            $failed = $failed || (!$warnOnly && !$inherited);
            fwrite(STDERR, sprintf(
                "::%s::Type ratchet: %s.%s is %d, the baseline has %s%s\n",
                $warnOnly || $inherited ? 'warning' : 'error',
                $scope,
                $metric,
                $count,
                $expected ?? 'no value',
                $inherited ? ', like the base' : '',
            ));
        }
    }
    if ($failed) {
        fwrite(STDERR, "Lower the baseline with --write-baseline after reducing debt\n");
        fwrite(STDERR, 'observed: ' . $ratchet->renderCounts($counts));
        fwrite(STDERR, 'baseline: ' . $ratchet->renderCounts($baseline));
        exit(1);
    }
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
