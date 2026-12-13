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
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use Normalizer;
use WeakMap;
use function count;
use function in_array;
use function is_array;
use function is_bool;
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

    /**
     * The `headingIds` value each tree was last resolved with, which its `generatedId` fields carry.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Option\HeadingIds>|null
     */
    private static ?WeakMap $resolvedHeadingIds = null;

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

    /**
     * @var array<string, int>
     */
    private array $footnoteNumber = [];

    /**
     * Every id that is taken: authored ids, then generated heading ids.
     *
     * @var array<string, true>
     */
    public array $taken = [];

    /**
     * C2-I-084: the id of the first heading whose folded plain text is the key.
     *
     * @var array<string, string>
     */
    private array $headingKeys = [];

    /**
     * @var array<string, string>
     */
    private array $plainKeys = [];

    /**
     * The next suffix to try per id base, so a run of equal slugs costs linear time.
     *
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * Ids a cross-reference resolves against (C2-H-095).
     *
     * @var array<string, string>
     */
    private array $xrefIds = [];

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
        return self::$resolvedHeadingIds[$doc] ?? null;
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
        $this->walkView = new WalkView($o->rendered);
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
                self::$resolvedHeadingIds ??= new WeakMap();
                self::$resolvedHeadingIds[$doc] = $opts->headingIds;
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
            $r->body = Walk::bodyRanges($doc, $r->pos, $r->end, $r->nodes);
            $r->numberFootnotes();
            $r->headingIds();
            $r->captions();
            $r->keepGrids = $keep;
            $r->references();
            $doc->f['stages'] = ($doc->f['stages'] ?? null) === ['includeExpansion']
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
     * C2-B-085: the first definition of a key wins.
     *
     * @return void
     */
    private function collectDefinitions(): void
    {
        foreach ($this->doc->children ?? [] as $child) {
            $key = $child->f['key'] ?? null;
            if (!is_string($key)) {
                continue;
            }
            if ($child->kind === NodeType::LinkReferenceDefinition) {
                $first = $this->linkDefs[$key] ??= $child;
            } elseif ($child->kind === NodeType::Footnote) {
                $first = $this->footnoteDefs[$key] ??= $child;
            } elseif ($child->kind === NodeType::AbbreviationDef) {
                $first = $this->abbrDefs[$key] ??= $child;
            } else {
                continue;
            }
            if ($first !== $child) {
                [$start, $end] = $this->duplicateRange($child, null);
                $this->findings?->add(
                    self::DUPLICATE[$child->type],
                    $child,
                    start: $start,
                    end: $end,
                    message: self::duplicateMessage($child, $key),
                );
            }
        }
        if ($this->doc->includeSources !== [] || $this->source === null) {
            $this->collectIncludedDefinitions();
        }
    }

    /**
     * Whether the parsed document may hold a snippet definition: the parse says so unless an extension may have added one.
     *
     * @param string $s
     *
     * @return bool
     */
    private function mayHoldDefinition(string $s): bool
    {
        $parsed = $this->o->extensions === [] ? $this->doc->layout['parsedSnippetDefinition'] ?? null : null;

        return is_bool($parsed) ? $parsed : str_contains($s, '{$');
    }

    /**
     * C2-N-090: a later snippet definition of a name stays, renders nothing and reports at its `$` and name.
     *
     * @return void
     */
    private function duplicateSnippets(): void
    {
        SnippetExpander::registry($this->doc, function (Node $node): void {
            $name = is_string($node->f['name'] ?? null) ? $node->f['name'] : '';
            $start = $node->start;
            $this->findings?->add(
                'duplicate-snippet',
                $node,
                $node->file,
                $start < 0 ? -1 : $start + 1,
                $start < 0 ? -1 : $start + 2 + strlen($name),
                Message::fill('duplicate-snippet', ['name' => $name]),
            );
        });
    }

    /**
     * C2-N-053, C2-N-055: each expansion is a separate definition scope, even when two includes read one file.
     *
     * @return void
     */
    private function collectIncludedDefinitions(): void
    {
        $stack = [[$this->doc, 0]];
        while ($stack !== []) {
            [$node, $scope] = array_pop($stack);
            $origin = $node->layout['snippetOriginScope'] ?? null;
            if (is_int($origin)) {
                $scope = $origin;
            }
            $this->nodeScope[spl_object_id($node)] = $scope;
            $file = $node->f['file'] ?? null;
            if ($node->kind === NodeType::IncludeNode && $node->children !== null && is_string($file)) {
                $inside = spl_object_id($node);
                $this->scopeParent[$inside] = $scope;
                $this->collectIncludedDefinition($node->children, $inside, $file);
                $scope = $inside;
            }
            foreach (array_reverse(Walk::kids($node, $this->walkView)) as $child) {
                $stack[] = [$child, $scope];
            }
        }
    }

    /**
     * C2-B-085 within one expansion: each include is a parse of its own, so a file included twice repeats no definition.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param int $scope
     * @param string $file
     *
     * @return void
     */
    private function collectIncludedDefinition(array $children, int $scope, string $file): void
    {
        $seen = [];
        foreach ($children as $child) {
            $key = $child->f['key'] ?? null;
            if (!is_string($key) || !isset(self::DUPLICATE[$child->type])) {
                continue;
            }
            if (isset($seen[$child->type][$key])) {
                [$start, $end] = $this->duplicateRange($child, $file);
                $this->findings?->add(self::DUPLICATE[$child->type], $child, $file, $start, $end, self::duplicateMessage($child, $key));

                continue;
            }
            $seen[$child->type][$key] = true;
            match ($child->kind) {
                NodeType::LinkReferenceDefinition => $this->includeLinkDefs[$scope][$key] ??= $child,
                NodeType::Footnote => $this->includeFootnoteDefs[$scope][$key] ??= $child,
                default => $this->includeAbbrDefs[$scope][$key] ??= $child,
            };
        }
    }

    /**
     * C2-H-087: references of the body first, in document order, then those inside the notes, note by
     * note in number order. An unused definition is never visited.
     *
     * @return void
     */
    private function numberFootnotes(): void
    {
        $definitions = [];
        foreach ($this->nodes as $i => $node) {
            if ($node->kind === NodeType::Footnote) {
                $definitions[] = [$i, $this->end[$i]];
            }
        }
        $definitionMarks = [];
        $definitionIndex = 0;
        foreach ($this->noteMarks as $mark) {
            while (isset($definitions[$definitionIndex]) && $definitions[$definitionIndex][1] <= $mark) {
                $definitionIndex++;
            }
            if (isset($definitions[$definitionIndex]) && $mark >= $definitions[$definitionIndex][0]) {
                $definitionMarks[$mark] = true;
            }
        }
        foreach ($this->body as [$from, $to]) {
            $this->noteRefs($from, $to, $definitionMarks);
        }
        // The queue grows while it is read: a note can reference a later note.
        $i = 0;
        while (isset($this->notes[$i])) {
            $at = $this->pos[spl_object_id($this->notes[$i])] ?? null;
            if ($at !== null) {
                $this->noteRefs($at + 1, $this->end[$at]);
            }
            $i++;
        }
    }

    /**
     * The references in a range; an inline footnote's content waits for its turn as a note.
     *
     * @param int $from
     * @param int $to
     * @param array<int, true> $definitionMarks Marks inside definitions excluded from the body pass.
     *
     * @return void
     */
    private function noteRefs(int $from, int $to, array $definitionMarks = []): void
    {
        $marks = $this->noteMarks;
        $count = count($marks);
        for ($m = Walk::firstAtOrAfter($marks, $from); $m < $count; $m++) {
            $i = $marks[$m];
            if ($i >= $to) {
                break;
            }
            if ($i < $from) {
                continue;
            }
            if (isset($definitionMarks[$i])) {
                continue;
            }
            $node = $this->nodes[$i];
            if ($node->kind === NodeType::InlineFootnote) {
                $this->notes[] = $node;
                $node->f['number'] = count($this->notes);
                $from = $this->end[$i];

                continue;
            }
            $key = $node->f['key'] ?? null;
            $definition = is_string($key) ? $this->definition($node, $key, 'footnote') : null;
            if ($definition !== null) {
                $node->noteDefinition = $definition;
                $identity = 'n' . spl_object_id($definition);
                if (!isset($this->footnoteNumber[$identity])) {
                    $this->notes[] = $definition;
                    $this->footnoteNumber[$identity] = count($this->notes);
                }
                $node->f['number'] = $this->footnoteNumber[$identity];
            }
        }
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
        if (isset($this->taken[$id])) {
            $this->findings?->add(
                'duplicate-id',
                $node,
                $node->file,
                $range[0] ?? -1,
                $range[1] ?? -1,
                Message::fill('duplicate-id', ['explicit' => $id]),
            );
        }
        $this->taken[$id] = true;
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
     * C2-H-022 to C2-H-025: generated ids in document order, those of footnote bodies after the body in
     * note order; a heading in an unused definition takes none. C2-I-084: the first heading in that same
     * order is the target of its text, and a heading that is not written is no target.
     *
     * @return void
     */
    private function headingIds(): void
    {
        $ranges = $this->body;
        foreach ($this->notes as $note) {
            if ($note->kind === NodeType::Footnote) {
                $at = $this->pos[spl_object_id($note)];
                $ranges[] = [$at, $this->end[$at]];
            }
        }
        foreach ($ranges as [$from, $to]) {
            $this->headingIdsIn($from, $to);
        }
        foreach ($ranges as [$from, $to]) {
            $this->collectHeadings($from, $to);
        }
    }

    /**
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function headingIdsIn(int $at, int $to): void
    {
        $parse = $this->o->parseIds;
        if (!$parse && $this->o->headingIds === HeadingIds::Off) {
            return;
        }
        $published = $this->published;
        $list = $this->headings;
        $count = count($list);
        for ($h = Walk::firstAtOrAfter($list, $at); $h < $count && $list[$h] < $to; $h++) {
            $node = $this->nodes[$list[$h]];
            $attrs = $node->attrs();
            if ($attrs instanceof Attrs && $attrs->id !== null) {
                continue;
            }
            if ($parse) {
                $generated = $node->f['generatedId'] ?? null;
                if (is_string($generated)) {
                    $this->taken[$generated] = true;
                }
            } else {
                $this->generateId($node, $published);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \WeakMap<\MarkupCarve\Carve\Node, string>|null $published
     *
     * @return void
     */
    private function generateId(Node $node, ?WeakMap $published): void
    {
        $slug = Slug::of(PlainText::of($node->children ?? [], quotes: $this->o->textQuotes()), $this->o->headingIds);
        $n = $this->suffix[$slug] ?? 2;
        $id = $this->free($slug, $n);
        $kept = $published[$node] ?? null;
        // carve#7174: a published id the ids applied so far do not generate is authored, so it is reserved and takes no suffix.
        if ($kept !== null && $kept !== $id) {
            $attrs = $node->attrs();
            $attrs = $attrs instanceof Attrs ? $attrs : new Attrs();
            $attrs->id = $kept;
            $node->f['attrs'] = $attrs;
            $this->taken[$kept] = true;

            return;
        }
        $this->suffix[$slug] = $n;
        $this->taken[$id] = true;
        $node->f['generatedId'] = $id;
    }

    /**
     * C2-H-024: a taken id gets `-2`, then `-3`, until it is free.
     *
     * @param string $id
     *
     * @return string
     */
    public function unique(string $id): string
    {
        $n = $this->suffix[$id] ?? 2;
        $out = $this->free($id, $n);
        $this->suffix[$id] = $n;
        $this->taken[$out] = true;

        return $out;
    }

    /**
     * @param string $id
     * @param int $n The next suffix to try, left at the one after the id returned.
     *
     * @return string The first of `$id`, `$id-$n`, `$id-($n+1)` and so on that is not taken.
     */
    private function free(string $id, int &$n): string
    {
        $out = $id;
        while (isset($this->taken[$out])) {
            $out = $id . '-' . $n;
            $n++;
        }

        return $out;
    }

    /**
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function collectHeadings(int $at, int $to): void
    {
        $list = $this->headings;
        $count = count($list);
        for ($h = Walk::firstAtOrAfter($list, $at); $h < $count && $list[$h] < $to; $h++) {
            $node = $this->nodes[$list[$h]];
            $id = self::idOf($node);
            if ($id !== null) {
                $plain = self::nfc(Chars::fold(PlainText::of($node->children ?? [], quotes: $this->o->textQuotes())));
                if ($plain !== '') {
                    $this->headingKeys[$plain] ??= $id;
                }
                $this->xrefIds[self::nfc($id)] ??= $id;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string|null The authored id, else the generated id of a heading.
     */
    public static function idOf(Node $node): ?string
    {
        $attrs = $node->attrs();
        if ($attrs instanceof Attrs && $attrs->id !== null) {
            return $attrs->id;
        }
        $gen = $node->f['generatedId'] ?? null;

        return is_string($gen) ? $gen : null;
    }

    /**
     * C2-H-149, C2-H-150, C2-H-170: caption numbers per sequence key, in document order, a node before
     * the nodes inside it; footnote bodies after the body in note order.
     *
     * @return void
     */
    private function captions(): void
    {
        foreach ($this->body as [$from, $to]) {
            $this->captionsIn($from, $to);
        }
        foreach ($this->notes as $note) {
            if ($note->kind === NodeType::Footnote) {
                $at = $this->pos[spl_object_id($note)];
                $this->captionsIn($at, $this->end[$at]);
            }
        }
    }

    /**
     * C2-H-151: inside a captioned block or group whose caption has a mark, an equation's number
     * belongs to that caption.
     *
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function captionsIn(int $at, int $to): void
    {
        $panels = [];
        $ownedUntil = $at;
        $list = $this->numbered;
        $count = count($list);
        for ($c = Walk::firstAtOrAfter($list, $at); $c < $count && $list[$c] < $to; $c++) {
            $i = $list[$c];
            $node = $this->nodes[$i];
            $kind = $node->kind;
            $caption = $kind === NodeType::BlockExtension ? ClaimedFence::caption($node) : $node->caption();
            if ($caption instanceof Node) {
                $mark = self::captionMark($caption);
                if ($mark !== null) {
                    if (!isset($panels[spl_object_id($node)])) {
                        $mark[0]->f['n'] = $this->next(self::labelKey($mark[1], $this->o->symbols, $this->o->textQuotes()));
                        $id = $node->kind === NodeType::IncludeNode ? null : self::idOf($node);
                        if ($id !== null) {
                            $this->xrefIds[self::nfc($id)] ??= $id;
                        }
                    }
                    if ($this->end[$i] > $ownedUntil) {
                        $ownedUntil = $this->end[$i];
                    }
                }
            }
            if (
                $kind === NodeType::Math && $i >= $ownedUntil && ($node->f['display'] ?? false) === true
                && is_string($node->f['numberPrefix'] ?? null)
            ) {
                $node->f['number'] = $this->next($node->f['numberPrefix']);
            }
            if ($kind === NodeType::FigureGroup) {
                $this->markPanels($node, $panels);
            }
        }
    }

    /**
     * C2-H-066: a panel of a figure group takes no number.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int, bool> $panels
     */
    private function markPanels(Node $node, array &$panels): void
    {
        $caption = $node->caption();
        $numbered = $caption instanceof Node && self::captionMark($caption) !== null;
        foreach ($node->children ?? [] as $child) {
            if (self::isPanel($child)) {
                $panels[spl_object_id($child)] = true;
                if ($numbered) {
                    $id = self::idOf($child);
                    if ($id !== null) {
                        $this->xrefIds[self::nfc($id)] ??= $id;
                    }
                }
            }
        }
    }

    public static function isPanel(Node $node): bool
    {
        $kinds = [NodeType::Paragraph, NodeType::CodeBlock, NodeType::BlockQuote, NodeType::Math, NodeType::BlockExtension];

        return $node->kind === NodeType::Table || in_array($node->kind, $kinds, true)
            && ($node->kind === NodeType::BlockExtension ? ClaimedFence::caption($node) : $node->caption()) instanceof Node;
    }

    /**
     * @param string $key
     *
     * @return int
     */
    private function next(string $key): int
    {
        $this->sequence[$key] = ($this->sequence[$key] ?? 0) + 1;

        return $this->sequence[$key];
    }

    /**
     * The caption number mark and the label before it (C2-B-207): the first `caption_number` in the
     * top-level inline content of the caption.
     *
     * @param \MarkupCarve\Carve\Node $caption
     *
     * @return array{0: \MarkupCarve\Carve\Node, 1: array<\MarkupCarve\Carve\Node>}|null
     */
    public static function captionMark(Node $caption): ?array
    {
        foreach ($caption->children ?? [] as $block) {
            $before = [];
            foreach ($block->children ?? [] as $inline) {
                if ($inline->kind === NodeType::CaptionNumber) {
                    return [$inline, $before];
                }
                $before[] = $inline;
            }
        }

        return null;
    }

    /**
     * C2-B-208: the plain text of the label without trailing whitespace.
     *
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $label
     * @param array<string, string> $symbols
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     *
     * @return string
     */
    public static function labelKey(array $label, array $symbols, ?array $quotes = null): string
    {
        return rtrim(PlainText::of($label, $symbols, quotes: $quotes), " \t\n\r\u{00A0}");
    }

    /**
     * Link, image and cross-reference destinations, abbreviation expansions, table results.
     *
     * @return void
     */
    private function references(): void
    {
        foreach ($this->keyed as $i) {
            $node = $this->nodes[$i];
            $kind = $node->kind;
            if ($kind === NodeType::Table) {
                $this->table($node);

                continue;
            }
            $key = $node->f['key'] ?? null;
            if (!is_string($key)) {
                continue;
            }
            switch ($kind) {
                case NodeType::Link:
                case NodeType::Image:
                    if (($node->f['namespace'] ?? null) === 'link') {
                        $this->linkReference($node, $key);
                    }

                    break;
                case NodeType::Xref:
                    $this->xref($node, $key);

                    break;
                case NodeType::Abbreviation:
                    unset($node->f['expansion']);
                    $definition = $this->definition($node, $key, 'abbr');
                    if ($definition !== null) {
                        $node->f['expansion'] = $definition->f['expansion'] ?? '';
                    }

                    break;
            }
        }
        $this->snippetReferences();
    }

    /**
     * @return void
     */
    private function snippetReferences(): void
    {
        foreach ($this->snippetReferences as $node) {
            $key = $node->f['key'] ?? null;
            if (is_string($key) && ($node->f['namespace'] ?? null) === 'link') {
                $this->linkReference($node, $key);
            }
        }
    }

    private function xref(Node $node, string $key): void
    {
        $target = $this->xrefIds[self::nfc($key)] ?? null;
        if ($target !== null) {
            $node->f['href'] = '#' . $target;
        } elseif ($this->o->fragmentTargets === null) {
            // A diff fragment lacks the target its view resolved the reference to, and keeps the view's destination.
            unset($node->f['href']);
        }
    }

    /**
     * C2-I-081 to C2-I-084: link definitions first, then the headings for a link.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $key
     *
     * @return void
     */
    private function linkReference(Node $node, string $key): void
    {
        $field = $node->kind === NodeType::Image ? 'src' : 'href';
        $viewHref = $this->o->fragmentTargets === null ? null : $node->f[$field] ?? null;
        // C2-A-115, C2-A-135: the tooltip of a reference use is a result field, copied from its definition.
        unset($node->f[$field], $node->f['tooltip']);
        $definition = $this->definition($node, $key, 'link');
        $node->linkDefinition = $definition;
        if ($definition !== null) {
            $node->f[$field] = $definition->f['href'] ?? '';
            if (isset($definition->f['tooltip'])) {
                $node->f['tooltip'] = $definition->f['tooltip'];
            }

            return;
        }
        // A diff fragment lacks the heading its view resolved the reference to.
        $href = $this->headingHref($node, $key) ?? $viewHref;
        if ($href !== null) {
            $node->f[$field] = $href;
        }
    }

    private function headingHref(Node $node, string $key): ?string
    {
        // The key is read only to meet a heading id; without headings a long key costs its parse for nothing.
        if ($node->kind === NodeType::Image || ($node->f['refForm'] ?? null) === 'shortcut' || $this->headingKeys === []) {
            return null;
        }
        $plain = $this->plainKeys[$key] ??= self::nfc(Chars::fold(PlainText::of(
            InlineRunner::parse($key, [0, strlen($key)], new InlineContext()),
            quotes: $this->o->textQuotes(),
        )));

        return $plain !== '' && isset($this->headingKeys[$plain]) ? '#' . $this->headingKeys[$plain] : null;
    }

    private function definition(Node $node, string $key, string $kind): ?Node
    {
        $map = match ($kind) {
            'link' => $this->includeLinkDefs,
            'abbr' => $this->includeAbbrDefs,
            default => $this->includeFootnoteDefs,
        };
        $scope = $this->nodeScope[spl_object_id($node)] ?? 0;
        while ($scope !== 0) {
            if (isset($map[$scope][$key])) {
                return $map[$scope][$key];
            }
            $scope = $this->scopeParent[$scope] ?? 0;
        }

        return match ($kind) {
            'link' => $this->linkDefs[$key] ?? null,
            'abbr' => $this->abbrDefs[$key] ?? null,
            default => $this->footnoteDefs[$key] ?? null,
        };
    }

    /**
     * C2-I-079: runs of spaces, tabs and line breaks become one space; the ends are trimmed.
     *
     * @param string $text
     *
     * @return string
     */
    public static function fold(string $text): string
    {
        // C2-I-079: one character class run, linear; labels are short.
        return trim((string)preg_replace('/[ \t\r\n]+/', ' ', $text), ' ');
    }

    public static function nfc(string $text): string
    {
        // ASCII is NFC already; the check is far cheaper than a normalizer call (as in `Slug::of()`).
        if (preg_match('/[\x80-\xff]/', $text) !== 1) {
            return $text;
        }
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $text;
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
                $align = $cell->f['align'] ?? null;
                if (is_string($align) && !isset($cell->f['span'])) {
                    $marks[$grid->column[spl_object_id($cell)] ?? 0] = $align;
                }
                $valign = $cell->f['valign'] ?? null;
                if (is_string($valign) && !isset($cell->f['span'])) {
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
