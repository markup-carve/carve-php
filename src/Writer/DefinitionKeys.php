<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;

/**
 * The abbreviation expansions (C2-I-098) and link reference keys (C2-W-094) a block list defines.
 *
 * @internal
 */
final class DefinitionKeys
{
    /**
     * @var array<string, string>
     */
    private array $abbreviations = [];

    /**
     * @var array<string, true>
     */
    private array $labels = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * The expansion of each abbreviation key, the first definition winning, and the link reference keys.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array{array<string, string>, array<string, true>}
     */
    public function of(array $nodes): array
    {
        $this->abbreviations = [];
        $this->labels = [];
        $this->collect($nodes);

        return [$this->abbreviations, $this->labels];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function collect(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof AbbreviationDef) {
                $this->abbreviations[$node->key] ??= $node->expansion;
            } elseif ($node instanceof LinkReferenceDefinition) {
                $this->labels[$node->key] = true;
            }
            $this->collect($this->read->childList($node));
        }
    }
}
