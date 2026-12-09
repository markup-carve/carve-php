<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * One entry of a directory import's source tree, with the device and inode it had when it was listed.
 *
 * @internal
 */
final readonly class DirectoryEntry
{
    /**
     * @param string $path
     * @param \MarkupCarve\Carve\Cli\DirectoryEntryKind $kind
     * @param array{int, int}|null $identity Null for a skipped entry.
     */
    public function __construct(
        public string $path,
        public DirectoryEntryKind $kind,
        public ?array $identity,
    ) {
    }
}
