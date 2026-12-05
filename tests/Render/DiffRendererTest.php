<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiffRendererTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function stagedCases(): array
    {
        $source = file_get_contents(__DIR__ . '/diff-render-6274.json');
        self::assertIsString($source);
        $cases = json_decode($source, true, 512, JSON_THROW_ON_ERROR)['cases'];
        $out = [];
        foreach ($cases as $case) {
            $out[$case['id']] = [$case['before'], $case['after'], $case['options'], $case['expected']['html']];
        }

        return $out;
    }

    /**
      * @param string $before
     * @param string $after
@param array<string, mixed> $options
      * @param string $html
     */
    #[DataProvider('stagedCases')]
    public function testStagedCase(string $before, string $after, array $options, string $html): void
    {
        self::assertSame($html, Carve::renderDiff(Carve::parse($before), Carve::parse($after), $options));
    }

    public function testSiblingStructures(): void
    {
        $pairs = [
            ["- a\n  - old\n", "- a\n  - new\n", '<li>old</li>', '<li>new</li>'],
            ["|= H |\n| a |\n", "|= H |\n", '<td><del class="carve-diff">a</del></td>', '<tbody>'],
            [
                ":: Term\n: Definition old\n", ":: Term\n: Definition new\n",
                '<dd>Definition <del class="carve-diff">old</del><ins class="carve-diff">new</ins></dd>', '<dl>',
            ],
            [
                "| a |\n  ^ Old\n", "| a |\n  ^ New\n",
                '<caption><del class="carve-diff">Old</del><ins class="carve-diff">New</ins></caption>', '<table>',
            ],
            [
                "[x][id]\n\n[id]: https://old.test\n", "[x][id]\n\n[id]: https://new.test\n",
                '<del class="carve-diff"><a href="https://old.test">x</a></del>',
                '<ins class="carve-diff"><a href="https://new.test">x</a></ins>',
            ],
        ];
        foreach ($pairs as [$old, $next, $first, $second]) {
            $html = Carve::renderDiff(Carve::parse($old), Carve::parse($next));
            self::assertStringContainsString($first, $html);
            self::assertStringContainsString($second, $html);
        }
    }

    public function testDeletedHostHtmlIsEscaped(): void
    {
        $html = Carve::renderDiff(
            Carve::parse("```\nold\n```\n"),
            Carve::parse(''),
            ['codeBlockRenderer' => static fn (): string => '<b>host</b>'],
        );
        self::assertStringContainsString('&lt;b&gt;host&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>host</b>', $html);
    }
}
