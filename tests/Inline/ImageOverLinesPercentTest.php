<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8595, C2-I-074 with C2-I-089: a `%%` in an image over several lines is alt text in every scan that settles the
 * notes, also where only a later line shows the image.
 */
final class ImageOverLinesPercentTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'CC-8711' => [
                "^[![^[[^][^] %%]\n![[^] %%](u)",
                "<p>^[<img src=\"u\" alt=\"^[[^][^] %%]\n![[^] %%\"></p>",
            ],
            'CC-8712' => [
                "x^[![[^[^][^] %% a]\n![[^]^[ %%]](u)",
                "<p>x^[<img src=\"u\" alt=\"[^[^][^] %% a]\n![[^]^[ %%]\"></p>",
            ],
            'CC-8713' => [
                "x^[a![[^]^[ %%]\n![[^][^][^] %%](u)\n![[^b] %%]",
                "<p>x^[a<img src=\"u\" alt=\"[^]^[ %%]\n![[^][^][^] %%\">\n![[^b]</p>",
            ],
            'no note in front' => [
                "![^[[^][^] %%]\n![[^] %%](u)",
                "<p><img src=\"u\" alt=\"^[[^][^] %%]\n![[^] %%\"></p>",
            ],
            'an image over four lines' => [
                "x^[![[^b] %%\n^[![^[[^][^] %%](u)\n[![ %%\n![[^][^] %% ](u)](u)",
                "<p>x^[![[^b]\n^[<img src=\"u\" alt=\"^[[^][^] %%](u)\n[![ %%\n![[^][^] %% ](u)\"></p>",
            ],
            'comments on the lines below the image' => [
                "x^[[a![^[[^][^][^] %%]\na![a[^] %% ](u)]\n![[ %%](u)\n![[[^b] %%]]\na![[[^] %%]",
                "<p>x^[[a<img src=\"u\" alt=\"^[[^][^][^] %%]\na![a[^] %% \">]\n![[\n![[[^b]\na![[[^]</p>",
            ],
            'with other text for the percent signs the second line holds the image' => [
                "x^[[![^[[^][^] %%]\n![[^] %%](u)",
                "<p>x^[[![^[[^][^]\n![[^]</p>",
            ],
            'percent signs that would cut a label in the alt text' => [
                "x^[a![[^]^[^][ %%]\n![[^][^][^] %%](u)\n![[^b] %%]",
                "<p>x^[a<img src=\"u\" alt=\"[^]^[^][ %%]\n![[^][^][^] %%\">\n![[^b]</p>",
            ],
            'percent signs that a label takes with their opener' => [
                '^[[![ %%[^](u)[[^]][![ %%](v)]',
                '<p>^[[![</p>',
            ],
            'an opener that forms its image once later percent signs are a comment' => [
                "^[![![![ %%[^]](u)] %%]\n![ %%](v)",
                "<p>^[![<img src=\"u\" alt=\"![ %%[^]\">]\n<img src=\"v\" alt=\" %%\"></p>",
            ],
            'an image in an opener that forms none' => [
                "^[![![[^] %%[^]](v)\n^[[[^] %%](u)",
                "<p>^[![<img src=\"v\" alt=\"[^] %%[^]\">\n^[[[^]</p>",
            ],
            'a label in the alt text of an image that starts before it' => [
                '^[![[^][![  %% a]](u)',
                '<p>^[<img src="u" alt="[^][![  %% a]"></p>',
            ],
            'carve#8600: the first opener forms no image' => [
                "^[![^[^][^][[^][^ %%]\n![[^] %%](u)",
                "<p>^[![^[^][^][[^][^\n<img src=\"u\" alt=\"[^] %%\"></p>",
            ],
            'a label that an earlier scan cut at percent signs in an inner image' => [
                '^[![[^][![ %%](v)](u)',
                '<p>^[<img src="u" alt="[^][![ %%](v)"></p>',
            ],
            'percent signs in a label behind percent signs on the line above' => [
                "x^[![^[[^][^] %%]\n![[k %%][^](v)](u)",
                "<p>x^[<img src=\"u\" alt=\"^[[^][^] %%]\n![[k %%][^](v)\"></p>",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testRenders(string $source, string $html): void
    {
        $this->assertSame($html, Carve::render($source));
    }

    public function testReadsACommentWhereALabelTakesTheOpener(): void
    {
        $this->assertStringContainsString('</sup></a>[[^![</p>', Carve::render('^[![^[][[^![ %%[[]]](v)'));
    }

    /**
     * More unclosed notes than the bounded passes settle: as many pairs of lines read as one image as with other text
     * for the `%%`, as in carve-js. The bound on the passes is the open part of carve#8599.
     */
    public function testReadsPairsOfLinesInALongParagraphAsWithOtherText(): void
    {
        $lines = str_repeat("^[![^[[^][^] %%]\n![[^] %%](u)\n", 800);
        $text = substr_count(Carve::render(str_replace('%%', 'aa', $lines)), "aa]\n![[^] aa\">");
        $this->assertGreaterThanOrEqual(693, $text);
        $this->assertSame($text, substr_count(Carve::render($lines), "%%]\n![[^] %%\">"));
    }
}
