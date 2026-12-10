<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * How a directory import treats one entry of the source tree.
 *
 * @internal
 */
enum DirectoryEntryKind
{
    case Markdown;
    case Asset;
    case Skipped;
}
