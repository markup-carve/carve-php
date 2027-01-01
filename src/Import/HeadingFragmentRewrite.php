<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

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
     * @param \MarkupCarve\Carve\Import\FragmentTargets $targets
     * @param array<string|null> $generated The `generatedId` of each heading in tree order, where the check resolved it.
     */
    public function __construct(
        private readonly array $definitions,
        private readonly FragmentTargets $targets,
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
                [$target, $isAlias] = $replacement;
                $node[$field] = '#' . self::encoded($target);
            }
            // A reference use follows its definition, which reports the destination.
            if ($replacement !== null && $own) {
                $diagnostics[] = self::diagnostic(substr(rawurldecode($href), 1), $target, $isAlias, $nodePath);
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
     * The id of the heading a destination names without being its id, and whether it matches in another case; null where
     * it stays.
     *
     * @return array{string, bool}|null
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
        $id = preg_match('//u', $fragment) === 1 ? $this->targets->resolve($fragment) : null;
        if ($id === null || $id === $fragment) {
            return null;
        }

        return [$id, $id === $this->targets->alias($fragment)];
    }

    /**
     * @param string $fragment The decoded fragment.
     * @param string $id
     * @param bool $isAlias Whether the id matches the fragment in another case.
     * @param string $path
     */
    public static function diagnostic(string $fragment, string $id, bool $isAlias, string $path): Diagnostic
    {
        $reason = $isAlias ? 'the one heading id it matches without regard to case' : 'the id of the heading with that GitHub anchor';

        return new Diagnostic(
            new RecordCode('link-fragment-case-rewritten'),
            Severity::Hint,
            Channel::Parse,
            'Rewrote link fragment #' . $fragment . ' to #' . self::encoded($id) . ', ' . $reason . '.',
            $path,
        );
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
