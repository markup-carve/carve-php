<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Reads the members of an extension node's `props`.
 *
 * @internal
 */
final readonly class Props
{
    /**
     * @var array<string, mixed>
     */
    private array $members;

    public function __construct(?JsonValue $props)
    {
        $decoded = $props === null ? null : json_decode($props->json, true, 512, JSON_THROW_ON_ERROR);
        $this->members = is_array($decoded) ? $decoded : [];
    }

    public function string(string $key): ?string
    {
        $value = $this->members[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The entries of `refs` as the citations transform writes them, or null when it resolved none.
     *
     * @return array<\MarkupCarve\Carve\Extension\CitationRef>|null
     */
    public function citationRefs(): ?array
    {
        $refs = $this->members['refs'] ?? null;
        if (!is_array($refs)) {
            return null;
        }
        $out = [];
        foreach ($refs as $ref) {
            $ref = is_array($ref) ? $ref : [];
            $out[] = new CitationRef(
                is_string($ref['id'] ?? null) ? $ref['id'] : null,
                PlainText::str($ref['href'] ?? ''),
                PlainText::str($ref['key'] ?? ''),
                PlainText::str($ref['label'] ?? ''),
            );
        }

        return $out;
    }
}
