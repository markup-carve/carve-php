<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: a paragraph or heading that reads back is not lost where only an empty text at its end is missing
 * beside another loss, and one blank line follows it (C2-W-020).
 */
final class EmptyTextBesideLossTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}> The blocks, the source and the losses.
     */
    public static function trees(): iterable
    {
        yield 'beside a comment that takes a code span' => [
            '{"type":"paragraph",' . self::inlines('a', '%%x', '`c`', '') . '}',
            "a %% x`c`\n",
            ['field-unspellable /children/0/children/1/value', 'structure-unspellable /children/0/children/2'],
        ];

        yield 'beside a comment alone' => [
            '{"type":"paragraph",' . self::inlines('%%x', '') . '}',
            "%% x\n",
            ['structure-unspellable /children/0/children/0'],
        ];

        yield 'as the only loss' => [
            '{"type":"paragraph",' . self::inlines('a', '%%x', '') . '}',
            "a %% x\n",
            ['structure-unspellable /children/0'],
        ];

        yield 'behind a hard break in a heading' => [
            '{"type":"heading","level":1,' . self::inlines('a', "\\\n", '') . '},{"type":"paragraph",' . self::inlines('z') . '}',
            "= a\\\n\nz\n",
            ['structure-unspellable /children/0/children/2'],
        ];
    }

    /**
     * @param string $children
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('trees')]
    public function testLosses(string $children, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[' . $children . ']}',
        ));

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            array_values($written->diagnostics),
        ));
    }

    /**
     * @param string ...$parts `%%x` is a comment, `c` in backticks a code span, a line feed a break, the rest text.
     */
    private static function inlines(string ...$parts): string
    {
        return '"children":[' . implode(',', array_map(static fn (string $part): string => match ($part) {
            '%%x' => '{"type":"comment","form":"line","value":"x"}',
            '`c`' => '{"type":"code","value":"c"}',
            "\n" => '{"type":"soft_break"}',
            "\\\n" => '{"type":"hard_break"}',
            default => str_starts_with($part, '{') ? $part : '{"type":"text","value":"' . $part . '"}',
        }, $parts)) . ']';
    }
}
