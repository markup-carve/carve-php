<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6328: a tree that loses only a ruby keeps the passes' output where the groups that read back bare skip
 * them. The caption-like, thematic-break-like and pair-opener paragraphs still take their escapes from the passes.
 */
final class UnspelledSettledGroups6328Test extends TestCase
{
    public function testGroupsBesideALostRubyWriteAsThePassesWriteThem(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $tree = json_decode(Carve::encodeTree(Carve::parse(
            "See [a link](https://example.com/x) here.\n\n```lua\nlocal n = 1\n```\n\nThe _lazy_ dog.\n",
        )), true);
        $ruby = ['type' => 'ruby', 'pairs' => [['type' => 'ruby_pair', 'base' => [$text('a[b')], 'annotation' => [$text('x]')]]]];
        $tree['children'][] = ['type' => 'paragraph', 'children' => [$text('^ Not a caption')]];
        $tree['children'][] = ['type' => 'paragraph', 'children' => [$text('---')]];
        $link = ['type' => 'link', 'href' => '/u', 'children' => [$ruby]];
        $tree['children'][] = ['type' => 'paragraph', 'children' => [$text('r '), $link]];
        $tree['children'][] = ['type' => 'paragraph', 'children' => [$text('Plain tail.')]];

        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame(
            "See [a link](https://example.com/x) here.\n\n```lua\nlocal n = 1\n```\n\nThe \\_lazy_ dog.\n\n"
            . "\\^ Not a caption\n\n-\\-\\-\n\nr [a[b(x])](/u)\n\nPlain tail.\n",
            $written->source,
        );
        $this->assertSame(
            ['/children/5/children/1/children/0'],
            array_map(static fn ($d): string => (string)$d->path, $written->diagnostics),
        );
    }
}
