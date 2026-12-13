<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class GeneratedWrite7330Test extends TestCase
{
    public function testGeneratedAndReadbackPathsKeepCanonicalSource(): void
    {
        $sources = [
            "= Heading\n\nPlain prose with *strong* text.\n",
            "See the [guide]\\(new in 2.0) first.\n\n[guide]: /guide\n",
            '*\\ \\*"*',
            '^[\\` ];`',
        ];
        $renderer = new ProseMirrorRenderer();
        $converter = new ProseMirrorToCarve();
        foreach ($sources as $source) {
            $tree = Carve::parse($source);
            $editor = $renderer->renderJson($tree);
            $expected = Carve::write($tree);

            self::assertSame($expected, $converter->convert($editor));
            self::assertSame($expected, $converter->convertWithDiagnostics($editor)->source);
        }
    }

    public function testDeepEditorDataRetainsWriterDiagnostics(): void
    {
        $data = 'x';
        for ($depth = 0; $depth < 511; $depth++) {
            $data = ['a' => $data];
        }
        $editor = [
            'type' => 'doc',
            'attrs' => ['carve' => ['data' => ['x.y' => $data]]],
            'content' => [],
        ];

        $written = (new ProseMirrorToCarve())->convertWithDiagnostics($editor);

        self::assertNotEmpty($written->diagnostics);
    }
}
