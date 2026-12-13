<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class AttributeLookingParagraphTest extends TestCase
{
    public function testParsedAndSuppliedParagraphKeepLiteralAttributeLookingLines(): void
    {
        $source = "{#i}\n{k=\"\\\"\"}\n";
        $tree = [
            'astVersion' => '3.0',
            'type' => 'document',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => '{#i}'],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => '{k="\\""}'],
                    ],
                ],
            ],
        ];

        $document = Opts::doc($tree);
        if (!$document instanceof Document) {
            self::fail('The supplied paragraph must decode as a document.');
        }

        self::assertSame($source, Carve::format($source));
        self::assertSame($source, Carve::write($document));
    }
}
