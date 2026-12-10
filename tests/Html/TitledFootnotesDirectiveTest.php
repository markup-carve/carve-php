<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-158, C2-H-156: the footnotes directive that places the notes titles the section, its title numbered among the
 * admonitions. The expected HTML is the engine path's on typed-api 1299b7ae.
 */
final class TitledFootnotesDirectiveTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null, 2: string}>
     */
    public static function cases(): array
    {
        $note = "    <li id=\"%sfn1\">\n"
            . "      <p>n.<a href=\"#%sfnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
            . "    </li>\n";

        return [
            'after an admonition, a later directive plain' => [
                "::: note \"A\"\ny\n:::\n\nT[^1].\n\n::: footnotes \"N\"\npre\n:::\n\n::: footnotes \"M\"\nx\n:::\n\n[^1]: n.\n",
                null,
                "<aside class=\"admonition note\" aria-labelledby=\"adm-1\">\n  <p class=\"admonition-title\" id=\"adm-1\">A</p>\n"
                    . "  <p>y</p>\n</aside>\n<p>T<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a>.</p>\n"
                    . "<p>pre</p>\n<section role=\"doc-endnotes\" aria-labelledby=\"adm-2\">\n"
                    . "  <p class=\"admonition-title\" id=\"adm-2\">N</p>\n  <hr>\n  <ol>\n" . sprintf($note, '', '')
                    . "  </ol>\n</section>\n<div class=\"footnotes\">\n  <p class=\"admonition-title\">M</p>\n  <p>x</p>\n</div>",
            ],
            'with an id prefix' => [
                "T[^1].\n\n::: footnotes \"N\"\n:::\n\n[^1]: n.\n",
                new Options(idPrefix: 'p-'),
                "<p>T<a id=\"p-fnref1\" href=\"#p-fn1\" role=\"doc-noteref\"><sup>1</sup></a>.</p>\n"
                    . "<section role=\"doc-endnotes\" aria-labelledby=\"p-adm-1\">\n"
                    . "  <p class=\"admonition-title\" id=\"p-adm-1\">N</p>\n  <hr>\n  <ol>\n" . sprintf($note, 'p-', 'p-')
                    . "  </ol>\n</section>",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testTheSectionTakesTheDirectivesTitle(string $source, ?Options $options, string $html): void
    {
        $this->assertSame($html, (new ReadonlyHtml())->ofSource($source, $options, false)?->html);
        $this->assertSame($html, Carve::render(Carve::decodeTree(Carve::encodeTree(Carve::parse($source))), $options));
    }
}
