<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-003, C2-I-118 (carve#8964): the first format pass respells the source of a paragraph at the depth cap, and the next
 * pass still writes the paragraph as a capped one.
 */
final class CappedEscapedOpeners8964Test extends TestCase
{
    #[DataProvider('capped')]
    public function testTheSecondPassChangesNothing(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        self::assertSame([$expected, []], [$result->source, $result->diagnostics]);
        self::assertSame($expected, Carve::format($expected));
        self::assertSame($this->tree($source), $this->tree($expected));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function capped(): iterable
    {
        $line = "^[![^[[^][^] %%]\n";
        $written = "^\\[!\\[^\\[[^]\\[^] %% ]\n";
        $close = str_repeat(']', 197) . "\n";

        yield 'reported by the fuzz' => [
            $line . $line . "![[^] %%](u)\n" . str_repeat('[', 197) . '*/}^[x' . $close,
            $written . $written . "![\\[^\\] %%](u)\n\\" . str_repeat('[', 197) . '*/}^\\[x' . $close,
        ];

        $run = str_repeat('[', 196) . '}^';

        yield 'on one line' => [
            '[[[]^[[[[^][^]![[^]]()' . $run . "[]\n",
            '\\[[[]^\\[[[[^]\\[^]![\\[^\\]]()\\' . $run . "\\[]\n",
        ];

        yield 'behind brackets of an attribute value that the first pass drops' => [
            '[[[]^[[[[^][^]![[^]](){a="]]]" a=y}' . $run . "[]\n",
            '\\[[[]^\\[[[[^]\\[^]![\\[^\\]](){a=y}\\' . $run . "\\[]\n",
        ];

        yield 'between code spans whose runs the first pass shortens' => [
            '`\\\\`[[[]^[[[[^][^]![[^]]()' . $run . "[]``z`` a\n",
            '`\\\\`\\[[[]^\\[[[[^]\\[^]![\\[^\\]]()\\' . $run . "\\[]`z` a\n",
        ];
    }

    private function tree(string $source): string
    {
        return TreeEquality::fingerprint((new ReadonlyInput())->tree(Carve::parse($source, null, false)));
    }
}
