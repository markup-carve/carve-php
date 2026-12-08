<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Node;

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
     * The recorded call of this transform with this claim, or null for a call to make. The claimed node must carry
     * the same attributes, and where both passes read source positions, sit at the same position; otherwise the first
     * record not replayed yet matches.
     */
    public function next(ClaimTransform $transform, Claim $claim): ?ClaimRecord
    {
        if ($this->byClaim === []) {
            return null;
        }
        $key = $this->key($transform, $claim);
        if (!isset($this->byClaim[$key])) {
            return null;
        }
        // Read only when a record could match: the engine builds the readonly node for it.
        $node = $this->claimed($claim->typedNode());
        foreach ($this->byClaim[$key] as $index => $record) {
            if ($this->sameClaim($node, $this->claimed($record->claim->typedNode()))) {
                unset($this->byClaim[$key][$index]);
                if ($this->byClaim[$key] === []) {
                    unset($this->byClaim[$key]);
                }

                return $record;
            }
        }

        return null;
    }

    /**
     * The transform and the claim's form, name and source record.
     */
    private function key(ClaimTransform $transform, Claim $claim): string
    {
        return spl_object_id($transform) . "\0" . serialize([$claim->form->value, $claim->name, $claim->source->toArray()]);
    }

    /**
     * The attributes tell apart two claims of the same body; the position, where both have one, two equal claims.
     */
    private function sameClaim(
        Div|CodeBlock|InlineExtension|LeafExtension|null $node,
        Div|CodeBlock|InlineExtension|LeafExtension|null $recorded,
    ): bool {
        if ($node?->attrs != $recorded?->attrs) {
            return false;
        }
        $at = $node?->pos?->startOffset;
        $was = $recorded?->pos?->startOffset;

        return $at === null || $was === null || $at === $was;
    }

    private function claimed(Node $node): Div|CodeBlock|InlineExtension|LeafExtension|null
    {
        return $node instanceof Div || $node instanceof CodeBlock || $node instanceof InlineExtension || $node instanceof LeafExtension
            ? $node : null;
    }
}
