<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: whether a cell of the source holds a value or a node that a pipe cell cannot spell. A CSV cell can.
 *
 * @internal
 */
final class CellValues
{
    /**
     * @var string
     */
    private const FIELD = '~^(.+)/(alt|dir|value)$~D';

    /**
     * The values of the cell that was asked for last, by field.
     *
     * @var array<string, array<string, true>>
     */
    private array $held = [];

    /**
     * The types of its nodes.
     *
     * @var array<string, true>
     */
    private array $types = [];

    /**
     * The texts of that cell. A text of the supplied tree can be a part of one.
     */
    private string $texts = '';

    private ?Node $cell = null;

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
    }

    /**
     * Whether `$cell` lacks the value at `$path` of the supplied tree, or each node of the type that stands there.
     */
    public function isLost(string $path, Node $cell): bool
    {
        [$path, $field] = preg_match(self::FIELD, $path, $match) === 1 ? [$match[1], $match[2]] : [$path, null];
        $node = $this->tree;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $node = $this->read->step($node, $step);
            if ($node === null) {
                return false;
            }
        }
        if (!$node instanceof Node) {
            return false;
        }
        if ($this->cell !== $cell) {
            [$this->cell, $this->held, $this->types, $this->texts] = [$cell, [], [], ''];
            $this->collect($cell);
        }
        if ($field === null) {
            return !isset($this->types[$node->type()->value]);
        }
        $value = $this->read->string($node, $field);

        return $value !== null && !isset($this->held[$field][$value])
            && !($node instanceof Text && str_contains($this->texts, $value));
    }

    private function collect(Node $node): void
    {
        $this->types[$node->type()->value] = true;
        foreach (['alt', 'dir', 'value'] as $field) {
            $value = $this->read->string($node, $field);
            if ($value !== null) {
                $this->held[$field][$value] = true;
            }
        }
        if ($node instanceof Text) {
            $this->texts .= "\0" . $node->value;
        }
        foreach ($this->read->childList($node) as $child) {
            $this->collect($child);
        }
    }
}
