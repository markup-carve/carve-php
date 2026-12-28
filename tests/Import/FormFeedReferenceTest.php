<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Some libxml versions cut an attribute value at the character reference of a form feed (CC-9033, C2-M-102).
 */
final class FormFeedReferenceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function references(): array
    {
        $styled = static fn (string $reference): string => '<p>x <span style="color:red;' . $reference . 'font-weight:bold">b</span></p>';
        $bold = "x *b*{style=\"color: red\"}\n";

        return [
            'decimal' => [$styled('&#12;'), $bold],
            'leading zeros' => [$styled('&#0012;'), $bold],
            'without a semicolon' => [$styled('&#12'), $bold],
            'hexadecimal' => [$styled('&#x0C;'), $bold],
            'in a title' => ['<p><a href="/u" title="a&#12;b">c</a></p>', "[c](/u \"a\fb\")\n"],
            'beside a comment and a script' => ['<!-- &#12; --><script>x = "&#12;"</script>' . $styled('&#12;'), $bold],
            'a longer number' => ['<p>a&#123;b</p>', "a{b\n"],
        ];
    }

    #[DataProvider('references')]
    public function testEveryParserReadsTheReference(string $html, string $carve): void
    {
        foreach ([false, true] as $legacy) {
            $this->assertSame($carve, HtmlImporter::import($html, ['adapter' => 'google-docs'], $legacy)->source);
        }
    }
}
