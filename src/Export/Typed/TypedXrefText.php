<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

/**
 * The plain text of a cross-reference target, for an export that degrades or writes a reference as text.
 *
 * @internal
 */
interface TypedXrefText
{
    /**
     * The text of the target `$key` names, or null where it names none.
     */
    public function xrefText(string $key): ?string;
}
