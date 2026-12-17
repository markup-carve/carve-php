<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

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
}
