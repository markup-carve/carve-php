<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;

/**
 * C2-H-221: the changed caption of a paired table, quote or figure, inside its element.
 *
 * @internal
 */
final readonly class DiffCaptions
{
    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffRenderer $diff
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup $markup
     * @param \Closure(\MarkupCarve\Carve\Ast\BlockContent): bool $visible Whether the render writes a block.
     */
    public function __construct(private TypedDiffRenderer $diff, private DiffMarkup $markup, private Closure $visible)
    {
    }

    /**
     * `$html`, the block `$next` with its other changes marked, with those of its caption.
     */
    public function diff(string $html, Node $old, Node $next, string $before): string
    {
        $a = $this->captionOf($old);
        $b = $this->captionOf($next);
        $table = $next instanceof Table;
        $caption = new DiffCaptionHtml($html, $table);
        $content = $caption->content();
        if ($a === null || $b === null || $content === null) {
            return $html;
        }
        $shown = $this->markup->inert($content);
        $isSame = fn (string $was): bool => (new DiffCaptionHtml($this->markup->inert($was), $table))->content() === $shown;
        [$a, $b] = [$this->captionBlocks($a), $this->captionBlocks($b)];
        if ($this->diff->sameNodes($a, $b) && ($isSame($before) || $isSame($this->diff->fragment($old, false, true)))) {
            return $html;
        }
        [$left, $right] = [$this->captionInlines($a), $this->captionInlines($b)];
        if ($left !== null && $right !== null) {
            return $caption->with($this->diff->inlineSteps($left, $right));
        }
        $removed = (new DiffCaptionHtml($before, $old instanceof Table))->content() ?? '';

        return $caption->with(
            $this->markup->mark(DiffStepKind::Old, $removed) . $this->markup->mark(DiffStepKind::New, $content),
        );
    }

    private function captionOf(Node $node): ?Caption
    {
        return $node instanceof Paragraph || $node instanceof BlockQuote || $node instanceof Table ? $node->caption : null;
    }

    /**
     * The written blocks of a caption. An expanded include is one block here, as the render lays it out.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function captionBlocks(Caption $caption): array
    {
        $blocks = [];
        foreach ($caption->children as $block) {
            if ($block instanceof Node && ($this->visible)($block)) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * The text of a caption that writes one paragraph; null for other blocks.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $blocks
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function captionInlines(array $blocks): ?array
    {
        $first = count($blocks) === 1 ? $blocks[0] : null;

        return $first instanceof Paragraph && $first->caption === null ? $this->diff->children($first) : null;
    }
}
