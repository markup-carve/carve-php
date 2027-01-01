<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Resolve\GfmAnchors;

/**
 * Rewrites local fragments to the id of the heading they name by its GitHub anchor or in another case, and sets each
 * heading's `generatedId` when the check resolved the tree.
 *
 * @internal
 */
final class HeadingFragmentRewrite
{
    /**
     * The field that holds the destination, by node type.
     *
     * @var array<string, string>
     */
    private const DESTINATIONS = ['link' => 'href', 'image' => 'src', 'link_reference_definition' => 'href'];

    private int $heading = 0;

    /**
     * @param array<string, string> $definitions The local destination of each link definition by its key.
     * @param array<string, true> $ids
     * @param array<string, string|null> $aliases The one id by its lower case; null where several differ in case only,
     *     which stay as written (carve#3323).
     * @param array<string, string> $anchors The heading ids by GitHub anchor (carve#8811).
     * @param array<string|null> $generated The `generatedId` of each heading in tree order, where the check resolved it.
     */
    public function __construct(
        private readonly array $definitions,
        private readonly array $ids,
        private readonly array $aliases,
        private readonly array $anchors,
        private readonly array $generated = [],
    ) {
    }

    /**
     * @param array<mixed> $nodes
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function walk(array &$nodes, string $path, array &$diagnostics): void
    {
        foreach ($nodes as $index => &$node) {
            if (!is_array($node)) {
                continue;
            }
            $nodePath = $path . '/' . $index;
            $type = $node['type'] ?? null;
            $id = $type === 'heading' ? $this->nextId() : null;
            if ($id !== null) {
                $node['generatedId'] = $id;
            }
            $field = is_string($type) ? self::DESTINATIONS[$type] ?? '' : '';
            $href = $node[$field] ?? null;
            $key = $node['key'] ?? null;
            $own = $type === 'link_reference_definition' || ($key === null && $field === 'href');
            $replacement = is_string($href) && ($own || is_string($key) && $this->follows($key, $href)) ? $this->replacement($href) : null;
            if ($replacement !== null) {
                [$target, $reason] = $replacement;
                $node[$field] = '#' . $target;
            }
            // A reference use follows its definition, which reports the destination.
            if ($replacement !== null && $own) {
                $diagnostics[] = new Diagnostic(
                    new RecordCode(
                        'link-fragment-case-rewritten',
                    ),
                    Severity::Hint,
                    Channel::Parse,
                    'Rewrote link fragment ' . rawurldecode($href) . ' to #' . $target . ', ' . $reason . '.',
                    $nodePath,
                );
            }
            if (is_array($node['children'] ?? null)) {
                $this->walk($node['children'], $nodePath . '/children', $diagnostics);
            }
        }
        unset($node);
    }

    private function nextId(): ?string
    {
        return $this->generated[$this->heading++] ?? null;
    }

    /**
     * Whether a reference use still has the destination of its definition.
     */
    private function follows(string $key, string $href): bool
    {
        return isset($this->definitions[$key]) && $this->definitions[$key] === $href;
    }

    /**
     * The id of the heading a destination names without being its id, and why; null where it stays.
     *
     * @return array{string, string}|null
     */
    private function replacement(string $href): ?array
    {
        if (!str_starts_with($href, '#')) {
            return null;
        }
        $raw = substr($href, 1);
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $raw) === 1) {
            return null;
        }
        $fragment = rawurldecode($raw);
        if (preg_match('//u', $fragment) !== 1 || isset($this->ids[$fragment])) {
            return null;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($fragment, 'UTF-8') : strtolower($fragment);
        $alias = $this->aliases[$key] ?? null;
        if ($alias === null && array_key_exists($key, $this->aliases)) {
            return null;
        }
        $id = $this->anchors[(new GfmAnchors())->normal($fragment)] ?? $alias;
        if ($id === null || $id === $fragment) {
            return null;
        }

        $reason = $id === $alias ? 'the one heading id it matches without regard to case' : 'the id of the heading with that GitHub anchor';

        return [self::encoded($id), $reason];
    }

    /**
     * An id as a destination writes it: printable non-ASCII stays, the rest is percent-encoded as in carve-js.
     */
    public static function encoded(string $id): string
    {
        if (preg_match('/[^A-Za-z0-9_-]/', $id) !== 1) {
            return $id;
        }
        preg_match_all('/[^A-Za-z0-9\-_.!~*\'()\x{80}-\x{10FFFF}]|[\p{Z}\p{Cc}]/u', $id, $matches);

        return strtr($id, array_combine($matches[0], array_map(rawurlencode(...), $matches[0])));
    }
}
