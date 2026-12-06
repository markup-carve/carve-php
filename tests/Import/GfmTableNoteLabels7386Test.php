<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Port of carve-js `import/test/gfm-table-labels-7386.test.ts`.
 */
final class GfmTableNoteLabels7386Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function shapes(): array
    {
        return [
            'quoted table' => [
                "[^a|b]: Note.\n\n> | T[^a\\|b] |\n> |---|\n",
                "> |= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'listed table' => [
                "[^a|b]: Note.\n\n- | T[^a\\|b] |\n  |---|\n",
                "- |= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'top-level table' => [
                "[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n",
                "|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'definition interrupts a paragraph (REG-RS5181)' => [
                "Para[^a|b]\n[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n",
                "Para[^a%7Cb]\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'definition interrupts a quoted paragraph' => [
                "> P[^a|b]\n> [^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n",
                "> P[^a%7Cb]\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'definition after a thematic break' => [
                "---\n[^a|b]: Note.\n\n| [^a\\|b] |\n|---|\n",
                "***\n\n|= [^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'definition after a setext heading' => [
                "H\n===\n[^a|b]: Note.\n\n| [^a\\|b] |\n|---|\n",
                "= H\n\n|= [^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'definition after a quoted fence the quote ends' => [
                "> ```\n> x\n\n[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n",
                "> ```\n> x\n> ```\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'definition after indented ticks' => [
                "    ```\n\n[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n",
                "````\n```\n````\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
        ];
    }

    #[DataProvider('shapes')]
    public function testEscapedPipeCellCallResolvesToTheDecodedDefinition(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testLinkDefinitionAfterAParagraphOrANoteBodyStaysText(): void
    {
        $source = Carve::importDocument("P\n[a|b]: /u\n\n| [t][a\\|b] |\n|---|\n", ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("P\n[a|b]: /u\n\n|= \\[t]\\[a\\|b] |\n", $source);

        $source = Carve::importDocument("[^x]: N\n[a|b]: /u\n\n| [t][a\\|b] |\n|---|\n", ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("|= \\[t]\\[a\\|b] |\n\n[^x]: N\n  [a|b]: /u\n", $source);
    }
}
