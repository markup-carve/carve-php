<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * C2-T-018: a named include root is checked before any document is read, whether or not it has an include.
 *
 * @internal
 */
final readonly class IncludeRoot
{
    public function __construct(private string $path)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function check(): void
    {
        if ($this->path === '') {
            throw new UsageError('the include root is empty');
        }
        $path = (new FilePath($this->path))->path;
        if (@is_dir($path)) {
            return;
        }
        $reason = @file_exists($path) ? 'is not a directory' : 'cannot be read';

        throw new UsageError('the include root ' . $reason . ': ' . $this->path);
    }
}
