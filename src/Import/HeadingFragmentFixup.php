<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\Hub\NoteKeys;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\GfmAnchors;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * The heading fragments of a single-file GFM import.
 *
 * @internal
 */
final class HeadingFragmentFixup
{
    /**
     * The last step of a GFM import that needs ids and paths: both are those of the finished tree.
     *
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Import\AuthoredFragments $authored Takes the destinations that change.
     *
     * @return array<mixed>
     */
    public static function apply(
        array $children,
        ImportFormat $format,
        array &$diagnostics,
        AuthoredFragments $authored = new AuthoredFragments(),
    ): array {
        if ($format !== ImportFormat::Gfm) {
            return $children;
        }
        $hasHeading = false;
        $hasFragment = false;
        $definitions = [];
        $simple = self::simpleHeading($children, $hasHeading, $hasFragment, $definitions);
        if ($hasFragment) {
            // carve-js resolves the tree for the check, which leaves the number on each note reference.
            NoteKeys::numberReferences($children);
        }
        if (!$hasHeading || !$hasFragment) {
            return $children;
        }
        if ($simple !== null) {
            $id = Slug::of($simple, HeadingIds::KeepCase);
            $github = new GfmAnchors();
            $anchor = $github->normal($github->of($simple));
            $anchors = $anchor === '' ? [] : [$anchor => $id];
            $targets = new FragmentTargets([$id => true], [self::lower($id) => $id], $anchors);
            $rewrite = new HeadingFragmentRewrite($definitions, $targets, authored: $authored);
        } else {
            $document = ['type' => 'document', 'astVersion' => AstVersion::CURRENT, 'children' => $children];
            $read = $document;
            $typed = TypedTree::consumeArray($read);
            $plainTargets = (new PlainHeadingTargets())->of($typed);
            if ($plainTargets !== null) {
                [$ids, $aliases, $generated] = $plainTargets;
            } else {
                [$ids, $aliases] = HeadingTargets::fromHtml(Carve::render($typed, new Options(rawHtml: true)));
                // carve-js resolves the tree for this check, which leaves each heading's `generatedId` on the imported tree.
                $tree = (new TreeNumbers())->shortest(json_encode(
                    $document,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                    DeepJson::DEPTH,
                ));
                $generated = $tree === false ? [] : (new ResolvedHeadingIds())->of($tree);
                // Raw HTML such as an open comment can hide a heading of the tree from the rendered page.
                foreach (array_filter($generated, static fn (?string $id): bool => $id !== null && !isset($ids[$id])) as $id) {
                    $ids[$id] = true;
                    if (preg_match('/-(?:[2-9]|[1-9]\d+)$/D', $id) !== 1) {
                        $key = self::lower($id);
                        $aliases[$key] = array_key_exists($key, $aliases) && $aliases[$key] !== $id ? null : $id;
                    }
                }
            }
            $anchors = (new HeadingAnchors($typed, $generated))->ids();
            $targets = new FragmentTargets($ids, $aliases, $anchors, $plainTargets === null ? static fn (): Document => $typed : null);
            $rewrite = new HeadingFragmentRewrite($definitions, $targets, $generated, $authored);
        }
        $rewrite->walk($children, '/children', $diagnostics);

        return $children;
    }

    /**
     * The text of a plain single heading, which has no competing generated or raw target: its slug needs no render pass.
     *
     * @param array<mixed> $nodes
     * @param bool $hasHeading
     * @param bool $hasFragment
     * @param array<string, string> $definitions
     */
    private static function simpleHeading(array $nodes, bool &$hasHeading, bool &$hasFragment, array &$definitions): ?string
    {
        $plain = null;
        $complex = false;
        $pending = $nodes;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!is_array($node)) {
                $complex = true;

                continue;
            }
            $type = $node['type'] ?? null;
            if (is_string($node['href'] ?? null) && str_starts_with($node['href'], '#')) {
                $hasFragment = true;
                if ($type === 'link_reference_definition' && is_string($node['key'] ?? null)) {
                    $definitions[$node['key']] = $node['href'];
                }
            }
            $complex = $complex || !in_array($type, ['heading', 'paragraph', 'link', 'text'], true)
                || isset($node['attrs']);
            $children = $node['children'] ?? [];
            if (!is_array($children)) {
                $complex = true;
                $children = [];
            }
            if ($type === 'heading') {
                $hasHeading = true;
                if ($plain !== null) {
                    $complex = true;
                }
                $plain = self::plainHeading($children);
                if ($plain === null) {
                    $complex = true;
                }
            }
            foreach ($children as $child) {
                $pending[] = $child;
            }
        }

        return $complex ? null : $plain;
    }

    /**
     * @param array<mixed> $children
     */
    private static function plainHeading(array $children): ?string
    {
        $out = '';
        foreach ($children as $child) {
            if (!is_array($child) || ($child['type'] ?? null) !== 'text' || !is_string($child['value'] ?? null)) {
                return null;
            }
            $out .= $child['value'];
        }

        return $out;
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
