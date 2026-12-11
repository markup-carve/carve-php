<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-145: the Stage B passes compare a table with the span marks carve-js `addSpanMarks` gives it, so a
 * group next to a colspan table is repaired, not refused.
 */
final class StageBSpanMarks7245Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'a pair before a colspan head' => [
                '<p>a *b*</p><table><thead><tr><th colspan="2">a</th><th>c</th></tr></thead></table>',
                "a \\*b*\n\n|= a |= < |= c |\n",
            ],
            'a body colspan between escaped paragraphs' => [
                '<p>{{ r @shift:v }}</p><table><tr><td colspan="2">a</td><td>c</td></tr></table><p>![a *b*][r]</p>',
                "\\{{ r \\@shift:v }}\n\n| a | < | c |\n\n!\\[a \\*b*][r]\n",
            ],
            'a rowspan filling an empty row' => [
                '<p>a *b*</p><table><tr><td rowspan="2">a</td><td>b</td></tr><tr></tr></table>',
                "a \\*b*\n\n| a | b |\n| ^ |\n",
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testColspanTableGroupIsRepaired(string $html, string $source): void
    {
        $written = Carve::importDocument($html);

        self::assertSame($source, $written->source);
        $codes = array_map(static fn ($entry): string => $entry->code->value, $written->diagnostics);
        self::assertNotContains('writer-refused', $codes);
    }

    public function testSettledGroupsKeepTheirBareForm(): void
    {
        $html = '<h2 id="h">Head</h2><p>::: compare</p><pre><code class="language-carve">*a*</code></pre><p>:::</p>';

        $written = Carve::importDocument($html);

        self::assertSame("{#h}\n== Head\n\n\\::: compare\n\n```carve\n*a*\n```\n\n\\:::\n", $written->source);
        self::assertSame([], $written->diagnostics);
    }
}
