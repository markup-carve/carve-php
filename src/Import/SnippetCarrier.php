<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Snippet\Syntax;

/**
 * The value `N:MODE:$NAME` of a `data-carve-snippet` (C2-H-215). The name is null for any other value.
 *
 * @internal
 */
final class SnippetCarrier
{
    public readonly string $ordinal;

    public readonly string $mode;

    public readonly ?string $name;

    public function __construct(string $value)
    {
        $read = preg_match('/^([1-9][0-9]*):(inline|block):\$(.+)$/D', $value, $m) === 1 && Syntax::isName($m[3]);
        $this->ordinal = $read ? $m[1] : '';
        $this->mode = $read ? $m[2] : '';
        $this->name = $read ? $m[3] : null;
    }
}
