<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8833: a list item, description or quote whose only block is one paragraph shows a change of its caption and of
 * its attributes (C2-H-220, C2-H-221).
 */
final class DiffLoneParagraph8833Test extends TestCase
{
    /**
     * @var string
     */
    private const IMAGE = '![a](b.png)';

    public function testMarksAChangedCaptionInItsFigure(): void
    {
        $figure = "    <figure>\n      <img src=\"b.png\" alt=\"a\">\n      <figcaption>" . self::changed('cap', 'other')
            . "</figcaption>\n    </figure>\n";
        foreach (self::diffs('- ' . self::IMAGE . "\n  ^ cap", '- ' . self::IMAGE . "\n  ^ other") as $path => $html) {
            self::assertSame("<ul>\n  <li>\n" . $figure . "  </li>\n</ul>", $html, $path);
        }
        foreach (self::diffs(":: a\n: " . self::IMAGE . "\n  ^ cap", ":: a\n: " . self::IMAGE . "\n  ^ other") as $path => $html) {
            self::assertSame("<dl>\n  <dt>a</dt>\n  <dd>\n" . $figure . "  </dd>\n</dl>", $html, $path);
        }
    }

    public function testMarksEachCaptionInItsOwnFigure(): void
    {
        $image = self::IMAGE;
        foreach (self::diffs("> - $image\n>   ^ in\n^ out", "> - $image\n>   ^ inn\n^ outer") as $path => $html) {
            preg_match_all('~<figcaption>(.*?)</figcaption>~', $html, $captions);
            self::assertSame([self::changed('in', 'inn'), self::changed('out', 'outer')], $captions[1], $path);
        }
        foreach (self::diffs("> $image\n> ^ inner\n^ outer", "> $image\n> ^ inner2\n^ outer") as $path => $html) {
            preg_match_all('~<figcaption>(.*?)</figcaption>~', $html, $captions);
            self::assertSame([self::changed('inner', 'inner2'), 'outer'], $captions[1], $path);
        }
    }

    public function testFindsTheEndOfATableCaptionBehindOneInItsOwnRawHtml(): void
    {
        $raw = '`</caption>`{=html}';
        foreach (self::diffs("| a |\n^ y", "| a |\n^ x $raw w", rawHtml: true) as $path => $html) {
            self::assertStringContainsString('</caption></ins><ins class="carve-diff"> w</ins></caption>' . "\n  <tbody>", $html, $path);
        }
        // A tag in a cell ends no caption.
        foreach (self::diffs("| $raw |\n^ y", "| $raw |\n^ x", rawHtml: true) as $path => $html) {
            self::assertStringContainsString('<caption>' . self::changed('y', 'x') . "</caption>\n  <tbody>", $html, $path);
            self::assertStringContainsString('<td></caption></td>', $html, $path);
        }
    }

    public function testFindsTheCaptionAroundAFigcaptionInItsOwnRawHtml(): void
    {
        $quote = static fn (string $word): string => "> q\n^ $word `<figure><figcaption>`{=html}in`</figcaption></figure>`{=html}";
        foreach (self::diffs($quote('a'), $quote('b'), rawHtml: true) as $path => $html) {
            self::assertStringContainsString(
                "\n  <figcaption>" . self::changed('a', 'b') . " <figure><figcaption>in</figcaption></figure></figcaption>\n</figure>",
                $html,
                $path,
            );
        }
    }

    public function testComparesBlocksWhenTheAttributesAloneChanged(): void
    {
        foreach (self::diffs("- {.k}\n  one", '- one') as $path => $html) {
            self::assertSame(
                "<ul>\n  <li><ins class=\"carve-diff\">one</ins>\n    <del class=\"carve-diff\">\n      <p class=\"k\">one</p>\n"
                . "    </del>\n  </li>\n</ul>",
                $html,
                $path,
            );
        }
    }

    public function testKeepsTheAttributesOfALoneImage(): void
    {
        foreach (self::diffs("- {.k}\n  ![a](x)", "- {.k}\n  ![b](x)") as $path => $html) {
            self::assertStringContainsString('<img src="x" alt="a" class="k">', $html, $path);
            self::assertStringContainsString('<img src="x" alt="b" class="k">', $html, $path);
        }
    }

    #[DataProvider('hosts')]
    public function testShowsBothSidesOfEveryChange(string $first, string $rest): void
    {
        $image = self::IMAGE;
        $bodies = [
            $image, "$image\n^ cap", "$image\n^ other *cap*", "{.k}\n$image\n^ cap", "{.j}\n$image\n^ other", 'one', "{.k}\none",
            "{.j}\none", "{.k}\ntwo", '{% c %}',
        ];
        $sources = array_map(static fn (string $body): string => $first . str_replace("\n", "\n" . $rest, $body), $bodies);
        foreach ($sources as $before) {
            foreach ($sources as $after) {
                $old = Carve::render($before);
                $next = Carve::render($after);
                foreach (self::diffs($before, $after) as $path => $html) {
                    $case = $path . ":\n" . $before . "\n---\n" . $after;
                    if ($old === $next) {
                        self::assertSame($next, $html, $case);

                        continue;
                    }
                    self::assertStringContainsString('class="carve-diff"', $html, $case);
                    self::assertSame(self::text($next), self::text(self::without($html, 'del')), $case);
                    self::assertSame(self::text($old), self::text(self::without($html, 'ins')), $case);
                }
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hosts(): array
    {
        return [
            'item' => ['- ', '  '],
            'task item' => ['- [x] ', '      '],
            'description' => [":: a\n: ", '  '],
            'quote' => ['> ', '> '],
        ];
    }

    private static function changed(string $old, string $next): string
    {
        return '<del class="carve-diff">' . $old . '</del><ins class="carve-diff">' . $next . '</ins>';
    }

    private static function without(string $html, string $tag): string
    {
        return (string)preg_replace('~<' . $tag . ' class="carve-diff">.*?</' . $tag . '>~s', '', $html);
    }

    private static function text(string $html): string
    {
        return (string)preg_replace(['~<img[^>]*>~', '~<[^>]*>|\s~'], ['[image]', ''], $html);
    }

    /**
     * @return array<string, string> The change view of the readonly path and of the engine path.
     */
    private static function diffs(string $before, string $after, RenderProfile $profile = RenderProfile::Full, bool $rawHtml = false): array
    {
        $old = Carve::parse($before);
        $next = Carve::parse($after);

        return [
            'readonly path' => Carve::renderDiff($old, $next, new Options(profile: $profile, rawHtml: $rawHtml)),
            'engine path' => DiffRenderer::render(
                TypedSources::internal($old),
                TypedSources::internal($next),
                ['profile' => $profile->value, 'rawHtml' => $rawHtml],
            ),
        ];
    }
}
