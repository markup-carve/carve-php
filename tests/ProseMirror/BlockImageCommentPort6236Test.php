<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 tests/TestCase/Ast/BlockImageKeepsItsAttributeLineTest.php, "with a comment".
 */
final class BlockImageCommentPort6236Test extends TestCase
{
    public function testCommentAfterBlockImageKeepsItsRole(): void
    {
        $source = "![a](/i.png)\n%% note\n";
        $bridge = new ProseMirrorToCarve();
        $pm = (new ProseMirrorRenderer())->render(Engine::parse($source));
        $tree = $bridge->toTree($pm);

        $this->assertSame('image', $tree['children'][0]['role'] ?? null);
        $this->assertSame('<img src="/i.png" alt="a">', Carve::render(Opts::doc($tree)));
        $this->assertSame('<img src="/i.png" alt="a">', Carve::render(Carve::parse($bridge->convert($pm))));
    }

    public function testAttributeLineStaysOnBlockImage(): void
    {
        $source = "{.c}\n![a][ex]\n%% note\n\n[ex]: /i.png {.wide}\n";
        $bridge = new ProseMirrorToCarve();
        $pm = (new ProseMirrorRenderer())->render(Engine::parse($source));
        $tree = $bridge->toTree($pm);

        $this->assertSame('image', $tree['children'][0]['role'] ?? null);
        $this->assertSame(Carve::toHtml($source), Carve::render(Opts::doc($tree)));
        $this->assertSame(Carve::toHtml($source), Carve::toHtml($bridge->convert($pm)));
    }
}
