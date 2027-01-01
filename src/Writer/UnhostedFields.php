<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\CitationLocator;
use MarkupCarve\Carve\Ast\Value\NodeData;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-117, C2-I-036: `attrs`, `lang` and `dir` of a text or a non-breaking space have no spelling, and neither have
 * `metadata` and `data` of any node. They are left out of the tree the writer sees and reported at their own paths after
 * the write. The `metadata` of a text parts it from the text beside it, so the write itself reports that.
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
    public const TEXT_FIELDS = ['attrs', 'lang', 'dir'];

    /**
     * @var list<string>
     */
    private const NODE_FIELDS = ['metadata', 'data'];

    /**
     * C2-A-193: data that is no content, so leaving it out is no loss.
     *
     * @var array<string, true>
     */
    private const SILENT_DATA = ['carve.source' => true, 'carve.style' => true, 'carve.annotation' => true];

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
        // An entry at a node reports a field that the node lacks, so the content of the node is still written.
        $lostFields = array_filter(
            $this->paths($written, 'field-unspellable'),
            static fn (string $path): bool => !ctype_digit(substr((string)strrchr($path, '/'), 1)),
            ARRAY_FILTER_USE_KEY,
        );

        return new WriteResult(
            $written->source,
            EntryOrder::sort($tree, [...$this->losses($structures, $lostFields), ...$written->diagnostics]),
        );
    }

    /**
     * The losses of the fields in `$node`, where the write gave the extensions at the paths `$structures` as their fallback.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|true> $structures
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function lossesBelow(Node $node, string $path, array $structures): array
    {
        $this->strip($node, $path, [], null);

        return $this->losses($structures, []);
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|true> $structures The paths of the lost nodes.
     * @param array<string, true> $lostFields The paths of the lost fields.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function losses(array $structures, array $lostFields): array
    {
        $losses = [];
        foreach ($this->stripped as [$path, $type, $fields, $needed]) {
            if (array_diff_key($needed, $structures) !== [] || $this->isBelow($path, $lostFields)) {
                continue;
            }
            foreach ($fields as $field) {
                // The loss of a node covers its own fields.
                if (isset($structures[$path]) && in_array($field, self::NODE_FIELDS, true)) {
                    continue;
                }
                $losses[] = new Diagnostic(
                    new RecordCode('field-unspellable'),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell the $field field of a $type node here",
                    $path . '/' . $field,
                );
            }
        }

        return $losses;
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
        if ($node instanceof Text || $node instanceof NonBreakingSpace || $node instanceof HardBreak || $node instanceof SoftBreak) {
            $changes = $this->stripped($node, $this->fieldsOf($node), $path, $needed, $keeper);

            return $changes === [] ? null : $this->read->with($node, $changes);
        }
        $changes = [];
        $around = $needed;
        if ($this->isExtension($node)) {
            $this->markClaimedCaption($node, $path, $needed, $keeper);
            $needed[$path] = true;
            if (isset($this->failed[$path])) {
                $changes = $this->withoutSource($node);
            } elseif ($this->registered && $this->read->has($node, 'source') && !$this->read->isCoreSource($node)) {
                $keeper ??= $path;
            }
        }
        $changes += $this->stripped($node, $this->fieldsOf($node), $path, $around, $keeper);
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

        $locator = $node instanceof Citation ? $this->strippedLocator($node, $path, $needed, $keeper) : null;
        if ($locator !== null) {
            $changes['locator'] = $locator;
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    /**
     * The changes that leave out a source which does not read back. Behind an inline fallback the attribute block would
     * be read as text, so the attributes go with the source.
     *
     * @return array<string, null>
     */
    private function withoutSource(Node $node): array
    {
        return array_fill_keys(['source', ...($node instanceof InlineExtension ? self::TEXT_FIELDS : [])], null);
    }

    /**
     * Whether `$node` is a break with more than one of its text fields. The writer names the first one where it drops it.
     */
    public static function isBreakWithFields(Node $node): bool
    {
        return ($node instanceof HardBreak || $node instanceof SoftBreak)
            && count(array_filter([$node->attrs, $node->lang, $node->dir], static fn (mixed $field): bool => $field !== null)) > 1;
    }

    /**
     * The fields of the node that no source holds. The write itself reports the `metadata` of a text.
     *
     * @return list<string>
     */
    private function fieldsOf(Node $node): array
    {
        return match (true) {
            $node instanceof Document => [],
            $node instanceof Text => [...self::TEXT_FIELDS, 'data'],
            $node instanceof NonBreakingSpace || self::isBreakWithFields($node) => [...self::TEXT_FIELDS, ...self::NODE_FIELDS],
            default => self::NODE_FIELDS,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Citation $node
     * @param string $path
     * @param array<string, true> $needed
     * @param string|null $keeper
     */
    private function strippedLocator(Citation $node, string $path, array $needed, ?string $keeper): ?CitationLocator
    {
        if ($node->locator === null) {
            return null;
        }
        /** @var array<int, \MarkupCarve\Carve\Ast\InlineContent>|null $children */
        $children = $this->stripList($node->locator->children, $path . '/locator/children', $needed, $keeper);

        return $children === null ? null : new CitationLocator($children, $node->locator->label);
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
     * The fields of `$fields` that the node carries, each to be set to null. Their losses are kept for `withLosses()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<string> $fields
     * @param string $path
     * @param array<string, true> $needed
     * @param string|null $keeper
     *
     * @return array<string, null>
     */
    private function stripped(Node $node, array $fields, string $path, array $needed, ?string $keeper): array
    {
        $held = array_values(array_filter($fields, fn (string $field): bool => $this->read->has($node, $field)));
        if ($held === []) {
            return [];
        }
        if ($keeper !== null) {
            $this->kept[$keeper] = true;

            return [];
        }
        $lost = $this->holdsContentData($node) ? $held : array_values(array_diff($held, ['data']));
        // The loss of an extension without a source covers its fields.
        if ($lost !== [] && (!$this->isQualified($node) || $this->read->has($node, 'source'))) {
            $this->stripped[] = [$path, $node->type()->value, $lost, $needed];
        }

        return array_fill_keys($held, null);
    }

    private function holdsContentData(Node $node): bool
    {
        $data = $node->data ?? null;

        return $data instanceof NodeData && array_diff_key($data->items, self::SILENT_DATA) !== [];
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
        return $this->isQualified($node) || $this->read->isCoreSource($node);
    }

    private function isQualified(Node $node): bool
    {
        return $node instanceof BlockExtension
            || ($node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR));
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
