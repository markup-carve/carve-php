<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-178, C2-H-215, C2-H-216: a diff writes the carriers and templates that the render of the after tree writes.
 */
final class DiffRoundtrip8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function roundtrips(): iterable
    {
        yield 'a use in the text' => [
            "{\$v}: [k](/w)\n\na {{ \$v }}",
            "{\$v}: [k](/w)\n\nn a {{ \$v }}",
            "<template data-carve-snippets>{\$v}: [k](/w)</template>\n"
            . '<p><ins class="carve-diff">n </ins>a <a href="/w" data-carve-snippet="1:inline:$v">k</a></p>',
        ];

        yield 'a use in the text of a changed link' => [
            "{\$v}: [k](/w)\n\n[a {{ \$v }}](/x)",
            "{\$v}: [k](/w)\n\n[n a {{ \$v }}](/x)",
            "<template data-carve-snippets>{\$v}: [k](/w)</template>\n"
            . '<p><a href="/x"><ins class="carve-diff">n </ins>a <span data-carve-snippet="1:inline:$v">k</span></a></p>',
        ];

        yield 'an abbreviation' => [
            "*[HT]: Hyper\n\na HT",
            "*[HT]: Hyper\n\nn a HT",
            "<template data-carve-abbreviations>*[HT]: Hyper</template>\n"
            . '<p><ins class="carve-diff">n </ins>a <abbr title="Hyper">HT</abbr></p>',
        ];

        yield 'a run that grows is one template' => [
            "*[A]: a\n\nA",
            "*[A]: a\n\n*[B]: b\n\nA",
            "<template data-carve-abbreviations>*[A]: a\n\n*[B]: b</template>\n" . '<p><abbr title="a">A</abbr></p>',
        ];

        yield 'an inserted run' => [
            'x',
            "{\$v}: k\n\n{\$w}: {{ \$v }}\n\nx",
            "<ins class=\"carve-diff\">\n  <template data-carve-snippets>{\$v}: k\n\n{\$w}: {{ \$v }}</template>\n</ins>\n<p>x</p>",
        ];
    }

    #[DataProvider('roundtrips')]
    public function testRoundtrip(string $before, string $after, string $expected): void
    {
        self::assertSame($expected, $this->diff($before, $after, new Options(roundtrip: true)));
    }

    private function diff(string $before, string $after, Options $options): string
    {
        return Carve::renderDiff(Carve::parse($before), Carve::parse($after), $options);
    }
}
