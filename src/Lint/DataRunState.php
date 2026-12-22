<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownTargets;
use MarkupCarve\Carve\Html\Typed\TypedViewResolver;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Resolve\ReferenceTargets;
use stdClass;

/**
 * @phpstan-import-type TypedRules from \MarkupCarve\Carve\Lint\DataRules
 * @phpstan-import-type UntypedRules from \MarkupCarve\Carve\Lint\DataRules
 * @phpstan-import-type GenericBlocks from \MarkupCarve\Carve\Lint\DataRules
 *
 * @internal
 */
final class DataRunState
{
    /**
     * @var list<\stdClass>
     */
    public array $lookupBlocks = [];

    /**
     * @var list<\stdClass>
     */
    public array $lookupInline = [];

    /**
     * @var list<\stdClass>
     */
    public array $deferredBlocks = [];

    /**
     * @var list<\stdClass>
     */
    public array $deferredInline = [];

    /**
     * @var array<string, bool>
     */
    private array $blockDemand = [];

    /**
     * @var array<string, int> The first source offset of each footnote definition key.
     */
    private array $firstFootnoteStart = [];

    /**
     * @phpstan-param TypedRules $typedRules
     * @phpstan-param UntypedRules $untypedRules
     * @phpstan-param array<string, bool> $lookupRules
     * @phpstan-param array<string, array<string, true>|null> $typedBlockParents
     * @phpstan-param GenericBlocks $genericBlocks
     * @phpstan-param array<string, true> $needBlocks
     * @phpstan-param array<string, true> $needInline
     * @phpstan-param array<string, bool> $absentRule
     * @phpstan-param array{inline: array<string, true>, block: array<string, true>} $deferred
     */
    public function __construct(
        private DataRules $rules,
        private Context $context,
        private array $typedRules,
        private array $untypedRules,
        private array $lookupRules,
        private array $typedBlockParents,
        private array $genericBlocks,
        private array $needBlocks,
        private array $needInline,
        private bool $plainTableCellGate,
        public array $absentRule,
        private array $deferred,
    ) {
    }

    public function acceptBlock(
        string $type,
        string $parentType,
        string $itemOwnerType,
        Node $node,
        int $start,
        int $end,
        int $index,
    ): bool {
        if (isset($this->needBlocks[$type]) || isset($this->needBlocks['*'])) {
            return true;
        }
        if (
            $this->plainTableCellGate && $node instanceof TableCell && $node->span === null && $end >= $start
            && strcspn($this->context->source, '<>~?{^', $start, $end - $start) === $end - $start
        ) {
            return false;
        }

        return DataRules::typedBlockAccepts(
            $type,
            $parentType,
            $node,
            $start,
            $end,
            $this->typedRules,
            $this->typedBlockParents,
            $this->context,
        ) || DataRules::genericBlockAccepts(
            $type,
            $parentType,
            $itemOwnerType,
            $node,
            $index,
            $this->genericBlocks,
        );
    }

    public function mightUseBlock(string $type, string $parentType): bool
    {
        $key = $type . "\0" . $parentType;
        if (isset($this->blockDemand[$key])) {
            return $this->blockDemand[$key];
        }
        if (
            isset($this->typedRules['block'][$type]) || isset($this->needBlocks[$type])
            || isset($this->needBlocks['*'])
        ) {
            return $this->blockDemand[$key] = true;
        }
        foreach ($this->genericBlocks as $filter) {
            if ($filter['parents'] === null || isset($filter['parents'][$parentType])) {
                return $this->blockDemand[$key] = true;
            }
        }

        return $this->blockDemand[$key] = false;
    }

    public function mightUseInline(string $type, ?Node $node, int $start, int $end): bool
    {
        if (isset($this->needInline['*']) || isset($this->needInline[$type])) {
            return true;
        }
        foreach ($this->typedRules['inline'][$type] ?? [] as $rule) {
            if (DataRules::earlyPasses($rule['early'], $node, $this->context->source, $start, $end)) {
                return true;
            }
        }
        foreach ($this->untypedRules['inline'] as $rule) {
            if (DataRules::earlyPasses($rule['early'], $node, $this->context->source, $start, $end)) {
                return true;
            }
        }

        return false;
    }

    public function onInline(stdClass $record): void
    {
        $type = $record->type ?? '';
        if (isset($this->needInline[$type]) || isset($this->needInline['*'])) {
            $this->lookupInline[] = $record;
        }
        $this->apply($record, 'inline');
        if (isset($this->deferred['inline']['*']) || isset($this->deferred['inline'][$type])) {
            $this->deferredInline[] = $record;
        }
    }

    public function onBlock(stdClass $record): bool
    {
        $type = $record->type ?? '';
        if ($record->nodeSource instanceof Footnote) {
            $this->firstFootnoteStart[self::footnoteKey($record)] ??= $record->start;
        }
        $kept = false;
        if (isset($this->needBlocks[$type]) || isset($this->needBlocks['*'])) {
            $this->lookupBlocks[] = $record;
            $kept = true;
        }
        $this->apply($record, 'block');
        if (isset($this->deferred['block']['*']) || isset($this->deferred['block'][$type])) {
            $this->deferredBlocks[] = $record;
            $kept = true;
        }

        return $kept;
    }

    public function applyDeferredInline(): void
    {
        $targets = null;
        foreach ($this->deferredInline as $record) {
            $node = $record->nodeSource ?? null;
            if (
                $node instanceof Xref && $node->href === null && $record instanceof InlineRecord
                && $record->leaf === NodeType::SnippetDefinition->value
            ) {
                // A definition can lack the href that resolution sets on its expanded copy.
                $targets ??= $this->referenceTargets();
                $href = $targets->xrefHref($node->key);
                if ($href !== null) {
                    $record->nodeSource = $node->withHref($href);
                }
            }
            $this->apply($record, 'inline', true);
        }
    }

    private function referenceTargets(): ReferenceTargets
    {
        $targets = new ReferenceTargets();
        $document = $this->context->layout->node('');
        if (!$document instanceof Document) {
            return $targets;
        }
        // C2-N-091. Expanding a use can change a heading ID or reach a note that contains a target.
        $options = array_intersect_key($this->context->options, ['extensions' => true, 'headingIds' => true]);
        $opts = EngineOptions::from($options, ['parse', 'resolve']);
        $refs = new TypedMarkdownCopyRefs($document, $opts);
        $expander = new TypedMarkdownSnippets($document, $refs);
        $refs->targets = new TypedMarkdownTargets($expander, $document);
        try {
            $view = $expander->expand($document);
            $resolver = new TypedViewResolver($opts, copyFiles: $expander->copyFiles(), export: true);
            $resolver->resolve($view, $targets);
        } catch (UnsupportedNode) {
            // A view the resolver cannot verify supplies no additional targets.
        }

        return $targets;
    }

    public function apply(stdClass $record, string $kind, bool $lookups = false): void
    {
        foreach ($this->typedRules[$kind][$record->type ?? ''] ?? [] as $rule) {
            if ($this->lookupRules[$rule['id']] === $lookups && !($this->absentRule[$rule['id']] ?? false)) {
                if (
                    $rule['id'] === 'unused-footnote-definition'
                    && ($this->firstFootnoteStart[self::footnoteKey($record)] ?? null) !== $record->start
                ) {
                    continue;
                }
                if ($rule['id'] === 'uneven-list-indent' && $this->rules->rejectsUnevenListIndent($record)) {
                    continue;
                }
                if (
                    $rule['id'] === 'list-marker-below-content-column'
                    && $this->rules->rejectsListMarkerBelowColumn($record)
                ) {
                    continue;
                }
                $this->rules->apply($rule, $record);
            }
        }
        foreach ($this->untypedRules[$kind] as $rule) {
            if ($this->lookupRules[$rule['id']] === $lookups && !($this->absentRule[$rule['id']] ?? false)) {
                $this->rules->apply($rule, $record);
            }
        }
    }

    private static function footnoteKey(stdClass $record): string
    {
        return ($record->nodeSource ?? null) instanceof Footnote ? $record->nodeSource->key : '';
    }
}
