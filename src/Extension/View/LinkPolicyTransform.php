<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\LinkPolicy;
use MarkupCarve\Carve\Extension\ViewTransform;
use function in_array;

/**
 * `Navigation::linkPolicy()`: a link, autolink or image whose URL the policy refuses is written as its text, and each
 * link that stays gets the `rel` values.
 *
 * @internal
 */
final readonly class LinkPolicyTransform implements ViewTransform
{
    private ViewEdit $edit;

    /**
     * @param \MarkupCarve\Carve\Extension\LinkPolicy $policy
     * @param list<string> $rel
     */
    public function __construct(private LinkPolicy $policy, private array $rel)
    {
        $this->edit = new ViewEdit();
    }

    public function transform(Document $view): Document
    {
        return ViewRewrite::document($view, $this->rewrite(...), true);
    }

    /**
     * @return list<object>|null
     */
    private function rewrite(Node $node): ?array
    {
        if ($node instanceof Paragraph && $node->role === ParagraphRole::Image) {
            return $this->blockImage($node);
        }
        if ($node instanceof Image) {
            if ($node->src === null || $this->policy->allows($node->src)) {
                return null;
            }

            return ($node->alt ?? '') === '' ? [] : [$this->edit->text((string)$node->alt)];
        }
        if ($node instanceof Autolink) {
            return $this->autolink($node);
        }
        if (!$node instanceof Link || $node->href === null) {
            return null;
        }
        if (!$this->policy->allows($node->href)) {
            return $node->children;
        }

        return $this->rel === [] ? null : [$this->withRel($node)];
    }

    /**
     * A block image the policy refuses leaves a paragraph of its text, without the caption of the figure it was; an
     * empty text leaves nothing.
     *
     * @return list<object>|null
     */
    private function blockImage(Paragraph $node): ?array
    {
        foreach ($node->children as $child) {
            if ($child instanceof Image && $child->src !== null && !$this->policy->allows($child->src)) {
                $alt = $child->alt ?? '';

                $text = new Paragraph([$this->edit->text($alt)], attrs: $node->attrs, data: $node->data, pos: $node->pos);

                return $alt === '' ? [] : [$text];
            }
        }

        return null;
    }

    /**
     * @return list<object>|null
     */
    private function autolink(Autolink $node): ?array
    {
        if (!$this->policy->allows($node->href)) {
            return [$this->edit->text($node->text ?? $node->href)];
        }

        return $this->rel === [] ? null : [$this->withRel($this->edit->asLink($node))];
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\Attributed
     *
     * @param T $node
     *
     * @return T
     */
    private function withRel(Attributed $node): Attributed
    {
        $split = preg_split('/\s+/u', $this->edit->pairOf($node, 'rel') ?? '') ?: [];
        $parts = array_values(array_filter($split, static fn (string $p): bool => $p !== ''));
        foreach ($this->rel as $value) {
            if (!in_array($value, $parts, true)) {
                $parts[] = $value;
            }
        }

        return $this->edit->withPair($node, 'rel', implode(' ', $parts));
    }
}
