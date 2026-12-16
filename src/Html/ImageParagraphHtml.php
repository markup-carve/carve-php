<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * HTML rendering methods for the mutable tree.
 *
 * @internal
 */
trait ImageParagraphHtml
{
    /**
     * The image a block image paragraph writes in place of `<p>`, which stands on its own line in every container.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private function blockImage(Node $node): ?Node
    {
        if (
            $node->type !== 'paragraph' || ($node->f['role'] ?? null) !== 'image'
            || ($this->profile !== null && !$this->profile->allowsType('image'))
        ) {
            return null;
        }
        foreach ($node->children ?? [] as $kid) {
            if ($kid->type === 'image' && !(isset($kid->f['key']) && !isset($kid->f['src']))) {
                return $kid;
            }
        }

        return null;
    }

    /**
     * C2-H-007, C2-H-020: a resolved block image writes its `<img>` with no `<p>`.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    private function bareImage(Node $node): bool
    {
        return $this->blockImage($node) !== null;
    }

    /**
     * C2-H-018, C2-M-092: a paragraph a tightness rule writes bare keeps its `<p>` where the bare form would not import as
     * that one paragraph: an image-only run splits into image paragraphs (C2-M-013), and a bare block image
     * after it joins its run (C2-M-012).
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Node|null $next The next visible block of the same item.
     *
     * @return bool
     */
    private function bareReadsBack(Node $node, ?Node $next): bool
    {
        if ($next !== null && !self::hasFigureCaption($next) && $this->bareImage($next)) {
            return false;
        }
        $kids = $node->children ?? [];
        // Preserve the profile fallback of a degraded block image (C2-H-020, C2-H-165).
        if (($node->f['role'] ?? null) === ParagraphRole::Image->value) {
            return preg_match('/^(?:\s|<img\b[^>]*>|<!--.*?-->)*$/s', $this->inline->inlines($kids, 1)) !== 1;
        }
        if ($this->o->softBreak === SoftBreak::Br) {
            $kids = InlineRenderer::dropCommentLineBreaks($kids, false, $this->profile);
        }
        $image = false;
        foreach ($kids as $kid) {
            if ($kid->kind === NodeType::Image) {
                if (isset($kid->f['key']) && !isset($kid->f['src'])) {
                    return true;
                }
                $image = true;
            } elseif (!$this->imageRunSpace($kid)) {
                return true;
            }
        }

        return !$image || $this->profile?->allowsType(NodeType::Image->value) === false;
    }

    private function imageRunSpace(Node $kid): bool
    {
        return match ($kid->kind) {
            NodeType::Comment => true,
            NodeType::SoftBreak => $this->o->softBreak !== SoftBreak::Br,
            NodeType::Text => trim($kid->value(), " \t\n\f\r") === '',
            default => false,
        };
    }

    /**
     * C2-H-091: whether a block is written as `<p>`, so backlinks can be appended to it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public function writesParagraph(Node $node): bool
    {
        if ($node->type !== 'paragraph' || ($node->caption()) instanceof Node) {
            return false;
        }

        return !$this->bareImage($node);
    }

    /**
     * C2-H-018 to C2-H-020, C2-H-077.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param bool $bare
     * @param string $append HTML written before the closing tag (footnote backlinks).
     *
     * @return string|null
     */
    public function paragraph(Node $node, int $depth, bool $bare, string $append = ''): ?string
    {
        if ($node->type === 'include') {
            return $this->unexpandedInclude($node, $depth, $bare);
        }
        $f = $node->f;
        $carrier = $this->o->roundtrip ? SnippetExpander::carrierText($node) : '';
        if (
            $append === '' && $this->state->sourceLines === null && !isset($f['attrs']) && !isset($f['lang']) && !isset($f['dir'])
            && !isset($f['role']) && $carrier === ''
        ) {
            // No attributes, no source line and no role: neither a block image nor static math.
            $kids = $node->children ?? [];
            if (self::onlyComments($kids)) {
                return null;
            }
            $content = $this->inline->inlines($kids, $depth + 1);
            if ($content === '' && $kids !== [] && $this->profile !== null) {
                return null;
            }

            return $bare ? $this->state->pad($depth) . $content : $this->state->pad($depth) . '<p>' . $content . '</p>';
        }
        if (!self::visible($node)) {
            return $append === '' ? null : $this->state->pad($depth) . '<p>' . $append . '</p>';
        }
        $kids = $node->children ?? [];
        $image = $append === '' ? $this->blockImage($node) : null;
        if ($image !== null) {
            return $this->imageParagraph($image, $node, $depth);
        }
        $hasAttrs = isset($node->f['attrs']) || isset($node->f['lang']) || isset($node->f['dir']);
        $content = $this->inline->leaf($kids, $depth + 1) . $append;
        if ($content === '' && $kids !== [] && $this->profile !== null) {
            return null;
        }
        if ($bare && !$hasAttrs && $carrier === '') {
            return $this->state->pad($depth) . $content;
        }

        return $this->state->pad($depth) . '<p' . $this->paragraphAttrs($node, $carrier) . '>' . $content . '</p>';
    }

    /**
     * C2-H-016: the source line stands after the snippet carriers too.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $carrier
     *
     * @return string
     */
    private function paragraphAttrs(Node $node, string $carrier): string
    {
        $attrs = $this->attrs($node, [], [], [], [], ['align' => true]);
        if ($carrier === '') {
            return $attrs;
        }
        // The written line is the last attribute and has already replaced an authored one.
        $line = $this->line($node);
        $tail = $line === null ? '' : ' data-source-line="' . $line . '"';
        if ($tail === '' || !str_ends_with($attrs, $tail)) {
            return $attrs . $carrier;
        }

        return substr($attrs, 0, -strlen($tail)) . $carrier . $tail;
    }

    private function imageParagraph(Node $image, Node $node, int $depth): string
    {
        $attrs = $node->attrs();
        $own = $image->attrs();
        if ($attrs instanceof Attrs) {
            $attrs = clone $attrs;
            if ($own instanceof Attrs) {
                $attrs->merge($own);
            }
        } else {
            $attrs = $own;
        }
        $lang = $image->f['lang'] ?? $node->f['lang'] ?? null;
        $fields = $image->f;
        unset($image->f['attrs'], $image->f['lang']);
        if ($attrs instanceof Attrs) {
            $image->f['attrs'] = $attrs;
        }
        if (is_string($lang)) {
            $image->f['lang'] = $lang;
        }
        if (!isset($fields['dir']) && isset($node->f['dir'])) {
            $image->f['dir'] = $node->f['dir'];
        }
        // The breaks and comments beside the image are written too (C2-H-069). The image itself stays the tree's node,
        // so a loss on it keeps its path.
        try {
            return $this->state->pad($depth) . $this->inline->inlines($node->children ?? [], $depth + 1);
        } finally {
            $image->f = $fields;
        }
    }

    /**
     * C2-H-080: the `longDescription` blocks of the images in a block follow the block.
     *
     * @param string|null $html
     * @param \MarkupCarve\Carve\Node $block
     * @param int $depth
     *
     * @return string|null
     */
    private function withLongDescriptions(?string $html, Node $block, int $depth): ?string
    {
        if (!$this->state->longDescriptions) {
            return $html;
        }
        $extra = [];
        $stack = array_reverse($block->children ?? []);
        while ($stack !== []) {
            $node = array_pop($stack);
            $long = $node->f['longDescription'] ?? null;
            if ($node->type === 'image' && is_array($long)) {
                $extra = array_merge($extra, $this->blocks(PlainText::nodes($long), $depth));
            }
            foreach (array_reverse($node->children ?? []) as $kid) {
                $stack[] = $kid;
            }
        }
        if ($extra === []) {
            return $html;
        }

        return ($html === null ? '' : $html . "\n") . implode("\n", $extra);
    }
}
