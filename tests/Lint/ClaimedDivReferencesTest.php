<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7150: a claimed extension node holds its body twice (fallback and slots, C2-X-032); lint resolves references
 * in the copies as render does, reports a finding of the shared source once, and keeps the plus forms of the parse.
 */
final class ClaimedDivReferencesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function documents(): array
    {
        return [
            'defined link' => ["::: details\na [link][k]\n:::\n\n[k]: /out\n", []],
            'undefined link' => ["::: details\na [link][k]\n:::\n", ['unresolved-reference-link@14']],
            'defined image' => ["::: details\na ![alt][k]\n:::\n\n[k]: /i.png\n", []],
            'undefined image' => ["::: details\na ![alt][k]\n:::\n", ['unresolved-reference-link@14']],
            'defined footnote' => ["::: details\na[^n]\n:::\n\n[^n]: note\n", []],
            'undefined footnote' => ["::: details\na[^n]\n:::\n", ['unresolved-footnote@13']],
            'defined link in a quoted div' => ["> ::: details\n> a [link][k]\n> :::\n\n[k]: /out\n", []],
            'undefined link in a quoted div' => ["> ::: details\n> a [link][k]\n> :::\n", ['unresolved-reference-link@18']],
            'defined link in a nested div' => ["::: details\n:::: details\na [link][k]\n::::\n:::\n\n[k]: /out\n", []],
            'undefined link in a nested div' => ["::: details\n:::: details\na [link][k]\n::::\n:::\n", ['unresolved-reference-link@27']],
            'refused plus in a claimed div' => ["::: details\n- +\n  b\n:::\n", ['plus-refused@14']],
            'attaching plus in a claimed div' => [
                "::: details\n- +\n:::\n",
                ['unclosed-container-fence@0', 'plus-attach@12', 'unclosed-container-fence@16'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $expected Code and start offset of each finding.
     */
    #[DataProvider('documents')]
    public function testReferencesInClaimedDiv(string $source, array $expected): void
    {
        $found = array_map(
            static fn (Diagnostic $d): string => $d->code->value . '@' . ($d->range->startOffset ?? -1),
            Carve::lint($source, Opts::of(['rules' => ['plus-attach' => 'on'], 'extensions' => ['carve.details']])),
        );

        $this->assertSame($expected, $found);
    }
}
