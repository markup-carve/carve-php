<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-118 and C2-W-088: text openers across spans must leave room for the next span at the cap.
 */
final class DepthCapOpeners8029Test extends TestCase
{
    /**
     * @return array<string, array{int, string, string}>
     */
    public static function shapes(): array
    {
        return [
            'brace exposes a bare star' => [201, '{*x} ', str_repeat('[r]{}{*x} ', 199) . '[r]{}\\{\\*x} [r]{}{*x}' . "\n"],
            'bare star' => [201, '*x ', str_repeat('[r]{}*x ', 199) . '[r]{}\\*x [r]{}*x' . "\n"],
            'literal star run' => [201, '**x {=y} ', str_repeat('[r]{}**x {=y} ', 199) . '[r]{}**x \\{=y} [r]{}**x {=y}' . "\n"],
            'literal slash run' => [201, '//x {=y} ', str_repeat('[r]{}//x {=y} ', 199) . '[r]{}//x \\{=y} [r]{}//x {=y}' . "\n"],
            'two brace openers per text' => [
                102, '{=x}{_y} ', str_repeat('[r]{}{=x}{_y} ', 99) . '[r]{}{=x}\\{_y} [r]{}\\{=x}\\{_y} [r]{}{=x}{_y}' . "\n",
            ],
        ];
    }

    #[DataProvider('shapes')]
    public function testCappedTextOpenersReadBack(int $count, string $text, string $expected): void
    {
        $children = [];
        for ($i = 0; $i < $count; $i++) {
            $children[] = ['type' => 'span', 'children' => [['type' => 'text', 'value' => 'r']]];
            $children[] = ['type' => 'text', 'value' => $text];
        }
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];
        $result = Writer::writeWithDiagnostics($tree);
        self::assertSame([], $result->diagnostics);
        WrittenAs::assert($expected, $result->source);
    }
}
