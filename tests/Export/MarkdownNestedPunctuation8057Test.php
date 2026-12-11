<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownExport;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class MarkdownNestedPunctuation8057Test extends TestCase
{
    public function testCorpusRowsInBothExportPaths(): void
    {
        $rows = json_decode(
            (string)file_get_contents(__DIR__ . '/markdown-nested-punctuation-8057.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($rows);
        self::assertCount(10, $rows);
        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['name']);
            self::assertIsString($row['source']);
            self::assertIsString($row['markdown']);
            self::assertIsString($row['gfm']);
            $tree = Carve::parse($row['source']);
            self::assertSame($row['markdown'], Carve::writeTo('markdown', $tree), $row['name']);
            $typed = (new TypedMarkdownExport(EngineOptions::from([])))->export($tree, TypedSources::origin($tree));
            self::assertSame($row['markdown'], $typed->output, $row['name']);
            $imported = Carve::importDocument($row['gfm'], ...Opts::import(['from' => 'gfm']))->source;
            self::assertSame($row['markdown'], Carve::writeTo('markdown', Carve::parse($imported)), $row['name']);
        }
    }

    public function testControlCharactersKeepTheHtmlBoundary(): void
    {
        $tree = Carve::parse("{*\u{7f}{/b/}\u{7f}*}");
        self::assertSame("**<em>b</em>**\n", Carve::writeTo('markdown', $tree));
        $typed = (new TypedMarkdownExport(EngineOptions::from([])))->export($tree, TypedSources::origin($tree));
        self::assertSame("**<em>b</em>**\n", $typed->output);
    }

    public function testWhitespaceOnlyNeighborsKeepTheHtmlBoundary(): void
    {
        $rows = [
            '{* {/b/} *}' => "**<em>b</em>**\n",
            "{*\u{a0}{/b/}\u{a0}*}" => "\u{a0}**<em>b</em>**\u{a0}\n",
        ];
        foreach ($rows as $source => $expected) {
            $tree = Carve::parse($source);
            self::assertSame($expected, Carve::writeTo('markdown', $tree));
            $typed = (new TypedMarkdownExport(EngineOptions::from([])))->export($tree, TypedSources::origin($tree));
            self::assertSame($expected, $typed->output);
        }
    }

    public function testTwelveHundredPunctuationVariantsReadBack(): void
    {
        $lefts = [' ', ' (', ', ', ' "', ': '];
        $rights = [', ', ') ', '. ', ': ', '" '];
        $containers = ['', '> ', '- '];
        $words = ['b', 'b_c', '7', 'word'];
        for ($at = 0; $at < 1200; $at++) {
            $outer = $at % 2 === 0 ? '*' : '**';
            $inner = $outer === '*' ? '**' : '*';
            $left = $lefts[intdiv($at, 2) % count($lefts)];
            $right = $rights[intdiv($at, 10) % count($rights)];
            $container = $containers[intdiv($at, 50) % count($containers)];
            $word = $words[intdiv($at, 150) % count($words)];
            $tail = intdiv($at, 600) === 0 ? '' : '!';
            $source = "{$container}{$outer}a{$left}{$inner}{$word}{$inner}{$right}c{$outer}{$tail}";
            $imported = Carve::importDocument($source, ...Opts::import(['from' => 'gfm']))->source;
            $tree = Carve::parse($imported);
            $output = Carve::writeTo('markdown', $tree);
            $typed = (new TypedMarkdownExport(EngineOptions::from([])))->export($tree, TypedSources::origin($tree));
            self::assertSame($output, $typed->output, $source);
            $back = Carve::importDocument($output, ...Opts::import(['from' => 'gfm']))->source;
            self::assertSame($output, Carve::writeTo('markdown', Carve::parse($back)), $source);
            self::assertSame($this->marks(Carve::render($imported)), $this->marks(Carve::render($back)), $source);
        }
    }

    /**
     * The mark tags in rendered HTML.
     *
     * @return list<string>
     */
    private function marks(string $html): array
    {
        preg_match_all('#</?(?:em|strong)>#', $html, $matches);

        return $matches[0];
    }
}
