<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * Makes the texts and line breaks of a content the scanner does not need to read: builders, readonly nodes or engine
 * nodes, by the caller.
 *
 * @template-covariant T of object
 *
 * @internal
 */
interface InlineLeaves
{
    /**
     * @return T
     */
    public function text(string $value, int $start, int $end): object;

    /**
     * @return T
     */
    public function lineBreak(bool $hard, int $start, int $end): object;
}
