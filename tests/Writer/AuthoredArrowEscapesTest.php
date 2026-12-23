<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-090, C2-W-146: text that joins the arrow behind it (carve 8537), and what a restored spelling keeps (carve 8521).
 */
final class AuthoredArrowEscapesTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideTrees(): array
    {
        return [
            'hyphen' => ['\\---->', '\\---->'],
            'in a word' => ['a\\---->b', 'a\\---->b'],
            'two arrows' => ['\\----> \\---->', '\\----> \\---->'],
            'equals sign' => ['\\====>', '\\====>'],
            'less-than sign' => ['\\<----', '\\<----'],
            'left arrow' => ['<\\----', '<\\----'],
            'both sides' => ['<\\---->', '<\\---->'],
            'two hyphens' => ['\\-\\--->', '-\\--->'],
            'four hyphens' => ['\\-\\-\\-\\--->', '-\\--\\--->'],
            'long shaft' => ['\\-\\-\\-\\-\\-\\-\\---->', '-\\--\\-\\--\\---->'],
            'long shaft behind a less-than sign' => ['\\<\\-\\-\\-\\-\\--->', '<----\\--->'],
            'dash behind a long shaft' => ['---\\---->', '---\\---->'],
            'strong in a list' => ['- *x \\---->*', '- *x \\---->*'],
            'table cell' => ['| \\----> |', '| \\----> |'],
            'line block' => ["::: |\n\\---->\n:::", "::: |\n\\---->\n:::"],
            'bare tag' => ['= <u> \\---->', '= \\<u> \\---->'],
        ];
    }

    #[DataProvider('provideTrees')]
    public function testWritesTheArrowWithoutItsSource(string $source, string $expected): void
    {
        $result = Carve::writeWithDiagnostics(Carve::parse($source));

        $this->assertSame($expected . "\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function provideSources(): array
    {
        return [
            'beside an alt text' => [
                "\\---->\n![x\r\r\ny](u)",
                "\\---->\n![x\r\ny](u)\n",
                ['field-unspellable /children/0/children/3/alt'],
            ],
            'more hyphens beside an alt text' => [
                "\\-\\-\\-\\---->\n![x\r\r\ny](u)",
                "-\\--\\---->\n![x\r\ny](u)\n",
                ['field-unspellable /children/0/children/3/alt'],
            ],
            'beside a backslash and a CR' => [
                "\\---->\nx\\\r",
                "\\---->\nx\\\\\r\n",
                ['field-unspellable /children/0/children/3/value'],
            ],
            'escaped tag above a lost CR' => [
                "=  \\<u> \\---->\r",
                "= \\<u> \\---->\r\n",
                ['field-unspellable /children/0/children/2/value'],
            ],
            'bare tag above a lost CR' => [
                "= <u> \\---->\r",
                "= <u> \\---->\r\n",
                ['field-unspellable /children/0/children/2/value'],
            ],
            'restored heading' => ["= <u> \\---->\n", "= <u> \\---->\n", []],
            'restored paragraph' => ["x\\*y \\---->\n", "x\\*y \\---->\n", []],
            'restored caret line' => ["^ \\---->\n", "^ \\---->\n", []],
            'restored line block' => ["::: |\n| \\---->\n:::\n", "::: |\n| \\---->\n:::\n", []],
            'restored hyphens' => ["\\-\\--->\n", "\\-\\--->\n", []],
        ];
    }

    /**
     * @param string $source
     * @param string $expected
     * @param list<string> $losses
     */
    #[DataProvider('provideSources')]
    public function testFormatsTheArrow(string $source, string $expected, array $losses): void
    {
        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame($expected, $result->source);
        $this->assertSame($losses, $this->losses($result));
    }

    /**
     * @return list<string>
     */
    private function losses(WriteResult $result): array
    {
        return array_values(array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $result->diagnostics,
        ));
    }
}
