<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ReversiblePatch;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Node;
use stdClass;

/**
 * Trees for the reversible patch tests: a parsed source, edited as its decoded `encodeTree` JSON.
 */
final class TreeFixture
{
    /**
     * @param string $source
     * @param (\Closure(\stdClass): void)|null $edit
     * @param array<string, mixed> $options
     */
    public static function tree(string $source, ?Closure $edit = null, array $options = []): Node
    {
        return self::edited(Carve::parse($source), $edit, $options);
    }

    /**
     * @param \MarkupCarve\Carve\Node $tree
     * @param (\Closure(\stdClass): void)|null $edit
     * @param array<string, mixed> $options
     */
    public static function edited(Node $tree, ?Closure $edit = null, array $options = []): Node
    {
        $json = json_decode(Carve::encodeTree($tree), false, 512, JSON_THROW_ON_ERROR);
        assert($json instanceof stdClass);
        if ($edit !== null) {
            $edit($json);
        }

        return Carve::decodeTree((string)json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $options);
    }

    /**
     * The tree of `$source` with a `carve.identity` declaration and the host id `p<index>` on each top-level block.
     *
     * @param string $source
     * @param string $version
     */
    public static function identified(string $source, string $version = '1'): Node
    {
        return self::tree($source, static function (stdClass $tree) use ($version): void {
            $tree->extensions = [(object)['name' => 'carve.identity', 'version' => $version, 'required' => false, 'slots' => []]];
            foreach ($tree->children as $index => $node) {
                $node->data = (object)['carve.identity' => (object)['id' => 'p' . $index]];
            }
        });
    }

    public static function same(Node $a, Node $b): bool
    {
        return Carve::encodeTree($a) === Carve::encodeTree($b);
    }

    /**
     * @return array<array<string, string>>
     */
    public static function summary(Node $before, Node $after): array
    {
        return array_map(static fn ($change): array => $change->toArray(), Carve::summarizeTreeChanges($before, $after));
    }
}
