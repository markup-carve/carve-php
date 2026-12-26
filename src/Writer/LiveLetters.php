<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Comment;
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

    private string $letters = '';

    /**
     * @var array<array{\MarkupCarve\Carve\Writer\LivePlace, int}> The nodes on the way to the last one, each with its start.
     */
    private array $open = [];

    /**
     * @var array<int, string> The last letters up to where the attributes of a node stand, by the object id of its place.
     */
    private array $trails = [];

    public function enter(LivePlace $place): void
    {
        $this->leave($place->above);
        $this->open[] = [$place, strlen($this->letters)];
        $this->letters .= $this->of($this->shown($place->node));
    }

    /**
     * Leaves each open node below `$above`. Attributes stand behind an inline node and before a block.
     */
    public function leave(?LivePlace $above): void
    {
        for ($last = end($this->open); $last !== false && $last[0] !== $above; $last = end($this->open)) {
            array_pop($this->open);
            [$place, $start] = $last;
            $end = $place->node instanceof InlineContent ? strlen($this->letters) : $start;
            $this->trails[spl_object_id($place)] = $this->before($end);
        }
    }

    public function trail(LivePlace $place): string
    {
        return $this->trails[spl_object_id($place)] ?? '';
    }

    public function count(): int
    {
        return strlen($this->letters);
    }

    public function before(int $end): string
    {
        return $this->last(substr($this->letters, max(0, $end - self::CONTEXT), min($end, self::CONTEXT)));
    }

    public function behind(int $start): string
    {
        return substr($this->letters, $start, self::CONTEXT);
    }

    public function last(string $letters): string
    {
        return substr($letters, -self::CONTEXT);
    }

    /**
     * The letters and digits of `$value`.
     */
    public function of(string $value): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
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
            $node instanceof Mention => $node->target,
            $node instanceof Tag, $node instanceof Symbol => $node->name,
            default => (new NodeRead())->value($node),
        };
    }
}
