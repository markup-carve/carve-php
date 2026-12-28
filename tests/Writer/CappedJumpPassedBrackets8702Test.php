<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-I-118: the jump over capped bracket runs passes over the brackets that no round asks for (carve#8702).
 */
final class CappedJumpPassedBrackets8702Test extends TestCase
{
    #[DataProvider('runs')]
    public function testLeavesPassedBracketsBare(string $text, string $expected): void
    {
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph([new Text($text)])]));

        WrittenAs::assert($expected . "\n", $written->source);
        self::assertSame([], $written->diagnostics);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function runs(): iterable
    {
        yield 'one bracket passed over in each run' => [
            '[[^[[[^[[[^[[[^[[[^[*/}^[x]',
            '\[\[^\[[\[^\[[\[^\[[\[^\[[\[^\[*/}^\[x]',
        ];

        yield 'runs of another kind before' => [
            str_repeat('[^[', 8) . '[[^' . str_repeat('[[^', 4) . '[*/}^[x]',
            str_repeat('\[^\[', 8) . '[\[^' . str_repeat('\[\[^', 4) . '\[*/}^\[x]',
        ];

        yield 'one longer run between even ones' => [
            '[^[[^[[^[[^[[^[[^[[^[[[^[[^[[^[[^[[^[*/}^[x] [c]',
            '\[^\[\[^\[\[^\[\[^\[\[^\[\[^\[\[^\[[\[^\[\[^\[\[^\[\[^\[\[^\[*/}^\[x] \[c]',
        ];
    }

    #[DataProvider('pastCapRuns')]
    public function testKeepsEmphasisBehindBareBracketsPastTheCap(string $run): void
    {
        $inlines = [];
        for ($count = 0; $count < 205; $count++) {
            array_push($inlines, new Strong([new Text('q')]), new Text($run));
        }
        $inlines[] = new Text('[*/}^[x]');
        $written = Carve::writeWithDiagnostics(new Document([new Paragraph($inlines)]));

        self::assertSame([], $written->diagnostics);
        self::assertDoesNotMatchRegularExpression('/(?<!\\\\)\[/', $written->source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pastCapRuns(): iterable
    {
        yield 'runs of three' => ['[[[^'];
        yield 'runs of two' => ['[[^'];
    }
}
