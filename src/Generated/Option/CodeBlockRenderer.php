<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\Ast\Generated\CodeBlock;

/**
 * C2-H-206, C2-H-207: the host's HTML for an ordinary code block. Pass an instance, or a closure of the same shape,
 * as the `codeBlockRenderer` option.
 */
interface CodeBlockRenderer
{
    /**
     * Trusted HTML written in place of the block, or null for `$defaultHtml`.
     */
    public function render(CodeBlock $node, string $defaultHtml): ?string;
}
