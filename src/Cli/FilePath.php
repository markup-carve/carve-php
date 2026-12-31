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
     * A path that names an open stream of this process, by its number.
     *
     * @var string
     */
    private const OPEN_STREAM = '~^/(?:dev|proc/(?:self|thread-self|%d)(?:/task/\d+)?)/fd/(\d+)$~D';

    /**
     * What `fopen()` takes: a path, or the standard stream.
     */
    public string $path;

    /**
     * @param string $given
     * @param string|null $stream The standard stream that may stand here, such as `php://stdout`.
     * @param \MarkupCarve\Carve\Cli\PathSyntax $syntax
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function __construct(string $given, private ?string $stream = null, private PathSyntax $syntax = new PathSyntax())
    {
        $path = $syntax->withoutFileScheme($given);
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
     * What `fopen()` takes to write. PHP follows the links of a path before it opens it, and the link of an open pipe, as
     * behind `/dev/stdout`, leads to no path. So an open stream is taken by its number, and written where it stands.
     */
    public function writable(): string
    {
        $path = $this->path;
        for ($links = 0; $path !== '' && !$this->isStream() && $links <= self::MAX_LINKS; $links++) {
            $path = $this->inFollowedFolder($path) ?? '';
            if (preg_match(sprintf(self::OPEN_STREAM, getmypid()), $path, $match) === 1) {
                return 'php://fd/' . $match[1];
            }
            $target = @is_link($path) ? @readlink($path) : false;
            if ($target === false) {
                break;
            }
            $path = $this->syntax->absolute($target, dirname($path));
        }

        return $this->path;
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
        foreach (array_filter([$this->path, $this->followed($this->path)], is_string(...)) as $path) {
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
     * The absolute path without `.` and `..` segments, as the platform compares names.
     */
    private function absolute(): string
    {
        return $this->isStream() ? $this->path : $this->syntax->key($this->syntax->resolved($this->path));
    }

    private function place(): string
    {
        $path = $this->isStream() ? null : $this->inFollowedFolder($this->path);

        return $path === null ? $this->absolute() : $this->syntax->key($path);
    }

    /**
     * The path with the links of its folder followed. A link in its last segment stays.
     *
     * @return string|null Null where the folder is behind a file or is one.
     */
    private function inFollowedFolder(string $path): ?string
    {
        $path = $this->syntax->absolute($path);
        $name = (int)strrpos($path, '/') + 1;
        $folder = $this->followed(substr($path, 0, $name));

        return $folder === null || @is_file($folder) ? null : rtrim($folder, '/') . '/' . substr($path, $name);
    }

    /**
     * The path `fopen()` opens: links are followed as far as the path exists, and the segments behind that are names.
     *
     * @return string|null Null where a segment stands behind a file, which `fopen()` refuses.
     */
    private function followed(string $path, int $links = 0): ?string
    {
        $path = $this->syntax->absolute($path);
        $folder = $this->syntax->root($path);
        $parts = explode('/', substr($path, strlen($folder)));
        $segments = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
        foreach ($segments as $at => $segment) {
            $next = rtrim($folder, '/') . '/' . $segment;
            $real = @realpath($next);
            if ($real !== false) {
                if (isset($segments[$at + 1]) && @is_file($real)) {
                    return null;
                }
                $folder = $this->syntax->absolute($real);

                continue;
            }
            $target = $links < self::MAX_LINKS && @is_link($next) ? @readlink($next) : false;
            if ($target === false) {
                return $this->syntax->resolved($folder . '/' . implode('/', array_slice($segments, $at)));
            }
            $target = $this->syntax->absolute($target, $folder);

            return $this->followed(implode('/', [$target, ...array_slice($segments, $at + 1)]), $links + 1);
        }

        return $folder;
    }
}
