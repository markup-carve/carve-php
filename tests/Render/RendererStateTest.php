<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class RendererStateTest extends TestCase
{
    public function testSourceLineIndexesBelongToEachRender(): void
    {
        $source = "# A\n\n- One\n- Two\n";
        $document = Carve::parse($source);
        $lined = Opts::of(['sourceLines' => true]);

        $first = Carve::render($document, $lined);
        $withoutLines = Carve::render($document);
        $again = Carve::render($document, $lined);

        self::assertSame($first, $again);
        self::assertStringContainsString('<li data-source-line="4">Two</li>', $again);
        self::assertStringNotContainsString('data-source-line', $withoutLines);
    }
}
