<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$baseline = [];
foreach (file($root . '/scripts/complexity-baseline.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $entry = trim($line);
    if ($entry !== '' && $entry[0] !== '#') {
        $baseline[$entry] = true;
    }
}

$process = proc_open(
    [
        $root . '/vendor/bin/phpcs',
        '--standard=' . $root . '/phpcs.xml',
        '--sniffs=Generic.Metrics.CyclomaticComplexity',
        '--ignore-annotations',
        '--report=json',
        $root . '/src/',
    ],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root,
);
if (!is_resource($process)) {
    fwrite(STDERR, "could not start phpcs\n");
    exit(1);
}
$output = stream_get_contents($pipes[1]);
$errors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$status = proc_close($process);
$report = json_decode($output, true);
if (!is_array($report) || !isset($report['files']) || !is_array($report['files']) || $status > 2) {
    fwrite(STDERR, 'phpcs failed: ' . trim($errors) . "\n");
    exit(1);
}

$violations = [];
foreach ($report['files'] as $path => $file) {
    $relative = substr($path, strlen($root) + 1);
    $lines = file($path);
    if ($lines === false) {
        fwrite(STDERR, "could not read $relative\n");
        exit(1);
    }
    foreach ($file['messages'] as $message) {
        if ($message['type'] !== 'ERROR') {
            continue;
        }
        $source = implode('', array_slice($lines, $message['line'] - 1, 4));
        if (preg_match('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $match) !== 1) {
            fwrite(STDERR, "$relative:$message[line]: could not read function name\n");
            exit(1);
        }
        $violations[$relative . '::' . $match[1]] = true;
    }
}

$problems = [];
foreach ($violations as $entry => $_) {
    if (!isset($baseline[$entry])) {
        $problems[] = "$entry exceeds complexity 15";
    }
}
foreach ($baseline as $entry => $_) {
    if (!isset($violations[$entry])) {
        $problems[] = "$entry is a stale baseline entry";
    }
}

$baselineFiles = [];
foreach ($baseline as $entry => $_) {
    $baselineFiles[explode('::', $entry, 2)[0]] = true;
}
$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root),
    static fn (SplFileInfo $file): bool => !$file->isDir() || !in_array(
        $file->getFilename(),
        ['.', '..', '.git', 'vendor', 'node_modules'],
        true,
    ),
));
foreach ($files as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    $relative = substr($path, strlen($root) + 1);
    if (isset($baselineFiles[$relative])) {
        continue;
    }
    foreach (token_get_all((string)file_get_contents($path)) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $comment = $token[1];
        if (preg_match('/(?:phpcs:(?:disable|ignore)|@codingStandardsIgnore)[^\r\n]*CyclomaticComplexity/i', $comment) === 1
            || preg_match('/phpcs:(?:disable|ignore)(?:\s*(?:--[^\r\n]*)?)?(?:\r?\n|$)/i', $comment) === 1
        ) {
            $problems[] = "$relative:$token[2]: complexity suppression outside the writer baseline";
        }
    }
}

sort($problems);
if ($problems !== []) {
    fwrite(STDERR, implode("\n", $problems) . "\n");
    exit(1);
}
echo count($violations) . ' functions over 15 (baseline ' . count($baseline) . ")\n";
