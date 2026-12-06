<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;

/**
 * The HTML of an unchanged `parse()` result whose heading ids the options resolve alike, read from its readonly nodes.
 *
 * @internal
 */
final class ReadonlyHtml
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $input
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $lossless Null for a render with a loss too, for a caller that reports losses.
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host `xhtml` and `stripAuthoredStyle`, which the
     *   shared attribute writer and the readonly writers read.
     *
     * @return string|null Null for the engine path.
     */
    public function of(Document $input, ?TypedOptions $options, bool $lossless, ?PhpRender $host = null): ?string
    {
        $origin = TypedSources::origin($input);
        if ($origin?->headingIds === null) {
            return null;
        }
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : $options->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return $opts->headingIds === $origin->headingIds
            ? (new TypedHtmlRenderer($opts))->render($input, $origin->includes, $lossless) : null;
    }
}
