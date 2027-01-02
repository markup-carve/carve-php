<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ClaimedFence;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use WeakMap;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/**
 * The resolve stage (C2-A-133): footnote numbers, heading ids, caption numbers, reference
 * destinations, abbreviation expansions and table results. Every result is recomputed, so a tree
 * may be resolved again.
 *
 * @internal
 */
final class Resolver
{
    use MutableDefinitions;
    use MutableNotes;
    use MutableHeadings;
    use MutableCaptions;
    use MutableReferences;

    /**
     * Node types whose subtree end a later pass reads.
     *
     * @var array<string, true>
     */
    private const NEEDS_END = ['inline_footnote' => true, 'figure_group' => true, 'footnote' => true];

    /**
     * @var array<string>
     */
    public const STAGES = ['referenceResolution', 'tableAlignment'];

    /**
     * `STAGES` as the readonly tree holds them.
     *
     * @var list<\MarkupCarve\Carve\Ast\Enum\DocumentStage>
     */
    public const DOCUMENT_STAGES = [DocumentStage::ReferenceResolution, DocumentStage::TableAlignment];

    private WalkView $walkView;

    /**
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    public array $linkDefs = [];

    /**
     * @var array<int, array<string, \MarkupCarve\Carve\Node>>
     */
    private array $includeLinkDefs = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    public array $footnoteDefs = [];

    /**
     * @var array<int, array<string, \MarkupCarve\Carve\Node>>
     */
    private array $includeFootnoteDefs = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    private array $abbrDefs = [];

    /**
     * @var array<int, array<string, \MarkupCarve\Carve\Node>>
     */
    private array $includeAbbrDefs = [];

    /**
     * The expanded include occurrence containing each node, indexed by object id.
     *
     * @var array<int, int>
     */
    private array $nodeScope = [];

    /**
     * The enclosing include occurrence for each expanded include, or zero for the document.
     *
     * @var array<int, int>
     */
    private array $scopeParent = [];

    /**
     * Notes in number order: a footnote definition or an inline footnote.
     *
     * @var array<\MarkupCarve\Carve\Node>
     */
    public array $notes = [];

    private FootnoteNumbers $footnoteNumbers;

    /**
     * Every id that is taken: authored ids, then generated heading ids.
     *
     * @var array<string, true>
     */
    public array $taken = [];

    private ReferenceTargets $referenceTargets;

    private GeneratedIds $ids;

    /**
     * @var array<string, int>
     */
    private array $sequence = [];

    /**
     * The tree in pre-order without plain text, walked by index ranges in place of recursion.
     *
     * @var array<int, \MarkupCarve\Carve\Node>
     */
    private array $nodes = [];

    /**
     * @var array<int, int>
     */
    private array $end = [];

    /**
     * @var array<int, int>
     */
    private array $pos = [];

    /**
     * Pre-order indexes of the nodes each pass reads, filled by prepare().
     *
     * @var array<int, int>
     */
    private array $noteMarks = [];

    /**
     * @var array<int, int>
     */
    private array $headings = [];

    /**
     * @var array<int, int>
     */
    private array $numbered = [];

    /**
     * @var array<int, int>
     */
    private array $keyed = [];

    /**
     * @var array<\MarkupCarve\Carve\Node> The reference links and images inside snippet definitions.
     */
    private array $snippetReferences = [];

    /**
     * @var array<array{0: int, 1: int}>
     */
    private array $body = [];

    private BodyNoteRanges $noteRanges;

    /**
     * @var array<int, int>
     */
    private array $titled = [];

    private bool $longDescriptions = false;

    private bool $comments = false;

    private ?string $source = null;

    // Kept for the renderer when resolve() requests it.
    public ?Facts $facts = null;

    /**
     * @var array<int, \MarkupCarve\Carve\Resolve\TableGrid>
     */
    private array $tableGrids = [];

    private bool $keepGrids = false;

    /**
     * Types whose earlier result prepare() clears, whose nodes a later pass reads or that set a flag.
     *
     * @var array<string, true>
     */
    private const LISTED = [

        'footnote_ref' => true,
        'inline_footnote' => true,
        'heading' => true,
        'caption_number' => true,
        'math' => true,
        'figure_group' => true,
        'table' => true,
        'comment' => true,
        'image' => true,
        'snippet_definition' => true,
    ];

    /**
     * C2-B-085
     *
     * @var array<string, string>
     */
    private const DUPLICATE = [
        'link_reference_definition' => 'duplicate-link-reference-definition',
        'footnote' => 'duplicate-footnote-definition',
        'abbreviation_def' => 'duplicate-abbreviation-definition',
    ];

    /**
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return \MarkupCarve\Carve\Option\HeadingIds|null The `headingIds` value `$doc` was last resolved with.
     */
    public static function resolvedHeadingIds(Node $doc): ?HeadingIds
    {
        return $doc->resolvedHeadingIds();
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Diagnostics\Findings|null $findings
     * @param \WeakMap<\MarkupCarve\Carve\Node, string>|null $published carve#7116, carve#7174: the published id of each
     *     heading, for resolvePublishedIds().
     */
    private function __construct(
        private Node $doc,
        private Options $o,
        private ?Findings $findings,
        private ?WeakMap $published = null,
    ) {
        $this->walkView = new WalkView($o->rendered, $o->profile);
        $this->ids = new GeneratedIds();
        $this->footnoteNumbers = new FootnoteNumbers();
        $this->referenceTargets = new ReferenceTargets();
    }

    /**
     * carve#7116, carve#7174: resolves `$doc` with `keep-case` ids, giving each heading of `$published` its published
     * id as authored id where the source written with the ids applied so far, in walk order, would not generate it.
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param \WeakMap<\MarkupCarve\Carve\Node, string> $published
     *
     * @return void
     */
    public static function resolvePublishedIds(Node $doc, WeakMap $published): void
    {
        self::run($doc, null, Options::from([]), false, null, $published);
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param string|null $s The source, or null for a supplied tree.
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $keep Keep the walk's lists as Facts for HtmlRenderer::render().
     * @param \MarkupCarve\Carve\Diagnostics\Findings|null $findings Where duplicates are reported (C2-B-085, C2-A-039).
     * @param bool $source `$doc` is the parse of a source this render reads.
     *
     * @return self
     */
    public static function resolve(
        Node $doc,
        ?string $s,
        Options $opts,
        bool $keep = false,
        ?Findings $findings = null,
        bool $source = false,
    ): self {
        if ($source && $opts->rendered !== [] && $opts->extensions !== []) {
            // C2-X-032: a source renders as its parse, which reads no renderer and resolves the fallback of an extension
            // node; the render then resolves the children and slots a renderer claims and keeps the fallback as the
            // parse left it, as it does for a `parse()` result.
            $parse = clone $opts;
            $parse->rendered = [];
            self::run($doc, $s, $parse, false, null, null);
        }

        return self::run($doc, $s, $opts, $keep, $findings, null);
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param string|null $s
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $keep
     * @param \MarkupCarve\Carve\Diagnostics\Findings|null $findings
     * @param \WeakMap<\MarkupCarve\Carve\Node, string>|null $published
     *
     * @return self
     */
    private static function run(Node $doc, ?string $s, Options $opts, bool $keep, ?Findings $findings, ?WeakMap $published): self
    {
        $gc = gc_enabled();
        // The tree holds no cycles; with the collector on, each walk fills its root buffer and starts full scans.
        gc_disable();
        try {
            if (!$opts->parseIds) {
                $doc->rememberHeadingIds($opts->headingIds);
            }
            $r = new self($doc, $opts, $findings, $published);
            $r->source = $s;
            $doc->f['astVersion'] = AstVersion::CURRENT;
            if ($s !== null) {
                $doc->f['srcByteLength'] = strlen($s);
            }
            $r->collectDefinitions();
            if ($findings !== null && ($s === null || $doc->includeSources !== [] || $r->mayHoldDefinition($s))) {
                $r->duplicateSnippets();
            }
            $r->prepare();
            $r->noteRanges = new BodyNoteRanges($r->nodes, $r->end);
            $r->body = Walk::bodyRanges($doc, $r->pos, $r->end, $r->noteRanges);
            $r->numberFootnotes();
            $r->headingIds();
            $r->captions();
            $r->keepGrids = $keep;
            $r->references();
            $r->taken = $r->ids->all();
            $doc->f['stages'] = in_array('includeExpansion', (array)($doc->f['stages'] ?? []), true)
                ? array_merge(['includeExpansion'], self::STAGES) : self::STAGES;
            if ($keep) {
                $r->facts = new Facts(
                    $doc,
                    $r->nodes,
                    $r->end,
                    $r->pos,
                    $r->noteMarks,
                    $r->headings,
                    $r->numbered,
                    $r->titled,
                    $r->taken,
                    $r->longDescriptions,
                    $r->comments,
                    $r->tableGrids,
                );
            }
            $r->nodes = [];
            $r->end = [];
            $r->pos = [];
            $r->noteMarks = [];
            $r->headings = [];
            $r->numbered = [];
            $r->keyed = [];
            $r->snippetReferences = [];
            $r->titled = [];
        } finally {
            if ($gc) {
                gc_enable();
            }
        }

        return $r;
    }

    /**
     * One pass over the tree, which also builds the pre-order list: every earlier result is cleared
     * (a tree may be resolved again), authored
     * ids are reserved first in document order (C2-H-024), and the nodes each later pass reads are listed.
     *
     * @return void
     */
    private function prepare(): void
    {
        $this->nodes[0] = $this->doc;
        $n = 1;
        foreach (Walk::kids($this->doc, $this->walkView) as $kid) {
            $at = $n;
            $this->pos[spl_object_id($kid)] ??= $at;
            $n = $this->prepareFrom($kid, $n);
            $this->end[$at] = $n;
        }
        $this->end[0] = $n;
    }

    /**
     * The walk of Walk::order from one block of the document, inlined so the tree is touched once. Only
     * the nodes in NEEDS_END record where their subtree ends.
     *
     * @param \MarkupCarve\Carve\Node $start
     * @param int $n The index of $start.
     *
     * @return int The index after the subtree.
     */
    private function prepareFrom(Node $start, int $n): int
    {
        $stack = [$start];
        $top = 1;
        while ($top > 0) {
            $node = $stack[--$top];
            if (is_int($node)) {
                $this->end[$node] = $n;

                continue;
            }
            $this->nodes[$n] = $node;
            $i = $n++;
            $f = $node->f;
            $type = $node->type;
            if ($node->kind === NodeType::Footnote) {
                $this->pos[spl_object_id($node)] = $i;
            }
            $kids = Walk::children($node);
            foreach ($f as $key => $value) {
                if (($value instanceof Node || is_array($value) && Walk::nests($value)) && !isset(Walk::OPAQUE[$key])) {
                    $kids = Walk::kids($node, $this->walkView);

                    break;
                }
            }
            $caption = $f['caption'] ?? null;
            if ($node->kind === NodeType::BlockExtension) {
                $caption = ClaimedFence::caption($node);
            }
            $needsEnd = isset(self::NEEDS_END[$type]) || $caption !== null;
            if ($needsEnd) {
                $this->end[$i] = $n;
            }
            if ($kids !== null && $kids !== []) {
                self::pushKids($kids, $i, $needsEnd, $stack, $top);
            }
            $attrs = $f['attrs'] ?? null;
            if ($attrs instanceof Attrs) {
                $this->reserveFromAttrs($node, $attrs);
            }
            if (isset(self::LISTED[$type]) || $caption !== null || isset($f['key'])) {
                $this->listNode($node, $i);
            }
            if (is_array($f['title'] ?? null)) {
                $this->titled[] = $i;
            }
        }

        return $n;
    }

    /**
     * C2-N-090: a snippet definition renders nothing and its notes take no number, but its reference links and images
     * resolve where it is defined, as carve-js does, so the definition's AST and lint read the same targets.
     *
     * @param \MarkupCarve\Carve\Node $definition
     *
     * @return void
     */
    private function listSnippetReferences(Node $definition): void
    {
        $scope = $this->nodeScope[spl_object_id($definition)] ?? 0;
        $pending = $definition->children ?? [];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (($node->kind === NodeType::Link || $node->kind === NodeType::Image) && is_string($node->f['key'] ?? null)) {
                $this->nodeScope[spl_object_id($node)] = $scope;
                $this->snippetReferences[] = $node;
            }
            array_push($pending, ...Walk::allKids($node));
        }
    }

    /**
     * Push traversable children in reverse order, with the parent's end marker after them.
     *
     * @param array<\MarkupCarve\Carve\Node> $kids
     * @param int $i
     * @param bool $needsEnd
     * @param array<int, \MarkupCarve\Carve\Node|int> $stack
     * @param int $top
     *
     * @return void
     */
    private static function pushKids(array $kids, int $i, bool $needsEnd, array &$stack, int &$top): void
    {
        if ($needsEnd) {
            $stack[$top++] = $i;
        }
        for ($k = count($kids); $k > 0;) {
            $kid = $kids[--$k];
            // Plain text holds no slot and no result and is never listed; most nodes are text.
            if ($kid->kind !== NodeType::Text || isset($kid->f['attrs'])) {
                $stack[$top++] = $kid;
            }
        }
    }

    private function reserveFromAttrs(Node $node, Attrs $attrs): void
    {
        if ($node->kind !== NodeType::IncludeNode && $attrs->id !== null) {
            $this->reserve($attrs->id, $node, $attrs->idRange);
        }
    }

    /**
     * C2-A-039: the first node in document order holds an id; each later one is reported.
     *
     * @param string $id
     * @param \MarkupCarve\Carve\Node $node
     * @param array{0: int, 1: int}|null $range
     *
     * @return void
     */
    private function reserve(string $id, Node $node, ?array $range): void
    {
        if ($node->kind === NodeType::Frontmatter && $range !== null) {
            // CC-1603: a metadata key is reported from the start of its block.
            $range = [$node->start, $range[1]];
        }
        if ($this->ids->contains($id)) {
            $this->findings?->add(
                'duplicate-id',
                $node,
                $node->file,
                $range[0] ?? -1,
                $range[1] ?? -1,
                Message::fill('duplicate-id', ['explicit' => $id]),
            );
        }
        $this->ids->reserve($id);
    }

    private static function duplicateMessage(Node $child, string $key): string
    {
        $label = is_string($child->f['label'] ?? null) ? $child->f['label'] : $key;

        return Message::fill(self::DUPLICATE[$child->type], ['label' => $label]);
    }

    /**
     * C2-B-085: a duplicate footnote ranges its marker, not the continued definition body.
     *
     * @return array{0: int, 1: int}
     */
    private function duplicateRange(Node $node, ?string $file): array
    {
        if ($node->kind !== NodeType::Footnote || $node->start < 0) {
            return [-1, -1];
        }
        $source = $file === null ? $this->source : ($this->doc->includeSources[$file] ?? null);
        if (!is_string($source)) {
            return [-1, -1];
        }
        $lineEnd = strpos($source, "\n", $node->start);
        $limit = $lineEnd === false ? strlen($source) : $lineEnd;
        for ($at = $node->start + 2; $at + 1 < $limit; $at++) {
            if ($source[$at] === '\\') {
                $at++;

                continue;
            }
            if ($source[$at] === ']' && $source[$at + 1] === ':') {
                return [$node->start, $at + 2];
            }
        }

        return [-1, -1];
    }

    /**
     * Clears the earlier result of a node and lists it for the pass that computes it.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $i
     *
     * @return void
     */
    private function listNode(Node $node, int $i): void
    {
        $kind = $node->kind;
        $numbered = $kind === NodeType::FigureGroup || ClaimedFence::caption($node) instanceof Node
            && ($kind !== NodeType::IncludeNode || $node->children === null);
        switch ($kind) {
            case NodeType::FootnoteRef:
            case NodeType::InlineFootnote:
                unset($node->f['number']);
                $this->noteMarks[] = $i;
                if ($kind === NodeType::InlineFootnote) {
                    $this->pos[spl_object_id($node)] = $i;
                }

                break;
            case NodeType::Heading:
                $this->listHeading($node, $i);

                break;
            case NodeType::CaptionNumber:
                unset($node->f['n']);

                break;
            case NodeType::Comment:
                $this->comments = true;

                break;
            case NodeType::SnippetDefinition:
                $this->listSnippetReferences($node);

                break;
            case NodeType::Image:
                $this->longDescriptions = $this->longDescriptions || is_array($node->f['longDescription'] ?? null);

                break;
            case NodeType::Math:
                if (isset($node->f['numberPrefix'])) {
                    unset($node->f['number']);
                    $numbered = true;
                }

                break;
        }
        if ($numbered) {
            $this->numbered[] = $i;
        }
        if ($kind === NodeType::Table || is_string($node->f['key'] ?? null)) {
            $this->keyed[] = $i;
        }
    }

    private function listHeading(Node $node, int $i): void
    {
        if (!$this->o->parseIds) {
            unset($node->f['generatedId']);
        }
        $this->headings[] = $i;
    }

    /**
     * C2-A-089, C2-B-213: `resolvedAlign` of each column and the span counts of the marks.
     *
     * @param \MarkupCarve\Carve\Node $table
     *
     * @return void
     */
    private function table(Node $table): void
    {
        $grid = TableGrid::of($table, $this->keepGrids);
        $grid->deriveSpans(true);
        if ($this->keepGrids) {
            $this->tableGrids[spl_object_id($table)] = $grid;
        }
        [$marks, $verticalMarks] = self::headMarks($grid);
        $columns = $table->f['columns'] ?? [];
        foreach (is_array($columns) ? $columns : [] as $c => $column) {
            if ($column instanceof Node) {
                self::columnAlignment($column, $marks[$c] ?? null, $verticalMarks[$c] ?? null);
            }
        }
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private static function headMarks(TableGrid $grid): array
    {
        $marks = [];
        $verticalMarks = [];
        foreach ($grid->rows as [$row, $group]) {
            if ($group->kind !== NodeType::TableHead) {
                continue;
            }
            foreach ($row->children ?? [] as $cell) {
                // C2-B-213: a data cell in the head keeps its marks to itself.
                if (($cell->f['header'] ?? false) !== true) {
                    continue;
                }
                $align = $cell->f['align'] ?? null;
                if (is_string($align)) {
                    $marks[$grid->column[spl_object_id($cell)] ?? 0] = $align;
                }
                $valign = $cell->f['valign'] ?? null;
                if (is_string($valign)) {
                    $verticalMarks[$grid->column[spl_object_id($cell)] ?? 0] = $valign;
                }
            }
        }

        return [$marks, $verticalMarks];
    }

    private static function columnAlignment(Node $column, ?string $mark, ?string $verticalMark): void
    {
        unset($column->f['resolvedAlign'], $column->f['resolvedValign']);
        $align = $mark ?? $column->f['align'] ?? null;
        if (is_string($align) && $align !== 'none') {
            $column->f['resolvedAlign'] = $align;
        }
        $valign = $verticalMark ?? $column->f['valign'] ?? null;
        if (is_string($valign)) {
            $column->f['resolvedValign'] = $valign;
        }
    }
}
