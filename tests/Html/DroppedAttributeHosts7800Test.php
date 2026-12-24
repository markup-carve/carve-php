<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-138, C2-H-116, C2-H-205: a dropped attribute is reported at the node that carries it, in render order.
 */
final class DroppedAttributeHosts7800Test extends TestCase
{
    /**
     * @param string $source
     * @param array<array{string, int, int}> $expected
     */
    #[DataProvider('hosts')]
    public function testNamesTheNodeOfTheAttribute(string $source, array $expected): void
    {
        $losses = array_map(
            static fn (Diagnostic $loss): array => [$loss->path, $loss->range?->startOffset, $loss->range?->endOffset],
            Carve::renderWithDiagnostics($source)->diagnostics,
        );

        self::assertSame($expected, $losses);
    }

    /**
     * A loss held back from an earlier sibling stays in front of the attribute that releases it.
     */
    public function testKeepsTheLossOfAnEarlierSiblingInFront(): void
    {
        $losses = Carve::renderWithDiagnostics(
            "> %% hi\n>\n> [x](javascript:a)\n",
            new Options(profile: RenderProfile::Comment),
        )->diagnostics;

        self::assertSame(
            ['/children/0/children/0', '/children/0/children/1/children/0/href'],
            array_map(static fn (Diagnostic $loss): ?string => $loss->path, $losses),
        );
    }

    /**
     * @return iterable<string, array{string, array<array{string, int, int}>}>
     */
    public static function hosts(): iterable
    {
        $a = '{data-marker=x}';
        $row = '/children/0/children/0/children/0';

        yield 'heading' => ["$a\n= H\n", [['/children/0', 1, 14]]];
        yield 'heading below level six' => ["$a\n======= H\n", [['/children/0', 1, 14]]];
        yield 'list items' => ["-$a a\n-$a b\n", [['/children/0/children/0', 2, 15], ['/children/0/children/1', 21, 34]]];
        yield 'task' => ["-$a [x] a\n", [['/children/0/children/0', 2, 15]]];
        yield 'paragraph of an item' => [
            "-$a a\n\n  $a\n  b\n",
            [['/children/0/children/0', 2, 15], ['/children/0/children/0/children/1', 23, 36]],
        ];

        yield 'cell' => ["| a |$a b |\n", [["$row/children/1", 6, 19]]];
        yield 'row and its cell' => ["|$a a | b |$a\n", [[$row, 25, 38], ["$row/children/0", 2, 15]]];
        yield 'definition of a link' => ["[a][r]\n\n[r]: /u $a\n", [['/children/0/children/0', 17, 30]]];
        yield 'definition of an image' => ["![a][r]\n\n[r]: /u $a\n", [['/children/0/children/0', 18, 31]]];
        yield 'reference over its definition' => ["[a][r]$a\n\n[r]: /u $a\n", [['/children/0/children/0', 7, 20]]];
        yield 'definition, not the text' => [
            "[[b]$a][r]\n\n[r]: /u $a\n",
            [['/children/0/children/0', 34, 47], ['/children/0/children/0/children/0', 5, 18]],
        ];

        yield 'nested spans' => [
            "[[a]$a]$a\n",
            [['/children/0/children/0', 21, 34], ['/children/0/children/0/children/0', 5, 18]],
        ];

        yield 'div' => ["$a\n::: foo\n[a]$a\n:::\n", [['/children/0', 1, 14], ['/children/0/children/0/children/0', 28, 41]]];
        yield 'span around a denied link' => [
            "[[a](javascript:x)]$a\n",
            [['/children/0/children/0', 20, 33], ['/children/0/children/0/children/0/href', 5, 17]],
        ];

        yield 'paragraph of an item with a denied link' => [
            "- $a\n  [a](javascript:x)\n",
            [['/children/0/children/0/children/0', 3, 16], ['/children/0/children/0/children/0/children/0/href', 24, 36]],
        ];

        yield 'denied link' => [
            "[a](javascript:x)$a\n",
            [['/children/0/children/0/href', 4, 16], ['/children/0/children/0', 18, 31]],
        ];
    }
}
