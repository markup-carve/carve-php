<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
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
            if (!is_string($id) || $id === '' || preg_match('/\s/u', $id) === 1) {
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
        $children = array_values($children);
        $paths = self::headingPaths($children);
        if (count($paths) !== count($ids)) {
            throw new ImportInputError('preserveHeadingIds gives ' . count($ids) . ' ids for ' . count($paths) . ' headings');
        }
        if ($ids === []) {
            return $children;
        }
        $generated = self::generatedIds($children);
        foreach ($paths as $index => $path) {
            $heading = &self::at($children, $path);
            $id = $ids[$index];
            $authored = $heading['attrs']['id'] ?? null;
            if ($authored === $id || ($authored === null && ($generated[$index] ?? null) === $id)) {
                unset($heading);

                continue;
            }
            $heading['attrs'] = ['id' => $id] + ($heading['attrs'] ?? []);
            unset($heading);
        }

        return $children;
    }

    /**
     * The child index path of every heading in document order.
     *
     * @param array<mixed> $children
     *
     * @return array<array<int>>
     */
    private static function headingPaths(array $children): array
    {
        $paths = [];
        $pending = [];
        for ($index = count($children) - 1; $index >= 0; $index--) {
            $pending[] = [$children[$index], [$index]];
        }
        while ($pending !== []) {
            [$node, $path] = array_pop($pending);
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'heading') {
                $paths[] = $path;
            }
            $nested = is_array($node['children'] ?? null) ? $node['children'] : [];
            for ($index = count($nested) - 1; $index >= 0; $index--) {
                $pending[] = [$nested[$index], [...$path, $index]];
            }
        }

        return $paths;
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
                if ($child instanceof Node) {
                    $pending[] = $child;
                }
            }
        }

        return $ids;
    }

    /**
     * @param array<mixed> $children
     * @param array<int> $path
     *
     * @return array<mixed>
     */
    private static function &at(array &$children, array $path): array
    {
        $node = &$children[array_shift($path)];
        foreach ($path as $index) {
            $node = &$node['children'][$index];
        }

        return $node;
    }
}
