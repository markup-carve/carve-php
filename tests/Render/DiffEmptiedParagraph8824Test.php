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
 * carve#8824: a paragraph that becomes one writing nothing is a deleted block (C2-H-019, C2-H-221).
 */
final class DiffEmptiedParagraph8824Test extends TestCase
{
    #[DataProvider('cases')]
    public function testOldTextIsMarked(string $before, string $after, string $expected, RenderProfile $profile = RenderProfile::Full): void
    {
        $old = Carve::parse($before);
        $next = Carve::parse($after);

        self::assertSame($expected, Carve::renderDiff($old, $next, new Options(profile: $profile)), 'readonly path');
        self::assertSame($expected, DiffRenderer::render(
            TypedSources::internal($old),
            TypedSources::internal($next),
            ['profile' => $profile->value],
        ), 'engine path');
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: \MarkupCarve\Carve\Option\RenderProfile}>
     */
    public static function cases(): iterable
    {
        $del = '<del class="carve-diff">';
        $block = static fn (string $text, string $indent = ''): string => "{$indent}{$del}\n{$indent}  <p>{$text}</p>\n{$indent}</del>";

        yield 'alone' => ["one\n", "{% c %}\n", $block('one')];
        yield 'with markup' => ["*one* two\n", "{% c %}\n", $block('<strong>one</strong> two')];
        yield 'after a paragraph' => ["x\n\none\n", "x\n\n{% c %}\n", "<p>x</p>\n" . $block('one')];
        yield 'no text under the profile' => ["[one]{.x}\n", "[]{.x}\n", $block('one'), RenderProfile::Comment];
        yield 'in a quote' => ["> one\n", "> {% c %}\n", "<blockquote>\n" . $block('one', '  ') . "\n</blockquote>"];
        yield 'in a list item' => [
            "- x\n\n  one\n",
            "- x\n\n  {% c %}\n",
            "<ul>\n  <li>x\n" . $block('one', '    ') . "\n  </li>\n</ul>",
        ];

        yield 'in a section' => [
            "# h\n\none\n",
            "# h\n\n{% c %}\n",
            "<section id=\"h\">\n  <h1>h</h1>\n" . $block('one', '  ') . "\n</section>",
        ];

        yield 'a whole description' => [
            ":: a\n: one\n",
            ":: a\n: {% c %}\n",
            "<dl>\n  <dt>a</dt>\n  <dd><del class=\"carve-diff\">one</del></dd>\n</dl>",
        ];

        yield 'the other direction' => ["{% c %}\n", "one\n", '<p><ins class="carve-diff">one</ins></p>'];
        yield 'empty on both sides' => ["{% c %}\n", "{% d %}\n", ''];
    }
}
