<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\CarveOptionError;

/**
 * A host closure `(CodeBlock, string): ?string` as a code block renderer.
 *
 * @internal
 */
final readonly class ClosureCodeBlockRenderer implements CodeBlockRenderer
{
    public function __construct(private Closure $callback)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function render(CodeBlock $node, string $defaultHtml): ?string
    {
        $html = ($this->callback)($node, $defaultHtml);
        if ($html !== null && !is_string($html)) {
            throw new CarveOptionError('codeBlockRenderer', 'returned a value that is neither text nor nothing');
        }

        return $html;
    }
}
