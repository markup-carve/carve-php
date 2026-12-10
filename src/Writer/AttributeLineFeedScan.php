<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-050, C2-W-011: one walk of a tree for attribute values with a line feed, nodes with a `fallback` and decorative
 * images. Paths are kept as a step stack and spelled only for a finding.
 *
 * @internal
 */
final class AttributeLineFeedScan
{
    /**
     * The fields the scan does not walk into.
     *
     * @var array<string, true>
     */
    private const UNSCANNED_FIELDS = ['attrs' => true, 'metadata' => true, 'data' => true, 'pos' => true, 'segments' => true];

    /**
     * The scanned fields of each node class, in `NodeRead::walkedFields()` order, and whether the class has `slots`.
     *
     * @var array<class-string, array{array<int, string>, bool}>
     */
    private array $fields = [];

    /**
     * @var array<int, string> The path steps of the node being read.
     */
    private array $steps = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses = [];

    /**
     * @var array<string, true>
     */
    private array $fallbackNodes = [];

    private bool $decorative = false;

    public function __construct(private NodeRead $read)
    {
    }

    public function scan(Node $tree): AttributeValueFindings
    {
        foreach ($this->read->childList($tree) as $at => $child) {
            $this->steps = ['children', (string)$at];
            $this->node($child);
        }

        return new AttributeValueFindings($this->losses, $this->fallbackNodes, $this->decorative);
    }

    private function node(Node $node): void
    {
        // A text leaf without attributes has no nested node or other field this scan can report.
        if ($node instanceof Text && $node->attrs === null) {
            return;
        }
        $fallback = $node->fallback ?? null;
        if (is_array($fallback) && ($fallback === [] || array_is_list($fallback))) {
            $this->fallbackNodes[$this->path()] = true;
        }
        if (($node->decorative ?? null) === true) {
            $this->decorative = true;
        }
        $attrs = $node->attrs ?? null;
        if ($attrs instanceof Attributes) {
            $this->keyValues($attrs);
        }
        [$names, $slotted] = $this->fields[$node::class] ??= $this->fieldsOf($node);
        $depth = count($this->steps);
        foreach ($names as $name) {
            if ($slotted && $name === 'children') {
                $this->slots($node, $depth);
            }
            $value = $node->{$name};
            if ($value instanceof Node) {
                $this->steps[$depth] = $name;
                $this->node($value);
            } elseif (is_array($value)) {
                $this->steps[$depth] = $name;
                $this->list($value);
            }
        }
        if ($slotted && !in_array('children', $names, true)) {
            $this->slots($node, $depth);
        }
        unset($this->steps[$depth]);
    }

    private function slots(Node $node, int $depth): void
    {
        $slots = $node->slots ?? null;
        if (!$slots instanceof NodeSlots || $slots->items === []) {
            return;
        }
        $this->steps[$depth] = 'slots';
        $this->list($slots->items);
    }

    /**
     * @param array<mixed> $value A list or map of nodes.
     */
    private function list(array $value): void
    {
        $depth = count($this->steps);
        foreach ($value as $at => $part) {
            if ($part instanceof Node) {
                if ($part instanceof Text && $part->attrs === null) {
                    continue;
                }
                $this->steps[$depth] = (string)$at;
                $this->node($part);
            } elseif (is_array($part)) {
                $this->steps[$depth] = (string)$at;
                $this->list($part);
            }
        }
        unset($this->steps[$depth]);
    }

    private function keyValues(Attributes $attrs): void
    {
        foreach (array_values($attrs->keyValues ?? []) as $at => [$key, $value]) {
            if (BraceBlock::isKey($key) && str_contains($value, "\n")) {
                $this->losses[] = new Diagnostic(
                    'field-unspellable',
                    Severity::Warning,
                    Channel::RenderLoss,
                    'Carve source cannot spell an attribute value with a line feed',
                    $this->path() . '/attrs/keyValues/' . $at . '/1',
                );
            }
        }
    }

    private function path(): string
    {
        $path = '';
        foreach ($this->steps as $step) {
            $path .= '/' . (strpbrk($step, '~/') === false ? $step : str_replace(['~', '/'], ['~0', '~1'], $step));
        }

        return $path;
    }

    /**
     * @return array{array<int, string>, bool}
     */
    private function fieldsOf(Node $node): array
    {
        $names = [];
        foreach ($this->read->nodeFieldNames($node) as $name) {
            if (!isset(self::UNSCANNED_FIELDS[$name]) && !($node instanceof IncludeNode && $name === 'children')) {
                $names[] = $name;
            }
        }

        return [$names, property_exists($node, 'slots')];
    }
}
