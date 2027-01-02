<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Generator;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\TaskName;

/**
 * The `<li>` and checkbox of a task item, named by its text (C2-H-032, C2-H-033, C2-H-174).
 *
 * @internal
 */
final class TypedTaskItems
{
    private readonly TaskName $names;

    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
        $this->names = new TaskName($r->o);
    }

    /**
     * C2-H-032, C2-H-033, C2-H-174: the `<li>` of a task item and its checkbox, named by the item's text.
     */
    public function open(ListItem $item, string $mark, bool $ordered): string
    {
        $state = Tables::TASK_STATE_ATTRIBUTE[$mark] ?? null;
        $structural = $state !== null ? [['data-task-state', $state]] : [];
        $style = $ordered ? [] : ['decl' => 'list-style: none', 'first' => false];
        $text = $this->label($item);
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
     * The item's accessible name: its text, else the text of its blocks, else the default label; one a diff gives the
     * item wins.
     */
    private function label(ListItem $item): string
    {
        $label = [];
        $otherContent = false;
        foreach ($this->blocks($item->children) as $child) {
            if ($child instanceof Paragraph || $child instanceof Heading) {
                $label[] = $this->inline->plain->of($child->children);
                $otherContent = true;
            } elseif ($child instanceof SnippetUse) {
                // C2-H-214: the engine names the item from the paragraph of the copy.
                $label[] = $this->text($child);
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
        $text = $this->r->taskLabels->given($item) ?? $text;
        $this->r->taskLabels->record($item, $text);

        return $text;
    }

    /**
     * C2-N-075: the blocks with each expanded include read as its children. The name does not depend on the profile, so an
     * include that the profile degrades counts too.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function blocks(array $nodes): Generator
    {
        foreach ($nodes as $node) {
            if ($node instanceof IncludeNode && $node->children !== null) {
                yield from $this->blocks($node->children);
            } else {
                yield $node;
            }
        }
    }

    /**
     * TaskName::descendants(): the titles and line texts of the blocks inside a task item, in document order.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function descendants(ListItem $item): string
    {
        $parts = [];
        $walker = new NodeWalker($item);
        $pending = array_reverse($walker->children($item));
        while ($pending !== []) {
            $node = array_pop($pending);
            // A definition that an include brought into the item is no block of it.
            if ($node instanceof Footnote || $node instanceof CitationDefinition || $node instanceof SnippetDefinition) {
                continue;
            }
            foreach (array_reverse($walker->children($node)) as $child) {
                $pending[] = $child;
            }
            $title = $node instanceof Admonition || $node instanceof Div || $node instanceof Directive || $node instanceof CodeBlock
                ? $node->title : null;
            if ($title !== null) {
                $text = $this->names->trim($this->inline->plain->of($title));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            if ($node instanceof SnippetUse && $node->mode === SnippetMode::Block) {
                $text = $this->names->trim($this->text($node));
                if ($text !== '') {
                    $parts[] = $text;
                }

                continue;
            }
            $inlines = match (true) {
                $node instanceof Paragraph, $node instanceof Heading, $node instanceof DefinitionTerm,
                $node instanceof CellParagraph, $node instanceof Line => $node->children,
                // Walk::kids() skips the caption of an expanded include, which the walker would visit twice.
                $node instanceof LeafExtension,
                $node instanceof IncludeNode && $node->children !== null && $node->caption !== null => throw new UnsupportedNode(),
                default => null,
            };
            if ($inlines !== null) {
                $text = $this->names->trim($this->inline->plain->of($inlines));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function text(SnippetUse $use): string
    {
        return ($this->inline->snippets ?? throw new UnsupportedNode())->text($use);
    }
}
