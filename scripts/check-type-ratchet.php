<?php

declare(strict_types=1);

use MarkupCarve\Carve\Test\PublicApi\TypeRatchet;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$baselinePath = $root . '/tests/PublicApi/type-ratchet-baseline.json';
$ratchet = new TypeRatchet();
$counts = $ratchet->count($root . '/src');
$baseline = is_file($baselinePath) ? $ratchet->decodeCounts((string)file_get_contents($baselinePath)) : null;
$arguments = $_SERVER['argv'] ?? [];
if (!is_array($arguments)) {
    $arguments = [];
}
if (in_array('--write-baseline', $arguments, true)) {
    if ($baseline !== null) {
        foreach ($counts as $scope => $metrics) {
            foreach ($metrics as $metric => $count) {
                if ($count > ($baseline[$scope][$metric] ?? -1)) {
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
if ($counts !== $baseline) {
    fwrite(STDERR, "Type ratchet differs from baseline; lower it with --write-baseline after reducing debt\n");
    fwrite(STDERR, 'observed: ' . $ratchet->renderCounts($counts));
    fwrite(STDERR, 'baseline: ' . $ratchet->renderCounts($baseline));
    exit(1);
}
$baseRef = getenv('TYPE_RATCHET_BASE_REF');
if (is_string($baseRef) && $baseRef !== '') {
    $baseBaseline = $root . '/tests/PublicApi/phpstan-max-baseline.neon';
    $baseItems = [
        'tests/PublicApi/type-ratchet-baseline.json' => (string)file_get_contents($baselinePath),
        'tests/PublicApi/phpstan-max-baseline.neon' => (string)file_get_contents($baseBaseline),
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
            preg_match_all('~^\s*count:\s*(\d+)\s*$~m', $text, $oldCounts);
            preg_match_all('~^\s*count:\s*(\d+)\s*$~m', $current, $newCounts);
            $oldTotal = array_sum(array_map('intval', $oldCounts[1]));
            $newTotal = array_sum(array_map('intval', $newCounts[1]));
            if ($newTotal > $oldTotal) {
                fwrite(STDERR, "PHPStan max baseline rose from $oldTotal to $newTotal\n");
                exit(1);
            }

            continue;
        }
        $previous = $ratchet->decodeCounts($text);
        foreach ($baseline as $scope => $metrics) {
            foreach ($metrics as $metric => $count) {
                if ($count > ($previous[$scope][$metric] ?? -1)) {
                    fwrite(STDERR, "$scope.$metric baseline rose from {$previous[$scope][$metric]} to $count\n");
                    exit(1);
                }
            }
        }
    }
}
echo $ratchet->renderCounts($counts);
