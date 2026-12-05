<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class TypedImportTest extends TestCase
{
    public function testTypedHtmlOptionsKeepTheCurrentImportResult(): void
    {
        $html = '<p>Hello <strong>there</strong>.</p>';
        $legacy = ['adapter' => 'generic', 'rawHtml' => false, 'maxNodes' => 20];
        $typed = new Options(adapter: Adapter::Generic, rawHtml: false, maxNodes: 20);

        self::assertEquals(Carve::importHtml($html, $legacy), Carve::importHtml($html, $typed));
    }

    public function testHtmlImportRefusesASelectedRenderOption(): void
    {
        try {
            Carve::importHtml('<p>Text.</p>', new Options(sections: true));
            self::fail('a render-only option must be refused');
        } catch (OptionError $error) {
            self::assertSame('/sections', $error->path);
        }
    }
}
