<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-112: text behind a node that the writer joins, drops or moves stays text.
 */
final class LiveText8839Test extends TestCase
{
    /**
     * @var array
     */
    private const PAYLOADS = ['{=html}', '{=latex}', '{.x}', '{#x}', '{onclick=x}', '](javascript:x)'];

    public function testImportedTextBehindJoinedCodeStaysText(): void
    {
        $result = Carve::importDocument(
            '<p><code>a</code><code>&lt;script&gt;x&lt;/script&gt;</code>{=html}</p>',
            ...Opts::import(['from' => 'html']),
        );

        $this->assertSame("`a<script>x</script>`\\{=html}\n", $result->source);
        $this->assertSame(['structure-unspellable /children/0/children/1'], $this->losses($result->diagnostics));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function marks(): array
    {
        return [
            'superscript' => ['sup', '{^`<b>`\\{=html}^}'],
            'subscript' => ['sub', '{,`<b>`\\{=html},}'],
            'delete' => ['del', '{-`<b>`\\{=html}-}'],
            'insert' => ['ins', '{+`<b>`\\{=html}+}'],
        ];
    }

    #[DataProvider('marks')]
    public function testImportedTextBehindCodeInAMarkStaysText(string $tag, string $source): void
    {
        $html = '<p><' . $tag . '><code>&lt;b&gt;</code>{=html}</' . $tag . '></p>';
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        $this->assertSame($source . "\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testTheCloserOfADeletedSpanEndsNoRawName(): void
    {
        $result = Carve::importDocument('<p><del><code>&lt;b&gt;</code>{=html</del></p>', ...Opts::import(['from' => 'html']));

        $this->assertSame("{-`<b>`\\{=html-}\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testSuppliedTextBehindJoinedCodeStaysText(): void
    {
        $written = $this->write([$this->code('a'), $this->code('<b>'), $this->text('{=html}')]);

        $this->assertSame("`a<b>`\\{=html}\n", $written->source);
        $this->assertSame(['structure-unspellable /children/0/children/1'], $this->losses($written->diagnostics));
    }

    /**
     * @return array<string, array{array<array<string, mixed>>}>
     */
    public static function hosts(): array
    {
        $code = ['type' => 'code', 'value' => 'a'];
        $math = ['type' => 'math', 'display' => false, 'value' => 'a'];
        $empty = ['type' => 'text', 'value' => ''];
        $cited = [['type' => 'citation', 'key' => 'a', 'namespace' => 'citation']];

        return [
            'two code spans' => [[$code, $code]],
            'three code spans' => [[$code, $code, $code]],
            'an empty text between code spans' => [[$code, $empty, $code]],
            'an empty span between code spans' => [[$code, ['type' => 'emphasis', 'children' => []], $code]],
            'two math spans' => [[$math, $math]],
            'small caps around code' => [[['type' => 'small_caps', 'children' => [$code]]]],
            'small caps before code' => [[['type' => 'small_caps', 'children' => [$code]], $code]],
            'a line comment behind code' => [[$code, $code, ['type' => 'comment', 'form' => 'line', 'value' => 'c']]],
            'an open bracket and code spans' => [[['type' => 'text', 'value' => '['], $code, $code]],
            'an empty comment behind a bracket' => [
                [
                    ['type' => 'text', 'value' => '['],
                    ['type' => 'comment', 'form' => 'braced', 'value' => ''],
                ],
            ],
            'a citation group' => [[['type' => 'citation_group', 'raw' => '[@a]', 'children' => $cited]]],
            'a citation group that reads as code' => [[['type' => 'citation_group', 'raw' => '`a`', 'children' => $cited]]],
            'code with a blank line' => [[['type' => 'code', 'value' => "a\n\nb"]]],
        ];
    }

    /**
     * @param array<array<string, mixed>> $host
     */
    #[DataProvider('hosts')]
    public function testTextBehindALostNodeStaysText(array $host): void
    {
        foreach (self::PAYLOADS as $payload) {
            foreach ([[$payload], [substr($payload, 0, 1), substr($payload, 1)], str_split($payload, 3)] as $parts) {
                $written = $this->write([...$host, ...array_map($this->text(...), $parts)]);
                $read = Carve::encodeTree(Carve::parse($written->source));

                $this->assertDoesNotMatchRegularExpression('/"(raw_inline|link|attrs|href)"/', $read, $written->source);
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function repeated(): array
    {
        $code = '<p><code>a</code><code>b</code>';

        return [
            'equal attributes behind it' => [$code . '{.x}</p><p><code class="x">z</code></p>', "`ab`\\{.x}\n\n`z`{.x}\n"],
            'an equal target behind it' => [$code . '[[c](u)](v)</p><p><a href="u">z</a></p>', "`ab`\\[\\[c](u)](v)\n\n[z](u)\n"],
            'a split cell before it' => [
                '<table><tr><td><strong class="x">a<br>b</strong></td></tr></table>' . $code . '{.x}</p>',
                "| *a*{.x}\\ |\n+ *b*{.x} |\n\n`ab`\\{.x}\n",
            ],
        ];
    }

    #[DataProvider('repeated')]
    public function testTextThatRepeatsAConstructTakesTheBackslash(string $html, string $source): void
    {
        $this->assertSame($source, Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
    }

    public function testDeeplyNestedTextStaysText(): void
    {
        foreach (['[', '!['] as $open) {
            $text = str_repeat($open, 300) . 'z' . str_repeat('](u)', 300);
            $written = $this->write([$this->code('a'), $this->code('b'), $this->text($text)]);
            $read = Carve::encodeTree(Carve::parse($written->source));

            $this->assertDoesNotMatchRegularExpression('/"(link|image)"/', $read);
        }
    }

    public function testBothFencesOfARawBlockInAValueStayText(): void
    {
        $math = ['type' => 'math', 'display' => false, 'value' => "a\n\n```=html\n<b>\n```\nz"];
        $written = $this->writeBlocks([$this->paragraph([$math]), $this->paragraph([$this->text('q')])]);

        $this->assertSame("$`a\n\n\\```=html\n<b>\n\\```\nz`\n\nq\n", $written->source);
    }

    public function testTextBesideALostIncludeStaysText(): void
    {
        $include = ['type' => 'include', 'path' => "a\nb"];
        $written = $this->writeBlocks([$include, $this->paragraph([$this->text("a\n\n{{ x.crv }}")])]);

        $this->assertSame("{{ a\nb }}\n\na\n\n\\{{ x.crv }}\n", $written->source);
    }

    public function testValueWithABlankLineStaysText(): void
    {
        foreach (['math' => ['display' => false], 'literal_inline' => [], 'raw_inline' => ['format' => 'latex']] as $type => $fields) {
            $written = $this->write([['type' => $type, 'value' => "a\n\n[q](u){.v}", ...$fields]]);
            $read = Carve::encodeTree(Carve::parse($written->source));

            $this->assertDoesNotMatchRegularExpression('/"(link|attrs|href)"/', $read, $written->source);
        }
    }

    public function testAttributesAndTargetsOfTheTreeStay(): void
    {
        $code = ['type' => 'code', 'value' => 'b', 'attrs' => ['classes' => ['x']]];
        $link = ['type' => 'link', 'href' => 'u', 'children' => [$this->text('t')]];
        $raw = ['type' => 'raw_inline', 'format' => 'html', 'value' => '<i>'];
        $written = $this->write([$raw, $this->text(' '), $link, $this->text(' '), $this->code('a'), $code, $this->text('{.x}')]);

        $this->assertStringStartsWith('`<i>`{=html} [t](u) `a', $written->source);
        $this->assertSame(1, substr_count(Carve::encodeTree(Carve::parse($written->source)), '"classes"'), $written->source);
    }

    public function testTextInASnippetTemplateStaysText(): void
    {
        $definition = [
            'type' => 'snippet_definition',
            'name' => 's',
            'children' => [$this->text('['), $this->code('a'), $this->code('b'), $this->text("[a](b\u{a0}c)")],
        ];
        $use = ['type' => 'snippet_use', 'mode' => 'inline', 'name' => 's'];
        $html = Carve::render($this->document([$definition, $this->paragraph([$use])]), new Options(roundtrip: true));

        $this->assertStringContainsString('{$s}: [`ab`[a\](b&nbsp;c)</template>', $html);
    }

    public function testDefinitionWithTheKeyOfACopiedCitationStays(): void
    {
        $citation = ['type' => 'citation', 'key' => 'a', 'namespace' => 'citation'];
        $written = $this->writeBlocks([
            $this->paragraph([['type' => 'citation_group', 'raw' => '[^a]', 'children' => [$citation]]]),
            ['type' => 'link_reference_definition', 'namespace' => 'link', 'key' => '^a', 'href' => 'u'],
        ]);

        $this->assertSame("[^a]\n\n[ ^a]: u\n", $written->source);
    }

    /**
     * @param array<array<string, mixed>> $inlines
     */
    private function write(array $inlines): WriteResult
    {
        return $this->writeBlocks([$this->paragraph($inlines)]);
    }

    /**
     * @param array<array<string, mixed>> $inlines
     *
     * @return array<string, mixed>
     */
    private function paragraph(array $inlines): array
    {
        return ['type' => 'paragraph', 'children' => $inlines];
    }

    /**
     * @param array<array<string, mixed>> $blocks
     */
    private function writeBlocks(array $blocks): WriteResult
    {
        return Carve::writeWithDiagnostics($this->document($blocks));
    }

    /**
     * @param array<array<string, mixed>> $blocks
     */
    private function document(array $blocks): Document
    {
        return Carve::decodeTree(json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function code(string $value): array
    {
        return ['type' => 'code', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private function losses(array $diagnostics): array
    {
        return array_map(static fn ($entry): string => $entry->code . ' ' . $entry->path, $diagnostics);
    }
}
