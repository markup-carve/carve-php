<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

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
        $isText = $node instanceof Text;
        $shown = $isText ? $node->value : $this->shown($node);
        // A run of texts goes on behind a node that shows nothing.
        $run = $isText ? $place->run : $shown;
        if ($run !== '') {
            $this->read($run);
        }
        // The writer copies the source of a citation, so what it spells is no text.
        $this->add($shown, $node instanceof CitationGroup ? $constructs[0] ?? null : null);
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
                $this->order->mark($construct->spelledKey(), $construct);
            }
        }
    }

    /**
     * Reads what `$value`, which starts here, spells.
     */
    private function read(string $value): void
    {
        $this->run = null;
        $this->added = 0;
        $this->spelled = [];
        if (!preg_match('/[<{]|\]\(|`=/', $value)) {
            return;
        }
        $run = '';
        $from = 0;
        $value = str_replace(self::SPELLED, ' ', $value);
        foreach ((new LivePlaces($value, LinkMark::Open))->spelledKeys() as [$at, $end, $keys]) {
            if ($at < $from) {
                $keys = [...(array)array_pop($this->spelled), ...$keys];
            } else {
                $run .= substr($value, $from, $at - $from) . str_pad(self::SPELLED, $end - $at);
                $from = $end;
            }
            $this->spelled[] = $keys;
        }
        $this->run = $run . substr($value, $from);
        $this->spelled = array_reverse($this->spelled);
    }

    /**
     * Adds `$value`, the next part of the run. What it spells belongs to `$owner`, or to the text.
     */
    private function add(string $value, ?LiveConstruct $owner = null): void
    {
        if ($this->run === null) {
            $this->addLetters($value);

            return;
        }
        foreach (explode(self::SPELLED, substr($this->run, $this->added, strlen($value))) as $index => $part) {
            foreach ($index === 0 ? [] : (array)array_pop($this->spelled) as $key) {
                $this->order->mark($key, $owner);
            }
            $this->addLetters($part);
        }
        $this->added += strlen($value);
    }

    private function addLetters(string $value): void
    {
        $letters = (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
        if ($letters !== '') {
            $this->order->add($letters);
            $this->tail = substr($this->tail . $letters, -self::CONTEXT);
        }
    }

    /**
     * The texts of `$nodes`, joined at the first of each run. What reads as nothing stands in a run too.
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
            } elseif (!$node instanceof Comment && ($node->children ?? null) !== []) {
                $first = null;
            }
        }

        return $runs;
    }

    private function shown(Node $node): string
    {
        return match (true) {
            $node instanceof Comment => '',
            $node instanceof CitationGroup => $node->raw,
            $node instanceof Image => (string)$node->alt,
            $node instanceof Mention => $node->target,
            $node instanceof Tag, $node instanceof Symbol => $node->name,
            default => (new NodeRead())->value($node),
        };
    }
}
