<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthoredSlotsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSlots(): array
    {
        $caption = "| a |\n^ \\---->\n";
        $title = "::: warning \"\\---->\"\nx\n:::\n";
        $label = "::a[\\---->]\n";
        $line = "::: |\n\\---->\n:::\n";
        $snippet = '{$a}: \---->' . "\n";
        $wide = ":::: warning\n|a|\n\n::: |\n" . str_repeat("\\====>\n", 33) . ":::\n::::\n";

        return [
            'CC-8339' => [$caption, $caption],
            'CC-8340' => [$title, $title],
            'CC-8341' => [$label, $label],
            'CC-8342' => [$line, $line],
            'CC-8343' => [$snippet, $snippet],
            'caption spacing' => ["|a|\n^    \\---->\n", $caption],
            'title and body' => [
                "::: warning \"\\---->\"\r\n|a|\r\n^ \\====>\r\n:::\r\n",
                "::: warning \"\\---->\"\n| a |\n^ \\====>\n:::\n",
            ],
            'multiline emphasis' => ["|a|\n^ \\----> *foo\n  | abc*\n", "| a |\n^ \\----> *foo\n  | abc*\n"],
            'comment before a break' => ["|a|\n^ \\----> %% x\\   \n  b\n", "| a |\n^ \\----> %% x\\\n  b\n"],
            'soft break' => ["|a|\n^ \\---->  \n  x\n", "| a |\n^ \\---->\n  x\n"],
            'many lines' => [$wide, str_replace('|a|', '| a |', $wide)],
        ];
    }

    #[DataProvider('provideSlots')]
    public function testRestore(string $source, string $expected): void
    {
        foreach ([false, true] as $normalize) {
            $options = Opts::of(['normalize' => $normalize]);
            $result = Carve::formatWithDiagnostics($source, $options);
            $this->assertSame([], $result->diagnostics);
            $this->assertSame($expected, $result->source);
            $this->assertSame($expected, Carve::format($expected, $options));
        }
    }
}
