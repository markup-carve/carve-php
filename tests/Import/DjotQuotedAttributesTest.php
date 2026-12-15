<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use PHPUnit\Framework\TestCase;

final class DjotQuotedAttributesTest extends TestCase
{
    public function testStrongCloserAfterAttributeValue(): void
    {
        $this->assertImport(
            'a *b{#id key="*"}*',
            'a *[b]{#id key=*}*',
            '<p>a <strong><span id="id" key="*">b</span></strong></p>',
        );
    }

    public function testUnmatchedOpenerBelongsToAttributedWord(): void
    {
        $this->assertImport(
            'a *b{#id key="*"}o',
            'a [*b]{#id key=*}o',
            '<p>a <span id="id" key="*">*b</span>o</p>',
        );
    }

    public function testWordAfterQuoteInEscapedAttributeOpener(): void
    {
        $this->assertImport(
            'hi\\{key="abc{#hi}"',
            'hi\\{key=“[abc]{#hi}”',
            '<p>hi{key=“<span id="hi">abc</span>”</p>',
        );
    }

    public function testBracedMarkersAndCommentsRemainDistinctFromQuotedValues(): void
    {
        $host = new PhpImport(from: ImportFormat::Djot);
        foreach (
            [
                'a {_foo=bar_}' => 'a /foo=bar/',
                'a {-foo=bar-}' => 'a {-foo=bar-}',
                'abc{% comment %}def{.c}' => '[abcdef]{.c}',
                'a *b{title="c{%*%}' => 'a *b\\{title=“c\\{%*%}',
            ] as $input => $source
        ) {
            self::assertSame($source . "\n", Carve::importDocument($input, host: $host)->source);
        }
    }

    private function assertImport(string $input, string $source, string $html): void
    {
        $result = Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Djot));
        self::assertSame($source . "\n", $result->source);
        self::assertSame($html, Carve::render($result->source));
    }
}
