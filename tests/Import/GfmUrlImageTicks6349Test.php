<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmUrlImageTicks6349Test extends TestCase
{
    public function testBareUrlStartsAfterCode(): void
    {
        $result = Carve::importDocument('`c`http://a.com', ...Opts::import(['from' => 'gfm']));

        self::assertSame("`c`[http://a.com](http://a.com)\n", $result->source);
    }

    public function testBareUrlStartsAfterNumberAndPeriodLikeCurrentJs(): void
    {
        self::assertSame(
            "1[http://a.com](http://a.com)\n",
            Carve::importDocument('1http://a.com', ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "a.[http://a.com](http://a.com)\n",
            Carve::importDocument('a.http://a.com', ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testBareUrlKeepsDestinationBackticks(): void
    {
        $result = Carve::importDocument('http://a.com`c`', ...Opts::import(['from' => 'gfm']));

        self::assertSame("[http://a.com\\`c\\`](http://a.com`c`)\n", $result->source);
    }

    public function testUrlInsideAnUnclosedLinkLabelStaysText(): void
    {
        foreach (['[a.http://a.com', '[a http://a.com'] as $input) {
            self::assertSame($input . "\n", Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        }
    }

    public function testBracketInUrlOrCodeDoesNotStartALinkLabel(): void
    {
        self::assertSame(
            "[http://a.com/\\[abc](http://a.com/%5Babc) [http://b.com](http://b.com)\n",
            Carve::importDocument('http://a.com/[abc http://b.com', ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "`[` [http://a.com](http://a.com)\n",
            Carve::importDocument('`[` http://a.com', ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testEscapedImageAltTicksDoNotPairWithNeighboringText(): void
    {
        self::assertSame(
            "a\\`\\` ![\\`](x) a\\`b\\`\n",
            Carve::importDocument('<p>a`` <img src="x" alt="`"> a`b`</p>', ...Opts::import(['from' => 'html']))->source,
        );
    }

    public function testImageTicksStayInTheTextPlan(): void
    {
        $result = Carve::importDocument('<p>a`b <img src="p`q.png" alt="i`"></p>', ...Opts::import(['from' => 'html']));

        self::assertSame("a\\`b ![i\\`](p`q.png)\n", $result->source);
        self::assertStringNotContainsString('<code>', Carve::render($result->source));
        $read = json_decode(Carve::encodeTree(Carve::parse($result->source)), true, 512, JSON_THROW_ON_ERROR);
        $imported = json_decode(Carve::encodeTree($result->tree), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue(TreeEquality::equal($read, $imported));
    }
}
