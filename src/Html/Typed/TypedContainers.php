<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;

/**
 * Divs, directives, admonitions, line blocks and definition lists from readonly nodes (C2-H-038 to C2-H-043,
 * C2-H-154 to C2-H-158).
 *
 * @internal
 */
final class TypedContainers
{
    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
    }

    /**
     * C2-H-042, C2-H-154: the title and label paragraphs of a div, an admonition or a directive.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     * @param int $depth
     * @param string|null $titleId
     * @param string|null $label
     *
     * @return array<string>
     */
    public function titleAndLabel(?array $title, ?string $label, int $depth, ?string $titleId = null): array
    {
        $out = [];
        if ($title !== null) {
            $id = $titleId === null ? '' : ' id="' . Escape::attr($this->r->o->idPrefix . $titleId) . '"';
            $out[] = $this->r->pad($depth) . '<p class="admonition-title"' . $id . '>' . $this->inline->inlines($title) . '</p>';
        }
        if ($label !== null) {
            $out[] = $this->r->pad($depth) . '<p class="div-label">' . Escape::text($label) . '</p>';
        }

        return $out;
    }

    public function div(Div $node, int $depth): string
    {
        $children = array_merge(
            $this->titleAndLabel($node->title, $node->groupLabel, $depth + 1),
            $this->r->blocks($node->children, $depth + 1),
        );
        $attrs = $this->r->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true], line: $this->r->line($node->pos));

        return $this->r->container($this->aw->divOpen($attrs), '</div>', $children, $depth);
    }

    /**
     * C2-H-158: a directive that places nothing is a div of its kind, a `footnotes` directive past the first one too.
     */
    public function directive(Directive $node, int $depth): string
    {
        $children = array_merge(
            $this->titleAndLabel($node->title, $node->groupLabel, $depth + 1),
            $this->r->blocks($node->children, $depth + 1),
        );
        $attrs = $this->aw->build(
            [],
            null,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            [$node->kind->value],
            style: ['align' => true],
            sourceLine: $this->r->line($node->pos),
            dir: $node->dir?->value,
        );

        return $this->r->container('<div' . $attrs . '>', '</div>', $children, $depth);
    }

    /**
     * C2-H-154 to C2-H-156: an admonition is labeled by its kind; a titled one needs a generated id, which takes the
     * engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function admonition(Admonition $node, int $depth): string
    {
        $titleId = null;
        $generated = [];
        $attrs = $this->inline->attrsOf($node->attrs);
        if ($attrs === null || ($attrs->get('aria-label') === null && $attrs->get('aria-labelledby') === null)) {
            if ($node->title !== null) {
                $titleId = $this->inline->diffTitleIds[spl_object_id($node)]
                    ?? $this->inline->notes()->titleId($node) ?? throw new UnsupportedNode();
            }
            $generated[] = $titleId !== null
                ? ['aria-labelledby', $titleId]
                : ['aria-label', $this->r->o->label('admonition' . ucfirst($node->kind->value))];
        }
        $children = array_merge(
            $this->titleAndLabel($node->title, $node->groupLabel, $depth + 1, $titleId),
            $this->r->blocks($node->children, $depth + 1),
        );
        $kinds = ['admonition', $node->kind->value];
        $line = $this->r->line($node->pos);
        $built = $this->aw->build([], null, $attrs, $node->lang, $kinds, [], $generated, sourceLine: $line, dir: $node->dir?->value);
        $open = '<aside' . $built . '>';

        return $this->r->container($open, '</aside>', $children, $depth);
    }

    /**
     * C2-H-218: a leaf extension no handler claimed is a div of its name around its label.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode Under a registration, which the engine path reads.
     */
    public function leafExtension(LeafExtension $node, int $depth): string
    {
        if ($this->r->o->extensions !== [] && $this->inline->extensionRenderer === null) {
            throw new UnsupportedNode();
        }
        $attrs = $this->aw->build(
            [],
            null,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            ['ext-' . $node->name],
            sourceLine: $this->r->line($node->pos),
            dir: $node->dir?->value,
        );

        return $this->r->pad($depth) . '<div' . $attrs . '>' . $this->inline->inlines($node->children) . '</div>';
    }

    /**
     * C2-H-043, C2-H-136: stanzas of lines, an empty line between them; a line that ends in a hard break does not
     * repeat the break between lines.
     */
    public function lineBlock(LineBlock $node, int $depth): string
    {
        $break = $this->r->o->xhtml ? "<br />\n" : "<br>\n";
        $stanzas = [];
        $lines = [];
        $previous = null;
        foreach ($node->children as $line) {
            if (!$line instanceof Line) {
                continue;
            }
            if ($line->children === []) {
                if ($lines !== []) {
                    $stanzas[] = $lines;
                }
                $lines = [];
                $previous = null;

                continue;
            }
            if ($previous !== null && $lines !== [] && $previous->children[count($previous->children) - 1] instanceof HardBreak) {
                $last = count($lines) - 1;
                if (str_ends_with($lines[$last], $break)) {
                    $lines[$last] = substr($lines[$last], 0, -strlen($break));
                }
            }
            $lines[] = $this->inline->verseLine($line->children);
            $previous = $line;
        }
        if ($lines !== []) {
            $stanzas[] = $lines;
        }
        $children = [];
        foreach ($stanzas as $stanza) {
            $children[] = $this->r->pad($depth + 1) . '<p>' . implode($break, $stanza) . '</p>';
        }
        $open = '<div' . $this->aw->build(
            $this->r->o->roundtrip ? [['data-carve-line-block', null]] : [],
            null,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            [],
            ['line-block'],
            style: ['align' => true],
            sourceLine: $this->r->line($node->pos),
            dir: $node->dir?->value,
        ) . '>';

        return $this->r->container($open, '</div>', $children, $depth);
    }

    /**
     * C2-H-038 to C2-H-040.
     */
    public function definitionList(DefinitionList $node, int $depth): string
    {
        $lines = [];
        $pad = $this->r->pad($depth + 1);
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $lines[] = $pad . '<dt' . $this->r->attrs($child->attrs, $child->lang, $child->dir, line: $this->r->line($child->pos)) . '>'
                    . $this->inline->inlines($child->children) . '</dt>';
            } elseif ($child instanceof DefinitionDescription) {
                $lines[] = $this->description($child, $depth + 1);
            }
        }

        $attrs = $this->r->attrs($node->attrs, $node->lang, $node->dir, line: $this->r->line($node->pos));

        return $this->r->container('<dl' . $attrs . '>', '</dl>', $lines, $depth);
    }

    /**
     * C2-H-039: a description of one paragraph stands on one line, bare.
     */
    private function description(DefinitionDescription $node, int $depth): string
    {
        $open = '<dd' . $this->r->attrs($node->attrs, $node->lang, $node->dir, line: $this->r->line($node->pos)) . '>';
        $blocks = $this->r->expanded($node->children);
        $children = $this->inline->snippets?->paragraphs($blocks) ?? $blocks;
        $visible = array_values(array_filter($children, $this->r->visible(...)));
        if ($visible === []) {
            $this->aroundNotes($children, null, static fn (): null => null);

            return $this->r->pad($depth) . $open . '</dd>';
        }
        $only = count($visible) === 1 ? $visible[0] : null;
        if ($only !== null && $this->r->leadParagraph($only)) {
            $lead = fn (): ?string => $this->r->lead($only, 0, $this->r->bareReadsBack($only));

            return $this->r->pad($depth) . $open . $this->aroundNotes($children, $only, $lead) . '</dd>';
        }
        if ($only !== null && $this->r->degrade?->degrades($only) === true) {
            $degrade = $this->r->degrade;

            return $this->aroundNotes($children, $only, static fn (): string => $degrade->description($open, $only, $depth));
        }

        return $this->r->container($open, '</dd>', $this->r->blocks($node->children, $depth + 1), $depth);
    }

    /**
     * Writes `$only` at its place among `$nodes`, so that what the notes an include brought along report (C2-H-116) keeps
     * its order.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     * @param \MarkupCarve\Carve\Ast\BlockContent|null $only
     * @param \Closure(): (string|null) $write
     */
    private function aroundNotes(array $nodes, ?BlockContent $only, Closure $write): string
    {
        $html = '';
        foreach ($nodes as $node) {
            if ($node === $only) {
                $html = (string)$write();
            } elseif ($node instanceof Footnote) {
                $this->r->block($node, 0);
            }
        }

        return $html;
    }
}
