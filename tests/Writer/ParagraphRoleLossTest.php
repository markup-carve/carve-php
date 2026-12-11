<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-157, C2-B-158, C2-B-198, C2-W-117: a paragraph whose written line reads back with another `role` reports it.
 */
final class ParagraphRoleLossTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function cases(): array
    {
        $math = ['type' => 'math', 'display' => true, 'value' => 'x'];
        $image = ['type' => 'image', 'src' => 'i.png', 'alt' => 'a'];
        $paragraph = static fn (array $children, ?string $role = null): array => ['type' => 'paragraph']
            + ($role === null ? [] : ['role' => $role]) + ['children' => $children];

        return [
            'display math without a role' => [$paragraph([$math]), "$$`x`\n", ['field-unspellable /children/0']],
            'an image without a role' => [$paragraph([$image]), "![a](i.png)\n", ['field-unspellable /children/0']],
            'display math with its role' => [$paragraph([$math], 'math'), "$$`x`\n", []],
            'an image with its role' => [$paragraph([$image], 'image'), "![a](i.png)\n", []],
            'display math and text' => [$paragraph([$math, ['type' => 'text', 'value' => ' y']]), "$$`x` y\n", []],
            'a space and an image' => [
                $paragraph([['type' => 'text', 'value' => ' '], $image]),
                " ![a](i.png)\n",
                ['field-unspellable /children/0', 'field-unspellable /children/0/children/0/value'],
            ],
            'display math in a quote' => [
                ['type' => 'block_quote', 'children' => [$paragraph([$math])]],
                "> $$`x`\n",
                ['field-unspellable /children/0/children/0'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $block
     * @param string $source
     * @param list<string> $losses
     *
     * @return void
     */
    #[DataProvider('cases')]
    public function testARoleTheParagraphDoesNotReadBackWithIsReported(array $block, string $source, array $losses): void
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]];
        $result = Writer::writeWithDiagnostics($tree);
        $this->assertSame($source, $result->source);
        $this->assertSame($losses, array_map(static fn ($d): string => $d->code->value . ' ' . $d->path, $result->diagnostics));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedRoles(): array
    {
        $math = ['type' => 'math', 'display' => true, 'value' => 'x'];

        return [
            'a role on text' => [['type' => 'paragraph', 'role' => 'math', 'children' => [['type' => 'text', 'value' => 'q']]]],
            'display math and an empty text' => [
                ['type' => 'paragraph', 'role' => 'math', 'children' => [$math, ['type' => 'text', 'value' => '']]],
            ],
        ];
    }

    /**
     * A role its children do not make is no tree a readonly node holds, so the writer refuses it (carve-php#6658).
     *
     * @param array<string, mixed> $block
     *
     * @return void
     */
    #[DataProvider('refusedRoles')]
    public function testARoleItsChildrenDoNotMakeIsRefused(array $block): void
    {
        $this->expectException(CarveTreeError::class);
        Writer::writeWithDiagnostics(['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]]);
    }
}
