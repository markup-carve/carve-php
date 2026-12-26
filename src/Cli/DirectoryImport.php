<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use FilesystemIterator;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HeadingTargets;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options as TypedOptions;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Staged Markdown tree conversion. The target is published only after all entries and links are checked.
 *
 * @internal
 */
final class DirectoryImport
{
    /**
     * @return array{files: int, assets: int, review: int, skipped: int, report: string}
     */
    public static function run(string $source, string $output, ?ImportLossReport $losses = null): array
    {
        $root = realpath($source);
        if ($root === false || !is_dir($root)) {
            throw new RuntimeException("source is not a directory: $source");
        }
        HubImporter::requireLibrary(ImportFormat::Gfm);
        $final = self::futurePath($output);
        if (file_exists($final) || is_link($final)) {
            throw new RuntimeException("output already exists: $final");
        }
        if ($final === $root || str_starts_with($final, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('output must be outside the source directory');
        }
        $entries = self::entries($root);
        if (array_filter($entries, static fn (DirectoryEntry $e): bool => $e->kind === DirectoryEntryKind::Markdown) === []) {
            throw new RuntimeException('source contains no Markdown files');
        }
        $parent = dirname($final);
        if (!is_dir($parent) && !mkdir($parent, 0777, true)) {
            throw new RuntimeException("cannot create output parent: $parent");
        }
        $shell = $parent . '/.' . basename($final) . '-' . bin2hex(random_bytes(8));
        if (!mkdir($shell, 0700) || !mkdir($shell . '/out')) {
            throw new RuntimeException('cannot create temporary directory');
        }
        $stage = $shell . '/out';
        try {
            [$files, $assets, $skipped] = self::convert($root, $stage, $entries, rtrim($source, '/'), $losses);
            $review = self::checkLinks($stage, $files, $assets);
            $report = [
                'schemaVersion' => 1,
                'sourceFormat' => 'markdown',
                'files' => $files,
                'assets' => $assets,
                'skipped' => $skipped,
                'review' => $review,
            ];
            $reportJson = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($stage . '/migration-report.json', $reportJson . "\n") === false) {
                throw new RuntimeException('cannot write migration report');
            }
            $claimed = PHP_OS_FAMILY !== 'Windows';
            if ($claimed && !@mkdir($final)) {
                throw new RuntimeException("output appeared during conversion: $final");
            }
            if (!@rename($stage, $final)) {
                if ($claimed) {
                    rmdir($final);
                }

                throw new RuntimeException("cannot create output: $final");
            }
            rmdir($shell);

            return [
                'files' => count($files),
                'assets' => count($assets),
                'review' => count($review),
                'skipped' => count($skipped),
                'report' => $final . '/migration-report.json',
            ];
        } catch (Throwable $error) {
            self::clean($shell);

            throw $error;
        }
    }

    /**
     * A report below the output could replace a converted file.
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public static function refuseReportInside(string $output, string $report): void
    {
        if (file_exists($report) && !is_file($report)) {
            // A pipe such as /dev/stdout has no path to resolve.
            return;
        }
        if (str_starts_with(self::futurePath($report) . '/', self::futurePath($output) . '/')) {
            throw new UsageError('--report-losses cannot write into the --output directory');
        }
    }

    private static function futurePath(string $path): string
    {
        $candidate = str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
        $missing = [];
        while (!file_exists($candidate) && !is_link($candidate)) {
            $parent = dirname($candidate);
            if ($parent === $candidate) {
                throw new RuntimeException("cannot resolve output path: $path");
            }
            $name = basename($candidate);
            if ($name === '.' || $name === '..') {
                throw new RuntimeException("output path traverses a missing directory: $path");
            }
            array_unshift($missing, $name);
            $candidate = $parent;
        }
        $ancestor = realpath($candidate);
        if ($ancestor === false) {
            throw new RuntimeException("cannot resolve output path: $path");
        }

        return $ancestor . ($missing === [] ? '' : '/' . implode('/', $missing));
    }

    /**
     * @return list<\MarkupCarve\Carve\Cli\DirectoryEntry>
     */
    private static function entries(string $root): array
    {
        $out = [];
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            $kind = match (true) {
                $entry->isLink() || !$entry->isFile() => DirectoryEntryKind::Skipped,
                preg_match('/\.(md|markdown)$/i', $entry->getFilename()) === 1 => DirectoryEntryKind::Markdown,
                default => DirectoryEntryKind::Asset,
            };
            $stat = $kind === DirectoryEntryKind::Skipped ? false : lstat($entry->getPathname());
            $out[] = new DirectoryEntry($path, $kind, $stat === false ? null : [$stat['dev'], $stat['ino']]);
        }
        usort($out, static fn (DirectoryEntry $a, DirectoryEntry $b): int => strcmp($a->path, $b->path));

        return $out;
    }

    /**
     * @param string $root
     * @param string $stage
     * @param list<\MarkupCarve\Carve\Cli\DirectoryEntry> $entries
     * @param string $display The source directory as the loss report names it.
     * @param \MarkupCarve\Carve\Cli\ImportLossReport|null $losses
     *
     * @throws \RuntimeException
     *
     * @return array{0: list<array{source: string, output: string, diagnostics: array<mixed>}>, 1: list<string>, 2: list<string>}
     */
    private static function convert(string $root, string $stage, array $entries, string $display, ?ImportLossReport $losses): array
    {
        $files = $assets = $skipped = [];
        $used = ['migration-report.json' => true];
        foreach ($entries as $entry) {
            $path = $entry->path;
            if ($entry->kind === DirectoryEntryKind::Skipped) {
                $skipped[] = $path;

                continue;
            }
            $dest = $entry->kind === DirectoryEntryKind::Markdown ? preg_replace('/\.(md|markdown)$/i', '.crv', $path) : $path;
            if ($dest === null) {
                throw new RuntimeException("invalid output path: $path");
            }
            if (!function_exists('mb_strtolower') && preg_match('/[^\x00-\x7F]/', $dest) === 1) {
                throw new RuntimeException('non-ASCII output names require mbstring');
            }
            $key = function_exists('mb_strtolower') ? mb_strtolower($dest, 'UTF-8') : strtolower($dest);
            if (isset($used[$key])) {
                throw new RuntimeException("two inputs map to the same output: $dest");
            }
            $used[$key] = true;
            $target = $stage . '/' . $dest;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true)) {
                throw new RuntimeException("cannot create directory for $dest");
            }
            [$handle, $mode] = self::openEntry($root . '/' . $path, $path, $entry->identity);
            $ok = false;
            $input = false;
            try {
                if ($entry->kind === DirectoryEntryKind::Asset) {
                    $ok = file_put_contents($target, $handle);
                } else {
                    $input = stream_get_contents($handle);
                }
            } finally {
                fclose($handle);
            }
            if ($entry->kind === DirectoryEntryKind::Asset) {
                if ($ok === false || !chmod($target, $mode)) {
                    throw new RuntimeException("cannot copy $path");
                }
                $assets[] = $path;

                continue;
            }
            if ($input === false) {
                throw new RuntimeException("cannot read $path");
            }
            $result = Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm));
            if (file_put_contents($target, $result->source) === false || !chmod($target, (0666 & ~umask()) & $mode)) {
                throw new RuntimeException("cannot write $dest");
            }
            $losses?->add($display . '/' . $path, $result, ImportFormat::Gfm, $input);
            $files[] = [
                'source' => $path,
                'output' => $dest,
                'diagnostics' => array_map(static fn (Diagnostic $d): array => $d->jsonSerialize(), $result->diagnostics),
            ];
        }

        return [$files, $assets, $skipped];
    }

    /**
     * @param string $input
     * @param string $path
     * @param array<int>|null $identity
     *
     * @throws \RuntimeException
     *
     * @return array{0: resource, 1: int}
     */
    private static function openEntry(string $input, string $path, ?array $identity): array
    {
        clearstatcache(true, $input);
        $before = @lstat($input);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000 || $identity !== [$before['dev'], $before['ino']]) {
            throw new RuntimeException("changed during migration: $path");
        }
        $handle = @fopen($input, 'rb');
        if ($handle === false) {
            throw new RuntimeException("cannot read $path");
        }
        $opened = fstat($handle);
        if ($opened === false || $identity !== [$opened['dev'], $opened['ino']]) {
            fclose($handle);

            throw new RuntimeException("changed during migration: $path");
        }

        return [$handle, $opened['mode'] & 0777];
    }

    /**
     * @param string $stage
     * @param list<array{source: string, output: string, diagnostics: array<mixed>}> $files
     * @param list<string> $assets
     *
     * @throws \RuntimeException
     *
     * @return array<string>
     */
    private static function checkLinks(string $stage, array &$files, array $assets): array
    {
        $outputs = array_fill_keys(array_merge(array_column($files, 'output'), $assets), true);
        $ids = [];
        $aliases = [];
        $needsIds = false;
        foreach ($files as $file) {
            $source = file_get_contents($stage . '/' . $file['output']);
            if ($source === false) {
                throw new RuntimeException('cannot read converted output');
            }
            $needsIds = $needsIds || str_contains($source, '#');
        }
        if ($needsIds) {
            foreach ($files as $file) {
                $source = file_get_contents($stage . '/' . $file['output']);
                if ($source === false) {
                    throw new RuntimeException('cannot read converted output');
                }
                $html = Carve::render($source, new TypedOptions(rawHtml: true));
                [$ids[$file['output']], $aliases[$file['output']]] = self::fragmentTargets($html);
            }
        }
        $review = [];
        foreach ($files as &$file) {
            // An assessment of a kept construct (carve#7059) needs no review.
            $losses = array_filter(
                $file['diagnostics'],
                static fn (mixed $d): bool => is_array($d) && $d['channel'] !== Channel::ImportAssessment->value,
            );
            if ($losses !== []) {
                $review[] = $file['source'];
            }
            $path = $stage . '/' . $file['output'];
            $source = file_get_contents($path);
            if ($source === false) {
                throw new RuntimeException('cannot read converted output');
            }
            if (!str_contains($source, '[') && !str_contains($source, '<')) {
                $file['links'] = [];

                continue;
            }
            $tree = DeepJson::decode(Carve::encodeTree(Carve::parse($source)), true);
            if (!is_array($tree)) {
                throw new RuntimeException('cannot read converted tree');
            }
            $check = new DirectoryLinks($file['source'], $outputs, $ids, $aliases);
            $check->rewrite($tree);
            $file['links'] = $check->links;
            foreach ($check->links as $link) {
                if ($link['status'] === 'unresolved') {
                    $review[] = $file['source'];

                    break;
                }
            }
            if ($check->changed) {
                $mode = fileperms($path) & 0777;
                $json = json_encode($tree, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, DeepJson::DEPTH);
                $written = Carve::write(Carve::decodeTree($json));
                if (!chmod($path, $mode | 0200) || file_put_contents($path, $written) === false || !chmod($path, $mode)) {
                    throw new RuntimeException('cannot write converted output');
                }
            }
        }
        unset($file);
        $review = array_values(array_unique($review));
        sort($review, SORT_STRING);

        return $review;
    }

    /**
     * @return array{0: array<string, true>, 1: array<string, string|null>}
     */
    private static function fragmentTargets(string $html): array
    {
        return HeadingTargets::fromHtml($html);
    }

    private static function clean(string $path): void
    {
        $directory = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
        $walk = new RecursiveIteratorIterator($directory, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
}
