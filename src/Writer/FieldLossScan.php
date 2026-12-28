<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Json\TreeDepth;

/**
 * C2-M-074, C2-W-117: reports each field of `UNSPELLED_FIELDS` and each `dir` a node carries, at any depth. An array
 * is a container (a list, `slots`), walked as `TreeDepth` walks it. Paths are kept as a step stack and spelled only
 * for a loss.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class FieldLossScan
{
    /**
     * The fields Carve source cannot spell, by node type.
     *
     * @var array<string, array<string>>
     */
    public const UNSPELLED_FIELDS = [
        'caption' => ['attrs', 'lang'],
        'definition_term' => ['attrs', 'lang'],
        'definition_description' => ['attrs', 'lang'],
        'image' => ['longDescription'],
    ];

    /**
     * The node fields the scan does not walk: they hold no node.
     *
     * @var array<string, true>
     */
    private const UNWALKED_FIELDS = TreeDepth::OPAQUE_FIELDS + ['attrs' => true, 'pos' => true, 'metadata' => true];

    /**
     * @var array<int, string> The path steps of the node being read.
     */
    private array $steps = [];

    /**
     * The depth of the extension whose slots are read, null outside slots. No other extension in them has a report.
     */
    private ?int $slotDepth = null;

    /**
     * @var list<array{string, string, string}> The losses of the scan, in its order.
     */
    private array $losses = [];

    public function __construct(private State $w)
    {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children The document's children.
     */
    public function scan(array $children): void
    {
        $known = $this->w->text->blockListScans->losses($children);
        if ($known !== null) {
            foreach ($known as [$path, $type, $field]) {
                $this->w->lose($path, $type, $field);
            }

            return;
        }
        $this->losses = [];
        $this->steps = ['children'];
        $this->list($children);
        $this->w->text->blockListScans->rememberLosses($children, $this->losses);
    }

    /**
     * The losses in the slots of an extension that is left out of the tree, at their paths below `$path`.
     */
    public function scanSlots(BlockExtension|InlineExtension $node, string $path): void
    {
        $this->steps = array_slice(explode('/', $path), 1);
        $this->slotDepth = count($this->steps);
        $this->node($this->w->read->with($node, ['fallback' => []]));
    }

    private function lose(string $type, string $field): void
    {
        $path = $this->path();
        $this->losses[] = [$path, $type, $field];
        $this->w->lose($path, $type, $field);
    }

    /**
     * @param array<DecodedValue> $nodes Nodes, or lists and maps of them.
     */
    private function list(array $nodes): void
    {
        $depth = count($this->steps);
        foreach ($nodes as $at => $node) {
            if ($node instanceof Node) {
                $this->steps[$depth] = (string)$at;
                $this->node($node);
            } elseif (is_array($node)) {
                $this->steps[$depth] = (string)$at;
                $this->list($node);
            }
        }
        unset($this->steps[$depth]);
    }

    private function node(Node $node): void
    {
        $type = $node->type()->value;
        foreach (self::UNSPELLED_FIELDS[$type] ?? [] as $field) {
            if ($this->w->read->has($node, $field)) {
                $this->lose($type, $field);
            }
        }
        if (isset($node->dir) && !$this->hasOtherReport($node, $type)) {
            $this->lose($type, 'dir');
        }
        $depth = count($this->steps);
        // A fallback that is written stands in the tree in the place of its extension (`SplicedFallbacks`).
        $unwritten = $node instanceof InlineExtension && $this->w->read->isCoreSource($node) ? 'fallback' : null;
        foreach ($this->w->read->walkedValues($node) as $field => $value) {
            if (isset(self::UNWALKED_FIELDS[$field]) || $field === $unwritten) {
                continue;
            }
            if ($value instanceof NodeSlots) {
                $value = $value->items;
            }
            if ($value instanceof Node) {
                $this->steps[$depth] = $field;
                $this->node($value);
            } elseif (is_array($value)) {
                $this->steps[$depth] = $field;
                $this->list($value);
            }
        }
        unset($this->steps[$depth]);
    }

    /**
     * Whether `UnhostedFields`, the first lost field of an atom or the loss of an extension without a source form reports
     * the node.
     */
    private function hasOtherReport(Node $node, string $type): bool
    {
        return $node instanceof Text || $node instanceof NonBreakingSpace
            || ($node instanceof InlineExtension && !$this->w->read->spellsExtension($node)
                && ($this->slotDepth === null || count($this->steps) === $this->slotDepth))
            || (isset(Inline::NO_HOSTS[$type]) && (isset($node->attrs) || isset($node->lang)));
    }

    private function path(): string
    {
        return '/' . implode('/', $this->steps);
    }
}
