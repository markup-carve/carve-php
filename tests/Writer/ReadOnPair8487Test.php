<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadOnPair8487Test extends TestCase
{
    #[DataProvider('pairs')]
    public function testTextBehindAPairThatReadOnTakesNoBackslash(string $html, string $expected): void
    {
        WrittenAs::assert($expected . "\n", HtmlImporter::import($html)->source);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pairs(): iterable
    {
        yield 'a later line' => ["<p><em>{/</em>}/\n= A</p>", "{/\\{//}}/\n= A"];
        yield 'the end of the paragraph' => ['<p><em>{/</em>}/</p>', '{/\{//}}/'];
        yield 'a space' => ['<p><em>{/</em>}/ A</p>', '{/\{//}}/ A'];
        yield 'a strong' => ["<p><strong>a {*</strong>}*\nb</p>", "{*a \\{**}}*\nb"];
        yield 'a list item' => ['<ul><li><em>{/</em>}/ A</li></ul>', '- {/\{//}}/ A'];
    }
}
