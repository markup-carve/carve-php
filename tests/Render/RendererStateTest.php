<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class RendererStateTest extends TestCase
{
    public function testSourceLineIndexesBelongToEachRender(): void
    {
        $source = "# A\n\n- One\n- Two\n";
        $document = Engine::parse($source);
        $plain = Options::from([], ['parse', 'resolve', 'render']);
        $lined = Options::from(['sourceLines' => true], ['parse', 'resolve', 'render']);

        [$first] = HtmlRenderer::renderWithLog($document, $lined, $source);
        [$withoutLines] = HtmlRenderer::renderWithLog($document, $plain, $source);
        [$again] = HtmlRenderer::renderWithLog($document, $lined, $source);

        self::assertSame($first, $again);
        self::assertStringContainsString('<li data-source-line="4">Two</li>', $again);
        self::assertStringNotContainsString('data-source-line', $withoutLines);
    }
}
