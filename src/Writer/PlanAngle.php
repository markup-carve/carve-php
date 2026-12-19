<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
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

    private function runEnd(int $at, string $characters): int
    {
        $end = $at;
        while (PlanCharacterClasses::contains($this->code($end), $characters)) {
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
        if (!PlanCharacterClasses::contains($this->code($at), Tables::AUTOLINK_SCHEME_FIRST)) {
            return false;
        }
        $end = $this->runEnd($at + 1, Tables::AUTOLINK_SCHEME_REST);
        if ($this->code($end) !== Atom::SCHEME_SEPARATOR_CODE) {
            return false;
        }
        $body = ++$end;
        while (true) {
            $code = $this->code($end);
            if ($code < 0) {
                return false;
            }
            $inside = $code < 128
                ? PlanCharacterClasses::contains($code, Tables::AUTOLINK_URL_CHARS)
                : self::isUrlCharacter($code);
            if (!$inside) {
                break;
            }
            $end++;
        }

        return $end > $body && $this->code($end) === Atom::ANGLE_END_CODE;
    }

    private function isEmail(int $at): bool
    {
        $sign = $this->runEnd($at, Tables::AUTOLINK_EMAIL_CHARS);
        if ($sign === $at || $this->code($sign) !== Atom::EMAIL_SEPARATOR_CODE) {
            return false;
        }
        $close = $this->runEnd($sign + 1, Tables::AUTOLINK_EMAIL_CHARS);
        if ($this->code($close) !== Atom::ANGLE_END_CODE) {
            return false;
        }
        $label = $close;
        while (
            $label > $sign + 1 && PlanCharacterClasses::contains(
                $this->code($label - 1),
                Tables::AUTOLINK_EMAIL_LAST,
            )
        ) {
            $label--;
        }

        return $label < $close && $label > $sign + 2 && $this->code($label - 1) === Position::EMAIL_LABEL_CODE;
    }

    private function isCrossReference(int $at): bool
    {
        if (
            $this->code($at + 1) !== Atom::XREF_CODES[1]
            || $this->code($at + 2) !== Atom::XREF_CODES[2] || $at < $this->leaf->angleFailEnd
        ) {
            return false;
        }
        $end = $at + 3;
        for (
            $code = $this->code($end); $code >= 0 && $code !== Atom::ANGLE_END_CODE && $code !== 32 && $code !== 10;
            $code = $this->code($end)
        ) {
            $end++;
        }
        if ($this->code($end) !== Atom::ANGLE_END_CODE) {
            $this->leaf->angleFailEnd = $end;
        }

        return $end > $at + 3 && $this->code($end) === Atom::ANGLE_END_CODE;
    }

    public function opensAngleAtom(int $at): bool
    {
        return $this->isCrossReference($at) || $this->isUrl($at + 1) || $this->isEmail($at + 1);
    }
}
