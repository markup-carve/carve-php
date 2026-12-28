<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\SnippetUse;

/**
 * A use the readonly expansion wrote as its spelling (C2-N-093, C2-N-094).
 *
 * @internal
 */
final readonly class TypedSnippetRefusal
{
    /**
     * @param string $code The code the engine reports.
     * @param \MarkupCarve\Carve\Ast\Node $placed The node written in the use's place.
     * @param \MarkupCarve\Carve\Ast\Node\SnippetUse $use
     * @param \MarkupCarve\Carve\Ast\Node\SnippetUse|null $authored The authored use, where the use stands in a copy.
     * @param string|null $message Null for a use past the text budget that an earlier one reported already.
     */
    public function __construct(
        public string $code,
        public Node $placed,
        public SnippetUse $use,
        public ?SnippetUse $authored,
        public ?string $message,
    ) {
    }
}
