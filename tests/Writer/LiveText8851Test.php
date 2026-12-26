<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a lost node, a copied source or a lost line feed never lets a text read back as markup.
 */
final class LiveText8851Test extends TestCase
{
    public function testTextBesideALostRawNodeStaysText(): void
    {
        $raw = ['type' => 'raw_inline', 'format' => 'html', 'value' => 'a<b>'];

        $this->assertSame(
            [
                "`q``a<b>`\\{=html}\n\n`a<b>`\\{=html}\n",
                ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/1/children/1'],
            ],
            $this->write([$this->code('q'), $raw], [$this->code('a'), $this->code('<b>'), $this->text('{=html}')]),
        );
    }

    public function testTextBesideALostAttributeStaysText(): void
    {
        $marked = ['type' => 'text', 'value' => 'x', 'attrs' => ['keyValues' => [['onclick', 'y']]]];

        $this->assertSame(
            [
                "x\n\n`ab`\\{onclick=y}\n",
                ['field-unspellable /children/0/children/0/attrs', 'structure-unspellable /children/1/children/1'],
            ],
            $this->write([$marked], [$this->code('a'), $this->code('b'), $this->text('{onclick=y}')]),
        );
    }

    public function testTheAttributeOfAJoinedSpanStays(): void
    {
        $marked = ['type' => 'code', 'value' => 'b', 'attrs' => ['classes' => ['k']]];
        $twin = $this->write([$this->code('a'), $marked], [$this->code('a'), $this->code('b'), $this->text('{.k}')]);
        $other = $this->write([$this->code('a'), $marked], [['value' => 'z'] + $marked, $this->text(' {.k}')]);

        $this->assertSame("`ab`{.k}\n\n`ab`\\{.k}\n", $twin[0]);
        $this->assertSame("`ab`{.k}\n\n`z`{.k} {.k}\n", $other[0]);
    }

    public function testAJoinedSpanStaysCodeWhereAnotherTextSpellsIt(): void
    {
        $text = [$this->text('`ab`')];
        $joined = [$this->code('a'), $this->code('b')];

        $this->assertSame("\\`ab\\`\n\n`ab`\n", $this->write($text, $joined)[0]);
        $this->assertSame("`ab`\n\n\\`ab\\`\n", $this->write($joined, $text)[0]);
    }

    public function testTheTextBeforeALinkTakesTheBackslash(): void
    {
        $link = ['type' => 'link', 'href' => 'u', 'children' => [$this->text('q')]];

        $this->assertSame("`ab`\\:n[q](u)\n", $this->write([$this->code('a'), $this->code('b'), $this->text(':n'), $link])[0]);
    }

    public function testACopiedSourceStaysAsItIs(): void
    {
        $citation = ['type' => 'citation', 'key' => 'a', 'namespace' => 'citation'];
        $group = ['type' => 'citation_group', 'raw' => '[@a]', 'children' => [$citation]];

        $this->assertSame(
            ["[@a]\\(u)\n", ['structure-unspellable /children/0/children/0']],
            $this->write([$group, $this->text('(u)')]),
        );
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function lostLineFeeds(): array
    {
        return [
            'strong' => ['*h*', "\n\\*h*\n", false],
            'mention' => ['@h', "\n\\@h\n", false],
            'list' => ['- h', "\n\n\\- h\n", true],
            'ordered list' => ['1. h', "\n\n1\\. h\n", true],
            'heading' => ['= h', "\n\n\\= h\n", true],
            'quote' => ['> h', "\n\n\\> h\n", true],
            'definition term' => [':: h', "\n\n\\:: h\n", true],
            'link definition' => ['[q]: u', "\n\n\\[q]: u\n", true],
            'code fence' => ["```\nh", "\n\n\\```\nh\n", true],
            'table row' => ['| h |', "\n\\| h |\n", false],
            'plain text' => ['h', "\nh\n", false],
        ];
    }

    #[DataProvider('lostLineFeeds')]
    public function testATextThatLostItsLineFeedKeepsItsEscapes(string $value, string $source, bool $isNodeLost): void
    {
        $path = '/children/0/children/0';
        $loss = $isNodeLost ? 'structure-unspellable ' . $path : 'field-unspellable ' . $path . '/value';

        $this->assertSame([$source, [$loss]], $this->write([$this->text("\n" . $value)]));
    }

    public function testTheContentBehindALostLineFeedTellsWhetherTheTextOpensABlock(): void
    {
        $path = '/children/0/children/0';

        $this->assertSame(
            ["\n>`c`\n", ["field-unspellable $path/value"]],
            $this->write([$this->text("\n>"), $this->code('c')]),
        );
        $this->assertSame(
            ["\n\n\\- `c`\n", ["structure-unspellable $path"]],
            $this->write([$this->text("\n- "), $this->code('c')]),
        );
        $this->assertSame(
            ["\n\\`\\``c`\n", ["field-unspellable $path/value"]],
            $this->write([$this->text("\n``"), $this->code('c')]),
        );
        $this->assertSame(
            ["\n\\:::\n\nz\n", ["field-unspellable $path/value"]],
            $this->write([$this->text("\n:::")], [$this->text('z')]),
        );
    }

    public function testATextBehindALostLineFeedKeepsItsEscapes(): void
    {
        [$source] = $this->write([$this->text("\n- h"), ['type' => 'soft_break'], $this->text('- h')]);

        $this->assertSame("\n\n\\- h\n\\- h\n", $source);
    }

    /**
     * @param array<array<string, mixed>> ...$paragraphs
     *
     * @return array{string, list<string>} The source of the paragraphs, and its losses.
     */
    private function write(array ...$paragraphs): array
    {
        $children = array_map(static fn (array $inlines): array => ['type' => 'paragraph', 'children' => $inlines], $paragraphs);
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $children];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));
        $losses = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics);

        return [$written->source, array_values($losses)];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private function code(string $value): array
    {
        return ['type' => 'code', 'value' => $value];
    }
}
