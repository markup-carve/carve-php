<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-191, C2-H-198: the heading-anchor probe resolves the imported tree, including kinds the readonly renderer does
 * not write, such as snippet uses.
 */
final class AnchorProbeWholeTreeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'block snippet after the reference' => [
                '<h1 id="foo">Foo</h1><a href="#foo" data-carve-ref="foo">Foo</a><p data-carve-snippet="1:block:$hi"></p>',
                "{#foo}\n= Foo\n\n[Foo][foo]\n\n{{ \$hi }}\n\n[foo]: #foo\n",
            ],
            'inline snippet beside the reference' => [
                '<h2 id="bar">Bar</h2><p><a href="#bar" data-carve-ref="bar">Bar</a> <span data-carve-snippet="1:inline:$x"></span></p>',
                "{#bar}\n== Bar\n\n[Bar][bar] {{ \$x }}\n\n[bar]: #bar\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testTheProbeReadsEveryKind(string $html, string $source): void
    {
        $result = HtmlImporter::import($html);

        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->codes());
    }
}
