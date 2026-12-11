<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotEmptyHeadingReferences7304Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function headings(): iterable
    {
        yield 'link' => ['# [][]', "= [][]\n", 'An unresolved Djot reference loses its link element.'];
        yield 'image' => ['# ![][]', "= ![][]\n", 'An unresolved Djot image reference loses its image element.'];
        yield 'blank image label' => ['# ![x][ ]', "= ![x][ ]\n", 'An unresolved Djot image reference loses its image element.'];
    }

    #[DataProvider('headings')]
    public function testKeepsLiteralHeadingText(string $input, string $source, string $message): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($source, $result->source);
        self::assertCount(1, $result->diagnostics);
        self::assertSame(
            ['structure-unspellable', 'render-loss', $message],
            [$result->diagnostics[0]->code->value, $result->diagnostics[0]->channel->value, $result->diagnostics[0]->message],
        );
        self::assertStringContainsString('<h1>', Carve::render($result->source));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function contexts(): iterable
    {
        yield 'level two' => ['## [][]', "== [][]\n"];
        yield 'quote' => ['> # [][]', "> = [][]\n"];
        yield 'div' => ["::: note\n# ![][]\n:::", "{.note}\n:::\n= ![][]\n:::\n"];
        yield 'surrounding text and sibling' => ["# before [][] after\n\n- sibling", "= before [][] after\n\n- sibling\n"];
        yield 'paragraph after empty heading' => ["# [][]\n\n[][]", "= [][]\n\n[][]\n"];
    }

    #[DataProvider('contexts')]
    public function testKeepsEmptyReferencesInOtherHeadingContexts(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
