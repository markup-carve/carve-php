<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;

/**
 * The C2-I-115 run shared by the inline reader and tree-source validation.
 *
 * @internal
 */
final class ArrowRuns
{
    public function canonicalSource(?SmartPunctuationKind $kind): ?string
    {
        return match ($kind) {
            SmartPunctuationKind::RightwardsArrow => '-->',
            SmartPunctuationKind::LeftwardsArrow => '<--',
            SmartPunctuationKind::LeftRightArrow => '<-->',
            SmartPunctuationKind::RightwardsDoubleArrow => '==>',
            SmartPunctuationKind::LeftwardsDoubleArrow => '<==',
            SmartPunctuationKind::LeftRightDoubleArrow => '<==>',
            default => null,
        };
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind, int}|null
     */
    public function match(string $text, int $at, int $end): ?array
    {
        $first = $text[$at] ?? '';
        if ($first !== '<' && $first !== '-' && $first !== '=') {
            return null;
        }
        $left = $first === '<';
        $runAt = $at + ($left ? 1 : 0);
        $mark = $text[$runAt] ?? '';
        if ($mark !== '-' && $mark !== '=') {
            return null;
        }
        $count = strspn($text, $mark, $runAt, $end - $runAt);
        $right = $runAt + $count < $end && $text[$runAt + $count] === '>';
        $length = $count + ($left ? 1 : 0) + ($right ? 1 : 0);
        if ($length < 3 || (!$left && !$right)) {
            return null;
        }

        return [$this->kind($mark === '=', $left, $right), $length];
    }

    private function kind(bool $double, bool $left, bool $right): SmartPunctuationKind
    {
        if ($double) {
            return match (true) {
                $left && $right => SmartPunctuationKind::LeftRightDoubleArrow,
                $left => SmartPunctuationKind::LeftwardsDoubleArrow,
                default => SmartPunctuationKind::RightwardsDoubleArrow,
            };
        }

        return match (true) {
            $left && $right => SmartPunctuationKind::LeftRightArrow,
            $left => SmartPunctuationKind::LeftwardsArrow,
            default => SmartPunctuationKind::RightwardsArrow,
        };
    }
}
