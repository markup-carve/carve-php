<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A cell writes a soft break as a space (C2-W-067), and `%%` behind a space opens a line comment (C2-B-133). The opener
 * takes one backslash (C2-W-088), also where the space stands in another node.
 */
final class CommentBehindLostBreak7907Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cells(): array
    {
        $soft = '{"type":"soft_break"}';
        $x = self::text('x');
        $z = self::text('%% z');
        $ruby = '{"type":"ruby","pairs":[{"type":"ruby_pair","base":[' . $z . '],"annotation":[' . self::text('r') . ']}]}';
        $braced = '{"type":"comment","form":"braced","value":"c"}';
        $blank = '{"type":"non_breaking_space"}';

        return [
            'a break at the start of a mark' => [self::node('emphasis', $soft, $z) . ',' . self::text('a'), '{/ \\%% z/}a'],
            'small caps that end in a break' => [self::node('emphasis', self::node('small_caps', $x, $soft), $z), '/x \\%% z/'],
            'two openers' => [
                self::node('emphasis', $x, $soft, $z, $soft, self::text('%% y')) . ',' . self::text('a'),
                '{/x \\%% z \\%% y/}a',
            ],
            'the opener in small caps' => [self::node('emphasis', $x, $soft, self::node('small_caps', $z)), '/x \\%% z/'],
            'the base of a ruby' => [self::node('emphasis', $x, $soft, $ruby), '/x \\%% z(r)/'],
            'a braced comment, behind which the signs are text' => [
                self::node('emphasis', $x, $soft, $braced, $z),
                '/x {% c %}%% z/',
            ],
            'a mark, behind which the signs are text' => [$x . ',' . $soft . ',' . self::node('emphasis', $z), 'x /%% z/'],
            'a no-break space' => [
                self::node('inline_footnote', $blank, self::text('%%')) . ',' . $soft . ',' . $x,
                '^[\\ \\%%] x',
            ],
        ];
    }

    #[DataProvider('cells')]
    public function testSignsBehindALostBreakTakeOneBackslash(string $content, string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"table","columns":[{"type":"table_column"}],"children":['
            . '{"type":"table_body","children":[{"type":"table_row","children":[{"type":"table_cell","header":false,"children":['
            . '{"type":"cell_paragraph","children":[' . $content . ']}]}]}]}]}]}',
        ))->source;

        $this->assertSame('| ' . $source . " |\n", $written);
        $this->assertSame($written, Carve::format($written));
        $this->assertStringNotContainsString('"form":"line"', Carve::encodeTree(Carve::parse($written)));
    }

    private static function text(string $value): string
    {
        return '{"type":"text","value":"' . $value . '"}';
    }

    private static function node(string $type, string ...$children): string
    {
        return '{"type":"' . $type . '","children":[' . implode(',', $children) . ']}';
    }
}
