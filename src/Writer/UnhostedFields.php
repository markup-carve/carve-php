<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\CitationLocator;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-117, C2-I-036: `attrs`, `lang` and `dir` of a text or a non-breaking space have no spelling. They are left out of
 * the tree the writer sees and reported at their own paths after the write.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class UnhostedFields
{
    /**
     * @var list<string>
     */
    private const FIELDS = ['attrs', 'lang', 'dir'];

    /**
     * @var list<array{string, string, list<string>, array<string, true>}> The path, the type and the lost fields of each
     *   such node, and the extensions that must be written as their fallback for the node to be written.
     */
    private array $stripped = [];

    /**
     * @var array<string, array{array<string, true>, string|null}> What `strip()` takes for the caption of a claimed code
     *   block, by the path of the caption.
     */
    private array $captions = [];

    /**
     * @var array<string, true> The paths of the extensions that keep such a field below them.
     */
    private array $kept = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param bool $registered Whether the caller registers extensions, whose transforms may give such a field.
     * @param array<string, true> $failed The paths of the extensions known to be written as their fallback (C2-X-049).
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly bool $registered,
        private readonly array $failed = [],
    ) {
    }

    /**
     * Whether a node at any depth of `$node` carries such a field.
     */
    public function in(Node $node): bool
    {
        if ($this->holds($node)) {
            return true;
        }
        foreach ($this->read->walkedValues($node) as $value) {
            if ($value instanceof NodeSlots) {
                $value = $value->items;
            }
            if ($value instanceof Node ? $this->in($value) : is_array($value) && $this->inList($value)) {
                return true;
            }
        }

        return $node instanceof Citation && $node->locator !== null && $this->inList($node->locator->children);
    }

    /**
     * @param array<DecodedValue> $values
     */
    private function inList(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof Node ? $this->in($value) : is_array($value) && $this->inList($value)) {
                return true;
            }
        }

        return false;
    }

    private function holds(Node $node): bool
    {
        return ($node instanceof Text || $node instanceof NonBreakingSpace)
            && ($node->attrs !== null || $node->lang !== null || $node->dir !== null);
    }

    public function without(Document $tree): Document
    {
        $copy = $this->strip($tree, '', [], null);

        return $copy instanceof Document ? $copy : $tree;
    }

    /**
     * The extensions of `$written` that kept such a field and were not written as their source.
     *
     * @return array<string, true>
     */
    public function refused(WriteResult $written): array
    {
        return array_intersect_key($this->kept, $this->paths($written, 'structure-unspellable'));
    }

    /**
     * The losses of `$written` together with one for each field that was left out of `$tree`.
     */
    public function withLosses(Document $tree, WriteResult $written): WriteResult
    {
        $structures = $this->paths($written, 'structure-unspellable');
        $lostFields = $this->paths($written, 'field-unspellable');
        $losses = [];
        foreach ($this->stripped as [$path, $type, $fields, $needed]) {
            if (array_diff_key($needed, $structures) !== [] || $this->isBelow($path, $lostFields)) {
                continue;
            }
            foreach ($fields as $field) {
                $losses[] = new Diagnostic(
                    new RecordCode('field-unspellable'),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell the $field field of a $type node here",
                    $path . '/' . $field,
                );
            }
        }

        return new WriteResult($written->source, EntryOrder::sort($tree, [...$losses, ...$written->diagnostics]));
    }

    /**
     * A copy of `$node` without the fields at any depth; null where nothing changes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, true> $needed The extensions around the node that hold it in their fallback.
     * @param string|null $keeper The extension around the node that keeps the fields.
     */
    private function strip(Node $node, string $path, array $needed, ?string $keeper): ?Node
    {
        if ($node instanceof Text || $node instanceof NonBreakingSpace) {
            return $this->holds($node) ? $this->stripped($node, $path, $needed, $keeper) : null;
        }
        $changes = [];
        if ($this->isExtension($node)) {
            $this->markClaimedCaption($node, $path, $needed, $keeper);
            $needed[$path] = true;
            if (isset($this->failed[$path])) {
                $changes['source'] = null;
            } elseif ($this->registered && $this->read->has($node, 'source') && !$this->read->isCoreSource($node)) {
                $keeper ??= $path;
            }
        }
        foreach ($this->writtenSlots($node) as $field => $value) {
            $at = $path . '/' . $field;
            [$slotNeeded, $slotKeeper] = $this->captions[$at] ?? [$needed, $keeper];
            $changed = $value instanceof Node
                ? $this->strip($value, $at, $slotNeeded, $slotKeeper)
                : $this->stripList($value, $at, $slotNeeded, $slotKeeper);
            if ($changed !== null) {
                $changes[$field] = $changed;
            }
        }

        if ($node instanceof Citation && $node->locator !== null) {
            /** @var array<int, \MarkupCarve\Carve\Ast\InlineContent>|null $children */
            $children = $this->stripList($node->locator->children, $path . '/locator/children', $needed, $keeper);
            if ($children !== null) {
                $changes['locator'] = new CitationLocator($children, $node->locator->label);
            }
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    /**
     * @param array<DecodedValue> $values Nodes, or lists of them.
     * @param string $path
     * @param array<string, true> $needed
     * @param string|null $keeper
     *
     * @return array<DecodedValue>|null
     */
    private function stripList(array $values, string $path, array $needed, ?string $keeper): ?array
    {
        $any = false;
        foreach ($values as $at => $value) {
            $changed = match (true) {
                $value instanceof Node => $this->strip($value, $path . '/' . $at, $needed, $keeper),
                is_array($value) => $this->stripList($value, $path . '/' . $at, $needed, $keeper),
                default => null,
            };
            if ($changed !== null) {
                $values[$at] = $changed;
                $any = true;
            }
        }

        return $any ? $values : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Text|\MarkupCarve\Carve\Ast\Node\NonBreakingSpace $node
     * @param string $path
     * @param array<string, true> $needed
     * @param string|null $keeper
     */
    private function stripped(Text|NonBreakingSpace $node, string $path, array $needed, ?string $keeper): ?Node
    {
        if ($keeper !== null) {
            $this->kept[$keeper] = true;

            return null;
        }
        $fields = array_values(array_filter(self::FIELDS, fn (string $field): bool => $this->read->has($node, $field)));
        $this->stripped[] = [$path, $node->type()->value, $fields, $needed];

        return $this->read->without($node, ...self::FIELDS);
    }

    /**
     * C2-X-082: the caption of a claimed code block is written beside the source of its claim.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, true> $needed
     * @param string|null $keeper
     */
    private function markClaimedCaption(Node $node, string $path, array $needed, ?string $keeper): void
    {
        $fallback = $this->read->nodes($node, 'fallback') ?? [];
        if ($this->read->sourceForm($node) === 'fence' && count($fallback) === 1 && $fallback[0] instanceof CodeBlock) {
            $this->captions[$path . '/fallback/0/caption'] = [$needed, $keeper];
        }
    }

    /**
     * The slots whose nodes the writer can spell. An extension without a source form is written as its fallback.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    private function writtenSlots(Node $node): array
    {
        $slots = $this->read->fieldValues($node);
        unset($slots['metadata'], $slots['extensions']);
        if ($node instanceof IncludeNode || ($this->isExtension($node) && isset($slots['fallback']))) {
            unset($slots['children']);
        }

        return $slots;
    }

    private function isExtension(Node $node): bool
    {
        return $node instanceof BlockExtension
            || ($node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR))
            || $this->read->isCoreSource($node);
    }

    /**
     * @return array<string, true>
     */
    private function paths(WriteResult $written, string $code): array
    {
        $paths = [];
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === $code && $entry->path !== null) {
                $paths[$entry->path] = true;
            }
        }

        return $paths;
    }

    /**
     * Whether `$path` stands in one of the lost fields.
     *
     * @param string $path
     * @param array<string, true> $fields
     */
    private function isBelow(string $path, array $fields): bool
    {
        for ($at = strrpos($path, '/'); $fields !== [] && $at !== false && $at > 0; $at = strrpos($path, '/')) {
            $path = substr($path, 0, $at);
            if (isset($fields[$path])) {
                return true;
            }
        }

        return false;
    }
}
