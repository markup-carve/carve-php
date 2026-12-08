<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\CitationDefinition;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\TaskName;
use MarkupCarve\Carve\Lint\Support;

/**
 * The `<li>` and checkbox of a task item, named by its text (C2-H-032, C2-H-033, C2-H-174).
 *
 * @internal
 */
final class TypedTaskItems
{
    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
    }

    /**
     * C2-H-032, C2-H-033, C2-H-174: the `<li>` of a task item and its checkbox, named by the item's text.
     */
    public function open(ListItem $item, string $mark, bool $ordered): string
    {
        $state = Tables::TASK_STATE_ATTRIBUTE[$mark] ?? null;
        $structural = $state !== null ? [['data-task-state', $state]] : [];
        $style = $ordered ? [] : ['decl' => 'list-style: none', 'first' => false];
        $label = [];
        $otherContent = false;
        foreach ($item->children as $child) {
            if ($child instanceof Paragraph || $child instanceof Heading) {
                $label[] = $this->inline->plain->of($child->children);
                $otherContent = true;
            } elseif (
                $this->r->visible($child) && !$child instanceof CitationDefinition
                && !$child instanceof SnippetDefinition
            ) {
                $otherContent = true;
            }
        }
        $text = implode(' ', $label);
        $names = new TaskName($this->r->o);
        if ($names->isBlank($text)) {
            $text = $otherContent ? $this->descendants($item) : '';
            if ($text === '') {
                $text = $names->label();
            }
        }
        $box = '<input type="checkbox"' . ((Tables::TASK_CHECKED[$mark] ?? false) ? ' checked' : '') . ' disabled'
            . ' aria-label="' . Escape::attr($text) . '"' . ($this->r->o->xhtml ? ' /> ' : '> ');

        return '<li' . $this->aw->build(
            $structural,
            null,
            $this->inline->attrsOf($item->attrs),
            $item->lang,
            ['task'],
            style: $style,
            sourceLine: $this->r->line($item->pos),
            dir: $item->dir?->value,
        ) . '>' . $box;
    }

    /**
     * TaskName::descendants(): the titles and line texts of the blocks inside a task item, in document order.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function descendants(ListItem $item): string
    {
        $parts = [];
        foreach ((new NodeWalker($item))->walk() as $node) {
            if ($node === $item) {
                continue;
            }
            $title = $node instanceof Admonition || $node instanceof Div || $node instanceof Directive || $node instanceof CodeBlock
                ? $node->title : null;
            if ($title !== null) {
                $text = Support::trim($this->inline->plain->of($title));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            $inlines = match (true) {
                $node instanceof Paragraph, $node instanceof Heading, $node instanceof DefinitionTerm,
                $node instanceof CellParagraph, $node instanceof Line => $node->children,
                // Walk::kids() skips the caption of an expanded include, which the walker would visit twice.
                $node instanceof LeafExtension, $node instanceof SnippetDefinition,
                $node instanceof IncludeNode && $node->children !== null && $node->caption !== null => throw new UnsupportedNode(),
                default => null,
            };
            if ($inlines !== null) {
                $text = Support::trim($this->inline->plain->of($inlines));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode(' ', $parts);
    }
}
