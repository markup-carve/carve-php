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
            'fence' => ($node['groupLabel'] ?? null) === $label && $this->text($node['title'] ?? null) === $title,
            default => $title === null && $label === null,
        };
    }

    /**
     * @param DecodedValue $title The inline nodes of a fence title.
     */
    private function text(mixed $title): ?string
    {
        if (!is_array($title)) {
            return null;
        }
        $values = array_map(static fn (mixed $node): mixed => is_array($node) ? $node['value'] ?? '' : '', $title);

        return implode('', array_filter($values, is_string(...)));
    }
}
