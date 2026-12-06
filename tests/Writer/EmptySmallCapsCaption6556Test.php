<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class EmptySmallCapsCaption6556Test extends TestCase
{
    public function testEachCaptionLossIsReportedOnce(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '2.0',
            'children' => [
                [
                    'type' => 'block_quote',
                    'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]]],
                    'caption' => [
                        'type' => 'caption',
                        'children' => [
                            [
                                'type' => 'paragraph',
                                'children' => [
                                    [
                                        'type' => 'strong',
                                        'children' => [['type' => 'small_caps', 'children' => []]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        self::assertSame("> x\n^ {**}\n", $written->source);
        self::assertSame([
            'structure-unspellable /children/0/caption/children/0/children/0',
            'structure-unspellable /children/0/caption/children/0/children/0/children/0',
        ], array_map(static fn ($entry): string => $entry->code . ' ' . $entry->path, $written->diagnostics));
    }
}
