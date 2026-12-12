<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;

/**
 * @internal
 */
final class CanonicalArrows
{
    public static function mayNeedFormat(string $source): bool
    {
        return str_contains($source, '<->') || str_contains($source, '<--') || str_contains($source, '<==')
            || str_contains($source, '<=>')
            || str_contains($source, '--->') || str_contains($source, '===>');
    }

    public static function source(?SmartPunctuationKind $kind, string $authored): string
    {
        return match ($kind) {
            SmartPunctuationKind::RightwardsArrow => '-->',
            SmartPunctuationKind::LeftwardsArrow => '<--',
            SmartPunctuationKind::LeftRightArrow => '<-->',
            SmartPunctuationKind::RightwardsDoubleArrow => '==>',
            SmartPunctuationKind::LeftwardsDoubleArrow => '<==',
            SmartPunctuationKind::LeftRightDoubleArrow => '<==>',
            default => $authored,
        };
    }

    public static function document(Document $document): Document
    {
        return (new ChildListRewriter((new self())->nodes(...)))->document($document);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $nodes, ChildSlot $slot): array
    {
        foreach ($nodes as $index => $node) {
            if (!$node instanceof SmartPunctuation) {
                continue;
            }
            $source = self::source($node->kind, $node->source);
            if ($source !== $node->source) {
                $nodes[$index] = $node->withSource($source);
            }
        }

        return $nodes;
    }
}
