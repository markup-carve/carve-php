<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: where the same letters stand before a lost node and a text that spells it, their order tells them apart.
 */
final class LiveText8861Test extends TestCase
{
    public function testTextBehindTheLettersOfALostRawNodeStaysText(): void
    {
        $lost = $this->paragraph($this->code('q'), $this->raw('<script>alert(1)</script>'));
        $twin = $this->paragraph($this->code('<script>'), $this->code('alert(1)</script>'), $this->text('{=html}'));

        $this->assertSame(
            [
                "`q``<script>alert(1)</script>`\\{=html}\n\n`<script>alert(1)</script>`\\{=html}\n",
                [
                    'field-unspellable /extensions',
                    'structure-unspellable /children/0/children/0',
                    'structure-unspellable /children/1/children/1',
                ],
            ],
            $this->write($lost, $twin),
        );
    }

    public function testTextBehindTheLettersOfALostAttributeStaysText(): void
    {
        $lost = $this->paragraph($this->text('click here now', 'y'));
        $twin = $this->paragraph($this->text('click here '), $this->code('no'), $this->code('w'), $this->text('{onclick=y}'));

        $this->assertSame(
            [
                "click here now\n\nclick here `now`\\{onclick=y}\n",
                [
                    'field-unspellable /extensions',
                    'field-unspellable /children/0/children/0/attrs',
                    'structure-unspellable /children/1/children/2',
                ],
            ],
            $this->write($lost, $twin),
        );
    }

    public function testTextStaysTextWhereTheTitleBeforeItIsLost(): void
    {
        $title = [$this->text("a\nb"), $this->code('c', 'z')];
        $div = ['type' => 'div', 'title' => $title, 'children' => [$this->paragraph($this->code('d', 'y'))]];
        $twin = $this->paragraph($this->code('d'), $this->code('e'), $this->text('{onclick=y}'));

        $this->assertSame(
            ":::\n`d`{onclick=y}\n:::\n\n`de`\\{onclick=y}\n\n`d`{onclick=y}\n",
            $this->write($div, $twin, $this->paragraph($this->code('d', 'y')))[0],
        );
    }

    public function testAttributesThatTheParseJoinsStayApartFromAText(): void
    {
        $lost = $this->paragraph($this->classed($this->text('z'), 'x'));
        $kept = $this->paragraph($this->code('a'), $this->classed($this->code('b'), 'k'), $this->text('{.x}'));
        $also = $this->paragraph($this->classed($this->text('abc'), 'k'), $this->code('!'), $this->code('?'), $this->text('{.x}'));

        $this->assertSame("z\n\n`ab`{.k}\\{.x}\n", $this->write($lost, $kept)[0]);
        $this->assertSame("z\n\nabc`!?`\\{.x}\n", $this->write($lost, $also)[0]);
    }

    public function testALostTitleSaysNothingAboutTheRawNodeBehindIt(): void
    {
        $title = [$this->text("abcdefgh{=html}\n")];
        $div = ['type' => 'div', 'title' => $title, 'children' => [$this->paragraph($this->text('intro'))]];

        $this->assertSame(
            ":::\nintro\n:::\n\n`abcdefgh`{=html}\n",
            $this->write($div, $this->paragraph($this->raw('abcdefgh')))[0],
        );
    }

    public function testARawNodeBesideItsTwinStaysInEitherOrder(): void
    {
        $lost = $this->paragraph($this->text('x', 'z'));
        $spelled = [$this->code('a'), $this->code('b'), $this->text('{=html}')];
        $first = $this->paragraph($this->raw('ab'), $this->text(' '), ...$spelled);
        $last = $this->paragraph(...[...$spelled, $this->text(' '), $this->raw('ab')]);

        $this->assertSame("x\n\n`ab`{=html} `ab`\\{=html}\n", $this->write($lost, $first)[0]);
        $this->assertSame("x\n\n`ab`\\{=html} `ab`{=html}\n", $this->write($lost, $last)[0]);
        $this->assertSame(
            "x\n\n`ab`\\{=html} `ab`{=html}\n",
            $this->write($lost, $this->paragraph(), $last, $this->paragraph())[0],
        );
    }

    public function testAnAttributeStaysBesideATextThatSpellsIt(): void
    {
        $twins = $this->paragraph($this->code('a', 'y'), $this->text(' '), $this->code('a'), $this->text('{onclick=y}'));

        $this->assertSame(
            "a\n\n`a`{onclick=y} `a`\\{onclick=y}\n",
            $this->write($this->paragraph($this->text('a', 'y')), $twins)[0],
        );
    }

    public function testTheImageBeforeTheTextThatSpellsItStaysAnImage(): void
    {
        $spelled = $this->text('![b](u)');
        $first = $this->paragraph(
            $this->code('b'),
            $this->code('b'),
            $this->text('{#i}'),
            $this->code('b'),
            $this->code('b'),
            $this->text('{=html}'),
            $this->text('[b](u)'),
        );
        $quote = [
            'type' => 'block_quote',
            'children' => [
                $this->paragraph($this->image('b'), $spelled, ['attrs' => ['id' => 'i']] + $this->text('b')),
                $this->paragraph($this->raw('bb'), $this->image('b'), $spelled),
            ],
        ];

        $this->assertStringEndsWith("> ![b](u)!\\[b](u)b\n>\n> `bb`{=html}![b](u)!\\[b](u)\n", $this->write($first, $quote)[0]);
    }

    public function testALostTitleIsToldFromAnotherOneWithTheSameLetters(): void
    {
        $intro = [$this->paragraph($this->text('intro'))];
        $div = fn (string $title): array => ['type' => 'div', 'title' => [$this->text($title)], 'children' => $intro];

        $this->assertSame(
            ":::\nintro\n:::\n\n`abcdefgh`{=html}\n\n::: \"abcdefgh\"\nintro\n:::\n",
            $this->write($div("abcdefgh{=html}\n"), $this->paragraph($this->raw('abcdefgh')), $div('abcdefgh'))[0],
        );
    }

    public function testALostTitleSaysNothingAboutTheImagesInFrontOfIt(): void
    {
        $images = $this->paragraph($this->image('b'), $this->text('![c](u)'));
        $div = ['type' => 'div', 'title' => [$this->text("t\nt")], 'children' => [$images]];

        $this->assertSame(
            "!\\[a](u)\n\n:::\n![b](u)!\\[c](u)\n:::\n",
            $this->write($this->paragraph($this->text('![a](u)')), $div)[0],
        );
    }

    public function testARunOfTextsGoesOnBehindANodeThatShowsNothing(): void
    {
        $empty = ['type' => 'emphasis', 'children' => []];
        $split = $this->paragraph($this->text("hey\n\n"), $empty, $this->text("{.x}\nyo"));

        $this->assertStringContainsString('\\{.x}', $this->write($this->lost(), $split)[0]);
        $this->assertStringContainsString('\\{.x}', $this->write($this->lost(), $this->paragraph($this->text("<b>\n\n{.x}\nyo")))[0]);
    }

    public function testAnAttributeStaysOnANodeWithoutLetters(): void
    {
        $twins = $this->paragraph($this->classed($this->text('a'), 'x'), $this->text(' {.x} '), $this->classed($this->code('!'), 'x'));
        $spelled = $this->paragraph($this->code('!'), $this->code('?'), $this->text('{.x}{.x}'));

        $this->assertStringContainsString('`!`{.x}', $this->write($twins)[0]);
        $this->assertSame("xyz\n\n`!?`\\{.x}{.x}\n", $this->write($this->lost(), $spelled)[0]);
    }

    public function testAnIdStaysBeforeATextThatSpellsIt(): void
    {
        $node = ['type' => 'emphasis', 'attrs' => ['id' => 'i'], 'children' => [$this->text('b')]];

        $source = $this->write($this->paragraph($this->text("\nabc"), $node, $this->text('{#i}')))[0];

        $this->assertStringContainsString('{/b/}{#i}', $source);
    }

    public function testTheFallbackOfAnExtensionTakesTheBackslash(): void
    {
        $extension = [
            'type' => 'inline_extension',
            'name' => 'x.y',
            'version' => '1',
            'props' => ['k' => 'v'],
            'children' => [],
            'fallback' => [$this->code('a'), $this->code('b'), $this->text('{.x}')],
        ];

        $this->assertSame("xyz\n\n`ab`\\{.x}\n", $this->write($this->lost(), $this->paragraph($extension))[0]);
    }

    public function testACopiedCitationKeepsItsLink(): void
    {
        $citation = [
            'type' => 'citation_group',
            'raw' => '[link](u)',
            'children' => [['type' => 'citation', 'key' => 'a', 'namespace' => 'citation']],
        ];

        $this->assertSame("xyz\n\n[link](u)\n", $this->write($this->lost(), $this->paragraph($citation))[0]);
    }

    public function testEqualParagraphsAreMatched(): void
    {
        $twins = $this->paragraph(
            $this->text('click here now', 'y'),
            $this->text(' click here '),
            $this->code('no'),
            $this->code('w'),
            $this->text('{onclick=y}'),
        );
        $source = $this->write($this->paragraph($this->text('gone', 'y')), ...array_fill(0, 9, $twins))[0];

        $this->assertSame("gone\n" . str_repeat("\nclick here now click here `now`\\{onclick=y}\n", 9), $source);
    }

    public function testATitleWithJoinedCodeSpansIsNotLost(): void
    {
        $title = [$this->code('<'), $this->code('b>'), $this->text('{.x}')];

        $this->assertSame("xyz\n\n::: \"`<b>`\\{.x}\"\n!\n:::\n", $this->write($this->lost(), $this->div(...$title))[0]);
    }

    public function testTheTitleWithoutAReportIsKeptOfTwoWithTheSameLetters(): void
    {
        $kept = $this->div($this->classed($this->code('b'), 'x'));

        $this->assertSame(":::\n!\n:::\n\n::: \"`b`{.x}\"\n!\n:::\n", $this->write($this->div($this->text("b{.x}\n")), $kept)[0]);
    }

    public function testACaptionThatGoesOnAsAParagraphIsNotLost(): void
    {
        $caption = ['type' => 'caption', 'children' => [$this->paragraph($this->text("hey\n\n{.x}\nyo"))]];
        $quote = ['type' => 'block_quote', 'children' => [$this->paragraph($this->text('i'))], 'caption' => $caption];

        $this->assertStringContainsString('\\{.x}', $this->write($this->lost(), $quote)[0]);
    }

    public function testJoinedCodeSpansKeepTheirLetters(): void
    {
        $first = $this->paragraph($this->code('<'), $this->code('b>'), $this->text('{.x}'));
        $this->assertSame(
            "xyz\n\n`<b>`\\{.x}\n\nb\n",
            $this->write($this->lost(), $first, $this->paragraph($this->text('b')))[0],
        );

        $second = $this->paragraph($this->code('<'), $this->code('ab'), $this->text('{.x}'));
        $this->assertSame(
            "`<ab`\\{.x}\n\n`ab`{.x}\n",
            $this->write($second, $this->paragraph($this->classed($this->code('ab'), 'x')))[0],
        );
    }

    public function testARubyKeepsItsText(): void
    {
        $pair = ['type' => 'ruby_pair', 'base' => [$this->text('a')], 'annotation' => [$this->text('bc')]];
        $ruby = ['type' => 'ruby', 'pairs' => [$pair]];
        $spelled = $this->paragraph($ruby, $this->code('a'), $this->code('b'), $this->text('{.x}'));

        $this->assertSame(
            "xyz\n\na(bc)`ab`\\{.x}\n\nc\n",
            $this->write($this->lost(), $spelled, $this->paragraph($this->text('c')))[0],
        );
    }

    public function testOnlyTheFallbackOfAnExtensionCounts(): void
    {
        $link = ['type' => 'link', 'href' => 'u', 'children' => [$this->text('Read more')]];
        $linked = $this->extension([$this->text('[Read more](u)')], [$link]);
        $this->assertSame("xyz\n\n[Read more](u)\n", $this->write($this->lost(), $this->paragraph($linked))[0]);

        $class = $this->extension([$this->text('abcdefgh{.x}')], [$this->classed($this->code('abcdefgh'), 'x')]);
        $this->assertSame("xyz\n\n`abcdefgh`{.x}\n", $this->write($this->lost(), $this->paragraph($class))[0]);
    }

    public function testAFallbackEndsTheRunOfTextsAroundIt(): void
    {
        $extension = $this->extension([], [$this->text('q')]);
        $texts = $this->paragraph($this->text('a'), $extension, $this->text("abcdefgh\n\n{.x}\nyo"));

        $this->assertSame("xyz\n\naqabcdefgh\n\n\\{.x}\nyo\n", $this->write($this->lost(), $texts)[0]);
    }

    public function testAnAttributeLineIsEscapedAndNotTheLastInlineNode(): void
    {
        $texts = $this->paragraph($this->text("g\n\n{.x}\njk"), $this->code('l'), $this->classed($this->code('n'), 'x'));

        $this->assertSame("g\n\n\\{.x}\njk`ln`{.x}\n", $this->write($texts)[0]);
    }

    public function testALongTextTakesLittleMemory(): void
    {
        $long = $this->classed($this->code(str_repeat('a', 300_000)), 'x');
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $source = $this->write($this->lost(), $this->paragraph($long, $this->text(' {.x}')))[0];

        $this->assertStringEndsWith("a`{.x} {.x}\n", $source);
        $this->assertLessThan(24_000_000, memory_get_peak_usage() - $before);
    }

    /**
     * @param array<string, mixed> ...$title
     *
     * @return array<string, mixed>
     */
    private function div(array ...$title): array
    {
        return ['type' => 'div', 'title' => $title, 'children' => [$this->paragraph($this->text('!'))]];
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param array<array<string, mixed>> $fallback
     *
     * @return array<string, mixed>
     */
    private function extension(array $children, array $fallback): array
    {
        $fields = ['name' => 'x.y', 'version' => '1', 'props' => ['k' => 'v']];

        return ['type' => 'inline_extension', 'children' => $children, 'fallback' => $fallback] + $fields;
    }

    public function testCaptionInCellOrCaptionIsWrittenAsText(): void
    {
        $inner = $this->quote([$this->paragraph($this->code('a'), $this->code('b'), $this->text('{.x}'))]);
        $this->assertSame("xyz\n\n> i\n^ i `ab`\\{.x}\n", $this->write($this->lost(), $this->quote([$inner]))[0]);

        $images = $this->paragraph($this->image('a'), $this->text('![a](u)'));
        $div = ['type' => 'div', 'title' => [$this->text('a')], 'children' => [$images]];
        $this->assertSame("> i\n^ a ![a](u)!\\[a](u)\n", $this->write($this->quote([$div]))[0]);

        $row = ['type' => 'table_row', 'children' => [['type' => 'table_cell', 'header' => false, 'children' => [$inner]]]];
        $table = ['type' => 'table', 'columns' => [], 'children' => [['type' => 'table_body', 'children' => [$row]]]];
        $this->assertSame("xyz\n\n| i `ab`\\{.x} |\n", $this->write($this->lost(), $table)[0]);
    }

    public function testBlockKeepsItsClassBehindLostText(): void
    {
        $q = $this->classed($this->paragraph($this->text('q')), 'x');
        $short = $this->quote([$this->paragraph($this->text('i'))], ['short' => [$this->text('{.x}')]]);
        $this->assertSame("> i\n^ i\n\n{.x}\nq\n", $this->write($short, $q)[0]);
        $this->assertSame("``{=html}\n\n{.x}\nq\n", $this->write($this->paragraph($this->classed($this->raw(''), 'x')), $q)[0]);
        $joined = $this->paragraph($this->code('a'), $this->classed($this->code(''), 'x'));
        $this->assertSame("`a`{.x}\n\n{.x}\nq\n", $this->write($joined, $q)[0]);
        $block = $this->classed(['type' => 'code_block', 'value' => ''], 'x');
        $this->assertSame("> i\n\n{.x}\nq\n", $this->write($this->quote([$block]), $q)[0]);
    }

    /**
     * @param array<array<string, mixed>> $caption
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function quote(array $caption, array $fields = []): array
    {
        $inside = [$this->paragraph($this->text('i'))];

        return ['type' => 'block_quote', 'children' => $inside, 'caption' => ['type' => 'caption', 'children' => $caption] + $fields];
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array{string, array<string>} The source of the blocks, and its losses.
     */
    private function write(array ...$blocks): array
    {
        $extension = ['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'extensions' => [$extension], 'children' => $blocks];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));
        $losses = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics);

        return [$written->source, $losses];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private function paragraph(array ...$children): array
    {
        return ['type' => 'paragraph', 'children' => $children];
    }

    /**
     * A paragraph whose class is lost.
     *
     * @return array<string, mixed>
     */
    private function lost(): array
    {
        return $this->paragraph($this->classed($this->text('xyz'), 'x'));
    }

    /**
     * @return array<string, mixed>
     */
    private function image(string $alt): array
    {
        return ['type' => 'image', 'src' => 'u', 'alt' => $alt];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $value, ?string $onclick = null): array
    {
        return ['type' => 'text', 'value' => $value] + $this->attributes($onclick);
    }

    /**
     * @return array<string, mixed>
     */
    private function code(string $value, ?string $onclick = null): array
    {
        return ['type' => 'code', 'value' => $value] + $this->attributes($onclick);
    }

    /**
     * @param array<string, mixed> $node
     * @param string $name
     *
     * @return array<string, mixed>
     */
    private function classed(array $node, string $name): array
    {
        return ['attrs' => ['classes' => [$name]]] + $node;
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(string $value): array
    {
        return ['type' => 'raw_inline', 'format' => 'html', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(?string $onclick): array
    {
        return $onclick === null ? [] : ['attrs' => ['keyValues' => [['onclick', $onclick]]]];
    }
}
