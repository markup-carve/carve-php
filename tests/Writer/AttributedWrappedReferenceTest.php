<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-075: attributes follow, but do not belong to, the verbatim reference text.
 */
final class AttributedWrappedReferenceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'full reference' => ["[a][no\npe]{.c #i}\n", "[a][no\npe]{#i .c}\n"],
            'collapsed reference' => ["[no\npe][]{.c #i}\n", "[no\npe][]{#i .c}\n"],
            'quote prefix' => ["> [a][no\n> pe]{.c #i}\n", "> [a][no\n> pe]{#i .c}\n"],
            'list prefix' => ["- [a][no\n  pe]{.c #i}\n", "- [a][no\n  pe]{#i .c}\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testWrappedReferenceKeepsItsAuthoredBreak(string $source, string $expected): void
    {
        $formatted = Writer::formatWithDiagnostics($source);

        self::assertSame([], $formatted->diagnostics);
        self::assertSame($expected, $formatted->source);
        self::assertSame($expected, Writer::format($expected));
        self::assertTrue(TreeEquality::equal(
            EngineOracleFixture::load('AttributedWrappedReferenceTest/trees')[$source],
            (new ReadonlyInput())->tree(Carve::parse($expected, null, false)),
        ));
    }
}
