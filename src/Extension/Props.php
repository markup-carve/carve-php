<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Resolve\PlainText;
use stdClass;
use function is_array;
use function is_string;

/**
 * Reads the members of an extension node's `props`.
 *
 * @internal
 */
final readonly class Props
{
    /**
     * @var array<int|string, mixed> A numeric member name reads as an int key.
     */
    private array $members;

    public function __construct(?JsonValue $props)
    {
        $decoded = $props === null ? null : DeepJson::decode($props->json);
        $this->members = $decoded instanceof stdClass ? get_object_vars($decoded) : [];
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
            $ref = $ref instanceof stdClass ? get_object_vars($ref) : [];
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
