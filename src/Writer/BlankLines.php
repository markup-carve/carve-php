<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-021, C2-W-117, C2-W-151: a soft break of a paragraph, a heading, a term or a line of a line block that ends a line
 * holding nothing, or only spaces and tabs, is written as an empty line or as the end of the block, so the tree that
 * reads back splits the block or loses the break. Each such soft break is reported, and so is one that only spaces and
 * tabs follow.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class BlankLines
{
    private bool $blank = true;

    private ?string $pending = null;

    /**
     * Whether the node being read is the first block of a description.
     */
    private bool $inDescription = false;

    /**
     * @var array<int, string> The path steps of the node being read.
     */
    private array $steps = [];

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function __construct(private State $w)
    {
    }

    /**
     * Reports the soft breaks of every holder under `nodes`.
     *
     * @param array<DecodedValue> $nodes The values of a list field; only its nodes are read.
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    public static function lose(array $nodes, string $path, State $w): void
    {
        $scan = new self($w);
        $scan->steps = [substr($path, 1)];
        $scan->list($nodes);
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param bool $first Whether the first node stands behind the marker of a description.
     */
    private function list(array $nodes, bool $first = false): void
    {
        $depth = count($this->steps);
        foreach ($nodes as $i => $node) {
            if ($node instanceof Node) {
                $this->steps[$depth] = (string)$i;
                $this->inDescription = $first && $i === 0;
                $this->node($node);
            }
        }
        unset($this->steps[$depth]);
    }

    /**
     * C2-W-117: whether the marker of `$node` stands before `$children` that write no content, so it reads back as text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    public static function holdNoContent(Node $node, array $children): bool
    {
        if (!$node instanceof Heading && !$node instanceof DefinitionTerm) {
            return false;
        }
        foreach ($children as $child) {
            if (!$child instanceof SoftBreak && !($child instanceof Text && $child->value === '')) {
                return false;
            }
        }

        return true;
    }

    private function node(Node $node): void
    {
        if (self::holdNoContent($node, $this->w->read->childList($node))) {
            return;
        }
        $holder = $node instanceof Paragraph || $node instanceof Heading || $node instanceof Line || $node instanceof DefinitionTerm;
        if ($holder) {
            // C2-B-067: the marker of an entry stands on its line, also where it opens nothing.
            $this->blank = !$node instanceof DefinitionTerm && !$this->inDescription;
            $this->inDescription = false;
            $this->pending = null;
            $this->inlines($this->w->read->childList($node), $this->path() . '/children');
            if ($this->blank && $this->pending !== null) {
                $this->w->lose($this->pending, 'soft_break', null);
            }
        }
        $depth = count($this->steps);
        foreach ($this->w->read->fieldValues($node) as $key => $value) {
            if ($value instanceof Node) {
                $this->steps[$depth] = $key;
                $this->node($value);
            } elseif (array_is_list($value) && (!$holder || $key !== 'children')) {
                $this->steps[$depth] = $key;
                $this->list($value, $node instanceof DefinitionDescription && $key === 'children');
            }
        }
        unset($this->steps[$depth]);
    }

    private function path(): string
    {
        return '/' . implode('/', $this->steps);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return void
     */
    private function inlines(array $nodes, string $path): void
    {
        foreach ($nodes as $i => $node) {
            if ($node instanceof SoftBreak) {
                $at = $path . '/' . $i;
                if ($this->blank) {
                    $this->w->lose($at, 'soft_break', null);
                }
                $this->blank = true;
                $this->pending = $at;
            } elseif ($node instanceof HardBreak) {
                $this->blank = true;
                $this->pending = null;
            } elseif ($node instanceof Text) {
                if (trim($node->value, " \t") !== '') {
                    $this->filled();
                }
            } else {
                // The markers of a container or an atom fill the line they stand on.
                $this->filled();
                $children = $this->w->read->children($node);
                if ($children !== null && array_is_list($children)) {
                    $this->inlines($children, $path . '/' . $i . '/children');
                    $this->filled();
                }
            }
        }
    }

    /**
     * @return void
     */
    private function filled(): void
    {
        $this->blank = false;
        $this->pending = null;
    }
}
