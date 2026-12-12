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
        if ($count < 2 || $count > 3 || (!$left && !$right)) {
            return null;
        }

        return [$this->kind($mark === '=', $left, $right, $count === 3), $length];
    }

    public function literalLength(string $text, int $at, int $end): int
    {
        $left = ($text[$at] ?? '') === '<';
        $runAt = $at + ($left ? 1 : 0);
        $mark = $text[$runAt] ?? '';
        if ($mark !== '-' && $mark !== '=') {
            return 0;
        }
        $count = strspn($text, $mark, $runAt, $end - $runAt);
        $right = $runAt + $count < $end && $text[$runAt + $count] === '>';
        if ((!$left && !$right) || ($count <= 3 && !($count === 1 && $left && $right))) {
            return 0;
        }
        if ($count === 1 && $left && $right) {
            return 2;
        }

        return $count + ($left ? 1 : 0) + ($right ? 1 : 0);
    }

    private function kind(bool $double, bool $left, bool $right, bool $long): SmartPunctuationKind
    {
        if ($double) {
            return match (true) {
                $left && $right && $long => SmartPunctuationKind::LongLeftRightDoubleArrow,
                $left && $long => SmartPunctuationKind::LongLeftwardsDoubleArrow,
                $right && $long => SmartPunctuationKind::LongRightwardsDoubleArrow,
                $left && $right => SmartPunctuationKind::LeftRightDoubleArrow,
                $left => SmartPunctuationKind::LeftwardsDoubleArrow,
                default => SmartPunctuationKind::RightwardsDoubleArrow,
            };
        }

        return match (true) {
            $left && $right && $long => SmartPunctuationKind::LongLeftRightArrow,
            $left && $long => SmartPunctuationKind::LongLeftwardsArrow,
            $right && $long => SmartPunctuationKind::LongRightwardsArrow,
            $left && $right => SmartPunctuationKind::LeftRightArrow,
            $left => SmartPunctuationKind::LeftwardsArrow,
            default => SmartPunctuationKind::RightwardsArrow,
        };
    }
}
