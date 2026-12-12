<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DefaultSourceRenderParityTest extends TestCase
{
    public function testPlainLinkPrefixesKeepTheDetailedHtml(): void
    {
        $line = "A plain sentence with text and a link [x](https://example.test).\n";
        foreach ([2048, 8192, 32768, 131072] as $bytes) {
            $source = substr(str_repeat($line, (int)ceil($bytes / strlen($line))), 0, $bytes);

            self::assertSame(Carve::renderWithDiagnostics($source)->html, Carve::render($source), (string)$bytes);
        }
    }

    public function testTrailingSpaceInOtherDocumentShapesKeepsTheDetailedHtml(): void
    {
        foreach (
            [
                'A [x](https://example.test) ',
                'A [x](https://example.test)  ',
                "A [x](https://example.test) \nB ",
                "# Heading\n\nA [x](https://example.test) ",
                "- Earlier\n\nA [x](https://example.test) ",
            ] as $source
        ) {
            self::assertSame(Carve::renderWithDiagnostics($source)->html, Carve::render($source), $source);
        }
    }
}
