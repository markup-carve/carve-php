<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-012, C2-W-117: the text of a block in a caption or a cell keeps its escapes and all of its parts.
 */
final class FlattenedBlockText7483Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function blocks(): array
    {
        return [
            'a pair in one block' => ['<ul><li>*a*</li></ul>', '\\*a*'],
            'a pair across two paragraphs' => ['<p>*a</p><p>b*</p>', '\\*a b*'],
            'a link across two items' => ['<ul><li>[a</li><li>b](u)</li></ul>', '\\[a b](u)'],
            'text beside real markup' => ['<ul><li><b>a</b></li><li>*b*</li></ul>', '*a* \\*b*'],
            'markup beside an escape' => ['<ul><li><b>E</b></li><li>*x*</li></ul>', '*E* \\*x*'],
            'text of a code block' => ['<pre>*a*</pre>', '\\*a*'],
            'lines of code' => ["<pre>a\n\n  b\n</pre>", 'a b'],
            'an admonition title' => ['<aside class="admonition note"><p class="admonition-title">T</p><p>b</p></aside>', 'T b'],
            'a table caption' => ['<table><caption>K</caption><tr><td>A</td></tr></table>', 'K A'],
            'a figure caption' => ['<figure><img src=j alt=y><figcaption>K</figcaption></figure>', '![y](j) K'],
            'a code caption' => ['<figure><pre>x</pre><figcaption>K</figcaption></figure>', 'x K'],
            'a nested code block' => ['<ul><li>A<pre>x</pre></li></ul>', 'A x'],
        ];
    }

    #[DataProvider('blocks')]
    public function testTextOfBlock(string $html, string $text): void
    {
        $figure = '<figure><img src=i alt=x><figcaption>' . $html . '</figcaption></figure>';
        self::assertSame("![x](i)\n^ " . $text . "\n", Carve::importDocument($figure)->source);
        self::assertSame('| ' . $text . " |\n", self::cell($html));
    }

    public function testBreakInCellIsSpace(): void
    {
        self::assertSame("| a{/b c/} d e |\n", self::cell('<ul><li>a<em>b<br>c</em></li><li>d<br>e</li></ul>'));
    }

    public function testEmphasisBesideEscapeStaysBare(): void
    {
        self::assertSame("| *E* [x] |\n", self::cell('<ul><li><b>E</b></li><li>[x]</li></ul>'));
    }

    public function testCaptionWithoutTextIsLeftOut(): void
    {
        $result = Carve::importDocument('<figure><img src=i alt=x><figcaption><hr></figcaption></figure>');
        self::assertSame("![x](i)\n", $result->source);
        self::assertSame(['/children/0/caption', '/children/0/caption/children/0'], self::paths($result->diagnostics));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function lineEnds(): array
    {
        return [
            'a line comment' => [['type' => 'comment', 'form' => 'line', 'value' => 'k'], ''],
            'a hard break with attributes' => [['type' => 'hard_break', 'attrs' => ['id' => 'x']], '/attrs'],
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param string $field
     */
    #[DataProvider('lineEnds')]
    public function testLineEndInCellIsReported(array $node, string $field): void
    {
        // The space at the line end is dropped (C2-W-151), and the path still names the supplied tree.
        $break = [self::text('a '), ['type' => 'text', 'value' => ' '], $node, self::text('b')];
        $cell = ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'paragraph', 'children' => $break]]];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];
        $table = ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
        $written = Carve::writeWithDiagnostics(Opts::doc(['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]]));
        self::assertSame("| a b |\n", preg_replace('/ +/', ' ', $written->source));
        $path = '/children/0/children/0/children/0/children/0';
        self::assertSame([$path, $path . '/children/0/children/2' . $field], self::paths($written->diagnostics));
    }

    public function testLabelAndRawContent(): void
    {
        $div = [
            'type' => 'div',
            'groupLabel' => '*L*',
            'title' => [self::text('/T/')],
            'children' => [['type' => 'paragraph', 'children' => [self::text('a ')]]],
        ];
        $raw = ['type' => 'raw_block', 'format' => 'html', 'value' => "<i>\n"];
        $image = [
            'type' => 'paragraph',
            'role' => 'image',
            'children' => [['type' => 'image', 'src' => 'i', 'alt' => 'x']],
            'caption' => ['type' => 'caption', 'children' => [$div, $raw]],
        ];
        $written = Carve::writeWithDiagnostics(Opts::doc(['type' => 'document', 'astVersion' => '3.0', 'children' => [$image]]));
        self::assertSame("![x](i)\n^ \\*L* \\/T/ a `<i>`{=html}\n", $written->source);
        $caption = '/children/0/caption';
        self::assertSame(
            [$caption, $caption . '/children/0', $caption . '/children/0/children/0', $caption . '/children/1'],
            self::paths($written->diagnostics),
        );
    }

    private static function cell(string $html): string
    {
        return Carve::importDocument('<table><tr><td>' . $html . '</td></tr></table>')->source;
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function paths(array $diagnostics): array
    {
        return array_map(static fn ($d): string => (string)$d->path, $diagnostics);
    }
}
