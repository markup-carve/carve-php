<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-221: the lead of an item or description is the first block that writes something.
 */
final class DiffLead8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function leads(): iterable
    {
        $change = '<del class="carve-diff">x</del><ins class="carve-diff">y</ins>';

        yield 'an item' => ["- {% c %}\n\n  x", "- {% c %}\n\n  y", "<ul>\n  <li>" . $change . "</li>\n</ul>"];
        yield 'an item with a later block' => [
            "- {% c %}\n\n  x\n  - s",
            "- {% c %}\n\n  y\n  - s",
            "<ul>\n  <li>" . $change . "\n    <ul>\n      <li>s</li>\n    </ul>\n  </li>\n</ul>",
        ];

        yield 'a description' => [
            ":: t\n: {% c %}\n\n  x",
            ":: t\n: {% c %}\n\n  y",
            "<dl>\n  <dt>t</dt>\n  <dd>" . $change . "</dd>\n</dl>",
        ];

        yield 'an inserted item' => [
            '- a',
            "- a\n- {% c %}\n\n  y",
            "<ul>\n  <li>a</li>\n  <li><ins class=\"carve-diff\">y</ins></li>\n</ul>",
        ];
    }

    #[DataProvider('leads')]
    public function testACommentIsNoLead(string $before, string $after, string $expected): void
    {
        self::assertSame($expected, Carve::renderDiff(Carve::parse($before), Carve::parse($after)));
    }
}
