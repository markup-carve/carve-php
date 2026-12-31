<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * A file the command line names (C2-T-011), and the one place that decides whether two names are one file. PHP opens
 * more than files: `file://` is read as the path behind it, and every other stream wrapper is refused.
 *
 * @internal
 */
final readonly class FilePath
{
    /**
     * As many links as Linux follows.
     *
     * @var int
     */
    private const MAX_LINKS = 40;

    /**
     * What `fopen()` takes: a path, or the standard stream.
     */
    public string $path;

    /**
     * @param string $given
     * @param string|null $stream The standard stream that may stand here, such as `php://stdout`.
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function __construct(string $given, private ?string $stream = null)
    {
        $path = (string)preg_replace('~^file://(?:localhost)?(?=/)~i', '', $given);
        if ($stream !== null && strcasecmp($path, $stream) === 0) {
            $path = $stream;
        } elseif ($this->hasWrapper($path)) {
            throw new UsageError($given . ': a stream wrapper is not a file path');
        }
        $this->path = $path;
    }

    public function isStream(): bool
    {
        return $this->path === $this->stream;
    }

    /**
     * C2-T-053: both names lead to the same file. Where one leads to none, C2-T-015 compares the names.
     */
    public function isFileOf(self $other): bool
    {
        $files = [$this->file(), $other->file()];

        return in_array(null, $files, true) ? $this->absolute() === $other->absolute() : $files[0] === $files[1];
    }

    /**
     * C2-T-015: two names of one place to write, also through a link to its folder.
     */
    public function collidesWith(self $other): bool
    {
        return $this->absolute() === $other->absolute() || $this->place() === $other->place();
    }

    /**
     * The regular file behind the name, or null where there is none.
     */
    public function file(): ?string
    {
        if ($this->isStream()) {
            $stream = @fopen($this->path, 'ab');

            return $stream === false ? null : (new FileStat(@fstat($stream)))->identity();
        }
        // `fopen()` drops a `..` behind a missing folder, so it finds files that `stat()` does not.
        foreach ([$this->path, $this->followed($this->path)] as $path) {
            $stat = @stat($path);
            if ($stat !== false) {
                return (new FileStat($stat))->identity() ?? (@is_file($path) ? (@realpath($path) ?: null) : null);
            }
        }

        return null;
    }

    private function hasWrapper(string $path): bool
    {
        // PHP takes `data:` without slashes, and reads an unknown scheme as a path.
        return preg_match('~^(?:([a-z0-9.+-]{2,})://|(?-i:(data):))~i', $path, $match) === 1
            && in_array(strtolower($match[2] ?? $match[1]), stream_get_wrappers(), true);
    }

    /**
     * The absolute path without `.` and `..` segments.
     */
    private function absolute(): string
    {
        return $this->isStream() ? $this->path : $this->joined($this->segments($this->path));
    }

    private function place(): string
    {
        return $this->isStream() ? $this->path : rtrim($this->followed(dirname($this->path)), '/') . '/' . basename($this->path);
    }

    /**
     * The path `fopen()` opens: links are followed as far as the path exists, and the segments behind that are names.
     */
    private function followed(string $path, int $links = 0): string
    {
        $folder = '/';
        $segments = $this->segments($path);
        foreach ($segments as $at => $segment) {
            $next = rtrim($folder, '/') . '/' . $segment;
            $real = @realpath($next);
            if ($real !== false) {
                $folder = $real;

                continue;
            }
            $rest = array_slice($segments, $at);
            $target = $links < self::MAX_LINKS && @is_link($next) ? @readlink($next) : false;
            if ($target === false) {
                return $this->joined([...$this->segments($folder), ...$rest]);
            }
            $target = str_starts_with($target, '/') ? $target : $folder . '/' . $target;

            return $this->followed(implode('/', [$target, ...array_slice($rest, 1)]), $links + 1);
        }

        return $folder;
    }

    /**
     * @return list<string> The segments from the root, without empty ones and `.`.
     */
    private function segments(string $path): array
    {
        $absolute = str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;

        return array_values(array_filter(explode('/', $absolute), static fn (string $part): bool => $part !== '' && $part !== '.'));
    }

    /**
     * @param array<string> $segments
     */
    private function joined(array $segments): string
    {
        $parts = [];
        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($parts);
            } else {
                $parts[] = $segment;
            }
        }

        return '/' . implode('/', $parts);
    }
}
