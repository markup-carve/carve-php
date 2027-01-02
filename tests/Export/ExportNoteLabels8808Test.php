<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-098: the labels of the notes in an export of a document with includes (markup-carve/carve#8808).
 */
final class ExportNoteLabels8808Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'b' => "b[^1]\n\n[^1]: note B\n",
        'up' => "c[^1]\n",
        'deep' => "d[^1]\n\n{{ b }}\n",
        'both' => "b[^1]^[own]\n\n[^1]: note B[^2]\n\n[^1]: lost\n\n[^2]: second\n\n[^u]: unused[^1]\n",
        'heads' => "x[^1]\n\n[^1]: = N\n",
        'two' => "b[^1-2]\n\n[^1-2]: note B\n",
        'child' => "{{ \$s }}\n\n[^n]: own\n",
        'define' => "{\$s}: x[^1]\n\n[^1]: note B\n",
        'use' => "{{ \$s }} y[^n]\n\n[^n]: own\n",
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'a later note' => [
                "a[^1]\n\n[^1]: note A\n\n{{ b }}\n",
                "a[^1]\n\nb[^1-2]\n\n[^1]: note A\n[^1-2]: note B\n",
            ],
            'the first reference in the included file' => [
                "{{ b }}\n\na[^1]\n\n[^1]: note A\n",
                "b[^1]\n\na[^1-2]\n\n[^1]: note B\n[^1-2]: note A\n",
            ],
            'a file included twice' => [
                "{{ b }}\n\n{{ b }}\n",
                "b[^1]\n\nb[^1-2]\n\n[^1]: note B\n[^1-2]: note B\n",
            ],
            'a note of the parent' => [
                "a[^1]\n\n[^1]: note A\n\n{{ up }}\n",
                "a[^1]\n\nc[^1]\n\n[^1]: note A\n",
            ],
            'a nested include' => [
                "a[^1]\n\n[^1]: note A\n\n{{ deep }}\n",
                "a[^1]\n\nd[^1]\n\nb[^1-2]\n\n[^1]: note A\n[^1-2]: note B\n",
            ],
            'a taken label' => [
                "a[^1] x[^1-2]\n\n[^1]: note A\n\n[^1-2]: note X\n\n{{ b }}\n",
                "a[^1] x[^1-2]\n\nb[^1-3]\n\n[^1]: note A\n[^1-2]: note X\n[^1-3]: note B\n",
            ],
            'an unused note' => [
                "a\n\n[^1]: note A\n\n{{ b }}\n",
                "a\n\nb[^1]\n\n[^1-2]: note A\n[^1]: note B\n",
            ],
            'a reference with no note' => [
                "p[^1]\n\n{{ b }}\n",
                "p\\[^1\\]\n\nb[^1]\n\n[^1]: note B\n",
            ],
            'an include in a quote' => [
                "> {{ b }}\n\na[^1]\n\n[^1]: note A\n",
                "> b[^1]\n\na[^1-2]\n\n[^1]: note B\n[^1-2]: note A\n",
            ],
            'notes in notes' => [
                "a[^1]\n\n[^1]: note A\n\n{{ both }}\n",
                "a[^1]\n\nb[^1-2][^3]\n\n[^1]: note A\n[^3]: own\n[^1-2]: note B[^2]\n[^2]: second\n[^u]: unused[^1-2]\n",
            ],
            'headings in notes' => [
                "a[^1]\n\n{{ heads }}\n\n</#M>\n\n[^1]: = M\n",
                "a[^1]\n\nx[^1-2]\n\n[M](#m)\n\n[^1-2]: # N\n[^1]: # M\n",
            ],
            'headings of one text in notes' => [
                "a[^1]\n\n{{ heads }}\n\n</#N> </#N-2>\n\n[^1]: = N\n",
                "a[^1]\n\nx[^1-2]\n\n[N](#n) [N](#n-1)\n\n[^1-2]: # N\n[^1]: # N\n",
            ],
            'a cell of a list table' => [
                "::: list-table \"C[^1]\"\n- - q[^1]\n  - {{ b }}\n:::\n\n[^1]: note A\n",
                "|  |  |\n| --- | --- |\n| q[^1] | b[^1-2] |\n\nC[^1]\n\n[^1-2]: note B\n[^1]: note A\n",
            ],
            'a snippet of the parent' => [
                "{\$s}: x[^n]\n\n{{ use }}\n\nz[^n]\n\n[^n]: of the document\n",
                "x[^n] y[^n-2]\n\nz[^n]\n\n[^n-2]: own\n[^n]: of the document\n",
            ],
            'a snippet before the include of its definition' => [
                "a[^1] {{ \$s }}\n\n{{ define }}\n\n[^1]: note A\n",
                "a[^1] x[^1-2]\n\n[^1-2]: note B\n[^1]: note A\n",
            ],
            'an include in a used note' => [
                "a[^1]\n\n[^1]: note A\n\n    {{ b }}\n",
                "a[^1]\n\n[^1]: note A\n\n    b[^1-2]\n[^1-2]: note B\n",
            ],
            'an include in an unused note' => [
                "a\n\n[^1]: note A\n\n    {{ b }}\n\n[^z]: last\n\n{{ b }}\n",
                "a\n\nb[^1]\n\n[^1-2]: note A\n\n    b[^1-3]\n[^1-3]: note B\n[^z]: last\n[^1]: note B\n",
            ],
            'a snippet of an include in a duplicate' => [
                "a[^1] {{ \$s }}\n\n[^1]: note A\n\n[^1]: lost\n\n    {{ define }}\n",
                "a[^1] x[^1-2]\n\n[^1]: note A\n[^1-2]: note B\n",
            ],
            'an include in a duplicate' => [
                "a[^1]\n\n{\$s}: s\n\n[^1]: note A\n\n[^1]: lost\n\n    {{ b }}\n\n{{ \$s }}\n",
                "a[^1]\n\ns\n\n[^1]: note A\n",
            ],
            'an unused note beside a snippet of the parent' => [
                "{\$s}: x[^n]\n\n{{ child }}\n\n[^n]: of the document\n",
                "x[^n]\n\n[^n-2]: own\n[^n]: of the document\n",
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testMarkdown(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', self::tree($source)));
        // A tree that no parse made is resolved again for the export.
        self::assertSame($expected, Carve::writeTo('markdown', Carve::decodeTree(Carve::encodeTree(self::tree($source)))));
    }

    public function testASecondLabelWithANumberIsNotSplit(): void
    {
        $tree = self::tree("a[^1-2]\n\n[^1-2]: note A\n\n{{ two }}\n");

        self::assertSame("a[^1-2]\n\nb[^1-2-2]\n\n[^1-2]: note A\n[^1-2-2]: note B\n", Carve::writeTo('markdown', $tree));
    }

    public function testPlainTextAndTheTerminal(): void
    {
        $tree = self::tree("a[^1]\n\n[^1]: note A\n\n{{ b }}\n");

        self::assertSame("a[1]\n\nb[1-2]\n\n[^1]: note A\n[^1-2]: note B\n", Carve::writeTo('plain', $tree));
        self::assertStringContainsString('[^1-2]', Carve::writeTo('ansi', $tree));
        $tree = self::tree("a[^1]\n\n[^1]: note A\n\n    {{ b }}\n");
        self::assertSame("a[1]\n\n[^1]: note A\n\nb[1-2]\n[^1-2]: note B\n", Carve::writeTo('plain', $tree));
        self::assertSame("p[^1]\n\nb[1]\n\n[^1]: note B\n", Carve::writeTo('plain', self::tree("p[^1]\n\n{{ b }}\n")));
    }

    private static function tree(string $source): Document
    {
        $resolver = static function (IncludeRequest $request): IncludeResponse {
            return new IncludeResponse(text: self::FILES[$request->path], id: $request->path);
        };

        return Carve::parse($source, new Options(includes: new Includes($resolver), extensions: [ListTable::bundle()]));
    }
}
