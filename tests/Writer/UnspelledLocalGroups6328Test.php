<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6328: beside a lost ruby, a group keeps its local form where the passes would write it so: inert text
 * without a check, other text after one read-back. A misread local form, and a ruby a bracket repair can read
 * through, still take the passes.
 */
final class UnspelledLocalGroups6328Test extends TestCase
{
    public function testGroupsBesideALostRubyWriteAsThePassesWriteThem(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse(
            "# Title words\n\nPlain words, more words.\n\n{*a *\"x\"*}\n\nSee [a link](/u) here.\n",
        )), true);
        $tree['children'][] = self::paragraph(self::text('Ruby '), self::ruby('漢字', 'kanji'), self::text(' here.'));
        $tree['children'][] = self::paragraph(
            self::text('Linked '),
            ['type' => 'link', 'href' => '/v', 'children' => [self::ruby('a[b', 'x]')]],
        );
        $tree['children'][] = self::paragraph(self::text('Close ['), self::ruby('漢字', 'kanji'), self::text(']'));

        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame(
            "= Title words\n\nPlain words, more words.\n\n{*a *\"x\"*}\n\nSee [a link](/u) here.\n\n"
            . "Ruby 漢字(kanji) here.\n\nLinked [a[b(x])](/v)\n\nClose [漢字(kanji)]\n",
            $written->source,
        );
        $this->assertSame(
            ['/children/4/children/1', '/children/5/children/1/children/0', '/children/6/children/1'],
            array_map(static fn ($d): string => (string)$d->path, $written->diagnostics),
        );
    }

    public function testEveryGroupKeepsItsLocalFormWhereAllTextIsInert(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("Some plain words.\n\nMore words, here\nand there.\n")), true);
        $tree['children'][] = self::paragraph(self::text('Ruby '), self::ruby('漢字', 'kanji'));

        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame("Some plain words.\n\nMore words, here\nand there.\n\nRuby 漢字(kanji)\n", $written->source);
        $this->assertSame(['/children/2/children/1'], array_map(static fn ($d): string => (string)$d->path, $written->diagnostics));
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function ruby(string $base, string $annotation): array
    {
        return [
            'type' => 'ruby',
            'pairs' => [['type' => 'ruby_pair', 'base' => [self::text($base)], 'annotation' => [self::text($annotation)]]],
        ];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array ...$children): array
    {
        return ['type' => 'paragraph', 'children' => $children];
    }
}
