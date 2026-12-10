<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * What the bare comparison of C2-W-088 Stage B decided, for the fallback and the kind rescue (carve-js `StageBChoices`).
 *
 * @internal
 */
final class StageBChoices
{
    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $moved The reported `[` openers case eight moved.
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $repairs The C2-W-125 repairs of the bare parse.
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $reported The openers the bare parse reported.
     * @param list<\MarkupCarve\Carve\Writer\Check\ReportedKind> $kinds Their kinds, read from the bare parse.
     */
    public function __construct(
        public readonly array $moved,
        public readonly array $repairs,
        public readonly array $reported,
        public readonly array $kinds,
    ) {
    }
}
