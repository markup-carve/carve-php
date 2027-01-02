<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Generated\WriterPositions as WriterPosition;
use MarkupCarve\Carve\Html\Typed\TypedViewOrigin;
use MarkupCarve\Carve\Html\Typed\TypedViewOverlay;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Json\TypedSources;
use WeakMap;

/**
 * Reads a readonly tree in one pass into the arrays the writer walks, equal, key order included, to what the engine
 * encoder gives for the engine form of the same tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class ReadonlyInput
{
    /**
     * @var int
     */
    private const MIN_EXPANSION_BUDGET = 1_000_000;

    /**
     * The fields `node()` writes in a place of their own.
     *
     * @var array<string, true>
     */
    private const OWN_PLACE = ['children' => true, 'pos' => true, 'id' => true];

    /**
     * An empty, unadorned cell without a position: every one of a wide table shares this value.
     *
     * @var array{
     *     type: \MarkupCarve\Carve\Ast\NodeType,
     *     header: false,
     *     children: array{array{type: \MarkupCarve\Carve\Ast\NodeType, children: array{}}}
     * }
     */
    private const EMPTY_CELL = [
        'type' => NodeType::TableCell,
        'header' => false,
        'children' => [['type' => NodeType::CellParagraph, 'children' => []]],
    ];

    private int $expansionBudget = 0;

    /**
     * The form of each node `treeForms()` converts, while it runs.
     *
     * @var \WeakMap<object, array<string, DecodedValue>>|null
     */
    private ?WeakMap $forms = null;

    /**
     * @param bool $jsonObjects Keep the objects of JSON payloads as objects, as the canonical JSON and a JSON tree need:
     *   an empty one is `{}` there, not `[]`. The writer reads them as arrays.
     * @param bool $kinds Node kinds as `NodeType` cases, the form the writer reads.
     * @param bool $readBack The form of the writer's read-backs: each `pos` as `startOffset << 32 | endOffset`
     *   (`TreeEncoder::offsets()` reads it) and floats as the parse gives them.
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewOverlay|null $overlay The nodes a render view writes in place of
     *   nodes of the tree.
     * @param bool $positions Keep each `pos`; `format()` writes from a tree without them.
     * @param bool $nodeIds Keep each node `id`; the writer ignores them (C2-A-228).
     */
    public function __construct(
        private bool $jsonObjects = false,
        private bool $kinds = false,
        private bool $readBack = false,
        private ?TypedViewOverlay $overlay = null,
        private bool $positions = true,
        private bool $nodeIds = true,
    ) {
    }

    /**
     * Whether each `pos` is kept.
     */
    public function positions(): bool
    {
        return $this->positions;
    }

    /**
     * @return array<string, DecodedValue>
     */
    public function tree(Document $document): array
    {
        $this->begin($document);

        return $this->node($document);
    }

    /**
     * `tree()`, with the form of each node it converts put in `$forms`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param \WeakMap<object, array<string, DecodedValue>> $forms
     *
     * @return array<string, DecodedValue>
     */
    public function treeForms(Document $document, WeakMap $forms): array
    {
        $this->forms = $forms;
        try {
            return $forms[$document] = $this->tree($document);
        } finally {
            $this->forms = null;
        }
    }

    /**
     * Starts the expansion budget of a walk over `$document`.
     */
    public function begin(Document $document): void
    {
        $source = TypedSources::origin($document)?->source;
        $length = $source !== null ? strlen($source) : ($document->srcByteLength ?? 0);
        $this->expansionBudget = max(self::MIN_EXPANSION_BUDGET, min(max($length, 0), intdiv(PHP_INT_MAX, 8)) * 8);
    }

    /**
     * Lifts the expansion budget, for a walk over a tree that is already within it.
     */
    public function unbounded(): void
    {
        $this->expansionBudget = PHP_INT_MAX;
    }

    /**
     * One node as `tree()` gives it, without its children. It spends no expansion budget: a tree of `parse()` or
     * `decodeTree()` is already within it.
     *
     * @return array<string, DecodedValue>
     */
    public function fields(Node|BlockContent|InlineContent $node): array
    {
        $this->expansionBudget = PHP_INT_MAX;

        return $this->node($node, false);
    }

    /**
     * One node and its subtree as `tree()` gives them, spending no expansion budget, as `fields()`.
     *
     * @return array<string, DecodedValue>
     */
    public function subtree(Node|BlockContent|InlineContent $node): array
    {
        $this->expansionBudget = PHP_INT_MAX;

        return $this->node($node);
    }

    /**
     * @return array<string, DecodedValue>
     */
    private function node(Node|BlockContent|InlineContent $node, bool $withChildren = true): array
    {
        // Generated nodes hold public properties only, so the cast keys them by name, without access checks.
        $fields = (array)$node;
        $title = isset($fields['title']) ? $this->value($fields['title']) : null;
        $children = $withChildren && is_array($fields['children'] ?? null) ? $this->list($fields['children']) : null;
        $out = ['type' => $this->kinds ? $node->type() : $node->type()->value];
        foreach ($fields as $key => $item) {
            if ($item === null || isset(self::OWN_PLACE[$key])) {
                continue;
            }
            $value = is_string($item) || is_int($item) || is_bool($item) ? $item
                : ($key === 'title' ? $title : $this->value($item));
            if ($value !== [] || !isset(TreeEncoder::OMIT_EMPTY[$key])) {
                $out[(string)$key] = $value;
            }
        }
        // `id` is declared on the base node, so the cast lists it first; the encoder writes it after the other fields.
        if ($this->nodeIds && is_string($fields['id'] ?? null)) {
            $out['id'] = $fields['id'];
        }
        if ($node instanceof Abbreviation || $node instanceof InlineExtension) {
            $out = $this->withoutHidden($out, $node);
        }
        if ($children !== null) {
            $out['children'] = $children;
        }
        if ($this->positions) {
            $out = $this->withPosition($out, $fields);
        }

        return $out;
    }

    /**
     * `$out` without an expansion over the budget and without the source record of a core extension.
     *
     * @param array<string, DecodedValue> $out
     * @param \MarkupCarve\Carve\Ast\Node\Abbreviation|\MarkupCarve\Carve\Ast\Node\InlineExtension $node
     *
     * @return array<string, DecodedValue>
     */
    private function withoutHidden(array $out, Abbreviation|InlineExtension $node): array
    {
        if ($node instanceof InlineExtension) {
            if (!str_contains($node->name, WriterPosition::QUALIFIED_NAME_SEPARATOR)) {
                unset($out['source'], $out['fallback'], $out['version']);
            }
        } elseif ($node->expansion !== null && !$this->spendExpansion($node->expansion)) {
            unset($out['expansion']);
        }

        return $out;
    }

    /**
     * @param array<string, DecodedValue> $out
     * @param array<DecodedValue> $fields
     *
     * @return array<string, DecodedValue>
     */
    private function withPosition(array $out, array $fields): array
    {
        $pos = $fields['pos'] ?? null;
        if ($pos instanceof Position) {
            $out['pos'] = $this->readBack ? $pos->startOffset << 32 | $pos->endOffset : $this->position($pos);
        }

        return $out;
    }

    /**
     * A node of a render view list, with the origin of a placed snippet copy.
     *
     * @return array<string, DecodedValue>
     */
    private function viewNode(Node $node): array
    {
        $out = $this->node($node);
        $origin = $this->overlay?->origins?->originOf($node);
        if ($origin !== null) {
            $out['origin'] = $this->origin($origin);
        }

        return $out;
    }

    /**
     * C2-T-054: the snippet use a placed copy of a render view came from.
     *
     * @return array<string, DecodedValue>
     */
    private function origin(TypedViewOrigin $origin): array
    {
        $out = ['kind' => 'snippet', 'name' => $origin->name, 'use' => $origin->use === null ? null : $this->position($origin->use)];
        if ($origin->parent !== null) {
            $out['parent'] = $this->origin($origin->parent);
        }

        return $out;
    }

    /**
     * @return array<string, int|string>
     */
    private function position(Position $pos): array
    {
        $out = [
            'startLine' => $pos->startLine,
            'endLine' => $pos->endLine,
            'startColumn' => $pos->startColumn,
            'endColumn' => $pos->endColumn,
            'startOffset' => $pos->startOffset,
            'endOffset' => $pos->endOffset,
        ];
        if ($pos->file !== null) {
            $out['file'] = $pos->file;
        }

        return $out;
    }

    /**
     * Whether an abbreviation keeps its expansion, which the walk's budget then pays for.
     */
    public function spendExpansion(string $expansion): bool
    {
        $cost = strlen($expansion);
        if ($cost > $this->expansionBudget) {
            return false;
        }
        $this->expansionBudget -= $cost;

        return true;
    }

    /**
     * @param array<DecodedValue> $items
     *
     * @return array<DecodedValue>
     */
    private function list(array $items): array
    {
        if ($this->overlay !== null && array_is_list($items)) {
            return $this->overlaidList($items);
        }
        $out = [];
        foreach ($items as $key => $item) {
            $out[$key] = $item instanceof Node ? $this->child($item) : $this->value($item);
        }

        return $out;
    }

    /**
     * @return array<string, DecodedValue>
     */
    private function child(Node $node): array
    {
        $out = $this->node($node);
        if ($this->forms !== null) {
            $this->forms[$node] = $out;
        }

        return $out === self::EMPTY_CELL && $node instanceof TableCell ? self::EMPTY_CELL : $out;
    }

    /**
     * A list of a render view: each node the overlay replaces gives way to the nodes written in its place.
     *
     * @param list<DecodedValue> $items
     *
     * @return list<DecodedValue>
     */
    private function overlaidList(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $placed = $item instanceof Node ? $this->overlay?->replacementsOf($item) : null;
            if ($placed === null) {
                $out[] = $item instanceof Node ? $this->viewNode($item) : $this->value($item);

                continue;
            }
            foreach ($placed as $node) {
                $out[] = $this->viewNode($node);
            }
        }

        return $out;
    }

    /**
     * @return array{id?: string, classes?: array<int, string>, keyValues?: array<int, array{string, string}>}
     */
    private function attributes(Attributes $attrs): array
    {
        $out = [];
        if ($attrs->id !== null) {
            $out['id'] = $attrs->id;
        }
        if ($attrs->classes !== null && $attrs->classes !== []) {
            $out['classes'] = $attrs->classes;
        }
        if ($attrs->keyValues !== null && $attrs->keyValues !== []) {
            $out['keyValues'] = $attrs->keyValues;
        }

        return $out;
    }

    /**
     * Field values: scalars, lists, readonly nodes, JSON payloads and the generated value objects.
     */
    public function value(mixed $value): mixed
    {
        if (!is_object($value)) {
            if (is_float($value) && !$this->readBack) {
                // An integral float reads back as the integer its JSON text decodes to.
                return json_decode((string)(new TreeNumbers())->encode($value));
            }

            return is_array($value) ? $this->list($value) : $value;
        }
        if ($value instanceof Node) {
            $out = $this->node($value);
            if ($this->forms !== null) {
                $this->forms[$value] = $out;
            }

            return $out;
        }
        if ($value instanceof JsonValue) {
            return DeepJson::decode($value->json, !$this->jsonObjects);
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof Attributes) {
            return $this->attributes($value);
        }
        $fields = get_object_vars($value);
        if (array_keys($fields) === ['items'] && is_array($fields['items'])) {
            // A map of a value object: data, slots and metadata fields are JSON objects.
            return $this->jsonObjects ? (object)$this->list($fields['items']) : $this->list($fields['items']);
        }
        $out = [];
        foreach ($fields as $field => $item) {
            if ($item !== null) {
                $out[$field] = $this->value($item);
            }
        }

        return $this->jsonObjects && $out === [] ? (object)[] : $out;
    }
}
