<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * carve#7116: restores the 0.1 `preserveHeadingIds` route of the Markdown importer (carve-js
 * `import/src/published-heading-ids.ts`). The caller gives one id per heading in document order, and each id the
 * renderer would not generate anyway becomes the heading's authored id (C2-H-022, C2-H-024).
 *
 * @internal
 */
final class PublishedHeadingIds
{
    /**
     * @param mixed $value The caller's option value.
     *
     * @throws \MarkupCarve\Carve\OptionError A value that is not a list of ids.
     *
     * @return array<string>
     */
    public static function read(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new OptionError('option preserveHeadingIds: not a list of ids');
        }
        foreach ($value as $id) {
            // A failed match is ill-formed UTF-8, which no id may hold.
            if (!is_string($id) || $id === '' || preg_match('/\s/u', $id) !== 0) {
                throw new OptionError('option preserveHeadingIds: not a list of ids');
            }
        }

        return $value;
    }

    /**
     * Gives each imported heading its published id.
     *
     * @param array<mixed> $children The imported document children.
     * @param array<string> $ids
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError A list whose length is not the number of headings.
     *
     * @return array<mixed>
     */
    public static function apply(array $children, array $ids): array
    {
        $count = self::count($children);
        if ($count !== count($ids)) {
            throw new ImportInputError('preserveHeadingIds gives ' . count($ids) . ' ids for ' . $count . ' headings');
        }
        if ($ids === []) {
            return $children;
        }
        $index = 0;

        return self::assign($children, $ids, self::generatedIds($children), $index);
    }

    /**
     * @param array<mixed> $nodes
     */
    private static function count(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $count += ($node['type'] ?? null) === 'heading' ? 1 : 0;
            if (is_array($node['children'] ?? null)) {
                $count += self::count($node['children']);
            }
        }

        return $count;
    }

    /**
     * Walks the nodes in document order, as `count()` and `generatedIds()` do; a tree is no deeper than C2-A-171 allows.
     *
     * @param array<mixed> $nodes
     * @param array<string> $ids
     * @param array<string|null> $generated
     * @param int $index The next heading's position.
     *
     * @return array<mixed>
     */
    private static function assign(array $nodes, array $ids, array $generated, int &$index): array
    {
        foreach ($nodes as $at => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'heading') {
                $node = self::withId($node, $ids[$index], $generated[$index] ?? null);
                $index++;
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = self::assign($node['children'], $ids, $generated, $index);
            }
            $nodes[$at] = $node;
        }

        return $nodes;
    }

    /**
     * @param array<mixed> $heading
     * @param string $id
     * @param string|null $generated
     *
     * @return array<mixed>
     */
    private static function withId(array $heading, string $id, ?string $generated): array
    {
        $attrs = is_array($heading['attrs'] ?? null) ? $heading['attrs'] : [];
        $authored = $attrs['id'] ?? null;
        if ($authored === $id || ($authored === null && $generated === $id)) {
            return $heading;
        }
        $heading['attrs'] = ['id' => $id] + $attrs;

        return $heading;
    }

    /**
     * The generated id of each heading in document order, as the renderer resolves the tree.
     *
     * @param array<mixed> $children
     *
     * @return array<string|null>
     */
    private static function generatedIds(array $children): array
    {
        $json = json_encode(['type' => 'document', 'astVersion' => '2.0', 'children' => $children], JSON_THROW_ON_ERROR);
        $doc = TreeReader::read($json, []);
        Resolver::resolve($doc, null, Options::from([]));
        $ids = [];
        $pending = [$doc];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'heading') {
                $generated = $node->f['generatedId'] ?? null;
                $ids[] = is_string($generated) ? $generated : null;
            }
            foreach (array_reverse($node->children ?? []) as $child) {
                $pending[] = $child;
            }
        }

        return $ids;
    }
}
