<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: a text that a line comment takes in leaves the construct that it spells to the node in front.
 */
final class CommentTakesText8883Test extends TestCase
{
    /**
     * @param string $source
     * @param string $html
     * @param array<array<string, mixed>> $inlines
     */
    #[DataProvider('nodes')]
    public function testTheNodeInFrontStaysInAParagraph(string $source, string $html, array $inlines): void
    {
        $written = $this->write(['type' => 'paragraph', 'children' => $inlines]);

        $this->assertSame($source . "\n", $written[0]);
        $this->assertSame("<p>$html</p>", Carve::render($written[0]));
        $this->assertNotContains('structure-unspellable /children/0/children/0', $written[1]);
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<array<string, mixed>> $inlines
     */
    #[DataProvider('nodes')]
    public function testTheNodeInFrontStaysInACell(string $source, string $html, array $inlines): void
    {
        $written = $this->write($this->table($inlines));

        $this->assertSame("| $source |\n", $written[0]);
        $this->assertStringContainsString("<td>$html</td>", Carve::render($written[0]));
    }

    /**
     * @return iterable<string, array{string, string, array<array<string, mixed>>}>
     */
    public static function nodes(): iterable
    {
        $nested = self::link('[a](u)');
        $link = self::link('a');
        $line = self::comment('q');
        $text = self::text('[z](u)');
        $strong = ['type' => 'strong', 'attrs' => ['classes' => ['k']], 'children' => [self::text('x')]];
        $raw = ['type' => 'raw_inline', 'format' => 'html', 'value' => '<b>'];

        yield 'link with a link text' => ['[\\[a\\](u)](u) %% q[z](u)', '<a href="u">[a](u)</a>', [$nested, $line, $text]];
        yield 'plain link' => ['[a](u) %% q[z](u)', '<a href="u">a</a>', [$link, $line, $text]];
        yield 'same letters' => ['[a](u) %% q[a](u)', '<a href="u">a</a>', [$link, $line, self::text('[a](u)')]];
        yield 'no letters' => ['[a](u) %% q[](u)', '<a href="u">a</a>', [$link, $line, self::text('[](u)')]];
        yield 'empty comment' => ['[a](u) %%[z](u)', '<a href="u">a</a>', [$link, self::comment(''), $text]];
        yield 'target that the text goes on with' => [
            '[a](u) %% [](uv)', '<a href="u">a</a>', [$link, self::comment('[](u'), self::text('v)')],
        ];

        yield 'text in strong' => [
            '[a](u) %% q{*[z](u)*}', '<a href="u">a</a>', [$link, $line, ['type' => 'strong', 'children' => [$text]]],
        ];

        yield 'text behind code' => [
            '[a](u) %% q`k`[z](u)', '<a href="u">a</a>', [$link, $line, ['type' => 'code', 'value' => 'k'], $text],
        ];

        yield 'attribute' => ['*x*{.k} %% q*b*{.k}', '<strong class="k">x</strong>', [$strong, $line, self::text('*b*{.k}')]];
        yield 'raw node' => ['`<b>`{=html} %% q`x`{=html}', '&lt;b&gt;', [$raw, $line, self::text('`x`{=html}')]];
    }

    public function testOnlyTheLossesOfTheCommentAreReported(): void
    {
        $this->assertSame(
            ['field-unspellable /children/0/children/1/value', 'field-unspellable /children/0/children/2/value'],
            $this->write(['type' => 'paragraph', 'children' => [self::link('[a](u)'), self::comment('q'), self::text('[z](u)')]])[1],
        );
    }

    public function testATextOnTheNextLineStaysText(): void
    {
        $inlines = [self::link('a'), self::comment('q'), self::text("y\n[z](u)")];

        $this->assertSame("[a](u) %% qy\n\\[z](u)\n", $this->write(['type' => 'paragraph', 'children' => $inlines])[0]);
    }

    public function testATextBehindALinkThatACommentTakesInStaysText(): void
    {
        $inlines = [self::text('start'), self::comment('q'), self::link('a'), self::text("\n\n[!](u)")];

        $this->assertSame("start %% q[a](u)\n\n\\[!](u)\n", $this->write(['type' => 'paragraph', 'children' => $inlines])[0]);
    }

    /**
     * A break in a cell is written as a blank, so the comment takes in the next line too.
     */
    public function testALinkStaysInFrontOfALineThatACellJoins(): void
    {
        $inlines = [self::link('a'), self::comment('q'), ['type' => 'soft_break'], self::text('[z](u)')];

        $this->assertSame("| [a](u) %% q [z](u) |\n", $this->write($this->table($inlines))[0]);
    }

    /**
     * @param array<string, mixed> $block
     *
     * @return array{string, array<string>}
     */
    private function write(array $block): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        return [
            $written->source,
            array_map(static fn (Diagnostic $entry): string => $entry->knownCode()?->value . ' ' . $entry->path, $written->diagnostics),
        ];
    }

    /**
     * @param array<array<string, mixed>> $inlines
     *
     * @return array<string, mixed>
     */
    private function table(array $inlines): array
    {
        $cell = ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'cell_paragraph', 'children' => $inlines]]];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];

        return ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function link(string $text): array
    {
        return ['type' => 'link', 'href' => 'u', 'children' => [self::text($text)]];
    }

    /**
     * @return array{type: string, form: string, value: string}
     */
    private static function comment(string $value): array
    {
        return ['type' => 'comment', 'form' => 'line', 'value' => $value];
    }

    /**
     * @return array{type: string, value: string}
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
