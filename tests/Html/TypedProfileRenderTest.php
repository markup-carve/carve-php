<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Render profiles on the readonly path (C2-H-129, C2-H-163 to C2-H-167): what a profile admits, the inline nodes and the
 * document blocks it degrades, and the `rel` words it adds, as the engine writes them.
 */
final class TypedProfileRenderTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Option\RenderProfile}>
     */
    public static function documents(): array
    {
        return [
            'comment: admitted prose and a link with rel' => [
                "Some *strong* and _em_ text with `code` and [a link](https://e.com){rel=\"me\"}.\n\n- one\n- two\n",
                RenderProfile::Comment,
            ],
            'comment: smart punctuation and an image degrade inline' => [
                "It's \"quoted\" -- with ![alt](i.png) and <https://e.com> and @ann.\n",
                RenderProfile::Comment,
            ],
            'comment: a denied link writes its text' => [
                "[run](javascript:alert(1)) and <javascript:x>\n",
                RenderProfile::Comment,
            ],
            'comment: a heading and a table at the top degrade' => [
                "# Title\n\nText.\n\n| a | b |\n| 1 | 2 |\n\n***\n",
                RenderProfile::Comment,
            ],
            'minimal: links degrade, mentions do not link' => [
                "See [here](https://e.com) and @ann and #tag.\n\n> quoted\n",
                RenderProfile::Minimal,
            ],
            'minimal: a code block and a definition list degrade' => [
                "``` php\necho 1;\n```\n\n: term\n  : description\n",
                RenderProfile::Minimal,
            ],
            'comment: notes are no part of the profile, so marks write their text' => [
                "Text[^n] and^[inline *note*].\n\n::: footnotes\n:::\n\n[^n]: Note with\n\n    - a list\n",
                RenderProfile::Comment,
            ],
            'comment: a quote whose one block is degraded' => ["> # Heading\n\n> # A\n>\n> text\n", RenderProfile::Comment],
            'minimal: degraded blocks in list items' => [
                "- ``` php\n  x\n  ```\n- lead\n\n  # Head\n\n  ***\n- ***\n\n  after\n",
                RenderProfile::Minimal,
            ],
            'article: a degraded block in an admonition and in a description' => [
                "::: note\n``` =html\n<b>x</b>\n```\n:::\n\n:: term\n: ``` =html\n  <b>x</b>\n  ```\n",
                RenderProfile::Article,
            ],
            'comment: nesting past the limit' => ["> > > > > deep\n\n- > > > > item\n", RenderProfile::Comment],
            'comment: comment lines and trailing comments are dropped' => [
                "a\n%% c\nb %% d\n\n*s\n%% e\nt*\n\n- x %% f\n  y\n",
                RenderProfile::Comment,
            ],
            'minimal: a comment line beside a hard break keeps the break' => ["a\\\n%% c\nb\n", RenderProfile::Minimal],
            'article: notes are written' => ["# H\n\nA[^n] B^[inline].\n\n[^n]: One.\n", RenderProfile::Article],
            'comment: a block image is a paragraph of its alt text' => ["![a *b*](i.png){.c}\n\nText.\n", RenderProfile::Comment],
            'minimal: a captioned block image degrades with its caption' => ["![a](i.png)\n^ Figure #: cap\n", RenderProfile::Minimal],
            'comment: block images in a tight and a loose list' => [
                "- ![x](i.png)\n- y\n\n---\n\n- a\n\n  ![x](i.png)\n",
                RenderProfile::Comment,
            ],
            'comment: snippet uses write their degraded copies' => [
                '{$v}: *a* [l](u) `c`' . "\n\n" . 'x {{ $v }} y' . "\n\n" . '{{ $v }}' . "\n\n" . '- i {{ $v }}' . "\n",
                RenderProfile::Comment,
            ],
            'minimal: a definition with attributes is a degraded span' => [
                '{$v .c}: X' . "\n\n" . 'a {{ $v }}' . "\n",
                RenderProfile::Minimal,
            ],
            'minimal: cross-references write their target text' => [
                "# Intro *here*\n\n{#fig}\n![a](i.png)\n^ Figure #: A *cap*\n\nSee </#Intro-here>, *</#fig>* and </#nope>.\n",
                RenderProfile::Minimal,
            ],
            'comment: a cross-reference in a degraded heading' => ["# Intro\n\n## About </#Intro>\n", RenderProfile::Comment],
            'article: raw content is denied' => [
                "Text `<b>x</b>`{=html} here.\n\n``` =html\n<div>raw</div>\n```\n",
                RenderProfile::Article,
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testAProfileIsWrittenFromTheReadonlyNodes(string $source, RenderProfile $profile): void
    {
        $doc = Carve::parse($source);
        $options = new Options(profile: $profile);

        $html = (new TypedHtmlRenderer((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])))->render($doc);

        self::assertNotNull($html);
        self::assertSame(EngineOracleFixture::load('TypedProfileRenderTest/html')[$profile->value . '|' . $source], $html);
        self::assertSame($html, Carve::render($doc, $options));
        $host = new PhpRender(xhtml: true);
        self::assertSame(
            EngineOracleFixture::load('TypedProfileRenderTest/html')['xhtml|' . $profile->value . '|' . $source],
            Carve::render($doc, $options, $host),
        );
    }

    public function testCommentLinksCarryTheProfileRelWords(): void
    {
        $doc = Carve::parse("[a](https://e.com){rel=\"me nofollow\"} and <https://f.com>\n");

        $html = Carve::render($doc, new Options(profile: RenderProfile::Comment));

        self::assertStringContainsString('rel="me nofollow ugc"', $html);
        self::assertStringContainsString('<a href="https://f.com" rel="nofollow ugc">', $html);
    }

    /**
     * A degraded block in a note is laid out by the readonly path as the engine lays it out.
     *
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Option\RenderProfile}>
     */
    public static function noteDocuments(): array
    {
        return [
            'a degraded block in a note' => ["Text[^n].\n\n[^n]: ``` =html\n    <b>x</b>\n    ```\n", RenderProfile::Article],
        ];
    }

    #[DataProvider('noteDocuments')]
    public function testADegradedBlockInANoteIsWrittenFromTheReadonlyNodes(string $source, RenderProfile $profile): void
    {
        $doc = Carve::parse($source);
        $options = new Options(profile: $profile);

        $html = (new TypedHtmlRenderer((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])))->render($doc);
        self::assertSame(EngineOracleFixture::load('TypedProfileRenderTest/html')[$profile->value . '|' . $source], $html);
        self::assertSame(
            EngineOracleFixture::load('TypedProfileRenderTest/html')[$profile->value . '|' . $source],
            Carve::render($doc, $options),
        );
    }

    /**
     * C2-N-092, C2-H-214: the span a definition with attributes writes stands at the use, so its degraded construct is
     * reported there, as on the engine path (CC-2351).
     */
    public function testADegradedSnippetSpanIsReportedAtTheUse(): void
    {
        $source = '{$v .c}: X' . "\n\n" . 'a {{ $v }}' . "\n";
        $options = new Options(profile: RenderProfile::Comment);

        self::assertNotNull((new ReadonlyHtml())->ofSource($source, $options, true));
        $expected = EngineOracleFixture::load('TypedProfileRenderTest/diagnostics')['snippet-span'];
        $result = Carve::renderWithDiagnostics($source, $options);
        self::assertSame('<p>a X</p>', $result->html);
        self::assertSame('/children/1/children/1', $result->diagnostics[0]->path ?? null);
        self::assertSame($expected['html'], $result->html);
        self::assertEquals($expected['diagnostics'], self::plain($result->diagnostics));
    }

    /**
     * Every degraded node is a loss: a render that reports losses, or fails on them, takes the engine path.
     */
    public function testADegradedNodeIsTheEnginePathsLoss(): void
    {
        $doc = Carve::parse("It's # here.\n\n# Title\n");
        $strict = new Options(profile: RenderProfile::Comment, strictLosses: true);

        $internal = (new OptionsConverter($strict))->toInternalFor(['parse', 'resolve', 'render']);
        self::assertNull((new TypedHtmlRenderer($internal))->render($doc));
        $options = new Options(profile: RenderProfile::Comment);
        $expected = EngineOracleFixture::load('TypedProfileRenderTest/diagnostics')['degraded-node'];
        $result = Carve::renderWithDiagnostics($doc, $options);
        self::assertNotSame([], $result->diagnostics);
        self::assertSame($expected['html'], $result->html);
        self::assertEquals($expected['diagnostics'], self::plain($result->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<mixed>
     */
    private static function plain(array $diagnostics): array
    {
        return json_decode((string)json_encode($diagnostics, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
