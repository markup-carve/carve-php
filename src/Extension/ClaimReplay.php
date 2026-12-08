<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;

/**
 * The transform calls of a typed claim pass that fell back, for the engine claim pass that takes over, so no host
 * transform runs twice (carve-php#6861). The engine pass gets the recorded result of each claim the typed pass offered
 * the same transform; calls of one claim replay in their order. The two passes visit nested claims in different
 * orders (the typed pass offers a list's items before their children), so records are matched by claim, not by turn.
 *
 * @internal
 */
final class ClaimReplay
{
    /**
     * The replay for the next engine claim pass, which takes it, so a pass a host callback starts does not read it.
     * The caller that sets it clears it when its engine call returns.
     */
    public static ?self $pending = null;

    /**
     * @var array<string, array<int, \MarkupCarve\Carve\Extension\ClaimRecord>> The records not yet replayed, by claim.
     */
    private array $byClaim = [];

    /**
     * @param array<int, \MarkupCarve\Carve\Extension\ClaimRecord> $records In call order.
     */
    public function __construct(array $records)
    {
        foreach ($records as $record) {
            $this->byClaim[$this->key($record->transform, $record->claim)][] = $record;
        }
    }

    /**
     * The first recorded call of this transform with this claim not replayed yet, or null for a call to make.
     */
    public function next(ClaimTransform $transform, Claim $claim): ?ClaimRecord
    {
        $key = $this->key($transform, $claim);
        if (!isset($this->byClaim[$key])) {
            return null;
        }
        $record = array_shift($this->byClaim[$key]);
        if ($this->byClaim[$key] === []) {
            unset($this->byClaim[$key]);
        }

        return $record;
    }

    /**
     * The transform and what it reads of the claim: the form, name and source record, and the attributes of the
     * claimed node, which tell apart two claims of the same body.
     */
    private function key(ClaimTransform $transform, Claim $claim): string
    {
        $node = $claim->typedNode();
        $attrs = $node instanceof Div || $node instanceof CodeBlock || $node instanceof InlineExtension || $node instanceof LeafExtension
            ? $node->attrs : null;

        return spl_object_id($transform) . "\0" . serialize([$claim->form, $claim->name, $claim->source, $attrs]);
    }
}
