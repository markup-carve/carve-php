<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8697: a changed link writes no anchor in its text and its note marks behind it (C2-H-081, C2-H-088).
 */
final class DiffLinkNotes8697Test extends TestCase
{
    /**
     * @var string
     */
    private const MARK = '<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>';

    /**
     * @var string
     */
    private const OLD_MARK = '<a href="#fn1" role="doc-noteref"><sup>1</sup></a>';

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        $link = '<a href="/v">l ' . self::ins('n ') . 'x</a>' . self::MARK;
        $second = '<a id="fnref2" href="#fn2" role="doc-noteref"><sup>2</sup></a>';

        return [
            'paragraph' => ['[l x[^1]](/v)', '[l n x[^1]](/v)', '<p>' . $link . '</p>'],
            'list item' => ['- [l x[^1]](/v)', '- [l n x[^1]](/v)', '<li>' . $link . '</li>'],
            'quote' => ['> [l x[^1]](/v)', '> [l n x[^1]](/v)', '<blockquote><p>' . $link . '</p></blockquote>'],
            'table cell' => ["|= H |\n| [l x[^1]](/v) |", "|= H |\n| [l n x[^1]](/v) |", '<td>' . $link . '</td>'],
            'emphasis around' => ['*[l x[^1]](/v)*', '*[l n x[^1]](/v)*', '<strong>' . $link . '</strong>'],
            'changed emphasis inside' => [
                '[*l x[^1]*](/v)',
                '[*l n x[^1]*](/v)',
                '<a href="/v"><strong>l ' . self::ins('n ') . 'x</strong></a>' . self::MARK,
            ],
            'added note' => ['[l x](/v)', '[l x[^1]](/v)', '<a href="/v">l x</a>' . self::ins(self::MARK)],
            'removed note' => ['[l x[^1]](/v)', '[l x](/v)', '<a href="/v">l x</a>' . self::del(self::OLD_MARK)],
            'one run of deletions, then one of insertions' => [
                '[[^1] a](/v)',
                '[x[^2][^1] a](/v)',
                '<a href="/v">' . self::ins('x') . ' a</a>' . self::del(self::OLD_MARK) . self::ins(self::MARK . $second),
            ],
            'two notes at the end of an emphasis' => [
                '[a *x[^1][^2]* t](/v)',
                '[b *x[^1][^2]* t](/v)',
                '<a href="/v">' . self::del('a') . self::ins('b') . ' <strong>x</strong> t</a>' . self::MARK . $second,
            ],
            'superscript at the end' => [
                '[a x{^2^}](/v)',
                '[b x{^2^}](/v)',
                '<a href="/v">' . self::del('a') . self::ins('b') . ' x<sup>2</sup></a>',
            ],
            'inner link' => ['[a [b](/w)](/v)', '[a [c](/w)](/v)', '<a href="/v">a ' . self::del('b') . self::ins('c') . '</a>'],
            'inner autolink' => [
                '[a <https://x.y> b](/v)',
                '[a <https://x.y> c](/v)',
                '<a href="/v">a https://x.y ' . self::del('b') . self::ins('c') . '</a>',
            ],
            'unresolved inner link' => [
                '[a [b][zz]](/v)',
                '[a [c][zz]](/v)',
                '<a href="/v">a ' . self::del('[b][zz]') . self::ins('[c][zz]') . '</a>',
            ],
            'inline footnote' => ['[x^[old]](/v)', '[x^[new]](/v)', '<a href="/v">x</a>' . self::MARK],
            'inline footnote outside a link' => ['x^[old]', 'x^[new]', '<p>x' . self::MARK . '</p>'],
        ];
    }

    #[DataProvider('cases')]
    public function testBothDiffPaths(string $before, string $after, string $expected): void
    {
        $notes = "\n\n[^1]: n\n\n[^2]: m\n";
        $old = Carve::parse($before . $notes);
        $next = Carve::parse($after . $notes);

        self::assertStringContainsString($expected, Carve::renderDiff($old, $next));
        self::assertStringContainsString($expected, DiffRenderer::render(TypedSources::internal($old), TypedSources::internal($next), []));
    }

    /**
     * C2-H-080: the blocks of a long description stand behind the paragraph, not in the link.
     */
    public function testALongDescriptionStaysOutsideTheLink(): void
    {
        $tree = static function (string $text): string {
            $description = [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '€€']]]];
            $image = ['type' => 'image', 'src' => '/i.png', 'alt' => 'A', 'longDescription' => $description];
            $link = ['type' => 'link', 'href' => '/v', 'children' => [['type' => 'text', 'value' => $text], $image]];
            $paragraph = ['type' => 'paragraph', 'children' => [$link]];

            return json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [$paragraph]], JSON_THROW_ON_ERROR);
        };
        $old = Carve::decodeTree($tree('a'));
        $next = Carve::decodeTree($tree('b'));
        $expected = '<p><a href="/v">' . self::del('a') . self::ins('b') . "<img src=\"/i.png\" alt=\"A\"></a></p>\n<p>€€</p>";

        self::assertSame($expected, Carve::renderDiff($old, $next));
        self::assertSame($expected, DiffRenderer::render(TypedSources::internal($old), TypedSources::internal($next), []));
    }

    public function testThePanelLanguageStandsBeforeItsRole(): void
    {
        self::assertStringContainsString(
            '<div class="tab-panel" lang="fr" role="group" aria-label="T">',
            Carve::render(
                ":::: tabs\n{:fr}\n::: tab \"T\"\na\n:::\n::::\n",
                new Options(extensions: array_values(Tabs::bundle()->definitions())),
            ),
        );
    }

    #[DataProvider('dropped')]
    public function testADroppedAttributeKeepsTheElementAroundAFallback(string $attribute): void
    {
        $source = ":::: toc\n{{$attribute}}\n::: details\nd\n:::\n::::\n\n= H\n";
        $extensions = array_values([...Navigation::tocPlacement()->definitions(), ...Details::bundle()->definitions()]);

        self::assertStringContainsString(
            "<div class=\"toc\">\n  <div>\n    <p>d</p>\n  </div>\n",
            Carve::render($source, new Options(extensions: $extensions)),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dropped(): array
    {
        return ['a reserved key' => ['data-marker=x'], 'an event handler' => ['onclick=x']];
    }

    private static function ins(string $html): string
    {
        return '<ins class="carve-diff">' . $html . '</ins>';
    }

    private static function del(string $html): string
    {
        return '<del class="carve-diff">' . $html . '</del>';
    }
}
