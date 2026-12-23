<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7043, C2-I-074 with C2-I-089: a `%%` behind an image opener that forms no image is a line comment, and the
 * notes are read with it as one. Outputs are carve-js and carve-rs `main`.
 */
final class CommentInUnformedImageNotesTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'shape 1: comment swallows the inner opener' => [
                "![^[ %%^[\n]\n",
                "<p>![<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'shape 2: note on the next line' => [
                "![ %%^[\n^[][^]\n",
                "<p>![\n"
                    . "<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a>[^]</p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'shape 3: comment swallows a bracket' => [
                "![^[ %%[\n][^\n",
                "<p>![<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a>[^</p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'shape 4: image inside an unclosed note' => [
                "^[![ %%[^]()\n",
                '<p>^[<img src="" alt=" %%[^"></p>',
            ],
            'shape 4 without the comment forms the image' => [
                "^[![ x[^]()\n",
                '<p>^[<img src="" alt=" x[^"></p>',
            ],
            'image that forms keeps the percent run' => [
                "^[![ %%](u)]\n",
                "<p><a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . '      <p><img src="u" alt=" %%">'
                    . "<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'in a quote' => [
                "> ![^[ %%^[\n> ]\n",
                "<blockquote><p>![<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p></blockquote>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'in a list item' => [
                "- ![^[ %%^[\n  ]\n",
                "<ul>\n"
                    . "  <li>![<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></li>\n"
                    . "</ul>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'two images' => [
                "![![^[ %%^[\n]\n",
                "<p>![![<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'a note tried with the percent run as alt leaves the note in it alone' => [
                "![^[[]^[]\n%%]\n",
                "<p>![^[[]<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'an empty caret label keeps the inner note' => [
                "![^[[][^]^[]\n%%]\n",
                "<p>![^[[][^]<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                    . "  <hr>\n"
                    . "  <ol>\n"
                    . "    <li id=\"fn1\">\n"
                    . "      <p><a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n"
                    . "  </ol>\n"
                    . '</section>',
            ],
            'an image that forms once the notes settle' => [
                "![^[[^[]]]\n%%]()^[\n",
                "<p><img src=\"\" alt=\"^[[^[]]]\n%%\">^[</p>",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testRenders(string $source, string $html): void
    {
        $this->assertSame($html, Carve::render($source));
    }
}
