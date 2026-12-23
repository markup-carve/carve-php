<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ClaimLines;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8602: a nest of claimed divs is written once; the body of an inner div is cut from the lines of the outer one.
 */
final class NestedClaimLines8602Test extends TestCase
{
    /**
     * @return array<string, array{0: (\Closure(string): string)|null}>
     */
    public static function wraps(): array
    {
        return [
            'directly' => [null],
            'in list items' => [self::prefixed('- ', '  ')],
            'in ordered items' => [self::prefixed('10. ', '    ')],
            'in quotes' => [self::prefixed('> ', '> ')],
            'in quotes in items' => [self::prefixed('- > ', '  > ')],
        ];
    }

    /**
     * @param (\Closure(string): string)|null $wrap
     */
    #[DataProvider('wraps')]
    public function testNestIsWrittenOnce(?Closure $wrap): void
    {
        $bodies = self::bodies(self::nest(12, $wrap));
        self::assertCount(12, $bodies);
        for ($level = 1; $level <= 12; $level++) {
            self::assertSame(self::bodies(self::nest($level, $wrap))[0], $bodies[12 - $level], 'level ' . $level);
        }

        $outer = self::outerDiv(self::nest(12, $wrap));
        $lines = new ClaimLines();
        $lines->noteInner($outer, self::written($outer));
        $inner = 0;
        foreach ((new NodeWalker($outer))->walk() as $node) {
            if ($node instanceof Div && $node !== $outer) {
                $inner++;
                self::assertNotNull($lines->bodyOf($node));
            }
        }
        self::assertSame(11, $inner);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function alone(): array
    {
        return [
            // A hard break is a bare line end only inside the hard-break block.
            'hard breaks' => ["::::: details\n{.hardbreaks}\n:::: box\n::: details\na\\\nb\n:::\n::::\n:::::\n", "a\\\nb\n"],
            // The block that needs the repair stands outside the inner div, whose text needs no escape.
            'repair beside' => [
                ":::::: details\n::::: details\n:::: note \"t\"\n\\:::x\n::::\n+ y\n::::::\n x\n",
                "::: note \"t\"\n\\:::x\n:::\n\n+ y\n",
            ],
            // A comment that ends the item leaves the fences in it open.
            'comment ends item' => ["::::: details\n- ::: details\n  ```\n  x\n%% c\n:::::\n", "```\nx\n```\n"],
            // The prefix of the item keeps the plus from attaching; written alone it is escaped.
            'plus in an item' => [":::: details\n- ::: details\n  - +\n  :::\n::::\n", "- \\+\n"],
            // A colon run inside a fence the comment leaves open is no closer.
            'colons in an open fence' => [
                "::::: details\n- ::: details\n  ```\n  x\n  :::\n%% c\n:::::\n",
                "```\nx\n:::\n```\n",
            ],
            // At the depth cap a list marker opens nothing.
            'depth cap' => [
                ":::: details\n" . str_repeat('> ', 198) . "::: details\n" . str_repeat('> ', 198) . "- x\n"
                    . str_repeat('> ', 198) . ":::\n::::\n",
                "\\- x\n",
            ],
        ];
    }

    #[DataProvider('alone')]
    public function testInnerDivKeepsItsOwnSpelling(string $source, string $body): void
    {
        self::assertSame($body, self::bodies($source)[1]);
    }

    /**
     * @return list<string>
     */
    private static function bodies(string $source): array
    {
        $document = Carve::parse($source, Opts::of(['extensions' => ['carve.details']]));
        $bodies = [];
        foreach ((new NodeWalker($document))->walk() as $node) {
            if ($node instanceof BlockExtension && $node->source !== null) {
                $bodies[] = $node->source->body;
            }
        }

        return $bodies;
    }

    private static function outerDiv(string $source): Div
    {
        foreach ((new NodeWalker(Carve::parse($source, null, false)))->walk() as $node) {
            if ($node instanceof Div) {
                return $node;
            }
        }
        self::fail('no div');
    }

    private static function written(Div $div): string
    {
        $document = new Document([new Div($div->children, title: $div->title)], AstVersion::CURRENT);
        $tree = (new ReadonlyInput(positions: false))->tree($document);
        $children = $tree['children'] ?? [];

        return Writer::writeBlocks(is_array($children) ? $children : []);
    }

    /**
     * @param int $depth
     * @param (\Closure(string): string)|null $wrap
     */
    private static function nest(int $depth, ?Closure $wrap): string
    {
        $source = 'x';
        for ($level = 0; $level < $depth; $level++) {
            $run = str_repeat(':', 3 + $level);
            $source = "{$run}details \"t\"\n{$source}\n\npara\n{$run}";
            $source = $wrap === null ? $source : $wrap($source);
        }

        return $source . "\n";
    }

    /**
     * @return \Closure(string): string
     */
    private static function prefixed(string $first, string $rest): Closure
    {
        return static function (string $block) use ($first, $rest): string {
            $out = [];
            foreach (explode("\n", $block) as $at => $line) {
                $out[] = $at === 0 ? $first . $line : ($line === '' ? rtrim($rest) : $rest . $line);
            }

            return implode("\n", $out);
        };
    }
}
