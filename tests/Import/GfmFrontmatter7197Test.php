<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmFrontmatter7197Test extends TestCase
{
    /**
     * The two Markdown import dialects share this frontmatter boundary.
     *
     * @return array<string, array{string}>
     */
    public static function dialects(): array
    {
        return ['gfm' => ['gfm'], 'markdown' => ['markdown']];
    }

    #[DataProvider('dialects')]
    public function testUnsupportedTypedNamesStayText(string $from): void
    {
        self::assertSame("-\\--1\n\n***\n", Carve::importDocument("---1\n\n---\n", ...Opts::import(['from' => $from]))->source);
        foreach (['---1', '---a', '--- a', '---JSON', '---ini', '---yaml2'] as $opener) {
            $document = ImportTree::array(Carve::importDocument("{$opener}\n\n---\n", ...Opts::import(['from' => $from])));
            self::assertSame(['paragraph', 'thematic_break'], array_column($document['children'], 'type'), $opener);
        }
    }

    #[DataProvider('dialects')]
    public function testSupportedTypedNamesRemainFrontmatter(string $from): void
    {
        foreach (['yaml', 'toml', 'json'] as $name) {
            foreach (['', ' '] as $gap) {
                $document = ImportTree::array(Carve::importDocument("---{$gap}{$name}\nk: v\n---\n", ...Opts::import(['from' => $from])));
                self::assertSame('frontmatter', $document['children'][0]['type']);
                self::assertSame($name, $document['children'][0]['format']);
                self::assertSame("k: v\n", $document['children'][0]['value']);
            }
        }
    }

    /**
     * More lines than the pattern of the envelope can hold on the stack of PCRE.
     */
    #[DataProvider('dialects')]
    public function testLongFrontmatterStays(string $from): void
    {
        $value = str_repeat("key: value\n", 30000);
        foreach (['---', '---yaml', '--- yaml'] as $opener) {
            $document = ImportTree::array(Carve::importDocument("{$opener}\n{$value}---\n\nBody.\n", ...Opts::import(['from' => $from])));
            self::assertSame(['frontmatter', 'paragraph'], array_column($document['children'], 'type'), $opener);
            self::assertSame($value, $document['children'][0]['value'], $opener);
        }
    }
}
