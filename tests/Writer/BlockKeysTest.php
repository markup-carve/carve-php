<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Writer\BlockKeys;
use MarkupCarve\Carve\Writer\CharacterRun;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\RunSpan;
use MarkupCarve\Carve\Writer\RunSpelling;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The key of a quote comes from the runs of its blocks and must be the one that its own run gives.
 */
final class BlockKeysTest extends TestCase
{
    #[TestWith(["> a -- b\n>\n> > c ==> d\n> >\n> > > e %% f\n"])]
    #[TestWith(["> > a\n> ^ b -- c\n> ^ d\n"])]
    #[TestWith(["> - a\n>\n>   > b\n>\n> ```\n> c\n> ```\n"])]
    #[TestWith(["> :::\n> a\n>\n> > b != c\n> :::\n"])]
    #[TestWith([">\n"])]
    public function testAQuoteHasTheKeyOfItsRun(string $source): void
    {
        $quote = Carve::parse($source)->children[0];

        $this->assertInstanceOf(BlockQuote::class, $quote);
        $this->assertSame($this->keyOfRun($quote), (new BlockKeys(new NodeRead()))->of($quote));
        $this->assertNotNull($this->keyOfRun($quote));
    }

    #[TestWith([0, true])]
    #[TestWith([1, false])]
    public function testAQuotePastTheBoundsHasNoKey(int $beyond, bool $hasKey): void
    {
        // Two marks around the quote and a line end for each of its two paragraphs.
        $rest = CharacterRun::MAX_LENGTH - 4 - 150_000 + $beyond;
        $last = $this->paragraph($rest);
        $quote = new BlockQuote([$this->paragraph(150_000), $last]);
        $keys = new BlockKeys(new NodeRead());

        $this->assertSame($hasKey, $keys->of($quote) !== null);
        $this->assertSame($this->keyOfRun($quote), $keys->of($quote));
        $this->assertNotNull($keys->of($last));
    }

    public function testARunStopsAtItsBounds(): void
    {
        $run = (new CharacterRun(new NodeRead()))->add([new Text('é'), new Text(str_repeat('b', CharacterRun::MAX_LENGTH))], '');

        $this->assertTrue($run->full);
        $this->assertCount(CharacterRun::MAX_LENGTH, $run->codes);
        $this->assertCount(CharacterRun::MAX_LENGTH, $run->kinds);
        $this->assertSame([0xC3, 0xA9, 98], array_slice($run->codes, 0, 3));
        $this->assertSame([0, 0, 1], array_slice($run->owners, 0, 3));
    }

    public function testAChainOfQuotesIsReadOnce(): void
    {
        $paragraphs = array_map(fn (): Paragraph => $this->paragraph(1000), range(1, 60));
        $chain = [];
        $block = $paragraphs[0];
        foreach ($paragraphs as $paragraph) {
            $block = new BlockQuote([$paragraph, $block]);
            $chain[] = $block;
        }
        $keyed = static function (array $blocks): void {
            $keys = new BlockKeys(new NodeRead());
            foreach ($blocks as $block) {
                $keys->of($block);
            }
        };

        // The same text at one level. Read again at each level, it costs about 30 times as much.
        $growth = Linearity::excess(static fn () => $keyed($paragraphs), static fn () => $keyed(array_reverse($chain)), 1);
        $this->assertLessThanOrEqual(Linearity::LIMIT, $growth);
    }

    public function testAnUnchangedChainIsNotSpelledForEachQuote(): void
    {
        $flat = new BlockQuote([$this->paragraph(150_000)]);
        $deep = $flat;
        for ($depth = 1; $depth < 195; $depth++) {
            $deep = new BlockQuote([$deep]);
        }
        $keyed = static fn (BlockQuote $quote): ?string => (new BlockKeys(new NodeRead()))->of($quote);

        $growth = Linearity::excess(static fn () => $keyed($flat), static fn () => $keyed($deep), 1);
        $this->assertLessThanOrEqual(Linearity::LIMIT, $growth);
    }

    /**
     * The key of the outer quote takes no more than its bounds, and the inner ones still get theirs.
     */
    public function testAChainPastTheBoundsIsReadUpToThem(): void
    {
        $chain = static function (int $depth, Paragraph $paragraph): BlockQuote {
            $block = new BlockQuote([$paragraph]);
            while (--$depth > 0) {
                $block = new BlockQuote([$paragraph->withChildren($paragraph->children), $block]);
            }

            return $block;
        };
        $paragraph = $this->paragraph(90_000);
        [$short, $long] = [$chain(3, $paragraph), $chain(60, $paragraph)];
        $keyed = static fn (BlockQuote $quote): ?string => (new BlockKeys(new NodeRead()))->of($quote);

        $growth = Linearity::excess(static fn () => $keyed($short), static fn () => $keyed($long), 1);
        $this->assertLessThanOrEqual(Linearity::LIMIT, $growth);

        $keys = new BlockKeys(new NodeRead());
        for ($block = $short; $block instanceof BlockQuote; $block = $block->children[1] ?? null) {
            $this->assertSame($this->keyOfRun($block), $keys->of($block));
        }
        $this->assertNull($keys->of($short));
    }

    public function testAQuotePastTheBoundsKeepsFewOfItsBlocks(): void
    {
        $quote = new BlockQuote(array_map(fn (): Paragraph => $this->paragraph(100_000), range(1, 120)));
        $keys = new BlockKeys(new NodeRead());
        $before = memory_get_usage();

        $this->assertNull($keys->of($quote));
        $this->assertLessThan(5_000_000, memory_get_usage() - $before);
    }

    private function keyOfRun(Node $block): ?string
    {
        $run = (new CharacterRun(new NodeRead()))->add([$block], '');

        $spelling = new RunSpelling();
        $spelling->append($run);

        return $run->full ? null : (new RunSpan($spelling, [0, 0, 0], $spelling->end()))->digest();
    }

    private function paragraph(int $length): Paragraph
    {
        return new Paragraph([new Text(str_repeat('a', $length))]);
    }
}
