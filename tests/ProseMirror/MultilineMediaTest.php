<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class MultilineMediaTest extends TestCase
{
    public function testEditedMediaUsesTheLineBreaksItsContainerCanSpell(): void
    {
        $renderer = new ProseMirrorRenderer();
        $bridge = new ProseMirrorToCarve();
        foreach (
            [
                '![aLFb](/u)' => "![a\nb](/u)",
                '> ![aLFb](/u)' => "> ![a\n> b](/u)",
                '- ![aLFb](/u)' => "- ![a\n  b](/u)",
                "![aLFb](/u)\n^ C" => "![a  b](/u)\n^ C",
                "|= h |\n| ![aLFb](/u) |" => "|= h |\n| ![a  b](/u) |",
                'x ![aLFb](/u)' => "x ![a\nb](/u)",
                '$$`aLFb`' => "$$`a\nb`",
            ] as $input => $want
        ) {
            $json = json_encode($renderer->renderSource($input . "\n"), JSON_THROW_ON_ERROR);
            $edit = str_starts_with($input, '$') ? '\r\n' : ' \r\n\t\n ';
            self::assertSame($want . "\n", $bridge->convert(str_replace('LF', $edit, $json)));
        }
        $image = ['type' => 'image', 'attrs' => ['alt' => "a\nb", 'src' => '/u']];
        self::assertSame("![a\nb](/u)\n", $bridge->convert(['type' => 'doc', 'content' => [$image]]));
    }

    public function testUnchangedUnspellableMediaRetainsTheTypedTree(): void
    {
        $renderer = new ProseMirrorRenderer();
        $bridge = new ProseMirrorToCarve();
        foreach (['![aLFb](/u)', "![aLFb](/u)\n^ C", 'x ![aLFLFb](/u)', '$$`aLFb`'] as $input) {
            $json = Carve::encodeTree(Carve::parse($input, positions: false));
            $tree = Carve::decodeTree(str_replace('LF', '\n', $json));
            self::assertEquals($tree->children, $bridge->toTree($renderer->render($tree))->children);
        }
    }

    public function testCaptionedMathRetainsItsRoleAndEscapedSpacesSurvive(): void
    {
        $renderer = new ProseMirrorRenderer();
        $bridge = new ProseMirrorToCarve();
        $doc = $renderer->renderJson(Carve::parse("$$`aLFb`\n^ C"));
        $tree = $bridge->toTree(str_replace('LF', '\n', $doc));
        self::assertStringContainsString('"role":"math"', Carve::encodeTree($tree));
        $doc = $renderer->renderJson(Carve::parse('![aLFb](/u)'));
        $saved = $bridge->savedTree(str_replace('LF', '\\\\ \n', $doc));
        self::assertSame("a\\ \nb", $saved['tree']['children'][0]['children'][0]['alt']);
    }
}
