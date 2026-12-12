<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\TestCase;

/**
 * An `image` start tag stands for `img` in the HTML Standard, also directly in a table, where PHP's parser drops it.
 */
final class HtmlImportImageTagTable7352Test extends TestCase
{
    public function testAnImageTagDirectlyInATableKeepsItsPicture(): void
    {
        $html = '<table><tr><td>x</td></tr><image src=b alt=k></table>';

        self::assertSame("![k](b)\n\n| x |\n", HtmlImporter::import($html)->source);
    }

    public function testAnImageTagInsideACellStillKeepsItsPicture(): void
    {
        $html = '<table><tr><td><image src=b alt=k></td></tr></table>';

        self::assertSame("| ![k](b) |\n", HtmlImporter::import($html)->source);
    }

    public function testAnImageTagInARawTextElementIsNotRewritten(): void
    {
        $html = '<script>var s = "<image src=b>";</script><p>x</p>';

        self::assertSame("x\n", HtmlImporter::import($html)->source);
    }
}
