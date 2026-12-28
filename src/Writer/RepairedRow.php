<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * A row that `TableRepair` wrote again.
 *
 * @internal
 */
final readonly class RepairedRow
{
    /**
     * @param \MarkupCarve\Carve\Writer\FormRow $form The content that its source reads as.
     * @param non-empty-array<string> $lines The source lines of the row.
     */
    public function __construct(public FormRow $form, public array $lines)
    {
    }
}
