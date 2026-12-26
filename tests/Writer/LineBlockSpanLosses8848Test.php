<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-069, C2-W-117: a span with a line feed in a line block takes the marks around it, which are reported too (carve#8848, carve#8855).
 */
final class LineBlockSpanLosses8848Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}> The content of the line, its source and its losses.
     */
    public static function lines(): iterable
    {
        $lost = static fn (string ...$paths): array => array_map(
            static fn (string $path): string => 'structure-unspellable ' . $path,
            array_values($paths),
        );
        $code = '{"type":"code","value":"a\nb"}';
        $spans = [
            'code' => [$code, "`a\nb`"],
            'a literal' => ['{"type":"literal_inline","value":"a\nb"}', "!`a\nb`"],
            'raw text' => ['{"type":"raw_inline","format":"html","value":"a\nb"}', "`a\nb`{=html}"],
            'a comment' => ['{"type":"comment","form":"braced","value":"a\nb"}', "{% a\nb %}"],
        ];
        foreach ($spans as $name => [$span, $source]) {
            yield 'an emphasis around ' . $name => [self::holder('emphasis', $span), '/' . $source . '/', $lost('/0', '/0/0')];
        }

        yield 'two pairs' => [
            self::holder('strong', self::holder('emphasis', '{"type":"text","value":"x "},' . $code)),
            "*/x `a\nb`/*",
            $lost('/0', '/0/0', '/0/0/1'),
        ];

        yield 'a literal over a blank line' => [
            self::holder('strong', self::holder('emphasis', '{"type":"literal_inline","value":"a\n\nb"}')),
            "*/!`a\n\nb`/*",
            $lost('/0', '/0/0', '/0/0/0'),
        ];

        yield 'math' => [
            self::holder('emphasis', '{"type":"math","display":false,"value":"c\nd"}'),
            '/$' . "`c\nd`/",
            $lost('/0', '/0/0'),
        ];

        yield 'math over a blank line' => [
            self::holder('emphasis', '{"type":"math","display":false,"value":"a\n\nb"}'),
            '/$' . "`a\n\nb`/",
            $lost('/0', '/0/0'),
        ];

        yield 'math without a mark' => [
            '{"type":"text","value":"x "},{"type":"math","display":true,"value":"c\nd"}',
            'x $$' . "`c\nd`",
            $lost('/1'),
        ];

        yield 'equal math on both sides of math without a mark' => [
            '{"type":"math","display":false,"value":"x"},{"type":"math","display":false,"value":"c\nd"},'
                . '{"type":"math","display":false,"value":"x"}',
            '$`x`$' . "`c\nd`" . '$`x`',
            $lost('/1'),
        ];

        yield 'a literal in the base of a ruby' => [
            '{"type":"ruby","pairs":[{"type":"ruby_pair","base":['
                . self::holder('emphasis', '{"type":"literal_inline","value":"a\n\nb"}')
                . '],"annotation":[{"type":"text","value":"z"}]}]}',
            "/!`a\n\nb`/(z)",
            $lost('/0', '/0/pairs/0/base/0', '/0/pairs/0/base/0/0'),
        ];

        yield 'no mark' => ['{"type":"text","value":"x "},' . $code, "x `a\nb`", $lost('/1')];
        yield 'a blank line, which is joined' => [
            self::holder('emphasis', '{"type":"code","value":"a\n\nb"}'),
            '/`a  b`/',
            ['field-unspellable /0/0/value'],
        ];
    }

    /**
     * @param string $line
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('lines')]
    public function testReportsTheMarksAroundTheSpan(string $line, string $source, array $losses): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"line_block","children":['
            . '{"type":"line","children":[' . $line . ']}]}]}');
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame("::: |\n" . $source . "\n:::\n", $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' '
                . str_replace('/children', '', substr((string)$entry->path, strlen('/children/0/children/0'))),
            $written->diagnostics,
        ));
    }

    /**
     * The fence in the math ends the block, so the link reads back in the paragraph behind it.
     */
    public function testKeepsTheLinkBehindAFenceInTheSpan(): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"line_block","children":['
            . '{"type":"line","children":[{"type":"emphasis","children":[{"type":"math","display":false,"value":"a\n:::\nb"},'
            . '{"type":"text","value":"q "},{"type":"link","href":"u","children":[{"type":"text","value":"x"}]}]}]}]}]}');

        $this->assertSame(
            ['/children/0/children/0/children/0', '/children/0/children/0/children/0/children/0'],
            array_map(static fn (Diagnostic $entry): string => (string)$entry->path, Carve::writeWithDiagnostics($tree)->diagnostics),
        );
    }

    private static function holder(string $type, string $content): string
    {
        return '{"type":"' . $type . '","children":[' . $content . ']}';
    }
}
