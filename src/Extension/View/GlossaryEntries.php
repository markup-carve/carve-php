<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use SplObjectStorage;

/**
 * The glossary entries of one view: the first term of a slug takes a generated id, and the first of a key is the
 * target of its uses.
 *
 * @internal
 */
final class GlossaryEntries
{
    /**
     * @var array<string, string>
     */
    private array $targets = [];

    /**
     * @var array<string, true>
     */
    private array $slugs = [];

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Generated\DefinitionTerm, string>
     */
    private SplObjectStorage $ids;

    public function __construct(private readonly IdPool $pool)
    {
        $this->ids = new SplObjectStorage();
    }

    public function add(DefinitionTerm $term, string $slug, string $key): void
    {
        $authored = $term->attrs?->id;
        if (!isset($this->slugs[$slug])) {
            $this->slugs[$slug] = true;
            if ($authored === null) {
                $this->ids[$term] = $this->pool->fresh('gloss-' . $slug);
            }
        }
        $id = $authored ?? $this->generatedId($term);
        if ($id !== null && !isset($this->targets[$key])) {
            $this->targets[$key] = $id;
        }
    }

    public function generatedId(DefinitionTerm $term): ?string
    {
        return $this->ids->offsetExists($term) ? $this->ids[$term] : null;
    }

    /**
     * The copy of a term, which takes over the generated id of the term it copies.
     */
    public function renamed(DefinitionTerm $term, DefinitionTerm $copy): DefinitionTerm
    {
        if ($copy !== $term && $this->ids->offsetExists($term)) {
            $this->ids[$copy] = $this->ids[$term];
        }

        return $copy;
    }

    public function target(string $key): ?string
    {
        return $this->targets[$key] ?? null;
    }
}
