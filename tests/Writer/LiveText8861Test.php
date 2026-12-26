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
                ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/1/children/1'],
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
                ['field-unspellable /children/0/children/0/attrs', 'structure-unspellable /children/1/children/2'],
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
