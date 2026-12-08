<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * The single-file form of the directory importer's unique heading-fragment case repair.
 *
 * @internal
 */
final class HeadingFragmentFixup
{
    /**
     * @param array<mixed> $children
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<mixed>
     */
    public static function apply(array $children, array &$diagnostics): array
    {
        $hasHeading = false;
        $hasFragment = false;
        $simple = self::simpleHeading($children, $hasHeading, $hasFragment);
        if (!$hasHeading || !$hasFragment) {
            return $children;
        }
        if ($simple !== null) {
            $ids = [$simple => true];
            $aliases = [self::lower($simple) => $simple];
        } else {
            $document = ['type' => 'document', 'astVersion' => AstVersion::CURRENT, 'children' => $children];
            $html = Engine::render($document, ['rawHtml' => true]);
            [$ids, $aliases] = HeadingTargets::fromHtml($html);
            $children = self::withGeneratedIds($document);
        }
        self::rewrite($children, '/children', $ids, $aliases, $diagnostics);

        return $children;
    }

    /**
     * carve-js resolves the tree for this check, which leaves each heading's `generatedId` on the imported tree.
     *
     * @param array<string, mixed> $document
     *
     * @return array<mixed>
     */
    private static function withGeneratedIds(array $document): array
    {
        $doc = TreeDecoder::fromArray($document);
        if ($doc === null) {
            return $document['children'];
        }
        Resolver::resolve($doc, null, Options::from([], ['parse', 'resolve']));
        $children = $document['children'];
        self::copyGeneratedIds($children, $doc->children ?? []);

        return $children;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<\MarkupCarve\Carve\Node> $resolved The same nodes, decoded and resolved.
     */
    private static function copyGeneratedIds(array &$nodes, array $resolved): void
    {
        foreach ($nodes as $index => &$node) {
            $twin = $resolved[$index] ?? null;
            if (!is_array($node) || $twin === null || ($node['type'] ?? null) !== $twin->type) {
                continue;
            }
            $id = $twin->f['generatedId'] ?? null;
            if ($node['type'] === 'heading' && is_string($id)) {
                $node['generatedId'] = $id;
            }
            if (is_array($node['children'] ?? null)) {
                self::copyGeneratedIds($node['children'], $twin->children ?? []);
            }
        }
        unset($node);
    }

    /**
     * A plain single heading has no competing generated or raw target. Its slug needs no render pass.
     *
     * @param array<mixed> $nodes
     * @param bool $hasHeading
     * @param bool $hasFragment
     */
    private static function simpleHeading(array $nodes, bool &$hasHeading, bool &$hasFragment): ?string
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
            if ($type === 'link' && is_string($node['href'] ?? null) && str_starts_with($node['href'], '#')) {
                $hasFragment = true;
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

        return $plain === null || $complex ? null : Slug::of($plain, HeadingIds::KeepCase);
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

    /**
     * @param array<mixed> $nodes
     * @param string $path
     * @param array<string, true> $ids
     * @param array<string, string|null> $aliases
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function rewrite(array &$nodes, string $path, array $ids, array $aliases, array &$diagnostics): void
    {
        foreach ($nodes as $index => &$node) {
            if (!is_array($node)) {
                continue;
            }
            $nodePath = $path . '/' . $index;
            $href = $node['href'] ?? null;
            if (($node['type'] ?? null) === 'link' && is_string($href) && str_starts_with($href, '#')) {
                $raw = substr($href, 1);
                if (preg_match('/%(?![0-9A-Fa-f]{2})/', $raw) === 1) {
                    continue;
                }
                $fragment = rawurldecode($raw);
                if (preg_match('//u', $fragment) !== 1) {
                    continue;
                }
                $replacement = $ids[$fragment] ?? false ? null : ($aliases[self::lower($fragment)] ?? null);
                if (is_string($replacement) && $replacement !== $fragment) {
                    $node['href'] = '#' . $replacement;
                    $diagnostics[] = new Diagnostic(
                        'link-fragment-case-rewritten',
                        Severity::Hint,
                        Channel::Parse,
                        'Rewrote link fragment #' . $fragment . ' to #' . $replacement
                            . ', the one heading id it matches without regard to case.',
                        $nodePath,
                    );
                }
            }
            if (is_array($node['children'] ?? null)) {
                self::rewrite($node['children'], $nodePath . '/children', $ids, $aliases, $diagnostics);
            }
        }
        unset($node);
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
