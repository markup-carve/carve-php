<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8736, C2-X-032: a reference does not resolve to a heading in the children of an extension without a renderer.
 */
final class ExtensionChildrenTargets8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function targets(): iterable
    {
        yield 'markdown' => ['markdown', '', "# X\n\n# Y\n\n[Y](#y)\n"];

        yield 'markdown, a heading in the fallback' => [
            'markdown',
            '{"type":"heading","level":1,"attrs":{"id":"Y"},"children":[{"type":"text","value":"F"}]}',
            "# F\n\n# Y\n\n[F](#f)\n",
        ];

        yield 'plain' => ['plain', '', "X\n\nY\n\nY\n"];
    }

    /**
     * @param string $target
     * @param string $fallback
     * @param string $expected
     */
    #[DataProvider('targets')]
    public function testTarget(string $target, string $fallback, string $expected): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0",'
            . '"extensions":[{"name":"org.x.box","version":"1","required":false,"slots":[]}],"children":['
            . '{"type":"block_extension","name":"org.x.box","version":"1","fallback":[' . $fallback . '],"children":['
            . '{"type":"heading","level":1,"attrs":{"id":"Y"},"children":[{"type":"text","value":"X"}]}]},'
            . '{"type":"heading","level":1,"attrs":{"id":"Y"},"children":[{"type":"text","value":"Y"}]},'
            . '{"type":"paragraph","children":[{"type":"xref","key":"Y","namespace":"heading"}]}]}');

        self::assertSame($expected, Carve::writeTo($target, $tree));
    }
}
