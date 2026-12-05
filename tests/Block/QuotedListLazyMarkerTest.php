<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-020: a marker outside a quote cannot interrupt its list item's lazy line.
 */
final class QuotedListLazyMarkerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        $description = '<dl><dt>t</dt><dd><p>a</p><blockquote><ul><li>b' . "\n" . '- c</li></ul></blockquote></dd></dl>';
        $footnote = '<p>x<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>'
            . '<section role="doc-endnotes" aria-label="Footnotes"><hr><ol><li id="fn1"><p>a</p>'
            . '<blockquote><ul><li>b' . "\n" . '- c</li></ul></blockquote>'
            . '<p><a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>'
            . '</li></ol></section>';

        return [
            'description' => [":: t\n: a\n\n  > - b\n- c\n", $description],
            'footnote' => ["[^1]: a\n\n  > - b\n- c\n\nx[^1]\n", $footnote],
            'ordered list in description' => [
                ":: t\n: a\n\n  > 1. b\n2. c\n",
                '<dl><dt>t</dt><dd><p>a</p><blockquote><ol><li>b' . "\n"
                . '2. c</li></ol></blockquote></dd></dl>',
            ],
            'nested quote in description' => [
                ":: t\n: a\n\n  > > - b\n- c\n",
                '<dl><dt>t</dt><dd><p>a</p><blockquote><blockquote><ul><li>b' . "\n"
                . '- c</li></ul></blockquote></blockquote></dd></dl>',
            ],
            'top level quote' => ["> - b\n- c\n", '<blockquote><ul><li>b' . "\n" . '- c</li></ul></blockquote>'],
            'quote in a div' => [
                "::: div\n> - b\n- c\n::: \n",
                '<div class="div"><blockquote><ul><li>b' . "\n" . '- c</li></ul></blockquote></div>',
            ],
            'outer list takes the sibling' => [
                "- a\n\n  > - b\n- c\n",
                '<ul><li>a' . "\n    " . '<blockquote><ul><li>b</li></ul></blockquote></li><li>c</li></ul>',
            ],
            'plain quote in description' => [
                ":: t\n: a\n\n  > b\n- c\n",
                '<dl><dt>t</dt><dd><p>a</p><blockquote><p>b' . "\n" . '- c</p></blockquote></dd></dl>',
            ],
            'indented marker in description' => [
                ":: t\n: a\n\n  > - b\n  - c\n",
                '<dl><dt>t</dt><dd><p>a</p><blockquote><ul><li>b</li></ul></blockquote><ul><li>c</li></ul></dd></dl>',
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testMarkerOwnership(string $source, string $expected): void
    {
        $html = preg_replace('/>\s+</', '><', Carve::toHtml($source));

        $this->assertSame($expected, $html);
    }
}
