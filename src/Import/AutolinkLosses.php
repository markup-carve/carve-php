<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use Throwable;

/**
 * Check the local angle spelling of imported autolinks without reparsing the whole imported document.
 *
 * @phpstan-type ImportNode array<array-key, mixed>
 *
 * @internal
 */
final class AutolinkLosses
{
    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses = [];

    public function __construct(private readonly bool $active)
    {
    }

    /**
     * @phpstan-param ImportNode $document
     *
     * @param array $document
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function find(array $document): array
    {
        if ($this->active) {
            $this->visit($document, '');
        }

        return $this->losses;
    }

    /**
     * @phpstan-param ImportNode $node
     *
     * @param array $node
     * @param string $path
     */
    private function visit(array $node, string $path): void
    {
        if (($node['type'] ?? null) === 'autolink' && !$this->spellable($node)) {
            $this->losses[] = new Diagnostic(
                'structure-unspellable',
                'warning',
                'render-loss',
                'Carve source cannot spell an autolink node here',
                $path,
            );
        }
        foreach ($node as $field => $value) {
            if (!is_array($value)) {
                continue;
            }
            $at = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$field);
            if (isset($value['type'])) {
                $this->visit($value, $at);
            } else {
                foreach ($value as $index => $child) {
                    if (is_array($child) && isset($child['type'])) {
                        $this->visit($child, $at . '/' . $index);
                    }
                }
            }
        }
    }

    /**
     * @phpstan-param ImportNode $node
     *
     * @param array $node
     */
    private function spellable(array $node): bool
    {
        $href = $node['href'] ?? null;
        if (!is_string($href)) {
            return false;
        }
        // An angle autolink needs a URL scheme or an email address; a relative target has neither.
        if (!str_contains($href, ':') && !str_contains($href, '@')) {
            return false;
        }
        $text = $node['text'] ?? null;
        $body = is_string($text) && str_starts_with($href, 'mailto:') ? substr($href, 7) : $href;
        try {
            $read = Carve::parse('<' . $body . '>')->children[0]->children[0] ?? null;
        } catch (Throwable) {
            return false;
        }

        return $read?->type === 'autolink' && ($read->f['href'] ?? null) === $href
            && ($read->f['text'] ?? null) === $text;
    }
}
