<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A note on the marker line of an item stays a note when it holds a container. The outputs are those of carve-js.
 */
final class DjotItemNoteContainer7806Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function inputs(): array
    {
        return [
            'attribute group in the item of the note' => [
                "1. [^n]: 1. {#i}\n        x\n",
                ". %%\n\n[^n]: . %%\n\n  x\n",
                ['import-attribute-dropped'],
            ],
            'item' => ["- [^n]: - a\n        x\n", "- %%\n\n[^n]: - a\n        x\n", []],
            'sublist' => ["- [^n]: - a\n    - x\n", "- %%\n\n[^n]: - a\n  - x\n", []],
            'quote' => ["- [^n]: > a\nx\n", "- %%\n\n[^n]: > a\n  > x\n", []],
            'table before text of the item' => ["- [^n]: | a |\n  x\n", "- x\n\n[^n]: | a |\n", []],
            'task item' => ["- [ ] [^n]: - a\n      x\n", "- [ ] %%\n\n[^n]: - a\n        x\n", []],
            'line at the column of the note of a task' => [
                "- [ ] [^n]: | a |\n      next\n",
                "- [ ] next\n\n[^n]: | a |\n",
                [],
            ],
            'the same in a quote' => ["> - [ ] [^n]: | a |\n>       x\n", "> - [ ] x\n\n[^n]: | a |\n", []],
            'line below an empty note of a task' => ["- [x] [^n]:\n\n      x\n", "- [x] x\n\n[^n]: %%\n", []],
            'blank after the note of a task' => ["- [ ] [^n]: - a\n\n- [ ] b\n", "- [ ] %%\n- [ ] b\n\n[^n]: - a\n", []],
            'blank after a quoted note of a task' => [
                "- [ ] > [^n]: a\n\n  x\n- [ ] b\n",
                "- [ ] >\n\n  x\n\n- [ ] b\n\n[^n]: a\n",
                [],
            ],
            'blank after a quoted note' => ["- > [^n]: a\n\n  x\n- b\n", "- >\n\n  x\n\n- b\n\n[^n]: a\n", []],
            'text glued to the marker' => ["- [^n]:this is\n  text\n", "- [^n]:this is\n  text\n\n[^n]: %%\n", []],
            'glued in a task' => ["- [ ] [^n]:this is\n  text\n", "- [ ] [^n]:this is\n  text\n\n[^n]: %%\n", []],
            'glued in a sublist' => ["- - [^n]:this is\n    text\n", "- - [^n]:this is\n    text\n\n[^n]: %%\n", []],
            'glued in a quote' => ["- > [^n]:this is\n  > text\n", "- > [^n]:this is\n  > text\n\n[^n]: %%\n", []],
            'one glued word is a reference' => ["- [^n]:word\n\n[x][^n]\n", "- %%\n\n[x](word)\n", []],
            'a reference is no note' => ["- [a]: - a\n  x\n", "- [a]: - a\n  x\n", []],
        ];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('inputs')]
    public function testReadsTheNoteOfAnItem(string $input, string $expected, array $codes): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $this->assertSame($codes, array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }
}
