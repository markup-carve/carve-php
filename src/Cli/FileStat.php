<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The regular file that `stat()` or `fstat()` found. A terminal is none: it may be the input and the output without a
 * conflict.
 *
 * @internal
 */
final readonly class FileStat
{
    /**
     * @param array<int|string, int>|false $stat
     */
    public function __construct(private array|false $stat)
    {
    }

    /**
     * Null also where the file system has no inode, as on some of Windows.
     */
    public function identity(): ?string
    {
        return $this->stat === false || ($this->stat['mode'] & 0170000) !== 0100000 || $this->stat['ino'] === 0
            ? null
            : $this->stat['dev'] . ':' . $this->stat['ino'];
    }
}
