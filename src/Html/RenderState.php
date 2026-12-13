<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ClaimedFence;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Facts;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Resolve\WalkView;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use WeakMap;

/**
 * What the renderer needs to know before it writes a byte (C2-H-102 to C2-H-110), read from a
 * resolved tree: the notes in number order, the ids of note marks, the admonition ids, the texts of
 * cross-reference targets and the link definitions.
 *
 * @internal
 */
final class RenderState
{
    private WalkView $walkView;

    /**
     * Indentation strings in this render.
     *
     * @var array<int, string>
     */
    private array $pads = [];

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
     * Paragraphs silenced by a profile in this render.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Node, true>
     */
    public WeakMap $silenced;

    public ?SourceLineState $sourceLines = null;

    public bool $notesPlaced = false;

    private int $extensionIds = 0;

    public function pad(int $depth): string
    {
        return $this->pads[$depth] ??= str_repeat('  ', $depth);
    }

    public function nextExtensionId(string $prefix, bool $reserve = true): string
    {
        do {
            $id = $prefix . '-' . ++$this->extensionIds;
        } while ($reserve && !$this->reserveExtensionId($id));

        return $id;
    }

    /**
     * C2-H-201: the derived-text budget of the render.
     */
    public DerivedTextBudget $derived;

    /**
     * Node types whose subtree end a later pass reads.
     *
     * @var array<string, true>
     */
    private const NEEDS_END = ['inline_footnote' => true, 'footnote' => true];

    /**
     * @var array<int, \MarkupCarve\Carve\Node>
     */
    public array $notes = [];

    /**
     * Note mark id per reference node (spl_object_id).
     *
     * @var array<int, string>
     */
    public array $refIds = [];

    /**
     * @var array<int, string>
     */
    public array $noteIds = [];

    /**
     * @var array<int, array<string>>
     */
    public array $backlinks = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    public array $linkDefs = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    public array $footnoteDefs = [];

    /**
     * Generated text of a cross-reference target by id (C2-H-096), a heading until xrefText() asks for it.
     *
     * @var array<string, string|\MarkupCarve\Carve\Node>
     */
    private array $xrefText = [];

    /**
     * @var array<string, string>
     */
    private array $xrefTitle = [];

    /**
     * @var array<string, string|null>
     */
    private array $xrefHtmlText = [];

    /**
     * Generated title ids of admonitions and of the placing footnotes directive (C2-H-156).
     *
     * @var array<int, string>
     */
    public array $admonitionIds = [];

    public ?Node $placingDirective = null;

    // Images with long descriptions need a paragraph search.
    public bool $longDescriptions = false;

    // Comments require the C2-H-069 inline line check.
    public bool $comments = false;

    /**
     * @var array<int, \MarkupCarve\Carve\Resolve\TableGrid>
     */
    public array $tableGrids = [];

    /**
     * @var array<string, true>
     */
    private array $taken = [];

    public function isIdTaken(string $id): bool
    {
        return isset($this->taken[$id]);
    }

    /**
     * C2-X-044: reserve a generated extension id that is neither an id in use nor the start of one followed by `-`.
     */
    public function reserveExtensionId(string $id): bool
    {
        if (isset($this->taken[$id])) {
            return false;
        }
        if ($this->prefixCount !== count($this->taken)) {
            $this->prefixes = [];
            foreach ($this->taken as $taken => $_) {
                for ($at = strpos((string)$taken, '-'); $at !== false; $at = strpos((string)$taken, '-', $at + 1)) {
                    $this->prefixes[substr((string)$taken, 0, $at)] = true;
                }
            }
        }
        if (isset($this->prefixes[$id])) {
            return false;
        }
        $this->taken[$id] = true;
        for ($at = strpos($id, '-'); $at !== false; $at = strpos($id, '-', $at + 1)) {
            $this->prefixes[substr($id, 0, $at)] = true;
        }
        $this->prefixCount = count($this->taken);

        return true;
    }

    /**
     * @var array<string, true>
     */
    private array $prefixes = [];

    private int $prefixCount = -1;

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    private int $admonitions = 0;

    /**
     * The tree in pre-order without plain text, and the indexes of note marks and titled nodes in it.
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
     * @var array<int, int>
     */
    private array $marks = [];

    /**
     * @var array<int, int>
     */
    private array $titled = [];

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Html\Profile|null $profile
     * @param \MarkupCarve\Carve\Resolve\Facts|null $facts The lists of the resolve of this tree, in place of a walk.
     * @param string|null $source The source used for optional line annotations.
     */
    public function __construct(
        private Node $doc,
        private Options $o,
        private ?Profile $profile = null,
        ?Facts $facts = null,
        ?string $source = null,
    ) {
        $this->walkView = new WalkView($o->rendered);
        $this->silenced = new WeakMap();
        if ($o->sourceLines) {
            $this->sourceLines = new SourceLineState($doc, $source);
        }
        $length = $doc->f['srcByteLength'] ?? 0;
        $length = is_int($length) ? max(0, $length) : 0;
        $jsonLength = $doc->layout['jsonByteLength'] ?? null;
        if (is_int($jsonLength)) {
            $length = min($length, $jsonLength);
        }
        $budget = SnippetExpander::budgetOf($doc);
        // C2-N-094: the snippet copies drew on the budget first; the render goes on from what they left.
        $left = SnippetExpander::budgetLeft($doc);
        $this->derived = $left === null ? new DerivedTextBudget($budget, $budget) : new DerivedTextBudget(...$left);
        $this->definitions();
        if ($facts !== null && $facts->doc === $doc) {
            $this->fromFacts($facts);
        } else {
            $this->scan();
        }
        ksort($this->notes);
        if ($this->notes === []) {
            // C2-H-158: with no section to place, the directive is a plain `<div class="footnotes">`.
            $this->placingDirective = null;
        }
        $body = Walk::bodyRanges($doc, $this->pos, $this->end, $this->nodes);
        $this->allAdmonitionIds($body);
        $this->allRefs($body);
        $this->nodes = [];
        $this->end = [];
        $this->pos = [];
        $this->marks = [];
        $this->titled = [];
    }

    /**
     * What scan() collects, from the lists of the resolve: the notes, then the cross-reference texts of
     * headings and numbered captions in document order.
     *
     * @param \MarkupCarve\Carve\Resolve\Facts $facts
     *
     * @return void
     */
    private function fromFacts(Facts $facts): void
    {
        $this->nodes = $facts->nodes;
        $this->end = $facts->end;
        $this->pos = $facts->pos;
        $this->marks = $facts->noteMarks;
        $this->titled = $facts->titled;
        $this->taken = $facts->taken;
        $this->longDescriptions = $facts->longDescriptions;
        $this->comments = $facts->comments;
        $this->tableGrids = $facts->tableGrids;
        foreach ($this->marks as $i) {
            $this->noteOf($this->nodes[$i]);
        }
        $headings = $facts->headings;
        $numbered = $facts->numbered;
        $h = 0;
        $c = 0;
        $hn = count($headings);
        $cn = count($numbered);
        while ($h < $hn || $c < $cn) {
            if ($c >= $cn || ($h < $hn && $headings[$h] < $numbered[$c])) {
                $this->headingTarget($this->nodes[$headings[$h++]]);
            } else {
                $node = $this->nodes[$numbered[$c++]];
                if (isset($node->f['attrs']) || $node->type === 'figure_group') {
                    $this->authoredTarget($node);
                }
            }
        }
    }

    /**
     * The first link definition, footnote definition and placing directive of each key (C2-B-085).
     *
     * @return void
     */
    private function definitions(): void
    {
        foreach ($this->doc->children ?? [] as $child) {
            $key = $child->f['key'] ?? null;
            if ($child->type === 'link_reference_definition' && is_string($key)) {
                $this->linkDefs[$key] ??= $child;
            } elseif ($child->type === 'footnote' && is_string($key)) {
                $this->footnoteDefs[$key] ??= $child;
            } elseif ($child->type === 'directive' && ($child->f['kind'] ?? null) === 'footnotes') {
                $this->placingDirective ??= $child;
            }
        }
    }

    /**
     * The body first, then the notes in number order (C2-H-088).
     *
     * @param array<array{0: int, 1: int}> $body
     *
     * @return void
     */
    private function allRefs(array $body): void
    {
        foreach ($body as [$from, $to]) {
            $this->refs($from, $to);
        }
        foreach ($this->notes as $note) {
            $at = $this->pos[spl_object_id($note)] ?? null;
            if ($at !== null) {
                $this->refs($at + 1, $this->end[$at]);
            }
        }
    }

    /**
     * The body first, then the footnote bodies in number order (C2-H-156).
     *
     * @param array<array{0: int, 1: int}> $body
     *
     * @return void
     */
    private function allAdmonitionIds(array $body): void
    {
        foreach ($body as [$from, $to]) {
            $this->admonitionIds($from, $to);
        }
        foreach ($this->notes as $note) {
            $at = $note->type === 'footnote' ? $this->pos[spl_object_id($note)] ?? null : null;
            if ($at !== null) {
                $this->admonitionIds($at, $this->end[$at]);
            }
        }
    }

    /**
     * The notes by number, the taken ids and the cross-reference texts, in document order.
     *
     * @return void
     */
    private function scan(): void
    {
        $this->nodes[0] = $this->doc;
        $n = 1;
        foreach (Walk::kids($this->doc, $this->walkView) as $kid) {
            $at = $n;
            $this->pos[spl_object_id($kid)] ??= $at;
            $n = $this->scanFrom($kid, $n);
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
    private function scanFrom(Node $start, int $n): int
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
            if (isset(self::NEEDS_END[$type])) {
                $this->end[$i] = $n;
            }
            if ($kids !== null && $kids !== []) {
                if (isset(self::NEEDS_END[$type])) {
                    $stack[$top++] = $i;
                }
                for ($k = count($kids); $k > 0;) {
                    $kid = $kids[--$k];
                    // Plain text holds no slot and no result and is never listed; most nodes are text.
                    if ($kid->type !== 'text' || isset($kid->f['attrs'])) {
                        $stack[$top++] = $kid;
                    }
                }
            }
            // A node with no fields (a paragraph, a delimiter span) has nothing to record.
            if ($f !== []) {
                $this->visit($node, $i, $f);
            }
        }

        return $n;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $i
     * @param array<string, mixed> $f
     *
     * @return void
     */
    private function visit(Node $node, int $i, array $f): void
    {
        $type = $node->type;
        if ($type === 'footnote_ref' || $type === 'inline_footnote') {
            $this->noteMark($node, $i);
        } elseif ($type === 'heading') {
            $this->headingTarget($node);
        } elseif ($type === 'image' && is_array($f['longDescription'] ?? null)) {
            $this->longDescriptions = true;
        } elseif ($type === 'comment') {
            $this->comments = true;
        }
        if (isset($f['title']) && is_array($f['title'])) {
            $this->titled[] = $i;
        }
        if (isset($f['attrs'])) {
            $this->authoredTarget($node);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node A footnote reference or an inline footnote.
     * @param int $i
     *
     * @return void
     */
    private function noteMark(Node $node, int $i): void
    {
        $this->marks[] = $i;
        if ($node->type === 'inline_footnote') {
            $this->pos[spl_object_id($node)] = $i;
        }
        $this->noteOf($node);
    }

    /**
     * The note a footnote reference or an inline footnote numbers, unless the profile drops it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    private function noteOf(Node $node): void
    {
        $inline = $node->type === 'inline_footnote';
        $number = $node->f['number'] ?? null;
        if (!is_int($number) || ($this->profile !== null && !$this->profile->allowsInline($node))) {
            return;
        }
        $note = $inline ? $node : ($node->noteDefinition ?? $this->footnoteDefs[PlainText::str($node->f['key'] ?? '')] ?? null);
        if ($note !== null) {
            $this->notes[$number] ??= $note;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $heading
     *
     * @return void
     */
    private function headingTarget(Node $heading): void
    {
        $id = Resolver::idOf($heading);
        if ($id !== null) {
            $this->taken[$id] = true;
            $this->xrefText[Resolver::nfc($id)] ??= $heading;
        }
    }

    /**
     * @param string $id
     * @param string $display
     *
     * @return string|null
     */
    public function xrefText(string $id, string $display = ''): ?string
    {
        $fragment = $this->o->fragmentTargets;
        if ($fragment !== null) {
            return $fragment->xrefText($id, $display, $this->o);
        }
        $id = Resolver::nfc($id);
        $text = $this->xrefText[$id] ?? null;
        if ($text instanceof Node) {
            $text = $this->xrefText[$id] = PlainText::written($text->children ?? [], $this->o->smartTypography);
        }

        if ($display === '' || $text === null || !isset($this->xrefTitle[$id])) {
            return $text;
        }
        $title = $this->xrefTitle[$id];

        return match ($display) {
            'title' => $title,
            'full' => $title === '' ? $text : $text . ': ' . $title,
            default => $text,
        };
    }

    public function xrefHtmlText(string $id, string $display = ''): ?string
    {
        $id = Resolver::nfc($id);
        $cacheKey = $display === '' ? $id : $id . "\0" . $display;
        if (!array_key_exists($cacheKey, $this->xrefHtmlText)) {
            $text = $this->xrefText($id, $display);
            $this->xrefHtmlText[$cacheKey] = $text === null ? null : Escape::text($text);
        }

        return $this->xrefHtmlText[$cacheKey];
    }

    /**
     * An authored id is taken; with a numbered caption it is a cross-reference target (C2-H-096).
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    private function authoredTarget(Node $node): void
    {
        $f = $node->f;
        $attrs = $f['attrs'] ?? null;
        $id = $attrs instanceof Attrs ? $attrs->id : null;
        if ($id !== null) {
            $this->taken[$id] = true;
        }
        $caption = $node->type === 'block_extension' ? ClaimedFence::caption($node) : $f['caption'] ?? null;
        $mark = $caption instanceof Node ? Resolver::captionMark($caption) : null;
        if ($mark !== null && is_int($mark[0]->f['n'] ?? null)) {
            $label = Resolver::labelKey($mark[1], $this->o->symbols);
            $text = ltrim($label . ' ' . $mark[0]->f['n']);
            if ($id !== null) {
                $key = Resolver::nfc($id);
                if (!isset($this->xrefText[$key])) {
                    $this->xrefText[$key] = $text;
                    if ($this->o->xrefDisplay) {
                        $this->xrefTitle[$key] = $this->captionTitle($caption);
                    }
                }
            }
            if ($node->type === 'figure_group') {
                $this->panelTargets($node, $text);
            }
        }
    }

    private function captionTitle(Node $caption): string
    {
        $blocks = $caption->children ?? [];
        foreach ($blocks as $blockIndex => $block) {
            if (!isset(Node::INLINE_PARENTS[$block->type])) {
                continue;
            }
            $inlines = $block->children ?? [];
            foreach ($inlines as $i => $inline) {
                if ($inline->type === 'caption_number') {
                    $tail = $this->captionTail(array_slice($inlines, $i + 1));

                    return implode(' ', array_filter(
                        [
                            $this->captionBlocksText(array_slice($blocks, 0, $blockIndex)),
                            $tail,
                            $this->captionBlocksText(array_slice($blocks, $blockIndex + 1)),
                        ],
                        static fn (string $part): bool => $part !== '',
                    ));
                }
            }
        }

        return $this->captionBlocksText($blocks);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $inlines
     */
    private function captionTail(array $inlines): string
    {
        $tail = PlainText::written($inlines, $this->o->smartTypography);

        return preg_replace('/^\s*(?:(?![@#])[\p{Pd}\p{Po}])+\s*|^\s+/u', '', $tail) ?? $tail;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $blocks
     */
    private function captionBlocksText(array $blocks): string
    {
        $parts = [];
        $pending = array_reverse($blocks);
        while (($block = array_pop($pending)) instanceof Node) {
            if (isset(Node::INLINE_PARENTS[$block->type])) {
                $parts[] = PlainText::written($block->children ?? [], $this->o->smartTypography);

                continue;
            }
            foreach (array_reverse($block->children ?? []) as $child) {
                $pending[] = $child;
            }
        }

        return implode(' ', $parts);
    }

    private function panelTargets(Node $group, string $text): void
    {
        $index = 0;
        foreach ($group->children ?? [] as $child) {
            if (!Resolver::isPanel($child)) {
                continue;
            }
            $index++;
            $id = Resolver::idOf($child);
            if ($id !== null) {
                $key = Resolver::nfc($id);
                if (!isset($this->xrefText[$key])) {
                    $this->xrefText[$key] = $text . PanelLetter::of($index);
                    if ($this->o->xrefDisplay) {
                        $caption = ClaimedFence::caption($child);
                        $this->xrefTitle[$key] = $caption instanceof Node ? self::captionTitle($caption) : '';
                    }
                }
            }
        }
    }

    /**
     * C2-H-202: each new note takes its id before its mark; every generated mark shares the document's taken ids.
     *
     * @param int $from
     * @param int $to
     *
     * @return void
     */
    private function refs(int $from, int $to): void
    {
        $marks = $this->marks;
        $count = count($marks);
        for ($m = Walk::firstAtOrAfter($marks, $from); $m < $count; $m++) {
            $i = $marks[$m];
            if ($i >= $to) {
                break;
            }
            if ($i < $from) {
                continue;
            }
            $node = $this->nodes[$i];
            $number = $node->f['number'] ?? null;
            if (!is_int($number) || !isset($this->notes[$number]) || ($this->profile !== null && !$this->profile->allowsInline($node))) {
                continue;
            }
            $this->noteIds[$number] ??= $this->unique('fn' . $number);
            $k = count($this->backlinks[$number] ?? []) + 1;
            $attrs = $node->attrs();
            $id = $attrs instanceof Attrs && $attrs->id !== null
                ? $attrs->id : $this->unique('fnref' . $number . ($k > 1 ? '-' . $k : ''));
            $this->refIds[spl_object_id($node)] = $id;
            $this->backlinks[$number][] = $id;
            if ($node->type === 'inline_footnote') {
                $from = $this->end[$i];
            }
        }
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
     * C2-H-155, C2-H-156.
     *
     * @param int $at
     * @param int $to
     *
     * @return void
     */
    private function admonitionIds(int $at, int $to): void
    {
        $list = $this->titled;
        $count = count($list);
        for ($t = Walk::firstAtOrAfter($list, $at); $t < $count && $list[$t] < $to; $t++) {
            $node = $this->nodes[$list[$t]];
            if (!($node->type === 'admonition' && !self::namedByAuthor($node) || $node === $this->placingDirective)) {
                continue;
            }
            $this->admonitions++;
            $base = 'adm-' . $this->admonitions;
            $id = $base;
            for ($n = 2; isset($this->taken[$id]); $n++) {
                $id = $base . '-' . $n;
            }
            $this->taken[$id] = true;
            $this->admonitionIds[spl_object_id($node)] = $id;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public static function namedByAuthor(Node $node): bool
    {
        $attrs = $node->attrs();

        return $attrs instanceof Attrs && ($attrs->get('aria-label') !== null || $attrs->get('aria-labelledby') !== null);
    }
}
