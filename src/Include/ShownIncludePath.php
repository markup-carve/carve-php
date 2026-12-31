<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * The path of an include as a message shows it: as written (C2-N-068), but never a host path (C2-N-013).
 *
 * @internal
 */
final readonly class ShownIncludePath
{
    /**
     * @var string
     */
    private const SCHEME = '~^[A-Za-z][A-Za-z0-9+.-]*:~';

    /**
     * @var string
     */
    private const PRIVATE_URI = '~
        ^[a-z]: | \\\\                      # a Windows drive or path
        | (?:^|:)file: | :/(?!/[^/])        # a file URI, or a path with no host in front
        | :/*[^/?\#]*@ | \?                 # user info, or a query, which can hold a token
        | [\p{Cc}\p{Cf}]                    # characters that act on a terminal
    ~xiu';

    public function of(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return '[absolute path]';
        }

        // Malformed UTF-8 makes the match false, which hides the path too.
        return preg_match(self::SCHEME, $path) === 1 && preg_match(self::PRIVATE_URI, $path) !== 0 ? '[URI]' : $path;
    }
}
