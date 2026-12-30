<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\LayoutEntries;
use MarkupCarve\Carve\Block\PlusEventStore;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\LintResult;
use MarkupCarve\Carve\Option\LintRule;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\PreparedLint;
use MarkupCarve\Carve\Writer\HeapPages;

/**
 * Lint of a 0.2 source (C2-W-103 to C2-W-113): the rules of `data/lint-rules.json` over the tree and the source lines, with
 * the control comments of C2-B-215 and C2-B-216.
 *
 * @internal
 */
final class Linter
{
    use LintTail;

    /**
     * C2-W-107: leaves whose text no line rule reads.
     *
     * @var array<string, true>
     */
    private const OPAQUE_LEAVES = [
        'code' => true,
        'raw_inline' => true,
        'literal_inline' => true,
        'math' => true,
        'autolink' => true,
        'comment' => true,
        'code_block' => true,
        'raw_block' => true,
        'frontmatter' => true,
        'include' => true,
        'link_reference_definition' => true,
        'abbreviation_def' => true,
    ];

    /**
     * C2-B-215: the control keywords, the longer first.
     *
     * @var array<string>
     */
    private const CONTROLS = ['disable-next-line', 'disable-line', 'disable', 'enable'];

    /**
     * @var array<string, bool>
     */
    private const CONTENT_TYPES = [
        'paragraph' => true,
        'caption' => true,
        'line' => true,
        'heading' => true,
        'definition_term' => true,
        'thematic_break' => true,
        'table_row' => true,
    ];

    /**
     * C2-W-146 uses the positioned readback. Only the text rules participate, before suppression (C2-W-108).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param string|null $masked Pass a string to receive the same line masks for speculative tag batches.
     * @param array<int, true>|null $blocks The top-level blocks the rules read, null for all.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function writerFindings(string $source, Document $tree, ?string &$masked = null, ?array $blocks = null): array
    {
        $catalog = array_intersect_key(self::catalog(), [
            LintRule::BareHtmlTag->value => true,
            LintRule::BlockMarkerAsText->value => true,
            LintRule::EmphasisMarkerBeforeAttributes->value => true,
            LintRule::TableShapedParagraph->value => true,
            LintRule::UnclosedInlineEmphasis->value => true,
        ]);
        $context = new Context($source, [], $catalog);
        $context->writerRangesOnly = true;
        $context->joinedText = TypedSources::origin($tree)?->joinedText;
        $this->place($tree, $context, $blocks);
        DataRules::run($context);
        if ($masked !== null) {
            $masked = '';
            $at = 0;
            foreach ($context->lines as $line) {
                $masked .= substr($source, $at, $line->start - $at) . ($line->masked ?? $line->text);
                $at = $line->end;
            }
        }

        return array_values($context->diagnostics);
    }

    /**
     * The bare colon runs of a source by line index, each with the containers open at it.
     *
     * @return array<int, \stdClass>
     */
    public function colonRuns(string $source, Document $tree): array
    {
        $context = new Context($source, [], self::catalog());
        $context->colonRunsOnly = true;
        $this->place($tree, $context, null);
        $no = static fn (): bool => false;
        $skip = static function (): void {
        };

        return (new DataModel($context, $skip, $no, $no, $no, $no, false, '', false))->bareColonRuns();
    }

    /**
     * The facts of the nodes that the lines are read with, without the rules of a node.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Lint\Context $context
     * @param array<int, true>|null $blocks The top-level blocks to read, null for all.
     */
    private function place(Document $tree, Context $context, ?array $blocks): void
    {
        self::measureRoot($tree, $context, $blocks);
        $ignored = [];
        foreach ($context->layout->nodes() as $path => $node) {
            $type = $node->type()->value;
            $context->nodeTypes[$path] = $type;
            $pos = Support::pos($node);
            if ($pos !== null) {
                self::placed($node, $type, (string)$path, $pos, $context, $ignored);
            }
            if ($node instanceof Table) {
                $context->layoutEntries += (new JoinedRows())->of($node, (string)$path, $context->source);
            }
        }
        sort($context->leafMask);
    }

    /**
     * @param \MarkupCarve\Carve\PreparedLint|string $source
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param int $suppressed Set to the number of include failures the cap held back (C2-T-024).
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function lint(PreparedLint|string $source, TypedOptions|array $options = [], int &$suppressed = 0): array
    {
        if ($options instanceof TypedOptions) {
            (new OptionsConverter($options))->assertFor(['parse', 'resolve', 'lint']);
            $options = self::typedOptions($options);
        }
        $prepared = null;
        if ($source instanceof PreparedLint) {
            if ($options !== []) {
                throw new CarveOptionError('lint', 'options belong to prepareLint', OptionErrorReason::UnreadOption);
            }
            $prepared = $source->parsed;
            $options = self::typedOptions($source->options);
            $source = $source->source;
        }
        self::validate($options);
        $parse = null;
        $own = self::lintSource($source, $options, $parse, $prepared);
        // A second parse is needed only when an include opener can exist.
        if (!isset($options['includes']) || !str_contains($source, '{{ ')) {
            if (isset($options['includes'])) {
                Includes::validate($options['includes']);
            }

            $suppressed = $parse->suppressedDiagnostics ?? 0;

            return (new EntryOrder())->sort(array_merge($own, $parse->diagnostics ?? []));
        }
        $rest = $options;
        unset($rest['includes']);

        $expanded = Includes::lint($source, $options['includes'], $rest, $own);
        $suppressed = $expanded->suppressedDiagnostics;

        return (new EntryOrder())->sort($expanded->diagnostics);
    }

    public static function prepare(string $source, TypedOptions $typedOptions): PreparedLint
    {
        (new OptionsConverter($typedOptions))->assertFor(['parse', 'resolve', 'lint']);
        $options = self::typedOptions($typedOptions);
        self::validate($options);

        return new PreparedLint(self::typedParse($options)->withLayout($source), $source, $typedOptions);
    }

    /**
     * The typed parse with positions that gives the source-layout record.
     *
     * @param array<string, mixed> $options
     */
    private static function typedParse(array $options): TypedParse
    {
        $parseOptions = array_intersect_key($options, ['extensions' => true, 'headingIds' => true]);

        return new TypedParse(
            Options::from($parseOptions, ['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Linted,
        );
    }

    /**
     * @return array{rules: array<string, string>, platforms: list<string>, upgrade: bool,
     *     extensions: list<\MarkupCarve\Carve\Extension\ExtensionDefinition>, headingIds: string,
     *     includes?: array{resolver: \Closure, file?: string|null, depth?: int, bytes?: int, count?: int,
     *     maxDiagnostics?: int}}
     */
    private static function typedOptions(TypedOptions $options): array
    {
        $lintOptions = [
            'rules' => array_map(static fn (RuleState $state): string => $state->value, $options->rules),
            'platforms' => array_map(static fn (Platform $platform): string => $platform->value, $options->platforms),
            'upgrade' => $options->upgrade,
            'extensions' => $options->extensions,
            'headingIds' => $options->headingIds->value,
        ];
        if ($options->includes !== null) {
            $lintOptions['includes'] = (new OptionArrays())->includes($options->includes);
        }

        return $lintOptions;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options Without `includes`.
     * @param \MarkupCarve\Carve\LintResult|null $parse Set to the entries of the parse and the count its cap held back.
     * @param \MarkupCarve\Carve\LayoutResult|null $prepared
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function lintSource(
        string $source,
        array $options,
        ?LintResult &$parse = null,
        ?LayoutResult $prepared = null,
    ): array {
        // A lint run builds no cycles, so the collector would only rescan the growing tree.
        $gc = gc_enabled();
        gc_disable();
        try {
            return self::lintRun($source, $options, $parse, $prepared);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
    }

    /**
     * @param array<mixed> $entries
     *
     * @return array<string, array<string, mixed>>
     */
    private static function layoutEntries(array $entries): array
    {
        $byPath = [];
        foreach ($entries as $entry) {
            if (
                is_array($entry) && is_string($entry['path'] ?? null)
                && is_int($entry['startOffset'] ?? null) && is_int($entry['endOffset'] ?? null)
            ) {
                $byPath[$entry['path']] = $entry;
            }
        }

        return $byPath;
    }

    /**
     * @param-out \MarkupCarve\Carve\LintResult $parse
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\LintResult|null $parse
     * @param \MarkupCarve\Carve\LayoutResult|null $prepared
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function lintRun(string $source, array $options, ?LintResult &$parse, ?LayoutResult $prepared): array
    {
        // The entries are read as arrays: decoding them into layout nodes only to serialize them again costs a parse
        // about a tenth of its time (carve-php#7243).
        $parsed = $prepared ?? self::typedParse($options)->withLayoutEntries($source);
        // A refused extension transform is a render loss, not a lint finding (carve-js lints the same way).
        $parse = new LintResult(array_values(array_filter(
            $parsed->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel !== Channel::RenderLoss,
        )), $parsed->suppressedDiagnostics);
        $document = $parsed->tree;
        $options['upgrade'] = ($options['upgrade'] ?? false) === true || self::declaresBelow02($document);
        $layoutNodes = $parsed instanceof LayoutEntries ? $parsed->record['nodes'] : (new LayoutDecoder())->entries($parsed->layout);
        $rawRefs = [];
        foreach ($layoutNodes as $entry) {
            if (isset($entry['rawRef'])) {
                $rawRefs[] = $entry;
            }
        }
        $entries = DataRuleSet::shared()->enabled() ? self::layoutEntries($layoutNodes) : [];
        $plus = (new PlusEventStore())->of($document);
        unset($parsed);
        $snippets = Snippets::findings($document, $source, $options);
        $snippetNotes = self::snippetNotes($document, $source);
        $c = new Context($source, $options, self::catalog());
        $c->readParse($document);

        $c->layoutEntries = $entries;
        if ($parse->diagnostics !== [] && !empty($options['extensions'])) {
            $parse = self::locateContainers($parse, $c);
        }
        unset($entries);
        $c->layout->rawRefs($rawRefs);
        /** @var array<int, array<array{0: string, 1: array<string>}>> $controls */
        $controls = [];
        self::measureRoot($document, $c);
        // The measure walk registered every node in tree order, so the visit reads that list instead of walking again.
        $childCounts = [];
        foreach ($c->layout->nodes() as $path => $node) {
            $path = (string)$path;
            $parent = $c->layout->parent($path);
            $index = $path === '' ? 0 : ($childCounts[$parent] = ($childCounts[$parent] ?? -1) + 1);
            self::visit($node, $path, $c, $controls, $parent, $index);
        }
        unset($childCounts, $document);
        foreach ($snippets as [$id, $start, $end, $path, $values]) {
            if ($c->active($id)) {
                $c->report($id, $start, $end, $path, $values);
            }
        }
        NodeRulesB::finish($c);
        (new PlusRules())->run($c, $plus);
        unset($plus);
        usort($c->leafMask, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        if ($c->dataRules) {
            DataRules::run($c);
            DataRules::runAttributes($c);
        }

        $order = new EntryOrder();
        $findings = $order->distinct($order->sort(self::filter($c, $controls)));
        $findings = self::withoutUsedSnippetNotes($findings, $snippetNotes);
        $dataRules = $c->dataRules;
        unset($c);
        if ($dataRules) {
            HeapPages::release();
        }

        return $findings;
    }

    /**
     * A claim can rebuild the parse target. Source lint has the layout path of the original fence.
     */
    private static function locateContainers(LintResult $parse, Context $context): LintResult
    {
        $entries = $parse->diagnostics;
        $paths = null;
        foreach ($entries as $i => $entry) {
            if ($entry->path !== null || $entry->range === null || $entry->knownCode() !== DiagnosticCode::UnclosedContainerFence) {
                continue;
            }
            if ($paths === null) {
                $paths = [];
                foreach ($context->layoutEntries as $path => $layout) {
                    if (is_int($layout['startOffset'] ?? null) && is_int($layout['endOffset'] ?? null)) {
                        $paths[$layout['startOffset']][$layout['endOffset']] = $path;
                    }
                }
            }
            $path = $paths[$entry->range->startOffset][$entry->range->endOffset] ?? null;
            if ($path !== null) {
                $entries[$i] = new Diagnostic(
                    $entry->code,
                    $entry->severity,
                    $entry->channel,
                    $entry->message,
                    $path,
                    $entry->range,
                    $entry->file,
                );
            }
        }

        return new LintResult($entries, $parse->suppressedDiagnostics);
    }

    /**
     * @return array<string, true>
     */
    private static function snippetNotes(Document $document, string $source): array
    {
        return str_contains($source, '{$') && str_contains($source, '{{') && str_contains($source, '[^')
            ? SnippetFootnotes::used($document) : [];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $findings
     * @param array<string, true> $used
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function withoutUsedSnippetNotes(array $findings, array $used): array
    {
        if ($used === []) {
            return $findings;
        }

        return array_values(array_filter(
            $findings,
            static fn (Diagnostic $entry): bool => $entry->code->value !== 'unused-footnote-definition'
            || !isset($used[($entry->file ?? '') . "\0" . ($entry->range->startOffset ?? -1)]),
        ));
    }

    /**
     * C2-W-156, C2-B-231: the line-1 frontmatter declares with `carve` or `carve-version` a version below 0.2.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     *
     * @return bool
     */
    private static function declaresBelow02(Document $document): bool
    {
        $first = $document->children[0] ?? null;
        if (!$first instanceof Frontmatter || ($first->pos->startOffset ?? -1) > 3) {
            return false;
        }
        $value = $first->value;

        return preg_match(
            '/(?:^|\n)[ \t]*(?:carve|carve-version):[ \t]*0+(?:\.0*[01](?:\.\d+)*)?[ \t]*\r?(?:\n|$)/',
            $value,
        ) === 1;
    }

    /**
     * C2-N-086: the rules that read the payload of a block, on a block whose positions count in `$text`, the file it came from.
     *
     * @param string $text
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, mixed> $options
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function lintPayload(string $text, AstNode $node, string $path, array $options): array
    {
        $c = new Context($text, $options + ['payload' => true], self::catalog());
        if (in_array($node->type()->value, NodeRule::BidiControl->types(), true) && $c->active(NodeRule::BidiControl->value)) {
            NodeRule::BidiControl->check($node, $path, $c);
        }

        return $c->diagnostics;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<int, array<array{0: string, 1: array<string>}>> $controls
     * @param string $parent
     * @param int $index
     *
     * @return void
     */
    private static function visit(AstNode $node, string $path, Context $c, array &$controls, string $parent, int $index): void
    {
        $type = $node->type()->value;
        $c->nodeTypes[$path] = $node instanceof BlockExtension && $node->source?->form === BlockExtensionForm::Div
            ? NodeType::Div->value : $type;
        if ($node instanceof Footnote) {
            $c->footnoteDefinitions[] = [$node, $path];
        } elseif ($node instanceof FootnoteRef) {
            $c->usedFootnotes[$node->key] = true;
        }
        $attrs = $node->attrs ?? null;
        $pos = Support::pos($node);
        // C2-A-027: the parse lifts `{:fr}` into `lang` (and `dir`), so an attribute line may leave `attrs` unset.
        if (
            $pos !== null && ($attrs !== null || isset($node->lang)
                || isset($node->dir))
        ) {
            $c->attachedLines[$pos->startLine] = true;
        }
        // C2-B-227: a table may have consumed every key it took.
        if ($c->attributeRules && $pos !== null && ($attrs !== null || $node instanceof Table)) {
            $c->attributed[] = [$node, $path, $parent, $pos];
        }
        if ($pos !== null) {
            self::placed($node, $type, $path, $pos, $c, $controls);
        }
        $rules = $c->nodeRules[$type] ??= array_values(array_filter(
            NodeRule::forType($type),
            static fn (NodeRule $rule): bool => $rule->runs($c),
        ));
        foreach ($rules as $rule) {
            $rule->check($node, $path, $c);
        }
    }

    /**
     * The line facts, the mask and the control comment of a node with a position.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $type
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Value\Position $pos
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<int, array<array{0: string, 1: array<string>}>> $controls
     *
     * @return void
     */
    private static function placed(AstNode $node, string $type, string $path, Position $pos, Context $c, array &$controls): void
    {
        self::markContent($type, $pos, $c);
        self::markLines($c, $node instanceof Comment && $node->form === CommentForm::Block ? 'comment_block' : $type, $path, $pos);
        if (isset(self::OPAQUE_LEAVES[$type])) {
            $c->leafMask[] = [$pos->startOffset, $pos->endOffset, $path, $type];
        }
        $control = $node instanceof Comment ? self::control($node, $c) : null;
        if ($control !== null) {
            $controls[$pos->startLine][] = $control;
        }
    }

    /**
     * The layout facts are measured before any rule runs, since a rule of a list reads the facts of its items.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $parent
     * @param int $quotes
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    private static function measure(AstNode $node, string $path, string $parent, int $quotes, Context $c): void
    {
        $c->layout->register($path, $node, $quotes, $parent);
        $bounds = $node instanceof BlockQuote ? Support::bounds($node) : null;
        $inner = $quotes + ($bounds !== null && self::marked($c->source, $bounds[0]) ? 1 : 0);
        foreach (self::children($node, $path) as [$child, $childPath]) {
            self::measure($child, $childPath, $path, $inner, $c);
        }
    }

    /**
     * Register the document and measure the tree below it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $root
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<int, true>|null $blocks The top-level blocks to measure, null for all.
     */
    private static function measureRoot(Document $root, Context $c, ?array $blocks = null): void
    {
        $c->layout->register('', $root, 0, '');
        foreach (self::children($root, '') as $index => [$child, $childPath]) {
            if ($blocks !== null && !isset($blocks[$index])) {
                continue;
            }
            self::measure($child, $childPath, '', 0, $c);
        }
    }

    /**
     * C2-A-025: the child nodes in source order, each with its path.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}>
     */
    private static function children(AstNode $node, string $path): array
    {
        $out = [];
        foreach (Tables::LINT_NODE_SLOTS[$node->type()->value] as [$names, $suffix]) {
            if ($names === null) {
                $slots = $node->slots ?? null;
                foreach ($slots instanceof NodeSlots ? $slots->items : [] as $name => $value) {
                    self::collect($value, $path . '/slots/' . $name, $out);
                }

                continue;
            }
            if ($node instanceof InlineExtension && $suffix === '/fallback') {
                // C2-X-032. A shared node represents one source occurrence in both views.
                $represented = [];
                foreach ($out as [$child]) {
                    $represented[spl_object_id($child)] = true;
                }
                foreach ($node->fallback ?? [] as $index => $child) {
                    if ($child instanceof AstNode && !isset($represented[spl_object_id($child)])) {
                        $out[] = [$child, $path . $suffix . '/' . $index];
                    }
                }

                continue;
            }
            $value = $node;
            foreach ($names as $name) {
                $value = is_object($value) && property_exists($value, $name) ? $value->{$name} : null;
            }
            self::collect($value, $path . $suffix, $out);
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @param string $path
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $out
     *
     * @return void
     */
    private static function collect(mixed $value, string $path, array &$out): void
    {
        if ($value instanceof AstNode) {
            $out[] = [$value, $path];

            return;
        }
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $i => $child) {
            if (is_int($i) && $child instanceof AstNode && !$child instanceof TableColumn && !self::emptyCell($child)) {
                $out[] = [$child, $path . '/' . $i];
            }
        }
    }

    /**
     * An empty, unadorned cell only counts toward its row's columns; no node rule can report on it.
     */
    private static function emptyCell(AstNode $node): bool
    {
        if (!$node instanceof TableCell || $node->header || ($node->pos !== null && $node->pos->startOffset !== $node->pos->endOffset)) {
            return false;
        }
        $only = $node->children[0] ?? null;

        return count($node->children) === 1 && $only instanceof CellParagraph && $only->children === []
            && self::bare($node, ['children', 'header', 'pos']) && self::bare($only, ['children', 'pos']);
    }

    /**
     * No field set beyond `$set`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string> $set
     */
    private static function bare(AstNode $node, array $set): bool
    {
        foreach ((array)$node as $field => $value) {
            if ($value !== null && !in_array($field, $set, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-B-003: a quote with marks, not a quote fence.
     *
     * @param string $s
     * @param int $start
     *
     * @return bool
     */
    private static function marked(string $s, int $start): bool
    {
        $p = $start + strspn($s, " \t", $start);
        // A quote's position starts at the attribute lines above its opener (C2-A-148).
        while (($s[$p] ?? '') === '{') {
            $feed = strpos($s, "\n", $p);
            if ($feed === false) {
                return false;
            }
            $p = $feed + 1 + strspn($s, " \t", $feed + 1);
        }

        return ($s[$p] ?? '') === '>';
    }

    private static function markLines(Context $c, string $type, string $path, Position $pos): void
    {
        $paragraph = $type === 'paragraph' || $type === 'caption' || $type === 'definition_term';
        $opaque = in_array($type, ['code_block', 'raw_block', 'frontmatter', 'comment_block'], true);
        $leaf = $paragraph || $type === 'heading' || $type === 'line';
        // C2-W-157: a standalone line comment owns the line. An inline comment keeps its block's path.
        if ($type === NodeType::Comment->value) {
            $line = $c->lines[$pos->startLine - 1] ?? null;
            if ($line !== null && $line->path === '') {
                $line->path = $path;
            }

            return;
        }
        if (!$leaf && !$opaque) {
            return;
        }
        for ($i = $pos->startLine - 1; $i < $pos->endLine && isset($c->lines[$i]); $i++) {
            if ($leaf && (!str_contains($path, '/fallback/') || !str_contains($c->lines[$i]->path, '/slots/'))) {
                $c->lines[$i]->path = $path;
            }
            if ($paragraph) {
                $c->lines[$i]->paragraph = true;
            }
            if ($opaque) {
                $c->lines[$i]->opaque = true;
            }
        }
    }

    /**
     * C2-B-215: a lint control comment, as its kind and the rule ids it names.
     *
     * @return array{0: string, 1: array<string>}|null
     */
    private static function control(Comment $node, Context $c): ?array
    {
        if ($node->form !== CommentForm::Line) {
            return null;
        }
        $raw = Support::raw($node, $c);
        $marker = strpos($raw, '%%');
        if ($marker === false || ($raw[$marker + 2] ?? '') !== ' ' || ($raw[$marker + 3] ?? '') === ' ') {
            return null;
        }
        $value = $node->value;
        if (!str_starts_with($value, 'carve-lint-')) {
            return null;
        }
        $suffix = substr($value, 11);
        foreach (self::CONTROLS as $kind) {
            if (!str_starts_with($suffix, $kind)) {
                continue;
            }
            $tail = substr($suffix, strlen($kind));
            if ($tail !== '' && $tail[0] !== ' ' && $tail[0] !== ',') {
                return null;
            }

            return [$kind, array_values(array_filter(preg_split('/[ ,]/', $tail) ?: [], static fn (string $id): bool => $id !== ''))];
        }

        return null;
    }
}
