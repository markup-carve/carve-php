<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * What a render tells the command line beside its public record.
 *
 * @internal
 */
final class RenderFacts
{
    /**
     * C2-H-052: raw HTML was escaped. It is no render loss, so no entry says so.
     */
    public bool $escapedRawHtml = false;
}
