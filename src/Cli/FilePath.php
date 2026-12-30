<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * Where `fopen()` finds a path of the command line. It removes a `..` behind a folder that does not exist, so
 * `missing/../out` opens `out`, although `stat()` finds nothing there.
 *
 * @internal
 */
final readonly class FilePath
{
    public function __construct(private string $path)
    {
    }

    /**
     * The absolute path without `.` and `..` segments (C2-T-015).
     */
    public function absolute(): string
    {
        $cwd = getcwd();
        $absolute = str_starts_with($this->path, '/') ? $this->path : ($cwd === false ? '' : $cwd) . '/' . $this->path;
        $parts = [];
        foreach (explode('/', $absolute) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts);
    }

    /**
     * The path behind `file://` and `php://filter`, which both open another path.
     */
    public function target(): self
    {
        $path = $this->path;
        while (preg_match('~^(?:file://(?:localhost(?=/))?|php://filter(?=/).*?/resource=)(.*)$~isD', $path, $match) === 1) {
            $path = $match[1];
        }

        return new self($path);
    }

    /**
     * The file past its links. A path that leads to none is compared without its `..` segments, even behind a link
     * (C2-T-053, C2-T-015).
     */
    public function identity(): string
    {
        foreach ([$this->path, $this->absolute()] as $candidate) {
            $stat = @stat($candidate);
            if ($stat !== false) {
                // Windows has no inode for every file system.
                return $stat['ino'] === 0 ? (string)realpath($candidate) : $stat['dev'] . ':' . $stat['ino'];
            }
        }

        $folder = @realpath(dirname($this->path)) ?: @realpath(dirname($this->absolute())) ?: dirname($this->absolute());

        return $this->descriptor() ?? $folder . '/' . basename($this->absolute());
    }

    /**
     * A descriptor has no stat by name. Opening it copies it, where any other stream could block or lose input.
     */
    private function descriptor(): ?string
    {
        $stream = preg_match('~^php://(stdin|fd/\d+)$~iD', $this->path) === 1 ? @fopen($this->path, 'rb') : false;

        return $stream === false ? null : (new StreamFile($stream))->identity();
    }
}
