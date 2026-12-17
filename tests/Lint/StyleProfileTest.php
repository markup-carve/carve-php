<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class StyleProfileTest extends TestCase
{
    public function testExplicitSelection(): void
    {
        $controls = [
            'block-opener-overindented' => '  = Heading',
            'fence-closer-indented' => "```js\na\n  ```",
            'figure-group-single-panel' => "::: figure\n| a |\n:::",
            'heading-marker-mixed' => "= A\n\n# B",
            'list-item-block-overindented' => "- a\n\n    > b",
            'plus-attach' => "- +\ntext",
            'slash-emphasis-across-lines' => "A /very\nlong/ phrase",
            'table-column-arity' => "{aligns=left}\n| a | b |",
        ];
        foreach ($controls as $code => $source) {
            foreach ([[], ['upgrade' => true], ['rules' => [$code => 'on']]] as $options) {
                $found = false;
                foreach (Carve::lint($source, Opts::of($options)) as $entry) {
                    $found = $found || $entry->code->value === $code;
                }
                self::assertSame(isset($options['rules']), $found, $code);
            }
        }
    }

    public function testInlineEvidence(): void
    {
        foreach (
            [
                ['Use {{ {title="See {.red} here"} }}', 0],
                ['*.js src/\\}*', 1],
                ['Page {_page} of {total}', 0],
                ['= Hello {{ x *and {.test}* }}', 0],
                ['*.NET {/oops*', 0],
                ['*.NET /}*', 0],
                ['A {{ *bold* {.cl} }}.', 0],
                ['Use {title="{x}"} and {only} here.', 2],
                ['Page {page} of {pages}{{suffix}}.', 0],
                ['*.NET `docs/`*', 0],
                ['*.NET {/em/}*', 0],
                ['*.NET [docs](/guide)*', 0],
            ] as [$source, $expected]
        ) {
            $count = 0;
            foreach (Carve::lint($source) as $entry) {
                if (in_array($entry->code->value, ['glob-shaped-strong', 'unattached-inline-attribute'], true)) {
                    $count++;
                }
            }
            self::assertSame($expected, $count, $source);
        }
    }

    public function testGluedRangeBeforeTemplate(): void
    {
        $ranges = [];
        foreach (Carve::lint('Hi {.x}{.y}{{name}}') as $finding) {
            if ($finding->code->value === 'unattached-inline-attribute') {
                $ranges[] = [$finding->range?->startOffset, $finding->range?->endOffset];
            }
        }
        self::assertSame([[3, 11]], $ranges);
        $starts = [];
        foreach (Carve::lint('Use {href={{url}}} here.') as $finding) {
            if ($finding->code->value === 'unattached-inline-attribute') {
                $starts[] = $finding->range?->startOffset;
            }
        }
        self::assertSame([4], $starts);
    }
}
