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

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array{string, array<string>} The source of the blocks, and its losses.
     */
    private function write(array ...$blocks): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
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
