<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-124: a ruby without pairs is written as nothing. A report of a node in a caption that reads back without such a ruby
 * goes to the ruby.
 *
 * @internal
 */
final class RubyWrappers
{
    /**
     * @var array<string, true>|null The paths of the nodes around a lost ruby that read back without it.
     */
    private ?array $standing = null;

    /**
     * @var array<string, array<string, \MarkupCarve\Carve\Ast\Node\Ruby>> The rubies without pairs below each node, by path.
     */
    private array $rubies = [];

    /**
     * @var array<string, string> The fingerprint of each node around such a ruby without it, by path.
     */
    private array $prints = [];

    /**
     * @var array<string, int> How many nodes of the caption have a fingerprint.
     */
    private array $counts = [];

    public function __construct(private readonly NodeRead $read, private readonly ReadonlyInput $arrays)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports in the caption.
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node\Caption|null $read What the caption reads back as.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function settled(array $entries, Caption $caption, string $path, ?Caption $read): array
    {
        $this->standing = null;
        $known = array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $entries), true);
        $settled = [];
        foreach ($entries as $entry) {
            $at = (string)$entry->path;
            if ($read === null || !$this->isStanding($entry, $caption, $path, $read)) {
                $settled[] = $entry;

                continue;
            }
            foreach (array_diff_key($this->rubies[$at], $known) as $below => $ruby) {
                $known[$below] = true;
                $settled[] = (new LossEntry())->node($ruby, $below);
            }
        }

        return $settled;
    }

    private function isStanding(Diagnostic $entry, Caption $caption, string $path, Caption $read): bool
    {
        if ($entry->code->value !== 'structure-unspellable') {
            return false;
        }
        $this->standing ??= $this->standingIn($caption, $path, $read);

        return isset($this->standing[(string)$entry->path]);
    }

    /**
     * @return array<string, true>
     */
    private function standingIn(Caption $caption, string $path, Caption $read): array
    {
        [$this->rubies, $this->prints, $this->counts] = [[], [], []];
        $this->withoutRubies($caption, $path);
        if ($this->prints === []) {
            return [];
        }
        $found = [];
        foreach ((new NodeWalker($read))->all() as $node) {
            if ($node instanceof InlineContent && $this->read->children($node) !== null) {
                $print = $this->print($node);
                $found[$print] = ($found[$print] ?? 0) + 1;
            }
        }

        return array_fill_keys(array_keys(array_filter(
            $this->prints,
            fn (string $print): bool => $this->counts[$print] <= ($found[$print] ?? 0),
        )), true);
    }

    /**
     * `$node` without the rubies that are written as nothing.
     */
    private function withoutRubies(Node $node, string $path): Node
    {
        $children = $this->read->children($node);
        if ($children === null) {
            return $node;
        }
        $kept = [];
        $rubies = [];
        foreach ($children as $at => $child) {
            $below = $path . '/children/' . $at;
            if ($child instanceof Ruby && $child->pairs === []) {
                $rubies[$below] = $child;

                continue;
            }
            $kept[] = $this->withoutRubies($child, $below);
            $rubies += $this->rubies[$below] ?? [];
        }
        $written = $rubies === [] ? $node : $this->read->withChildren($node, $kept);
        $this->rubies[$path] = $rubies;
        if ($node instanceof InlineContent) {
            $print = $this->print($written);
            $this->counts[$print] = ($this->counts[$print] ?? 0) + 1;
            if ($rubies !== []) {
                $this->prints[$path] = $print;
            }
        }

        return $written;
    }

    private function print(Node $node): string
    {
        return TreeEquality::fingerprint($this->arrays->subtree($node));
    }
}
