<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Under `roundtrip` a diff writes each snippet definition in one template, as the render of the after tree does.
 */
final class DiffSnippetTemplatesTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function documents(): array
    {
        $link = "{\$v}: [k](/w)\n\n";
        $one = '<template data-carve-snippets>{$v}: [k](/w)</template>';

        return [
            'paragraph' => [$link, "a {{ \$v }}\n", $one],
            'link text' => [$link, "a [x {{ \$v }}](/u)\n", $one],
            'list item' => [$link, "- a {{ \$v }}\n", $one],
            'quote' => [$link, "> a {{ \$v }}\n", $one],
            'heading' => [$link, "= a {{ \$v }}\n", $one],
            'table cell' => [$link, "| a {{ \$v }} |\n", $one],
            'strong' => [$link, "*a {{ \$v }}*\n", $one],
            'a definition that uses another' => [
                "{\$s}: q\n\nmid\n\n{\$v}: x {{ \$s }}\n\n",
                "a {{ \$v }}\n",
                '<template data-carve-snippets>{$s}: q</template><template data-carve-snippets>{$v}: x {{ $s }}</template>',
            ],
            'two definitions of one name' => [
                "{\$v}: x\n\nmid\n\n{\$v}: y\n\n",
                "a {{ \$v }}\n",
                '<template data-carve-snippets>{$v}: x</template><template data-carve-snippets>{$v}: y</template>',
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testEachDefinitionIsWrittenOnce(string $definitions, string $use, string $templates): void
    {
        $before = Carve::parse($definitions . $use);
        $after = Carve::parse($definitions . str_replace('a ', 'n a ', $use));

        self::assertSame($templates, $this->templates(Carve::renderDiff($before, $after, new Options(roundtrip: true))));
        self::assertSame($templates, $this->templates(
            Engine::renderDiff(TypedSources::internal($before), TypedSources::internal($after), ['roundtrip' => true]),
        ));
    }

    private function templates(string $html): string
    {
        preg_match_all('~<template.*?</template>~s', $html, $found);

        return implode('', $found[0]);
    }
}
