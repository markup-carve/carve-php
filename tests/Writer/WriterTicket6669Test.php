<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriterTicket6669Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function closedEnds(): array
    {
        return [
            'line block' => ["- a\n\n  ::: |\n  x\n  :::\n---son\n"],
            'empty quote' => ["- >\n---l\n"],
            'closed div' => ["- a\n\n  ::: note\n  x\n  :::\n---son\n"],
            'closed fence' => ["- a\n\n  ```\n  x\n  ```\n---son\n"],
        ];
    }

    #[DataProvider('closedEnds')]
    public function testClosedEndKeepsDirectParagraph(string $source): void
    {
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertTrue(TreeEquality::equal(
            TreeEncoder::decodedForWriter(Engine::parse($source)),
            TreeEncoder::decodedForWriter(Engine::parse($result->source)),
        ));
    }
}
