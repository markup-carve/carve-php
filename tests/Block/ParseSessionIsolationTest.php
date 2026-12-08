<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Block\ParseSession;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\TestCase;

final class ParseSessionIsolationTest extends TestCase
{
    public function testFindingsAndFramesBelongToOneParse(): void
    {
        $open = "```js\nx";
        $openSink = new TreeSink($open);
        $openSession = new ParseSession($openSink);
        $openFrame = $openSession->parse($open);
        self::assertSame($openSink->findings, $openSession->findings);
        self::assertSame(strlen($open), $openFrame->end);
        self::assertSame('unclosed-code-fence', $openSession->findings->finish($openSink->root)[0]->code);

        $closed = "= Heading\n\nA /sentence/.\n";
        $closedSink = new TreeSink($closed);
        $closedSession = new ParseSession($closedSink);
        $closedFrame = $closedSession->parse($closed);
        self::assertNotSame($openSession->findings, $closedSession->findings);
        self::assertSame(strlen($closed), $closedFrame->end);
        self::assertSame(0, $closedSession->findings->count());
        $expected = Engine::toJson($closed);
        Engine::toJson($open);
        self::assertSame($expected, Engine::toJson($closed));
    }
}
