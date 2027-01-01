<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\DiffDefinitions;
use PHPUnit\Framework\TestCase;

final class DiffDefinitionsTest extends TestCase
{
    public function testFragmentTakesOnlyTheDefinitionsItNames(): void
    {
        $a = ['type' => 'link_reference_definition', 'key' => 'a'];
        $b = ['type' => 'link_reference_definition', 'key' => 'b'];
        $note = [
            'type' => 'footnote',
            'key' => 'n',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'link', 'key' => 'c', 'children' => [['type' => 'text', 'value' => 'y']]],
                    ],
                ],
            ],
        ];
        $c = ['type' => 'link_reference_definition', 'key' => 'c'];
        $duplicate = ['type' => 'link_reference_definition', 'key' => 'a', 'value' => 'second'];
        $abbreviation = ['type' => 'abbreviation_def', 'key' => 'HTML'];
        $snippet = ['type' => 'snippet_definition', 'name' => 'v', 'children' => [['type' => 'text', 'value' => 'S']]];
        $paragraph = [
            'type' => 'paragraph',
            'children' => [
                ['type' => 'link', 'key' => 'a', 'children' => [['type' => 'text', 'value' => 'x']]],
                ['type' => 'footnote_ref', 'key' => 'n'],
            ],
        ];
        $definitions = new DiffDefinitions([
            'type' => 'document',
            'children' => [
                $a, $b, $note, $c, $duplicate, $abbreviation, $snippet, $paragraph,
            ],
        ]);

        self::assertSame([$a, $note, $c, $duplicate], $definitions->for($paragraph));
        self::assertSame([], $definitions->for(['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]]));
        self::assertSame([$a, $b, $note, $c, $duplicate, $abbreviation, $snippet], $definitions->all());
    }

    public function testUnusedDefinitionsLeaveTheDiffUnchanged(): void
    {
        $before = "Para [x][a] and HTML[^n].\n\n- item [b][]\n";
        $after = "Para [x][a] and HTML[^n] more.\n\n- item [b][]\n- new\n";
        $defs = "\n[a]: /a\n\n[b]: /b\n\n[^n]: note\n\n*[HTML]: Hyper\n";
        $unused = '';
        for ($i = 0; $i < 40; $i++) {
            $unused .= "\n[u$i]: /u$i\n\n[^m$i]: unused [x][a]\n\n*[T$i]: Term\n";
        }

        self::assertSame(
            Carve::renderDiff(Carve::parse($before . $defs), Carve::parse($after . $defs)),
            Carve::renderDiff(Carve::parse($before . $defs . $unused), Carve::parse($after . $defs . $unused)),
        );
    }

    public function testAnIncludedFileWithoutDefinitionsAddsNoScope(): void
    {
        $link = ['type' => 'link_reference_definition', 'key' => 'k', 'href' => '/a'];
        $text = ['type' => 'paragraph', 'children' => [['type' => 'link', 'key' => 'k', 'children' => []]]];
        $inner = ['type' => 'include', 'path' => 'inner', 'children' => [$text]];
        $outer = ['type' => 'include', 'path' => 'outer', 'children' => [$link, $inner]];
        $blocks = (new DiffDefinitions(['type' => 'document', 'children' => []]))->inPlace([$outer]);
        $file = $blocks[1][DiffDefinitions::FIELD] ?? null;

        self::assertInstanceOf(DiffDefinitions::class, $file);
        self::assertSame([['children' => [$text, $link]] + $outer], array_map(
            static fn (array $block): array => ['children' => $block['children'] ?? []] + $block,
            $file->around($text),
        ));
    }
}
