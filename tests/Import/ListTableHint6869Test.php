<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\Bbcode\BbcodeImporter;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Option\ImportFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A flattened table names the option that keeps its blocks (carve-js#6869), as the carve-js test of the same name.
 */
final class ListTableHint6869Test extends TestCase
{
    /**
     * @var string
     */
    private const HINT = 'The blocks in the cells of this table were flattened; the import option listTable (--list-table) keeps them';

    /**
     * @var string
     */
    private const LIST = '<table><tr><th>A</th></tr><tr><td><ul><li>x</li><li>y</li></ul></td></tr></table>';

    public function testSaysItOnceAndKeepsTheRecord(): void
    {
        $result = HtmlImporter::import(self::LIST);
        $cell = '/children/0/children/1/children/0/children/0';
        self::assertSame("|= A |\n| x y |\n", $result->source);
        self::assertSame(
            [
                $cell, "$cell/children/0/children/0", "$cell/children/0/children/0/children/0",
                "$cell/children/0/children/1", "$cell/children/0/children/1/children/0",
            ],
            array_map(static fn (Diagnostic $d): ?string => $d->path, $result->diagnostics),
        );
        self::assertSame([$cell], self::hints($result));
    }

    #[DataProvider('blocks')]
    public function testOneMessageForTwoCells(string $cell): void
    {
        $result = HtmlImporter::import("<table><tr><td>$cell</td><td>$cell</td></tr></table>");
        self::assertSame(['/children/0/children/0/children/0/children/0'], self::hints($result));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blocks(): array
    {
        return [
            'two paragraphs' => ['<p>x</p><p>y</p>'],
            'code block' => ['<pre><code>x</code></pre>'],
            'heading' => ['<h2>x</h2>'],
            'quote' => ['<blockquote><p>x</p></blockquote>'],
            'description list' => ['<dl><dt>a</dt><dd>b</dd></dl>'],
            'nested table' => ['<table><tr><td><ul><li>n</li></ul></td></tr></table>'],
        ];
    }

    public function testOneMessageForEachTable(): void
    {
        self::assertSame(
            ['/children/0/children/1/children/0/children/0', '/children/1/children/0/children/1/children/0/children/0'],
            self::hints(HtmlImporter::import(self::LIST . '<blockquote>' . self::LIST . '</blockquote>')),
        );
    }

    public function testSkipsAParagraphCell(): void
    {
        self::assertSame([], self::hints(HtmlImporter::import('<table><tr><td><p>x</p></td></tr></table>')));
        self::assertSame(
            ['/children/0/children/0/children/0/children/1'],
            self::hints(HtmlImporter::import('<table><tr><td><p>x</p></td><td><ul><li>y</li></ul></td></tr></table>')),
        );
    }

    public function testNamesTheFirstCellOfARowSpanTableAndNoTableInACaption(): void
    {
        self::assertSame(
            ['/children/0/children/0/children/0/children/0'],
            self::hints(HtmlImporter::import(
                '<table><tr><td><h2>a</h2></td><td rowspan=2><h2>b</h2></td></tr><tr><td><h2>c</h2></td></tr></table>',
            )),
        );
        self::assertCount(1, self::hints(HtmlImporter::import(
            '<table><tr><th scope=rowgroup><table><tr><td><h2>a</h2></td></tr></table></th><td><h2>b</h2></td></tr></table>',
        )));
        self::assertSame([], self::hints(HtmlImporter::import(
            '<table><caption><table><tr><td><h2>a</h2></td></tr></table></caption><tr><td>b</td></tr></table>',
        )));
    }

    public function testSaysNothingWithTheOptionOrWhereItIsRefused(): void
    {
        self::assertSame([], self::hints(HtmlImporter::import(self::LIST, ['listTable' => true])));
        self::assertSame([], self::hints((new HubImporter())->import(self::LIST, ImportFormat::Gfm)));
        self::assertSame([], self::hints((new BbcodeImporter())->import('[table][tr][td][list][*]x[*]y[/list][/td][/tr][/table]')));
    }

    /**
     * @return array<string|null>
     */
    private static function hints(ImportResult $result): array
    {
        return array_values(array_map(
            static fn (Diagnostic $d): ?string => $d->path,
            array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->message === self::HINT),
        ));
    }
}
