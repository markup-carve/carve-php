<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\TestCase;

final class PairSibling8292Test extends TestCase
{
    public function testEarlyStrongCloserDoesNotBraceTheFollowingEmphasis(): void
    {
        $html = '<p><strong># Ha*{}/</strong> <em>b</em></p>';

        self::assertSame("{*# Ha*{}/*} /b/\n", HtmlImporter::import($html)->source);
    }
}
