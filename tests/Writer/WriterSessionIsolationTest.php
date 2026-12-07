<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\TestCase;

final class WriterSessionIsolationTest extends TestCase
{
    public function testTwoInterleavedWritesMatchSequentialSessions(): void
    {
        $first = WriterTree::of(Engine::parse("[a][k] and /paired/\n\n[k]: /alpha\n"));
        $second = WriterTree::of(Engine::parse("> a \\* literal\n> b [c](u)\n"));

        $sequentialFirst = (new WriteSession())->write($first);
        $sequentialSecond = (new WriteSession())->write($second);

        $firstSession = new WriteSession();
        $secondSession = new WriteSession();
        $firstSession->bareCandidate($first);
        $secondSession->bareCandidate($second);
        $interleavedSecond = $secondSession->write($second);
        $interleavedFirst = $firstSession->write($first);

        self::assertSame($sequentialFirst, $interleavedFirst);
        self::assertSame($sequentialSecond, $interleavedSecond);
    }
}
