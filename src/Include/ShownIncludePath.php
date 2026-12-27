<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * C2-N-068: the path of an include as a message shows it, as the directive wrote it. An absolute path stays hidden.
 *
 * @internal
 */
final readonly class ShownIncludePath
{
    public function of(string $path): string
    {
        return str_starts_with($path, '/') ? '[absolute path]' : $path;
    }
}
