<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\TestCase;

final class ConvertWithDiagnosticsTest extends TestCase
{
    public function testConvertWithDiagnosticsReturnsSourceAndOnlyItsOwnWriterLosses(): void
    {
        $paragraph = static fn (string $text): array => [
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => $text]],
        ];
        $doc = [

            'type' => 'doc',
            'content' => [
                [
                    'type' => 'table',
                    'content' => [
                        [

                            'type' => 'tableRow',
                            'content' => [
                                [
                                    'type' => 'tableHeader',
                                    'content' => [$paragraph('H')],
                                ],
                            ],
                        ],
                        [

                            'type' => 'tableRow',
                            'content' => [
                                [
                                    'type' => 'tableCell',
                                    'content' => [$paragraph('two'), $paragraph('paras')],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $bridge = new ProseMirrorToCarve();
        $result = $bridge->convertWithDiagnostics($doc);
        self::assertSame("|= H |\n| two paras |\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/1/children/0/children/0', $result->diagnostics[0]->path);
        $this->expectException(CarveWriteError::class);
        $this->expectExceptionMessage('structure-unspellable');
        $bridge->convert($doc);
    }

    public function testDiagnosticConversionUsesTheSameRoleAdjustedTree(): void
    {
        $doc = [

            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph', 'content' => [
                        [
                            'type' => 'image',
                            'attrs' => ['src' => 'a.png', 'alt' => 'A'],
                        ],
                    ],
                ],
            ],
        ];
        $bridge = new ProseMirrorToCarve();
        $source = $bridge->convert($doc);
        $result = $bridge->convertWithDiagnostics($doc);
        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame([], Carve::writeWithDiagnostics(Opts::document($bridge->savedTree($doc)['tree']))->diagnostics);
    }
}
