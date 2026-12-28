<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node;

/**
 * The keys that tell the constructs of a tree apart.
 *
 * @internal
 */
final readonly class LiveKeys
{
    /**
     * A verbatim value without what a line end or a blank line changes in it.
     */
    public function verbatim(string $kind, string $value): string
    {
        return $kind . ' ' . preg_replace('/\s+/u', '', $value);
    }

    /**
     * @param string|null $id
     * @param array<string> $classes
     * @param array<array{string, string}> $pairs
     * @param string|null $lang
     *
     * @return array<string> One key for each attribute.
     */
    public function attributes(?string $id, array $classes, array $pairs, ?string $lang): array
    {
        $names = $classes === [] ? [] : (array)preg_split('/\s+/', implode(' ', $classes));
        $keys = array_map(static fn ($class): string => '.' . $class, $names);
        if ($id !== null) {
            $keys[] = $this->verbatim('#', $id);
        }
        foreach ($pairs as [$key, $value]) {
            $keys[] = $this->verbatim($key . '=', $value);
        }
        if ($lang !== null) {
            $keys[] = ':' . $lang;
        }

        return $keys;
    }

    /**
     * @return array<string> The keys of the attributes of `$node`.
     */
    public function of(Node $node): array
    {
        $attrs = $node instanceof Attributed ? $node->attributes() : null;

        $lang = (new NodeRead())->string($node, 'lang');

        return $this->attributes($attrs?->id, $attrs->classes ?? [], $attrs->keyValues ?? [], $lang);
    }
}
