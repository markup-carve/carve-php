<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

/**
 * What an include resolver answered: the text and id of a file, or why it read none (C2-N-008 to C2-N-013).
 *
 * @internal
 */
final readonly class TypedIncludeAnswer
{
    /**
     * @param string $text Empty when nothing was read.
     * @param string|null $id The id of the file, also on a budget refusal after the file was found.
     * @param \MarkupCarve\Carve\Diagnostics\DiagnosticCode|null $failure Why nothing was read.
     */
    public function __construct(public string $text, public ?string $id, public ?DiagnosticCode $failure = null)
    {
    }
}
