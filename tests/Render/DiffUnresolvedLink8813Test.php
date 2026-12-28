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
 * carve#8813: a changed reference that resolves to nothing is marked as a whole (C2-H-221).
 */
final class DiffUnresolvedLink8813Test extends TestCase
{
    #[DataProvider('cases')]
    public function testBothDiffPaths(string $before, string $after, string $expected): void
    {
        $old = Carve::parse($before);
        $next = Carve::parse($after);

        self::assertSame($expected, Carve::renderDiff($old, $next));
        self::assertSame($expected, DiffRenderer::render(TypedSources::internal($old), TypedSources::internal($next), []));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        $text = '<del class="carve-diff">one</del><ins class="carve-diff">two</ins>';

        return [
            'an element in the text' => [
                '[the *big* one][zz]',
                '[the *big* two][zz]',
                self::replaced('[the <strong>big</strong> one][zz]', '[the <strong>big</strong> two][zz]'),
            ],
            'plain text' => ['[the one][zz]', '[the two][zz]', self::replaced('[the one][zz]', '[the two][zz]')],
            'an image' => ['![the one][zz]', '![the two][zz]', self::replaced('![the one][zz]', '![the two][zz]')],
            'a reference in the text' => [
                '[a [one][yy]][zz]',
                '[a [two][yy]][zz]',
                self::replaced('[a [one][yy]][zz]', '[a [two][yy]][zz]'),
            ],
            'an extension around it' => [
                ':ext[[one][zz]]',
                ':ext[[two][zz]]',
                '<p><span class="ext-ext"><del class="carve-diff">[one][zz]</del><ins class="carve-diff">[two][zz]</ins></span></p>',
            ],
            'resolved before alone' => [
                "[the one][zz]\n\n[zz]: /z",
                '[the two][zz]',
                self::replaced('<a href="/z">the one</a>', '[the two][zz]'),
            ],
            'resolved after alone' => ['[the one][zz]', "[the two][zz]\n\n[zz]: /z", '<p><a href="/z">the ' . $text . '</a></p>'],
        ];
    }

    public function testTheTextOfALinkThatTheProfileRefusesIsCompared(): void
    {
        $html = Carve::renderDiff(Carve::parse('[a c](/u)'), Carve::parse('[b c](/u)'), new Options(profile: RenderProfile::Minimal));

        self::assertSame('<p><del class="carve-diff">a</del><ins class="carve-diff">b</ins> c</p>', $html);
    }

    private static function replaced(string $old, string $new): string
    {
        return '<p><del class="carve-diff">' . $old . '</del><ins class="carve-diff">' . $new . '</ins></p>';
    }
}
