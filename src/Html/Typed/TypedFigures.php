<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\LineOptions;
use MarkupCarve\Carve\Html\QuoteBody;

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
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $visible
     * @param int $depth
     * @param string $open
     */
    public function quoteBody(array $visible, int $depth, string $open): string
    {
        $body = new QuoteBody($this->r->pad($depth));

        return $body->render($open, $depth, $visible, $this->writeQuoteChild(...), $this->quoteView(...));
    }

    private function writeQuoteChild(QuoteBody $body, BlockContent $child, int $depth): void
    {
        if ($this->r->degrade?->degrades($child) === true) {
            $body->degraded($this->r->degrade->paragraphs($child));

            return;
        }
        $paragraph = $this->r->leadParagraph($child);
        $body->append($this->r->block($child, $depth, $paragraph ? $body : null), $paragraph);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\BlockContent $child
     * @param int $depth
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>|bool
     */
    private function quoteView(BlockContent $child, int $depth): array|bool
    {
        if (!$this->r->visible($child)) {
            return false;
        }
        if ($this->r->degrade?->degrades($child) === true) {
            return $this->r->degrade->hasText($child);
        }
        if ($child instanceof RawBlock) {
            return $child->format === 'html';
        }
        if (!$child instanceof BlockExtension || $this->r->extensions()->view->renderer($child) !== null) {
            return true;
        }

        return $this->aw->hasWrapper($this->inline->attrsOf($child->attrs), $child->lang, $child->dir?->value)
            ? true : $this->r->expanded($child->fallback);
    }

    /**
     * C2-H-080: a paragraph among blocks followed by the long descriptions of its images. A list written again without
     * its comment lines met its images twice.
     *
     * @param string|null $html
     * @param array<\MarkupCarve\Carve\Ast\Node\Image> $images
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
            $blocks = array_filter($image->longDescription ?? [], static fn (Node $node): bool => $node instanceof BlockContent);
            array_push($extra, ...$this->r->blocks($blocks, $depth));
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
        $this->inline->files?->standIn($placed, $image);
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
                [$outer, $line] = LineOptions::split($outer);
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
     */
    public function figureGroup(FigureGroup $node, int $depth): string
    {
        $children = [];
        foreach ($node->children as $child) {
            $html = $this->panel($child, $node, $depth);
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
     * C2-H-205: a loss of the attributes of a panel names the panel, not its group.
     */
    private function panel(BlockContent $child, FigureGroup $group, int $depth): ?string
    {
        $log = $this->inline->log;
        if (!$log->tracking || !$child instanceof Node) {
            return $this->panelHtml($child, $group, $depth);
        }
        $previous = $log->currentTyped;
        $from = count($log->losses);
        $log->currentTyped = $child;
        $html = $this->panelHtml($child, $group, $depth);
        $log->currentTyped = $previous;
        if (count($log->losses) > $from + 1) {
            $log->attributesFirst($child, $from);
        }

        return $html;
    }

    private function panelHtml(BlockContent $child, FigureGroup $group, int $depth): ?string
    {
        $extensions = $this->r->extensions();
        $fence = $child instanceof BlockExtension ? $extensions->view->captionedFence($child) : null;

        return match (true) {
            ($child instanceof Paragraph || $child instanceof CodeBlock || $child instanceof BlockQuote) && $child->caption !== null
                => $this->captioned($child, $depth + 1, true),
            $child instanceof Table => $this->r->container(
                '<figure' . $this->aw->build([], null, null, null, ['carve-figure-panel'], sourceLine: $this->r->line($child->pos)) . '>',
                '</figure>',
                [$this->r->table($child, $depth + 2)],
                $depth + 1,
            ),
            $child instanceof BlockExtension && $fence !== null => $extensions->panel($child, $fence, $depth + 1, $group),
            default => $this->r->block($child, $depth + 1),
        };
    }

    /**
     * C2-H-065: a caption of one paragraph is written bare, several blocks each get their element.
     *
     * @param string $tag `figcaption` or `caption`.
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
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
        if ($next instanceof Paragraph && $next->caption === null && $next->role === ParagraphRole::Image && $this->blockImage($next)) {
            return false;
        }
        if ($node instanceof IncludeNode) {
            return true;
        }
        $kids = $this->inline->dropCommentLineBreaks($node->children, false, $this->inline->profile);
        $image = null;
        foreach ($kids as $kid) {
            if ($kid instanceof Image) {
                if ($this->inline->resolution->destination($kid) === null) {
                    return true;
                }
                $image = $kid;
            } elseif (!$this->imageRunSpace($kid)) {
                return true;
            }
        }

        return $image === null || $this->inline->profile?->allowsInline($image) === false;
    }

    private function imageRunSpace(InlineContent $kid): bool
    {
        return $kid instanceof Comment || ($kid instanceof SoftBreak && trim($this->inline->softBreak) === '')
            || ($kid instanceof Text && trim($kid->value, " \t\n\f\r") === '');
    }
}
