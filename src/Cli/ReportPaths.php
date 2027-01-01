<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * C2-T-015, C2-T-053: a report never replaces an input, the product or the other report. Two paths name one file where
 * they are equal as absolute paths, or where both lead to one regular file or to one place where no file exists yet.
 *
 * @internal
 */
final class ReportPaths
{
    /**
     * As many links as Linux follows.
     *
     * @var int
     */
    private const MAX_LINKS = 40;

    /**
     * A name of an open stream. The shell may send two of them to one file, and neither write replaces the other.
     *
     * @var string
     */
    private const STREAM = '~^/(?:dev/(?:stdin|stdout|stderr|fd/\d+)|proc/(?:self|thread-self|\d+)(?:/task/\d+)?/fd/\d+)$~';

    /**
     * @param array<string, string> $reports The path of each report flag, by the name of the flag.
     * @param string|null $output
     * @param array<string> $inputs
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function check(array $reports, ?string $output, array $inputs): void
    {
        $reports = array_filter($reports, static fn (string $path): bool => $path !== '-');
        if ($reports === []) {
            return;
        }
        $read = [];
        foreach ($inputs as $input) {
            if ($input !== '-') {
                $read[] = [$this->absolute($input), $this->file($input, true)];
            }
        }
        // `--output -` names a file.
        $written = $output === null ? [] : ['output' => [$this->absolute($output), $this->file($output, false)]];
        foreach ($reports as $flag => $path) {
            $report = [$this->absolute($path), $this->file($path, false)];
            foreach ($read as $input) {
                if ($this->same($report, $input)) {
                    throw new UsageError('--' . $flag . ' names an input: ' . $path);
                }
            }
            foreach ($written as $other => $target) {
                if ($this->same($report, $target)) {
                    throw new UsageError('--' . $flag . ' shares a path with --' . $other);
                }
            }
            $written[$flag] = $report;
        }
    }

    /**
     * @param array<string, string> $reports The path of each report flag, by the name of the flag.
     * @param array<string> $included The files the includes of an input read.
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function checkIncluded(array $reports, array $included): void
    {
        $reports = array_filter($reports, static fn (string $path): bool => $path !== '-');
        $read = [];
        foreach ($included as $path) {
            $read[] = [$this->absolute($path), $this->file($path, true)];
        }
        foreach ($reports as $flag => $path) {
            $report = [$this->absolute($path), $this->file($path, false)];
            foreach ($read as $file) {
                if ($this->same($report, $file)) {
                    throw new UsageError('--' . $flag . ' names an included file: ' . $path);
                }
            }
        }
    }

    /**
     * A directory import reads every file of its folder.
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function checkFolder(string $report, string $folder): void
    {
        $file = $report === '-' ? null : $this->file($report, false);
        if ($file === null || !is_dir($folder) || !is_readable($folder)) {
            return;
        }
        $entries = new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME);
        /** @var string $entry */
        foreach (new RecursiveIteratorIterator($entries, flags: RecursiveIteratorIterator::CATCH_GET_CHILD) as $entry) {
            // The import skips links.
            if (!is_link($entry) && $this->file($entry, true) === $file) {
                throw new UsageError('--report-losses names a file of --directory: ' . $report);
            }
        }
    }

    /**
     * @param array{string, string|null} $a The absolute path and the file.
     * @param array{string, string|null} $b
     */
    private function same(array $a, array $b): bool
    {
        return $a[0] === $b[0] || ($a[1] !== null && $a[1] === $b[1]);
    }

    /**
     * The regular file a path leads to, or the place of one that does not exist. Null for a device, a pipe or a folder,
     * and for an open stream that is written.
     */
    private function file(string $path, bool $isInput): ?string
    {
        $target = $this->followed($path);
        if ($target === null && !$isInput) {
            return null;
        }
        $stat = @stat($path) ?: ($target === null ? false : @stat($target));
        if ($stat === false) {
            return $target;
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }

        // Windows has no inode for every file system.
        return $stat['ino'] === 0 ? (string)(realpath($path) ?: $target) : $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * The path past every link, also where the last one leads nowhere, or null for an open stream.
     */
    private function followed(string $path): ?string
    {
        $rest = $this->segments($path);
        $folder = [];
        $links = 0;
        while ($rest !== []) {
            $segment = array_shift($rest);
            if ($segment === '..') {
                array_pop($folder);

                continue;
            }
            $next = '/' . implode('/', [...$folder, $segment]);
            if ($rest === [] && preg_match(self::STREAM, $next) === 1) {
                return null;
            }
            $target = $links < self::MAX_LINKS && @is_link($next) ? @readlink($next) : false;
            if ($target === false) {
                $folder[] = $segment;

                continue;
            }
            $links++;
            if (str_starts_with($target, '/')) {
                $folder = [];
            }
            $rest = [...$this->parts($target), ...$rest];
        }

        return '/' . implode('/', $folder);
    }

    /**
     * The path from the root, without `.` and `..`, its links kept.
     */
    private function absolute(string $path): string
    {
        $parts = [];
        foreach ($this->segments($path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts);
    }

    /**
     * @return array<string>
     */
    private function segments(string $path): array
    {
        // PHP opens a file URI as the path behind it.
        $path = (string)preg_replace('~^file://(?:localhost)?(?=/)~i', '', $path);

        return $this->parts(str_starts_with($path, '/') ? $path : getcwd() . '/' . $path);
    }

    /**
     * @return array<string>
     */
    private function parts(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && $part !== '.'));
    }
}
