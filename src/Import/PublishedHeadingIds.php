<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Resolve\Resolver;
use WeakMap;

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
     * @throws \MarkupCarve\Carve\CarveOptionError A value that is not a list of ids.
     *
     * @return array<string>
     */
    public static function read(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveOptionError('preserveHeadingIds', 'not a list of ids');
        }
        foreach ($value as $id) {
            // A failed match is ill-formed UTF-8, which no id may hold.
            if (!is_string($id) || $id === '' || preg_match('/\s/u', $id) !== 0) {
                throw new CarveOptionError('preserveHeadingIds', 'not a list of ids');
            }
        }

        return $value;
    }

    /**
     * Gives each imported heading its published id.
     *
     * @param array<mixed> $children The imported document children.
     * @param array<string> $ids
     * @param \MarkupCarve\Carve\Option\ImportFormat $from
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError A list whose length is not the number of headings.
     *
     * @return array<mixed>
     */
    public static function apply(array $children, array $ids, ImportFormat $from): array
    {
        $count = self::count($children);
        if ($count !== count($ids)) {
            throw new ImportInputError(
                $from,
                ImportInputReason::InvalidInput,
                'preserveHeadingIds gives ' . count($ids) . ' ids for ' . $count . ' headings',
            );
        }
        if ($ids === []) {
            return $children;
        }
        $index = 0;

        return self::assign($children, $ids, self::skipped($children, $ids), $index);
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
     * @param array<bool> $skipped
     * @param int $index The next heading's position.
     *
     * @return array<mixed>
     */
    private static function assign(array $nodes, array $ids, array $skipped, int &$index): array
    {
        foreach ($nodes as $at => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'heading') {
                $node = $skipped[$index] ? $node : self::withId($node, $ids[$index]);
                $index++;
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = self::assign($node['children'], $ids, $skipped, $index);
            }
            $nodes[$at] = $node;
        }

        return $nodes;
    }

    /**
     * @param array<mixed> $heading
     * @param string $id
     *
     * @return array<mixed>
     */
    private static function withId(array $heading, string $id): array
    {
        $attrs = is_array($heading['attrs'] ?? null) ? $heading['attrs'] : [];
        if (($attrs['id'] ?? null) === $id) {
            return $heading;
        }
        $heading['attrs'] = ['id' => $id] + $attrs;

        return $heading;
    }

    /**
     * Whether each heading, in document order, leaves its published id to the renderer (carve#7174): the source
     * written with the ids applied so far generates it.
     *
     * @param array<mixed> $children
     * @param array<string> $ids
     *
     * @return array<bool>
     */
    private static function skipped(array $children, array $ids): array
    {
        $document = ['type' => 'document', 'astVersion' => AstVersion::CURRENT, 'children' => $children];
        $json = (new TreeNumbers())->shortest(json_encode($document, JSON_THROW_ON_ERROR, DeepJson::DEPTH));
        $doc = TreeReader::read($json, []);
        $copies = self::headingsOf($doc);
        /** @var \WeakMap<\MarkupCarve\Carve\Node, string> $published */
        $published = new WeakMap();
        foreach ($copies as $i => $copy) {
            $published[$copy] = $ids[$i];
            $attrs = $copy->attrs();
            // A heading that keeps another authored id gives it up first, as the 0.1 route did.
            if ($attrs instanceof Attrs && $attrs->id !== null && $attrs->id !== $ids[$i]) {
                $attrs->id = $ids[$i];
            }
        }
        Resolver::resolvePublishedIds($doc, $published);
        $skipped = [];
        foreach ($copies as $i => $copy) {
            $attrs = $copy->attrs();
            // A heading the resolve does not number, such as one in an unused note, takes its published id as written.
            $skipped[] = !($attrs instanceof Attrs && $attrs->id !== null) && ($copy->f['generatedId'] ?? null) === $ids[$i];
        }

        return $skipped;
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function headingsOf(Node $doc): array
    {
        $headings = [];
        $pending = [$doc];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'heading') {
                $headings[] = $node;
            }
            foreach (array_reverse($node->children ?? []) as $child) {
                $pending[] = $child;
            }
        }

        return $headings;
    }
}
