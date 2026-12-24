<?php

declare(strict_types=1);

// Drop a file from the Clover reports of shards that never ran it when another shard did.
// Lines of a file no test ran are guessed, and some of them the coverage driver never reports.

$reports = array_slice($argv, 1);
if ($reports === []) {
    fwrite(STDERR, "Usage: php scripts/ci-coverage-unrun.php CLOVER_FILE...\n");

    exit(2);
}

$load = static function (string $report): DOMXPath {
    $document = new DOMDocument();
    if (!$document->load($report)) {
        fwrite(STDERR, "Could not read $report\n");

        exit(1);
    }

    return new DOMXPath($document);
};

$run = [];
foreach ($reports as $report) {
    foreach ($load($report)->query('//file[line[@count > 0]]/@name') ?: [] as $name) {
        $run[$name->nodeValue] = true;
    }
}

foreach ($reports as $report) {
    $xpath = $load($report);
    $dropped = 0;
    foreach (iterator_to_array($xpath->query('//file[not(line[@count > 0])]') ?: []) as $file) {
        if ($file instanceof DOMElement && isset($run[$file->getAttribute('name')])) {
            $file->remove();
            $dropped++;
        }
    }
    if ($xpath->document->save($report) === false) {
        exit(1);
    }
    printf("%s: %d files dropped\n", $report, $dropped);
}
