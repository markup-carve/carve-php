<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7379: a cell label with an escaped pipe matches a `|` definition only as carve-js `gfmTableLabels` finds it.
final class GfmTableCellNoteLabel7379Test extends TestCase
{
    public function testADefinitionThatInterruptsAParagraphLeavesTheCellText(): void
    {
        $result = Carve::importDocument("Para[^a|b]\n[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n", ['from' => 'gfm']);

        self::assertSame("Para[^a|b]\n\n|= T\\[^a\\|b] |\n\n[^a|b]: Note.\n", $result->source);
        self::assertSame(1, substr_count(Carve::toHtml($result->source), 'role="doc-noteref"'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function encodedKeys(): array
    {
        return [
            'after a blank line' => [
                "Para[^a|b]\n\n[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n",
                "Para[^a%7Cb]\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
            'cell spelling wins the case' => [
                "| H | [^A\\|B] |\n|---|---|\n\n[^a|b]: Note.\n",
                "|= H |= [^A%7CB] |\n\n[^A%7CB]: Note.\n",
            ],
            'encodeURIComponent keeps !*\'(' => [
                "[^a!*'(b|c]: Note.\n\n| [^a!*'(b\\|c] |\n|---|\n",
                "|= [^a!*'(b%7Cc] |\n\n[^a!*'(b%7Cc]: Note.\n",
            ],
            'non-ASCII label' => [
                "[^ä|b]: Note.\n\n| [^Ä\\|b] |\n|---|\n",
                "|= [^%C3%84%7Cb] |\n\n[^%C3%84%7Cb]: Note.\n",
            ],
            'definition in a quote' => [
                "> [^a|b]: Note.\n\n| H |\n|---|\n| [^a\\|b] |\n",
                ">\n\n|= H |\n| [^a%7Cb] |\n\n[^a%7Cb]: Note.\n",
            ],
        ];
    }

    #[DataProvider('encodedKeys')]
    public function testAMatchedCellKeepsTheEncodedKey(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ['from' => 'gfm'])->source);
    }

    public function testAnEscapedDefinitionMatchesEvenAfterAParagraph(): void
    {
        $result = Carve::importDocument("> q\n> [^a\\|b]: Note.\n\n| [^a\\|b] |\n|---|\n", ['from' => 'gfm']);

        self::assertSame("> q\n\n|= [^a\\|b] |\n\n[^a\\|b]: Note.\n", $result->source);
    }

    public function testADefinitionInsideCodeIsNoDefinition(): void
    {
        $result = Carve::importDocument("```\n[^a|b]: x\n```\n\n| [^a\\|b] |\n|---|\n", ['from' => 'gfm']);

        self::assertStringContainsString('|= \\[^a\\|b] |', $result->source);
    }
}
