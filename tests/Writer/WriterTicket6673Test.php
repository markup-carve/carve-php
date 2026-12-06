<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class WriterTicket6673Test extends TestCase
{
    public function testCommentAtEndOfItemKeepsOutsideParagraph(): void
    {
        $source = " . q\n\n%% x\n ---toml\n";
        $expected = " . q\n\n   %% x\n\n ---toml\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertTrue(TreeEquality::equal(
            TreeEncoder::decodedForWriter(Engine::parse($source)),
            TreeEncoder::decodedForWriter(Engine::parse($result->source)),
        ));
    }
}
