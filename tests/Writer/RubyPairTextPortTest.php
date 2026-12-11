<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-grammars v0.1.24 tests/interchange-nodes-test.js: a ruby degrades to each base with its annotation in
 * parentheses (C2-A-175), and only the ruby is reported as unspellable.
 */
final class RubyPairTextPortTest extends TestCase
{
    /**
     * @param array<array<string, mixed>> $pairs
     * @param array $around
     *
     * @return array<string, mixed>
     */
    private static function tree(array $pairs, array $around = []): array
    {
        $ruby = ['type' => 'ruby', 'pairs' => $pairs];

        return [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [...($around[0] ?? []), $ruby, ...($around[1] ?? [])]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pair(string $base, string $annotation): array
    {
        $text = static fn (string $v): array => $v === '' ? [] : [['type' => 'text', 'value' => $v]];

        return ['type' => 'ruby_pair', 'base' => $text($base), 'annotation' => $text($annotation)];
    }

    public function testPairsAreSpelledAsText(): void
    {
        $result = Carve::writeWithDiagnostics(Opts::doc(self::tree([self::pair('漢', 'kan'), self::pair('字', '')])));

        $this->assertSame("漢(kan)字()\n", $result->source);
        $this->assertSame(
            [['structure-unspellable', '/children/0/children/0']],
            array_map(static fn ($d): array => [$d->code->value, $d->path], $result->diagnostics),
        );
    }

    public function testPairTextIsWrittenAsContentOfItsOwn(): void
    {
        $em = ['type' => 'emphasis', 'children' => [['type' => 'text', 'value' => 'e']]];
        $pair = ['type' => 'ruby_pair', 'base' => [$em], 'annotation' => [['type' => 'text', 'value' => '_u_']]];
        $tree = self::tree([$pair], [[['type' => 'text', 'value' => 'x']]]);

        // carve#7176: the ruby's text is written as content of its own; under Stage B (carve#6579) the emphasis
        // stays bare, as carve-js writes it, and the ruby is reported as unspellable.
        $this->assertSame("x/e/(_u_)\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
    }
}
