<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\Escape;
use function strlen;

/**
 * One index term: how it is shown (from its first use) and the ids of its uses.
 *
 * @internal
 */
final class IndexEntry
{
    /**
     * @var list<string>
     */
    public array $ids = [];

    /**
     * What the attributes of the display add to each index that shows it.
     */
    public readonly int $attributeBytes;

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    public function __construct(public readonly array $display)
    {
        $this->attributeBytes = $this->bytesOf($display);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    private function bytesOf(array $display): int
    {
        $bytes = 0;
        $policy = new AttrValuePolicy();
        $pending = $display;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node) {
                continue;
            }
            $attrs = $node instanceof Attributed ? $node->attributes() : null;
            foreach ($attrs->classes ?? [] as $class) {
                $bytes += strlen(Escape::attr($class)) + 1;
            }
            foreach ($attrs->keyValues ?? [] as [$key, $value]) {
                if (!$policy->omitsName(strtolower($key))) {
                    $bytes += strlen($key) + strlen(Escape::attr($value)) + 4;
                }
            }
            array_push($pending, ...(new NodeWalker($node))->children($node));
        }

        return $bytes;
    }
}
