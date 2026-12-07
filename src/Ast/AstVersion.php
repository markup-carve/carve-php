<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

/**
 * The AST contract version this engine reads and writes (C2-A-008).
 *
 * @internal
 */
final class AstVersion
{
    public const CURRENT = '3.0';

    public const MAJOR = 3;

    /**
     * Whether `$version` is a minor of the major this engine reads (C2-A-019).
     */
    public static function isCurrent(mixed $version): bool
    {
        return is_string($version) && preg_match('/^' . self::MAJOR . '\.(0|[1-9][0-9]*)$/D', $version) === 1;
    }
}
