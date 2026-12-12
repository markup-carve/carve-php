<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ResolveFreeShortBlocksTest extends TestCase
{
    public function testDirectClosureMatchesDeferredResolver(): void
    {
        $sources = [
            "para 1\n\npara 2\n\n",
            "- para 1\n\n- para 2\n\n",
            "> - > para 1\n\n> - > para 2\n\n",
            "> - > {#id1}\n>   > para 1\n\n> - > {#id2}\n>   > para 2\n\n",
        ];
        foreach ($sources as $source) {
            $direct = Carve::parseWithDiagnostics($source);
            $withDefinition = Carve::parseWithDiagnostics($source . "[unused]: https://example.test\n");

            self::assertEquals(
                $direct->tree->children,
                array_slice($withDefinition->tree->children, 0, count($direct->tree->children)),
            );
        }
    }
}
