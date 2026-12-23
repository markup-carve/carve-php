<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;

/**
 * C2-X-049: everything the writer writes for a claimed node. Its transform is asked with that, as it can read the
 * attributes and the caption.
 *
 * @internal
 */
final readonly class WrittenSource
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, true> $keys The link keys of the document.
     */
    public function __construct(private Node $node, private array $keys)
    {
    }

    /**
     * @param string $form
     * @param string $source The source form, which for a leaf holds the attribute block already.
     */
    public function text(string $form, string $source): string
    {
        $block = $form === 'leaf' ? '' : BraceBlock::of($this->node);

        return match ($form) {
            'inline' => $source . $block,
            'leaf' => $source,
            default => ($block === '' ? '' : $block . "\n") . $source . ($form === 'fence' ? $this->captionLines() : ''),
        };
    }

    /**
     * The caption that the writer puts below the closer of a claimed fence, which its fallback holds.
     */
    private function captionLines(): string
    {
        $caption = $this->caption();
        if ($caption === null) {
            return '';
        }
        $options = ['linkKeys' => $this->keys];
        $bare = rtrim(Writer::writeBlocks([new CodeBlock('')], $options), "\n");

        return substr(Writer::writeBlocks([new CodeBlock('', $caption)], $options), strlen($bare) + 1);
    }

    private function caption(): ?Caption
    {
        $fallback = $this->node instanceof BlockExtension ? $this->node->fallback : [];

        return count($fallback) === 1 && $fallback[0] instanceof CodeBlock ? $fallback[0]->caption : null;
    }
}
