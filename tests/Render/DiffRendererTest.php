<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiffRendererTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function stagedCases(): array
    {
        $out = [];
        $files = [
            'diff-render-6274.json',
            'diff-render-7046.json',
            'diff-render-7953.json',
            'diff-render-7964.json',
            'diff-render-7966.json',
        ];
        foreach ($files as $file) {
            $source = file_get_contents(__DIR__ . '/' . $file);
            self::assertIsString($source);
            foreach (json_decode($source, true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
                $out[$case['id']] = [$case['before'], $case['after'], $case['options'], $case['expected']['html']];
            }
        }

        return $out;
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<string, mixed> $options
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
            [
                "- a\n  - old\n", "- a\n  - new\n",
                '<li><del class="carve-diff">old</del><ins class="carve-diff">new</ins></li>', '<li>a',
            ],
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

    public function testGeneratedHostIdsAndLinksStayPaired(): void
    {
        $parseOptions = ['extensions' => [Details::bundle()]];
        $options = $parseOptions + [
            'renderers' => [
                'carve.details' => static function ($node, $host): string {
                    $id = ($host->nextId)('box');

                    return '<a id="' . $id . '" href="#' . $id . '">box</a>';
                },
            ],
        ];
        $html = Carve::renderDiff(
            Carve::parse('', $parseOptions),
            Carve::parse("::: details\nx\n:::\n\n::: details\ny\n:::\n", $parseOptions),
            $options,
        );
        self::assertSame(1, substr_count($html, 'id="box-1" href="#box-1"'));
        self::assertSame(1, substr_count($html, 'id="box-2" href="#box-2"'));
    }

    public function testInsertedHeadingOwnsFollowingBlock(): void
    {
        $html = Carve::renderDiff(Carve::parse("# A\n\nX\n"), Carve::parse("# A\n\n# B\n\nX\n"));
        self::assertStringContainsString("</section>\n<section id=\"B\">", $html);
        self::assertStringContainsString("  </ins>\n  <p>X</p>\n</section>", $html);
    }

    public function testUnchangedHostBlockStaysUnmarked(): void
    {
        $options = ['codeBlockRenderer' => static fn (): string => '<b>highlight</b>'];
        $html = Carve::renderDiff(
            Carve::parse("```\ncode\n```\n\nOld.\n"),
            Carve::parse("```\ncode\n```\n\nNew.\n"),
            $options,
        );
        self::assertSame(1, substr_count($html, '<b>highlight</b>'));
        self::assertStringNotContainsString('&lt;b&gt;highlight&lt;/b&gt;', $html);
    }

    public function testDeletedFootnoteEscapesHostHtml(): void
    {
        $options = ['codeBlockRenderer' => static fn (): string => '<img src=x onerror=alert(1)>'];
        $html = Carve::renderDiff(
            Carve::parse("A[^x]\n\n[^x]: Note\n    ```\n    old\n    ```\n"),
            Carve::parse("A[^x]\n\n[^x]: Safe\n"),
            $options,
        );
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
    }
}
