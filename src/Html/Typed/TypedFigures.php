<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\HtmlRenderer;

/**
 * Figures, captions, block images and long descriptions from readonly nodes (C2-H-062 to C2-H-065, C2-H-080).
 *
 * @internal
 */
final class TypedFigures
{
    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
    }

    /**
     * C2-H-080: a paragraph among blocks followed by the long descriptions of its images. A list written again without
     * its comment lines met its images twice.
     *
     * @param string|null $html
     * @param array<\MarkupCarve\Carve\Ast\Generated\Image> $images
     * @param int $depth
     */
    public function withLongDescriptions(?string $html, array $images, int $depth): ?string
    {
        $extra = [];
        $seen = [];
        foreach ($images as $image) {
            if (isset($seen[spl_object_id($image)])) {
                continue;
            }
            $seen[spl_object_id($image)] = true;
            foreach ($image->longDescription ?? [] as $block) {
                $written = $block instanceof BlockContent ? $this->r->block($block, $depth) : null;
                if ($written !== null) {
                    $extra[] = $written;
                }
            }
        }
        if ($extra === []) {
            return $html;
        }

        return ($html === null ? '' : $html . "\n") . implode("\n", $extra);
    }

    /**
     * The image a block image paragraph writes in place of `<p>`: its first resolved image.
     */
    public function blockImage(Paragraph $node): ?Image
    {
        foreach ($node->children as $kid) {
            if ($kid instanceof Image && !($kid->key !== null && $this->inline->resolution->destination($kid) === null)) {
                // C2-H-165: an image the profile degrades is text, and its paragraph a paragraph.
                return $this->inline->profile?->allowsInline($kid) === false ? null : $kid;
            }
        }

        return null;
    }

    /**
     * C2-H-007, C2-H-020: a block image takes the paragraph's attributes under its own, with the breaks and comments
     * beside it.
     */
    public function imageParagraph(Image $image, Paragraph $node): string
    {
        $attrs = $image->attrs;
        if ($node->attrs !== null) {
            $merged = $this->inline->attrsOf($node->attrs);
            $own = $this->inline->attrsOf($image->attrs);
            if ($merged !== null && $own !== null) {
                $merged->merge($own);
            }
            $attrs = $this->inline->attributesOf($merged);
        }
        $placed = $image->withAttrs($attrs)->withLang($image->lang ?? $node->lang)->withDir($image->dir ?? $node->dir);
        $this->inline->log->standIn($placed, $image);
        $this->inline->resolution->standIn($placed, $image);
        $kids = $node->children;
        foreach ($kids as $i => $kid) {
            if ($kid === $image) {
                $kids[$i] = $placed;

                break;
            }
        }

        return $this->inline->inlines($kids);
    }

    /**
     * C2-H-062, C2-H-063: a captioned paragraph, code block or quote is the first child of a `<figure>`.
     */
    public function captioned(Paragraph|CodeBlock|BlockQuote $node, int $depth, bool $panel = false): string
    {
        $caption = $node->caption;
        assert($caption !== null);
        $outer = $this->inline->attrsOf($node->attrs);
        if ($node instanceof CodeBlock) {
            $line = null;
            if ($outer !== null) {
                [$outer, $line] = HtmlRenderer::splitLineOptions($outer);
            }
            // The renderer sees the block as the figure holds it: its line options and nothing else.
            $block = $node->withCaption(null)->withAttrs($this->inline->attributesOf($line))->withLang(null)->withDir(null)
                ->withPos($this->r->ownPosition($node->pos));
            $inner = $this->r->pad($depth + 1) . $this->r->code($block, $line);
        } else {
            $bare = $node->withCaption(null)->withAttrs(null)->withLang(null)->withDir(null)->withPos($this->r->ownPosition($node->pos));
            $inner = $bare instanceof Paragraph ? $this->r->paragraphBlock($bare, $depth + 1) : $this->r->quote($bare, $depth + 1);
        }
        $children = $inner === null ? [] : [$inner];
        $children[] = $this->caption('figcaption', $caption, $depth + 1);
        $base = $panel ? ['carve-figure-panel'] : [];
        $line = $this->r->line($node->pos);
        $open = '<figure' . $this->aw->build([], null, $outer, $node->lang, $base, sourceLine: $line, dir: $node->dir?->value) . '>';

        return $this->r->container($open, '</figure>', $children, $depth);
    }

    /**
     * C2-H-064: the panels of a figure group, each a figure, and the group's caption.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function figureGroup(FigureGroup $node, int $depth): string
    {
        $children = [];
        foreach ($node->children as $child) {
            $html = match (true) {
                ($child instanceof Paragraph || $child instanceof CodeBlock || $child instanceof BlockQuote) && $child->caption !== null
                    => $this->captioned($child, $depth + 1, true),
                $child instanceof Table => $this->r->container(
                    '<figure' . $this->aw->build([], null, null, null, ['carve-figure-panel'], sourceLine: $this->r->line($child->pos))
                        . '>',
                    '</figure>',
                    [$this->r->table($child, $depth + 2)],
                    $depth + 1,
                ),
                // A captioned claimed fence panel writes the panel figure the engine path places.
                $child instanceof BlockExtension && $this->inline->extensionRenderer?->view->captionedFence($child) !== null
                    => throw new UnsupportedNode(),
                default => $this->r->block($child, $depth + 1),
            };
            if ($html !== null) {
                $children[] = $html;
            }
        }
        if ($node->caption !== null) {
            $children[] = $this->caption('figcaption', $node->caption, $depth + 1);
        }
        $attrs = $this->inline->attrsOf($node->attrs);
        $line = $this->r->line($node->pos);
        $built = $this->aw->build([], null, $attrs, $node->lang, ['carve-figure-group'], sourceLine: $line, dir: $node->dir?->value);
        $open = '<figure' . $built . '>';

        return $this->r->container($open, '</figure>', $children, $depth);
    }

    /**
     * C2-H-065: a caption of one paragraph is written bare, several blocks each get their element.
     *
     * @param string $tag `figcaption` or `caption`.
     * @param \MarkupCarve\Carve\Ast\Generated\Caption $caption
     * @param int $depth
     */
    public function caption(string $tag, Caption $caption, int $depth): string
    {
        $attrs = $this->aw->build([], null, $this->inline->attrsOf($caption->attrs), $caption->lang, dir: $caption->dir?->value);
        $open = '<' . $tag . $attrs . '>';
        $visible = array_values(array_filter($caption->children, $this->r->visible(...)));
        if (count($visible) === 1 && $visible[0] instanceof Paragraph && $visible[0]->caption === null) {
            return $this->r->pad($depth) . $open . $this->inline->inlines($visible[0]->children) . '</' . $tag . '>';
        }
        $blocks = [];
        foreach ($visible as $block) {
            $html = $block instanceof Paragraph && $block->caption === null
                ? $this->r->paragraph($block, $depth + 1, false)
                : $this->r->block($block, $depth + 1);
            if ($html !== null && $html !== '') {
                $blocks[] = $html;
            }
        }
        if ($blocks === []) {
            return $this->r->pad($depth) . $open . "\n" . $this->r->pad($depth) . '</' . $tag . '>';
        }

        return $this->r->container($open, '</' . $tag . '>', $blocks, $depth);
    }

    /**
     * C2-H-018, C2-M-092: a paragraph of only images keeps its `<p>` where the bare form would split into image
     * paragraphs on import (C2-M-013). Block images, which would join a bare run (C2-M-012), take the engine path.
     */
    public function bareReadsBack(Paragraph|IncludeNode $node, ?BlockContent $next = null): bool
    {
        if ($node instanceof IncludeNode) {
            return !($next instanceof Paragraph && $next->caption === null
                && $next->role === ParagraphRole::Image && $this->blockImage($next));
        }
        if ($next instanceof Paragraph && $next->caption === null && $next->role === ParagraphRole::Image && $this->blockImage($next)) {
            return false;
        }
        $image = false;
        foreach ($node->children as $kid) {
            if ($kid instanceof Image) {
                $image = true;
            } elseif (
                !$kid instanceof SoftBreak && !$kid instanceof Comment && !($kid instanceof Text && trim($kid->value, " \t\n") === '')
            ) {
                return true;
            }
        }
        if (!$image) {
            return true;
        }

        return preg_match('/^(?:\s|<img\b[^>]*>|<!--.*?-->)*$/s', $this->inline->inlines($node->children)) !== 1;
    }
}
