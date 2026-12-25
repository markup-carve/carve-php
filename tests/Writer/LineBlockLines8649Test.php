<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-135, C2-B-024: a line comment alone in a line of a line block is left out, and each line of the block takes the
 * prefix of its containers (carve#8649).
 */
final class LineBlockLines8649Test extends TestCase
{
    /**
     * @var string
     */
    private const A = '{"type":"line","children":[{"type":"text","value":"a"}]}';

    /**
     * @var string
     */
    private const B = '{"type":"line","children":[{"type":"text","value":"b"}]}';

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function blocks(): iterable
    {
        foreach (['hi', 'hi\nz'] as $value) {
            $comment = '{"type":"comment","form":"line","value":"' . $value . '"}';
            $line = '{"type":"line","children":[' . $comment . ']}';
            $between = self::A . ',' . $line . ',' . self::B;

            yield "alone, $value" => [self::block($line), "::: |\n\n:::\n", ['/children/0/children/0/children/0']];
            yield "between, $value" => [self::block($between), "::: |\na\n\nb\n:::\n", ['/children/0/children/1/children/0']];
            yield "in an item, $value" => [
                self::item(self::block($between)),
                "- ::: |\n  a\n\n  b\n  :::\n",
                ['/children/0/children/0/children/0/children/1/children/0'],
            ];

            yield "in a quote, $value" => [
                self::quote(self::block($between)),
                "> ::: |\n> a\n>\n> b\n> :::\n",
                ['/children/0/children/0/children/1/children/0'],
            ];
        }
        foreach (['soft_break', 'hard_break'] as $break) {
            $line = '{"type":"line","children":[{"type":"text","value":"a"},{"type":"' . $break . '"},{"type":"text","value":"b"}]}';

            yield "$break in a quote" => [
                self::quote(self::block($line . ',' . self::A)),
                "> ::: |\n> a\n> b\n> a\n> :::\n",
                ['/children/0/children/0/children/0/children/1'],
            ];
        }
    }

    /**
     * @param string $block
     * @param string $source
     * @param list<string> $lost
     */
    #[DataProvider('blocks')]
    public function testLines(string $block, string $source, array $lost): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $block . ']}'));

        self::assertSame($source, $written->source);
        self::assertSame(
            array_map(static fn (string $path): string => 'structure-unspellable ' . $path, $lost),
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    public function testLazyCommentStaysBehindContent(): void
    {
        $source = "- ::: |\n  a\n%% hi\n  b\n  :::\n";

        self::assertSame($source, Carve::write(Carve::parse($source)));
    }

    private static function block(string $lines): string
    {
        return '{"type":"line_block","children":[' . $lines . ']}';
    }

    private static function quote(string $block): string
    {
        return '{"type":"block_quote","children":[' . $block . ']}';
    }

    private static function item(string $block): string
    {
        return '{"type":"list","marker":{"char":"-","kind":"bullet"},"spacing":"tight","children":[{"type":"list_item","children":['
            . $block . ']}]}';
    }
}
