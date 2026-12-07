<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * One resolved entry of a citation's `props.refs`, as the citations transform writes it.
 *
 * @internal
 */
final readonly class CitationRef
{
    public function __construct(public ?string $id, public string $href, public string $key, public string $label)
    {
    }

    /**
     * The entries of `props.refs`, or null when the transform resolved none.
     *
     * @return array<\MarkupCarve\Carve\Extension\CitationRef>|null
     */
    public static function listOf(?JsonValue $props): ?array
    {
        $decoded = $props === null ? null : json_decode($props->json, true, 512, JSON_THROW_ON_ERROR);
        $refs = is_array($decoded) ? $decoded['refs'] ?? null : null;
        if (!is_array($refs)) {
            return null;
        }
        $out = [];
        foreach ($refs as $ref) {
            $ref = is_array($ref) ? $ref : [];
            $out[] = new self(
                is_string($ref['id'] ?? null) ? $ref['id'] : null,
                PlainText::str($ref['href'] ?? ''),
                PlainText::str($ref['key'] ?? ''),
                PlainText::str($ref['label'] ?? ''),
            );
        }

        return $out;
    }
}
