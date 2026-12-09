<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Inline\Chars;

/**
 * Internal engine type.
 *
 * @internal
 */
final class PlanAngle
{
    public function __construct(private readonly PlanLeaf $leaf)
    {
    }

    private function code(int $at): int
    {
        return $this->leaf->codes[$at] ?? -1;
    }

    private function runEnd(int $at, int $mask): int
    {
        $end = $at;
        while (PlanCharacterClasses::contains($this->code($end), $mask)) {
            $end++;
        }

        return $end;
    }

    private static function isUrlCharacter(int $code): bool
    {
        if ($code >= 0xD800 && $code <= 0xDFFF) {
            return true;
        }

        return !Chars::hasNonUrlUnicode(mb_chr($code, 'UTF-8'));
    }

    private function isUrl(int $at): bool
    {
        if (!PlanCharacterClasses::contains($this->code($at), PlanCharacterClasses::SCHEME_FIRST)) {
            return false;
        }
        $end = $this->runEnd($at + 1, PlanCharacterClasses::SCHEME_REST);
        if ($this->code($end) !== 58) {
            return false;
        }
        $body = ++$end;
        while (true) {
            $code = $this->code($end);
            if ($code < 0) {
                return false;
            }
            $inside = $code < 128
                ? PlanCharacterClasses::contains($code, PlanCharacterClasses::URL_BODY)
                : self::isUrlCharacter($code);
            if (!$inside) {
                break;
            }
            $end++;
        }

        return $end > $body && $this->code($end) === 62;
    }

    private function isEmail(int $at): bool
    {
        $sign = $this->runEnd($at, PlanCharacterClasses::EMAIL_LOCAL);
        if ($sign === $at || $this->code($sign) !== 64) {
            return false;
        }
        $close = $this->runEnd($sign + 1, PlanCharacterClasses::EMAIL_DOMAIN);
        if ($this->code($close) !== 62) {
            return false;
        }
        $label = $close;
        while (
            $label > $sign + 1 && PlanCharacterClasses::contains(
                $this->code($label - 1),
                PlanCharacterClasses::EMAIL_LAST,
            )
        ) {
            $label--;
        }

        return $label < $close && $label > $sign + 2 && $this->code($label - 1) === 46;
    }

    private function isCrossReference(int $at): bool
    {
        if ($this->code($at + 1) !== 47 || $this->code($at + 2) !== 35 || $at < $this->leaf->angleFailEnd) {
            return false;
        }
        $end = $at + 3;
        for (
            $code = $this->code($end); $code >= 0 && $code !== 62 && $code !== 32 && $code !== 10;
            $code = $this->code($end)
        ) {
            $end++;
        }
        if ($this->code($end) !== 62) {
            $this->leaf->angleFailEnd = $end;
        }

        return $end > $at + 3 && $this->code($end) === 62;
    }

    public function opensAngleAtom(int $at): bool
    {
        return $this->isCrossReference($at) || $this->isUrl($at + 1) || $this->isEmail($at + 1);
    }
}
