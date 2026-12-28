<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7210: a supplied tree goes through the Stage B passes, and writes the bytes carve-js writes.
 */
final class SuppliedTreeStageB7210Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            // The first group starts on line 1; only its passes put a blank line above it (C2-W-005).
            'typed frontmatter shape' => ["-\\--toml\n"],
            'typed frontmatter shape above a break' => ["-\\--1\n\n***\n"],
            // A paragraph that opens with a span starts at the span's bracket, not at its first text.
            'span-led paragraph in a list item' => ["- [:::]{#i}\n  x\n  \\:::\n"],
            'span-led paragraph in a quote' => ["> [:::]{.note}\n> x\n> \\:::\n"],
            // Behind a line that opened a block, every later line of the paragraph asks for its form.
            'quote lines below an attribute line' => ["\\{loose}\n\\> a\n\\> b\n"],
            // carve#7973: the comparison goes on below a line that opened a block.
            'heading lines around a tag' => ["\\# h\nx #a\\-é\n\\# h\n"],
            'div and description lines around a mention' => ["x @a\\-b\n\\::: n\nx @a\\-b\n\\: d\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testWriteAndFormatKeepTheCarveJsForm(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
        self::assertSame($source, Carve::format($source));
    }

    public function testThreeAngleTextsReadBackWithoutLoss(): void
    {
        // carve#7872: the third `</#x>` text does not pair the slashes left bare.
        $result = Carve::importDocument('<p>&lt;/#a&gt; &lt;/#b&gt; &lt;/#c&gt;</p>');

        WrittenAs::assert("\\<\\/\\#a> \\<\\/\\#b> \\<\\/\\#c>\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testADefinitionShapeBulksTheLaterBrackets(): void
    {
        // carve#7973: the bare parse reads a definition and a reference link, so every `[` of the leaf is escaped.
        $result = Carve::importDocument("<p>[r]: https://e.com /path\n[text][r] and [text](https://e.com/path)</p>");

        self::assertSame("\\[r]: https://e.com /path\n\\[text]\\[r] and \\[text](https://e.com/path)\n", $result->source);
    }
}
