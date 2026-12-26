<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-X-026: the title and the group label that the opener of a source form gives its node. The form of a leaf or an inline
 * extension holds neither.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class SourceOpener
{
    /**
     * @param array<DecodedValue> $source The array form of a source record.
     */
    public function __construct(private array $source)
    {
    }

    /**
     * Whether `$node`, the core node that the source reads as, has the group label of the record and, for a fence, its title.
     * The title of a div is inline content, which its own spelling is compared with.
     *
     * @param array<DecodedValue> $node
     */
    public function isReadAs(array $node): bool
    {
        $title = $this->source['title'] ?? null;
        $label = $this->source['groupLabel'] ?? null;

        return match ($this->source['form'] ?? null) {
            'div' => ($node['groupLabel'] ?? null) === $label && ($title === null) === (($node['title'] ?? null) === null),
            'fence' => ($node['groupLabel'] ?? null) === $label && $this->fenceTitle($node) === $title,
            default => $title === null && $label === null,
        };
    }

    /**
     * The title of a code block, whose inline nodes are text (C2-B-120). Null without a title.
     *
     * @param array<DecodedValue> $node
     */
    private function fenceTitle(array $node): ?string
    {
        $title = $node['title'] ?? null;
        if (!is_array($title)) {
            return null;
        }
        $text = '';
        foreach ($title as $part) {
            $value = is_array($part) ? $part['value'] ?? null : null;
            if (!is_string($value)) {
                return null;
            }
            $text .= $value;
        }

        return $text;
    }
}
