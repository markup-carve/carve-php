<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * How a platform writes paths: what is absolute, what separates the segments, and which names are the same. The paths it
 * returns have `/` as separator, which PHP opens on every platform.
 *
 * @internal
 */
final readonly class PathSyntax
{
    /**
     * @param bool $windows
     * @param string|null $folder The folder relative paths start from, or null for the working folder.
     */
    public function __construct(private bool $windows = DIRECTORY_SEPARATOR === '\\', private ?string $folder = null)
    {
    }

    /**
     * The path behind a `file://` name of this machine, and any other name as it is.
     */
    public function withoutFileScheme(string $name): string
    {
        $drive = $this->windows ? '/?(?=[a-z]:)|' : '';

        return (string)preg_replace('~^file://(?:localhost)?(?:' . $drive . '(?=/))~i', '', $name);
    }

    public function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || ($this->windows && preg_match('~^(?:\\\\|[a-z]:)~i', $path) === 1);
    }

    /**
     * The path from its root, without empty and `.` segments. A `..` stays.
     */
    public function absolute(string $path, ?string $folder = null): string
    {
        [$root, $rest] = $this->split($path);
        if ($root === '' || ($root === '/' && $this->windows)) {
            $base = $folder ?? $this->folder ?? (string)getcwd();
            [$baseRoot, $baseRest] = $this->split($base);
            $rest = $root === '' ? $baseRest . '/' . $rest : $rest;
            $root = $baseRoot;
        }

        return $root . implode('/', array_filter(explode('/', $rest), static fn (string $part): bool => $part !== '' && $part !== '.'));
    }

    /**
     * The root of an absolute path, such as `/`, `C:/` or `//server/share/`.
     */
    public function root(string $path): string
    {
        return $this->split($path)[0];
    }

    /**
     * The absolute path with each `..` resolved by name.
     */
    public function resolved(string $path): string
    {
        [$root, $rest] = $this->split($this->absolute($path));
        $parts = [];
        foreach (explode('/', $rest) as $segment) {
            if ($segment === '..') {
                array_pop($parts);
            } else {
                $parts[] = $segment;
            }
        }

        return $root . implode('/', $parts);
    }

    /**
     * Two absolute paths have the same key where the platform takes them for one name. Windows ignores the case, and the
     * dots and spaces that end a name.
     */
    public function key(string $path): string
    {
        if (!$this->windows) {
            return $path;
        }
        $path = (string)preg_replace('~(?<=[^/. ])[. ]+(?=/|$)~D', '', $path);

        // Upper case, as NTFS compares: a lower case depends on the letters around it, such as the final sigma.
        return function_exists('mb_convert_case') ? mb_convert_case($path, MB_CASE_UPPER_SIMPLE, 'UTF-8') : strtoupper($path);
    }

    /**
     * @return array{string, string} The root, empty for a relative path, and what follows it.
     */
    private function split(string $path): array
    {
        if (!$this->windows) {
            return str_starts_with($path, '/') ? ['/', substr($path, 1)] : ['', $path];
        }
        $path = str_replace('\\', '/', $path);
        // `\\?\C:\x` and `\\?\UNC\server\share` are the long forms of `C:\x` and `\\server\share`.
        $path = (string)preg_replace(['~^//[?.]/(?=[a-z]:)~i', '~^//[?.]/UNC/~i'], ['', '//'], $path);
        // PHP reads `C:x` as `C:\x`, not from the working folder of the drive.
        if (preg_match('~^(?:(//[^/]+)/+([^/]+)|([a-z]:)|/)/*~i', $path, $match) !== 1) {
            return ['', $path];
        }
        $root = implode('/', array_filter(array_slice($match, 1), static fn (string $part): bool => $part !== '')) . '/';

        return [$root, substr($path, strlen($match[0]))];
    }
}
