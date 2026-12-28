<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-022: the CR at the end of a line is lost, the blanks before it are not written, and the text keeps its
 * other escapes (carve#8741).
 */
final class BlankBeforeFinalCrTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'braces in an item' => ["- {.a} [ ] \r", "- \\{.a} [ ]\r\n"],
            'braces' => ["{.a} x \r", "\\{.a} x\r\n"],
            'tab' => ["{.a} [ ]\t\r", "\\{.a} [ ]\r\n"],
            'star' => ["*a \r", "\\*a\r\n"],
            'space' => ["a \r", "a\r\n"],
            'blanks on both sides' => ["a \t \r ", "a\r\n"],
            'heading' => ["= a \r", "= a\r\n"],
            'quote' => ["> a \r", "> a\r\n"],
            'description' => [":: t\n: a \r", ":: t\n: a\r\n"],
            'behind a mark' => ["*a* \r", "*a*\r\n"],
            'later line' => ["b\na \r", "b\na\r\n"],
            'no blank' => ["*a\r", "\\*a\r\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testKeepsTheEscape(string $source, string $expected): void
    {
        $formatted = Carve::formatWithDiagnostics($source);

        self::assertSame($expected, $formatted->source);
        self::assertSame(['field-unspellable'], array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            $formatted->diagnostics,
        ));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keptSources(): array
    {
        return [
            'the blank of a task box' => ["- [ ] \r"],
            'the blank of a heading marker' => ["= \r"],
            'the blank of a quote marker' => ["> \r"],
            'a CR inside the line' => ["a \rb"],
            'a CR in a pipe cell' => ["| a \r |"],
        ];
    }

    #[DataProvider('keptSources')]
    public function testKeepsOtherBlanks(string $source): void
    {
        self::assertSame($source . "\n", Carve::formatWithDiagnostics($source)->source);
    }

    public function testKeepsTheBlanksOfASnippetValueInTwoTexts(): void
    {
        $value = new SnippetDefinition('v', [new Text('a '), new Text(" \r")]);

        self::assertSame("{\$v}: a  \r\n", Carve::writeWithDiagnostics(new Document([$value]))->source);
    }

    public function testDropsTheBlankBesideACrInAnotherText(): void
    {
        $write = static function (Text|SoftBreak ...$children): array {
            $written = Carve::writeWithDiagnostics(new Document([new Paragraph(array_values($children))]));

            return [$written->source, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics)];
        };

        self::assertSame(["a\r\n", ['/children/0/children/1/value']], $write(new Text('a '), new Text("\r")));
        self::assertSame(["a\r\nb\n", ['/children/0/children/0/value']], $write(new Text("a \r"), new SoftBreak(), new Text('b')));
        foreach ([["\r", "a \r\r\n"], [" \r", "a \r\r\n"], ["\r\nb", "a \r\r\nb\n"]] as [$text, $source]) {
            self::assertSame([$source, ['/children/0/children/1/value']], $write(new Text("a \r"), new Text($text)));
        }
    }
}
