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
     * The field that holds the destination, by node type.
     *
     * @var array<string, string>
     */
    private const DESTINATIONS = ['link' => 'href', 'image' => 'src', 'link_reference_definition' => 'href'];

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
                $node[$field] = '#' . $replacement;
            }
            // A reference use follows its definition, which reports the destination.
            if ($replacement !== null && $own) {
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
