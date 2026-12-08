<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-021, C2-W-117, C2-W-151: a soft break of a paragraph, a heading or a line of a line block that ends a line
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
    /**
     * @var array
     */
    /**
     * @var array<string, true>
     */
    private const HOLDERS = ['paragraph' => true, 'heading' => true, 'line' => true];

    private bool $blank = true;

    private ?string $pending = null;

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function __construct(private State $w)
    {
    }

    /**
     * Reports the soft breaks of every holder under `nodes`.
     *
     * @param array<mixed> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    public static function lose(array $nodes, string $path, State $w): void
    {
        foreach ($nodes as $i => $node) {
            if ($node instanceof Node) {
                self::readonlyNode($node, $path . '/' . $i, $w);
            } elseif (is_array($node) && $w->read->kind($node) !== null) {
                self::node($node, $path . '/' . $i, $w);
            }
        }
    }

    /**
     * `node()` of a readonly node, whose fields are named properties.
     */
    private static function readonlyNode(Node $node, string $path, State $w): void
    {
        $holder = $node instanceof Paragraph || $node instanceof Heading || $node instanceof Line;
        if ($holder) {
            $scan = new self($w);
            $scan->inlines($node->children, $path . '/children');
            if ($scan->blank && $scan->pending !== null) {
                $w->lose($scan->pending, 'soft_break', null);
            }
        }
        foreach ($w->read->fieldValues($node) as $key => $value) {
            if ($value instanceof Node) {
                self::readonlyNode($value, $path . '/' . $key, $w);
            } elseif (array_is_list($value) && (!$holder || $key !== 'children')) {
                self::lose($value, $path . '/' . $key, $w);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private static function node(Node|array $node, string $path, State $w): void
    {
        $read = $w->read;
        $holder = isset(self::HOLDERS[$read->kind($node)->value ?? '']);
        if ($holder) {
            $scan = new self($w);
            $scan->inlines($read->childList($node), $path . '/children');
            if ($scan->blank && $scan->pending !== null) {
                $w->lose($scan->pending, 'soft_break', null);
            }
        }
        foreach ($read->fieldValues($node) as $key => $value) {
            if (in_array($key, ['attrs', 'data', 'pos'], true)) {
                continue;
            }
            $at = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
            if ($read->kind($value) !== null) {
                self::node($value, $at, $w);
            } elseif (is_array($value) && array_is_list($value) && (!$holder || $key !== 'children')) {
                self::lose($value, $at, $w);
            }
        }
    }

    /**
     * @param array<mixed> $nodes
     * @param string $path
     *
     * @return void
     */
    private function inlines(array $nodes, string $path): void
    {
        $read = $this->w->read;
        foreach ($nodes as $i => $node) {
            if ($node instanceof Node) {
                $type = $node->type();
            } elseif (is_array($node)) {
                $type = $read->kind($node);
            } else {
                continue;
            }
            if ($type === NodeType::SoftBreak) {
                $at = $path . '/' . $i;
                if ($this->blank) {
                    $this->w->lose($at, 'soft_break', null);
                }
                $this->blank = true;
                $this->pending = $at;
            } elseif ($type === NodeType::HardBreak) {
                $this->blank = true;
                $this->pending = null;
            } elseif ($type === NodeType::Text) {
                if (trim($read->value($node), " \t") !== '') {
                    $this->filled();
                }
            } else {
                // The markers of a container or an atom fill the line they stand on.
                $this->filled();
                $children = $read->children($node);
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
