<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Writer\Kinds;

/**
 * Check the local angle spelling of imported autolinks without reparsing the whole imported document.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * @param array<array-key, DecodedValue> $document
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
     * @param array<array-key, DecodedValue> $node
     * @param string $path
     */
    private function visit(array $node, string $path): void
    {
        if (Kinds::name($node) === 'autolink' && !$this->spellable($node)) {
            $this->losses[] = new Diagnostic(
                new RecordCode(
                    'structure-unspellable',
                ),
                Severity::Warning,
                Channel::RenderLoss,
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
     * @param array<array-key, DecodedValue> $node
     */
    private function spellable(array $node): bool
    {
        $href = $node['href'] ?? null;
        if (!is_string($href)) {
            return false;
        }
        $text = $node['text'] ?? null;
        if (is_string($text) && str_starts_with($href, 'mailto:')) {
            return Scanner::isEmail(substr($href, 7));
        }

        return Scanner::isUrl($href);
    }
}
