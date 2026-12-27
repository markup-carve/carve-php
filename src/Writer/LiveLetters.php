<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * The letters of a tree in document order. The last ones before a construct tell where it stands in the tree.
 *
 * @internal
 */
final class LiveLetters
{
    /**
     * How many bytes of letters tell two equal constructs apart.
     *
     * @var int
     */
    private const CONTEXT = 8;

    /**
     * @var string
     */
    private const SPELLED = "\x01";

    /**
     * Stands before the letters of a comment. It parts what the comment takes in from the node in front.
     *
     * @var string
     */
    private const COMMENT = "\x02";

    private readonly LiveOrder $order;

    /**
     * The last letters.
     */
    private string $tail = '';

    /**
     * @var array<array{\MarkupCarve\Carve\Writer\LivePlace, string, array<\MarkupCarve\Carve\Writer\LiveConstruct>}> The nodes on
     *     the way to the last one, each with the letters before it and its constructs.
     */
    private array $open = [];

    /**
     * @var array<int, string> The last letters up to where the attributes of a node stand, by the object id of its place.
     */
    private array $trails = [];

    /**
     * The last run of texts, with a sign in the place of each construct that it spells: read as markup it has
     * no letters. Null where the texts can spell none.
     */
    private ?string $run = null;

    /**
     * How much of the run is added.
     */
    private int $added = 0;

    /**
     * @var array<array<string>> The keys of the constructs that the run spells, the next one last.
     */
    private array $spelled = [];

    public function __construct()
    {
        $this->order = new LiveOrder();
    }

    public function order(): LiveOrder
    {
        return $this->order;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\LivePlace $place
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs The constructs of the node.
     */
    public function enter(LivePlace $place, array $constructs): void
    {
        $this->leave($place->above);
        if ($place->slot !== null) {
            $this->order->enterSlot($place->slot);
        }
        $this->open[] = [$place, $this->tail, $constructs];
        $node = $place->node;
        if (!$node instanceof InlineContent) {
            $this->mark($constructs);
        }
        $this->tail = substr($this->tail . $this->show($place, $constructs), -self::CONTEXT);
    }

    /**
     * Adds what the node at `$place` shows, and gives its letters.
     *
     * @param \MarkupCarve\Carve\Writer\LivePlace $place
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs The constructs of the node.
     */
    private function show(LivePlace $place, array $constructs): string
    {
        $node = $place->node;
        if ($node instanceof Text) {
            if ($place->run !== '') {
                $this->read($place->run);
            }

            return $this->add($node->value);
        }
        if ($node instanceof Comment) {
            // What a comment spells is no text of the source, so it gives no marks.
            $this->order->add(self::COMMENT);

            return self::COMMENT . $this->addLetters($node->value);
        }
        $shown = $this->shown($node);
        if (!$node instanceof CitationGroup) {
            return $shown === '' ? '' : $this->addValue($shown);
        }
        $this->read($shown);

        // The writer copies the source of a citation, so what it spells is no text.
        return $this->add($shown, $constructs[0] ?? null);
    }

    /**
     * Leaves each open node below `$above`. Attributes stand behind an inline node and before a block.
     */
    public function leave(?LivePlace $above): void
    {
        for ($last = end($this->open); $last !== false && $last[0] !== $above; $last = end($this->open)) {
            array_pop($this->open);
            [$place, $before, $constructs] = $last;
            $isInline = $place->node instanceof InlineContent;
            $this->trails[spl_object_id($place)] = $isInline ? $this->tail : $before;
            if ($isInline) {
                $this->mark($constructs);
            }
            if ($place->slot !== null) {
                $this->order->leaveSlot($place->slot);
            }
        }
    }

    public function trail(LivePlace $place): string
    {
        return $this->trails[spl_object_id($place)] ?? '';
    }

    public function count(): int
    {
        return $this->order->count();
    }

    public function behind(int $start): string
    {
        return substr($this->order->textOf($start, $start + self::CONTEXT), 0, self::CONTEXT);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs
     */
    private function mark(array $constructs): void
    {
        foreach ($constructs as $construct) {
            if ($construct->part->isSpellable()) {
                $isText = $construct->part === LivePart::Attribute && $construct->place->isBlank;
                $this->order->mark($construct->spelledKey(), $isText ? null : $construct);
            }
        }
    }

    /**
     * Adds the value of a node. It keeps all its letters: the writer joins values, and then they spell something else.
     */
    private function addValue(string $value): string
    {
        $letters = '';
        $from = 0;
        foreach ($this->spelledIn($value) as [$at, , $keys]) {
            $letters .= $this->addLetters(substr($value, $from, max(0, $at - $from)));
            foreach ($keys as $key) {
                $this->order->mark($key);
            }
            $from = max($from, $at);
        }

        return $letters . $this->addLetters(substr($value, $from));
    }

    /**
     * @return array<array{int, int, array<string>}> The start, the end and the keys of what `$value` spells.
     */
    private function spelledIn(string $value): array
    {
        return preg_match('/[<{]|\]\(|`=/', $value) === 1 ? (new LivePlaces($value, LinkMark::Open))->spelledKeys() : [];
    }

    /**
     * Reads what `$value`, which starts here, spells.
     */
    private function read(string $value): void
    {
        $this->run = null;
        $this->added = 0;
        $this->spelled = [];
        $value = str_replace(self::SPELLED, ' ', $value);
        $spelled = $this->spelledIn($value);
        if ($spelled === []) {
            return;
        }
        $run = '';
        $from = 0;
        $groups = [];
        $group = 0;
        foreach ($spelled as [$at, $end, $keys]) {
            if ($at >= $from) {
                $run .= substr($value, $from, $at - $from) . str_pad(self::SPELLED, $end - $at);
                $from = $end;
                $groups[++$group] = [];
            }
            foreach ($keys as $key) {
                $groups[$group][] = $key;
            }
        }
        $this->run = $run . substr($value, $from);
        $this->spelled = array_reverse($groups);
    }

    /**
     * Adds `$value`, the next part of the run. What it spells belongs to `$owner`, or to the text.
     */
    private function add(string $value, ?LiveConstruct $owner = null): string
    {
        if ($this->run === null) {
            return $this->addLetters($value);
        }
        foreach (explode(self::SPELLED, substr($this->run, $this->added, strlen($value))) as $index => $part) {
            foreach ($index === 0 ? [] : (array)array_pop($this->spelled) as $key) {
                $this->order->mark($key, $owner);
            }
            $this->addLetters($part);
        }
        $this->added += strlen($value);

        return $this->lettersOf($value);
    }

    private function addLetters(string $value): string
    {
        $letters = $this->lettersOf($value);
        if ($letters !== '') {
            $this->order->add($letters);
        }

        return $letters;
    }

    private function lettersOf(string $value): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
    }

    /**
     * The texts of `$nodes`, joined at the first of each run. What reads as nothing stands in a run too, but a line comment
     * takes in what stands behind it.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, string>
     */
    public function runs(array $nodes): array
    {
        $runs = [];
        $first = null;
        foreach (array_values($nodes) as $at => $node) {
            if ($node instanceof Text) {
                $first ??= $at;
                $runs[$first] = ($runs[$first] ?? '') . $node->value;
            } elseif (!$this->showsNothing($node)) {
                $first = null;
            }
        }

        return $runs;
    }

    private function showsNothing(Node $node): bool
    {
        if ($node instanceof Comment) {
            return $node->form !== CommentForm::Line;
        }
        if (($node->children ?? null) !== []) {
            return false;
        }

        return ($node->source ?? null) === null && ($node->fallback ?? []) === [];
    }

    private function shown(Node $node): string
    {
        return match (true) {
            $node instanceof CitationGroup => $node->raw,
            $node instanceof Image => (string)$node->alt,
            $node instanceof Mention => $node->target,
            $node instanceof Tag, $node instanceof Symbol => $node->name,
            default => (new NodeRead())->value($node),
        };
    }
}
