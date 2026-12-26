<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7878: the change view writes a soft break as the `softBreak` option says.
 */
final class DiffSoftBreak7878Test extends TestCase
{
    #[DataProvider('breaks')]
    public function testWritesTheBreakOfTheOption(SoftBreak $option, string $break): void
    {
        $old = Carve::parse("a one\nb");
        $next = Carve::parse("a two\nb");
        $expected = '<p>a <del class="carve-diff">one</del><ins class="carve-diff">two</ins>' . $break . 'b</p>';

        self::assertSame($expected, Carve::renderDiff($old, $next, new Options(softBreak: $option)));
        self::assertSame($expected, DiffRenderer::render(
            TypedSources::internal($old),
            TypedSources::internal($next),
            ['softBreak' => $option->value],
        ));
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Option\SoftBreak, string}>
     */
    public static function breaks(): array
    {
        return [
            'br' => [SoftBreak::Br, "<br>\n"],
            'space' => [SoftBreak::Space, ' '],
            'newline' => [SoftBreak::Newline, "\n"],
        ];
    }
}
