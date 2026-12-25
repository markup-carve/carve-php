<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * Rewrites local fragments to the one heading id they match without regard to case, and sets each heading's
 * `generatedId` when the check resolved the tree.
 *
 * @internal
 */
final class HeadingFragmentRewrite
{
    /**
     * The resolved `generatedId` of each heading, in the pre-order the walk visits them.
     *
     * @var array<string|null>
     */
    private array $generated = [];

    private int $heading = 0;

    /**
     * @param array<string, string> $definitions The local destination of each link definition by its key.
     * @param array<string, true> $ids
     * @param array<string, string|null> $aliases
     * @param string|null $tree The imported document as tree JSON, when the check resolves it.
     * @param list<string>|null $generated Heading ids already known from a plain tree.
     */
    public function __construct(
        private readonly array $definitions,
        private readonly array $ids,
        private readonly array $aliases,
        ?string $tree = null,
        ?array $generated = null,
    ) {
        if ($generated !== null) {
            $this->generated = $generated;

            return;
        }
        $doc = $tree === null ? null : TreeDecoder::json($tree);
        if ($doc === null) {
            return;
        }
        Resolver::resolve($doc, null, Options::from([], ['parse', 'resolve']));
        $pending = [$doc];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'heading') {
                $id = $node->f['generatedId'] ?? null;
                $this->generated[] = is_string($id) ? $id : null;
            }
            array_push($pending, ...array_reverse($node->children ?? []));
        }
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
            $id = $type === 'heading' ? $this->generated[$this->heading++] ?? null : null;
            if ($id !== null) {
                $node['generatedId'] = $id;
            }
            $field = $type === 'image' ? 'src' : 'href';
            $href = $node[$field] ?? null;
            $use = $type !== 'link_reference_definition' && isset($node['key']);
            $replacement = is_string($href) && $this->rewrites($node, $href) ? $this->replacement($href) : null;
            if ($replacement !== null) {
                $node[$field] = '#' . $replacement;
            }
            // A reference use follows its definition, which reports the destination.
            if ($replacement !== null && !$use) {
                $diagnostics[] = new Diagnostic(
                    new RecordCode(
                        'link-fragment-case-rewritten',
                    ),
                    Severity::Hint,
                    Channel::Parse,
                    'Rewrote link fragment ' . rawurldecode($href) . ' to #' . $replacement
                        . ', the one heading id it matches without regard to case.',
                    $nodePath,
                );
            }
            if (is_array($node['children'] ?? null)) {
                $this->walk($node['children'], $nodePath . '/children', $diagnostics);
            }
        }
        unset($node);
    }

    /**
     * Whether a node spells a destination of its own, or is a use of a definition with this destination.
     *
     * @param array<mixed> $node
     * @param string $href
     */
    private function rewrites(array $node, string $href): bool
    {
        $type = $node['type'] ?? null;
        $key = $node['key'] ?? null;
        if ($type === 'link_reference_definition' || ($type === 'link' && $key === null)) {
            return true;
        }

        return ($type === 'link' || $type === 'image') && is_string($key) && ($this->definitions[$key] ?? null) === $href;
    }

    private function replacement(string $href): ?string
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
        $replacement = $this->aliases[function_exists('mb_strtolower') ? mb_strtolower($fragment, 'UTF-8') : strtolower($fragment)] ?? null;

        return $replacement !== $fragment ? $replacement : null;
    }
}
