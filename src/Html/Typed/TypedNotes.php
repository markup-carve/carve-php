<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * The notes of a readonly document in number order and the ids of their marks, as RenderState computes them
 * (C2-H-087, C2-H-088, C2-H-202): the marks of the body first, then those inside each note in number order, every
 * generated id clear of the ids the document already takes.
 *
 * @internal
 */
final class TypedNotes
{
    use TypedChildren;

    /**
     * Notes by number: a footnote definition, or the inline footnote itself.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\InlineFootnote>
     */
    public array $notes = [];

    /**
     * @var array<int, string>
     */
    public array $noteIds = [];

    /**
     * The ids of the marks of each note, in the order they were given.
     *
     * @var array<int, array<string>>
     */
    public array $backlinks = [];

    /**
     * @var array<int, string>
     */
    private array $refIds = [];

    /**
     * Generated title ids of titled admonitions their author did not name, by node.
     *
     * @var array<int, string>
     */
    private array $titleIds = [];

    private int $admonitions = 0;

    /**
     * C2-H-158: the first footnotes directive among the document's blocks, which places the notes section.
     */
    private ?Directive $placing = null;

    private int $extensionIds = 0;

    /**
     * The starts of the taken ids before each `-`, for the extension ids (C2-X-044).
     *
     * @var array<string, true>
     */
    private array $prefixes = [];

    private int $prefixCount = -1;

    /**
     * Authored ids and heading ids.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * The first definition of each key among the document's blocks (C2-B-085).
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private array $definitions = [];

    /**
     * The definitions of the expanded includes around the node being scanned, innermost last: a mark resolves in its
     * own file first (C2-N-053, C2-N-055).
     *
     * @var list<array<string, \MarkupCarve\Carve\Ast\Node\Footnote>>
     */
    private array $scopes = [];

    private TypedResolution $resolution;

    /**
     * The scan is inside a block of the body, outside the footnote definitions.
     */
    private bool $collecting = false;

    /**
     * How many inline footnotes hold the node being scanned.
     */
    private int $inInlineNote = 0;

    /**
     * The note numbers of the body's marks the scan passed, in no particular order.
     *
     * @var list<int>
     */
    private array $reachedMarks = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Html\Typed\TypedHeadingIds|null $headingIds
     * @param bool $snippets The parse saw a snippet definition or use.
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution|null $resolution The note numbers of a changed view.
     * @param \MarkupCarve\Carve\Html\Typed\TypedExtensionView|null $extensionView Set where extensions are registered.
     * @param bool $placed The notes section is written, so a footnotes directive may place it (C2-H-165).
     */
    public function __construct(
        Document $doc,
        private readonly ?TypedHeadingIds $headingIds = null,
        bool $snippets = true,
        ?TypedResolution $resolution = null,
        ?TypedExtensionView $extensionView = null,
        bool $placed = true,
    ) {
        $this->extensionView = $extensionView;
        $this->extensionView?->declare($doc);
        $this->resolution = $resolution ?? new TypedResolution();
        foreach ($doc->children as $child) {
            if ($child instanceof Footnote) {
                $this->definitions[$child->key] ??= $child;
            }
        }
        $this->placing = $placed ? (new FootnotesPlace())->in($doc->children) : null;
        // The scan collects the marks of the body as it passes them, for keepReached().
        foreach ($doc->children as $child) {
            $this->collecting = !$child instanceof Footnote;
            $this->scan([$child], true);
        }
        $this->collecting = false;
        $this->keepReached();
        ksort($this->notes);
        if ($snippets) {
            $this->refuseUnwrittenUses($doc);
        }
        // C2-H-156: the admonition ids come first, the body before the footnote bodies in number order. The mark ids
        // follow the same order, and no `adm-` id can take a `fn` id's place, so one walk gives both.
        foreach ($doc->children as $child) {
            if (!$child instanceof Footnote) {
                $this->titlesAndMarks([$child], true);
            }
        }
        foreach ($this->notes as $note) {
            if ($note instanceof Footnote) {
                $this->titlesAndMarks([$note], true, true);
            } else {
                $this->assign($note->children);
            }
        }
    }

    public function isIdTaken(string $id): bool
    {
        return isset($this->taken[$id]);
    }

    /**
     * C2-X-048: the next generated id `<prefix>-<n>` whose ids with each of `$suffixes` no id in use takes.
     *
     * @param string $prefix
     * @param array<string> $suffixes
     *
     * @return string
     */
    public function nextSuffixedId(string $prefix, array $suffixes): string
    {
        do {
            $id = $prefix . '-' . ++$this->extensionIds;
            $taken = false;
            foreach ($suffixes as $suffix) {
                $taken = $taken || isset($this->taken[$id . $suffix]);
            }
        } while ($taken);
        // C2-X-044: the id and each written id are in use from now on, as carve-js `useId` records them.
        $this->taken[$id] = true;
        foreach ($suffixes as $suffix) {
            $this->taken[$id . $suffix] = true;
        }

        return $id;
    }

    /**
     * C2-X-044: `RenderState::nextExtensionId()`, the next generated id of an extension renderer.
     */
    public function nextExtensionId(string $prefix, bool $reserve = true): string
    {
        do {
            $id = $prefix . '-' . ++$this->extensionIds;
        } while ($reserve && !$this->reserveExtensionId($id));

        return $id;
    }

    /**
     * C2-X-044: an id that is neither in use nor the start of one followed by `-`.
     */
    private function reserveExtensionId(string $id): bool
    {
        if (isset($this->taken[$id])) {
            return false;
        }
        if ($this->prefixCount !== count($this->taken)) {
            $this->prefixes = [];
            foreach ($this->taken as $taken => $_) {
                $this->addPrefixes((string)$taken);
            }
        }
        if (isset($this->prefixes[$id])) {
            return false;
        }
        $this->taken[$id] = true;
        $this->addPrefixes($id);
        $this->prefixCount = count($this->taken);

        return true;
    }

    private function addPrefixes(string $id): void
    {
        for ($at = strpos($id, '-'); $at !== false; $at = strpos($id, '-', $at + 1)) {
            $this->prefixes[substr($id, 0, $at)] = true;
        }
    }

    public function refId(FootnoteRef|InlineFootnote $mark): ?string
    {
        return $this->refIds[spl_object_id($mark)] ?? null;
    }

    public function titleId(Admonition|Directive $admonition): ?string
    {
        return $this->titleIds[spl_object_id($admonition)] ?? null;
    }

    /**
     * The title ids in the notes section by object id, in the order of the section.
     *
     * @return array<int, string>
     */
    public function sectionTitles(): array
    {
        $ids = [];
        $nodes = $this->placing === null ? [] : [$this->placing];
        foreach ($this->notes as $note) {
            array_push($nodes, ...(new NodeWalker($note))->walk());
        }
        foreach ($nodes as $node) {
            $id = $this->titleIds[spl_object_id($node)] ?? null;
            if ($id !== null) {
                $ids[spl_object_id($node)] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether the author labeled an admonition, which then takes no generated title id (C2-H-155).
     */
    private function namedByAuthor(?Attributes $attrs): bool
    {
        foreach ($attrs->keyValues ?? [] as [$key]) {
            $lower = strtolower($key);
            if ($lower === 'aria-label' || $lower === 'aria-labelledby') {
                return true;
            }
        }

        return false;
    }

    /**
     * Gives each titled admonition its author did not name an `adm-N` id, in document order, and with `$marks` each
     * mark its id as assign() does.
     *
     * @param array<object> $nodes
     * @param bool $marks
     * @param bool $definitionRoot Whether this pass starts at a numbered note's definition.
     */
    private function titlesAndMarks(array $nodes, bool $marks, bool $definitionRoot = false): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Footnote && !$definitionRoot) {
                continue;
            }
            [$attrs, $children] = $this->kidsOf($node);
            if (
                $node instanceof Admonition && $node->title !== null && !$this->namedByAuthor($attrs)
                // C2-H-158: the directive that places the notes titles the section like an admonition.
                || $node === $this->placing && $node->title !== null && $this->notes !== []
            ) {
                $base = 'adm-' . ++$this->admonitions;
                $id = $base;
                for ($n = 2; isset($this->taken[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $this->taken[$id] = true;
                $this->titleIds[spl_object_id($node)] = $id;
            }
            // An inline footnote's own marks wait for its number (assign()).
            $childMarks = $marks;
            if ($marks && ($node instanceof FootnoteRef || $node instanceof InlineFootnote)) {
                $this->mark($node);
                $childMarks = !$node instanceof InlineFootnote;
            }
            $this->titlesAndMarks($children, $childMarks);
        }
    }

    private function take(object $node, ?Attributes $attrs): void
    {
        $id = match (true) {
            $node instanceof Heading
                => $attrs->id ?? ($this->headingIds === null ? $node->generatedId : $this->headingIds->generated($node)),
            // The engine takes no id of an include node.
            $node instanceof IncludeNode => null,
            default => $attrs?->id,
        };
        if ($id !== null) {
            $this->taken[$id] = true;
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function reach(object $node, bool $top): void
    {
        if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
            $number = $this->noteOf($node);
            if ($number !== null && $this->collecting && $this->inInlineNote === 0) {
                $this->reachedMarks[] = $number;
            }
        } elseif ($node instanceof Footnote && !$top) {
            throw new UnsupportedNode();
        } elseif ($node instanceof Table) {
            $this->scan($node->columns);
        }
    }

    /**
     * Takes the authored and heading ids, and collects the note of every mark, in or out of the body.
     *
     * @param array<object> $nodes
     * @param bool $top The document's own blocks, the only place a definition can stand.
     */
    private function scan(array $nodes, bool $top = false): void
    {
        foreach ($nodes as $node) {
            [$attrs, $children] = $this->kidsOf($node);
            $this->take($node, $attrs);
            $this->reach($node, $top);
            if ($node instanceof IncludeNode && $node->children !== null) {
                $this->scanInclude($node->children);

                continue;
            }
            // C2-H-087: the marks inside an inline footnote are reached through its number, not from the body.
            $inline = $node instanceof InlineFootnote;
            $this->inInlineNote += $inline ? 1 : 0;
            $this->scan($children);
            $this->inInlineNote -= $inline ? 1 : 0;
        }
    }

    /**
     * The blocks of an expanded include, whose own definitions stand among them as among the document's blocks.
     *
     * @param array<object> $blocks
     */
    private function scanInclude(array $blocks): void
    {
        $scope = [];
        foreach ($blocks as $block) {
            if ($block instanceof Footnote) {
                $scope[$block->key] ??= $block;
            }
        }
        $this->scopes[] = $scope;
        try {
            foreach ($blocks as $block) {
                $collecting = $this->collecting;
                $this->collecting = $collecting && !$block instanceof Footnote;
                $this->scan([$block], true);
                $this->collecting = $collecting;
            }
        } finally {
            array_pop($this->scopes);
        }
    }

    private function definitionOf(string $key): ?Footnote
    {
        for ($at = count($this->scopes) - 1; $at >= 0; $at--) {
            if (isset($this->scopes[$at][$key])) {
                return $this->scopes[$at][$key];
            }
        }

        return $this->definitions[$key] ?? null;
    }

    /**
     * @return int|null The mark's note number.
     */
    private function noteOf(FootnoteRef|InlineFootnote $mark): ?int
    {
        $number = $this->resolution->noteNumber($mark);
        if ($number === null) {
            return null;
        }
        $note = $mark instanceof InlineFootnote
            ? $mark : $this->resolution->footnote($mark) ?? $this->definitionOf($mark->key);
        if ($note !== null) {
            $this->notes[$number] ??= $note;
        }

        return $number;
    }

    /**
     * Keeps the notes a mark of the body reaches, directly or through a reached note. A tree the resolve numbered as a
     * whole numbers no other, but a part of it rendered alone with every definition (a diff fragment) may hold a
     * definition no mark of the part reaches.
     */
    private function keepReached(): void
    {
        $pending = $this->reachedMarks;
        $this->reachedMarks = [];
        $reached = [];
        while ($pending !== []) {
            $number = array_pop($pending);
            if (isset($reached[$number]) || !isset($this->notes[$number])) {
                continue;
            }
            $reached[$number] = true;
            $this->marksIn($this->notes[$number]->children, $pending);
        }
        $this->notes = array_intersect_key($this->notes, $reached);
    }

    /**
     * The note numbers of the marks in `$nodes`; an inline footnote's own marks are reached through its number.
     *
     * @param array<object> $nodes
     * @param array<int> $numbers
     */
    private function marksIn(array $nodes, array &$numbers): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $number = $this->resolution->noteNumber($node);
                if ($number !== null) {
                    $numbers[] = $number;
                }
                if ($node instanceof InlineFootnote) {
                    continue;
                }
            } elseif ($node instanceof Table) {
                $this->marksIn($node->columns, $numbers);
            }
            $this->marksIn($this->kidsOf($node)[1], $numbers);
        }
    }

    /**
     * Gives the marks of `$nodes` their ids in document order; an inline footnote's own marks wait for its number.
     *
     * @param array<object> $nodes
     */
    private function assign(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                $this->mark($node);
                if ($node instanceof InlineFootnote) {
                    continue;
                }
            }
            $this->assign($this->kidsOf($node)[1]);
        }
    }

    /**
     * C2-H-202: a new note takes its id before its first mark.
     */
    private function mark(FootnoteRef|InlineFootnote $mark): void
    {
        $number = $this->resolution->noteNumber($mark);
        if ($number === null || !isset($this->notes[$number])) {
            return;
        }
        $this->noteIds[$number] ??= $this->unique('fn' . $number);
        $k = count($this->backlinks[$number] ?? []) + 1;
        $id = $mark->attrs->id ?? $this->unique('fnref' . $number . ($k > 1 ? '-' . $k : ''));
        $this->refIds[spl_object_id($mark)] = $id;
        $this->backlinks[$number][] = $id;
    }

    private function unique(string $base): string
    {
        $id = $base;
        $next = $this->suffix[$base] ?? 2;
        while (isset($this->taken[$id])) {
            $id = $base . '-' . $next++;
        }
        $this->suffix[$base] = $next;
        $this->taken[$id] = true;

        return $id;
    }

    /**
     * The engine expands, charges and reports the snippet uses of a note definition no mark reaches, or of a later
     * definition of the same key; this renderer writes neither, so such a use takes the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function refuseUnwrittenUses(Document $doc): void
    {
        foreach ($doc->children as $child) {
            if ($child instanceof Footnote && !in_array($child, $this->notes, true) && $this->holdsUse($child->children)) {
                throw new UnsupportedNode();
            }
        }
    }

    /**
     * @param array<object> $nodes
     */
    private function holdsUse(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse) {
                return true;
            }
            if (!$node instanceof SnippetDefinition && $this->holdsUse($this->kidsOf($node)[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The attributes and children of a node as the engine's walk reads them. A snippet use or definition has none here
     * (C2-N-092: a copy carries no authored id, and TypedSnippets refuses a definition whose content numbers notes); an
     * extension node no extension claims gives its Walk::kids().
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode Any other kind childrenOf() refuses.
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function kidsOf(object $node): array
    {
        try {
            return $this->childrenOf($node);
        } catch (UnsupportedNode $refused) {
            return $node instanceof SnippetUse || $node instanceof SnippetDefinition
                ? [null, []]
                : $this->unclaimedChildren($node, $refused);
        }
    }
}
