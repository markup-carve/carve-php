<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResolveFreeShortBlocksTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'paragraphs' => ["para 1\n\npara 2\n\n"];
        yield 'list items' => ["- para 1\n\n- para 2\n\n"];
        yield 'nested quotes and lists' => ["> - > para 1\n\n> - > para 2\n\n"];
        yield 'authored IDs' => ["> - > {#id1}\n>   > para 1\n\n> - > {#id2}\n>   > para 2\n\n"];
    }

    #[DataProvider('sources')]
    public function testDirectClosureMatchesDeferredResolver(string $source): void
    {
        $direct = Carve::parseWithDiagnostics($source);
        $withDefinition = Carve::parseWithDiagnostics($source . "[unused]: https://example.test\n");

        self::assertEquals(
            $direct->tree->children,
            array_slice($withDefinition->tree->children, 0, count($direct->tree->children)),
        );
    }
}
