<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Extension\MathBlock;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\SemanticKey;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Extension\Wikilinks;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-022: the fallback a built-in transform builds holds no extension node, and it renders as the nodes it was made of.
 */
final class TransformFallback7707Test extends TestCase
{
    /**
     * @return array<string, array{string, list<\MarkupCarve\Carve\Extension\Bundle|string>, string}>
     */
    public static function cases(): array
    {
        $toc = Navigation::tableOfContents();
        $placement = Navigation::tocPlacement();

        return [
            'no link in the link of a contents entry' => [
                "= A :wiki[a]\n", [Wikilinks::bundle(), $toc], '<li><a href="#A">A a</a></li>',
            ],
            'attributes, language and direction in a contents entry' => [
                "= A :foo[Z]{.c k=v lang=de dir=rtl}\n", [$toc],
                '<a href="#A-Z">A <span class="ext-foo c" k="v" lang="de" dir="rtl">Z</span></a>',
            ],
            'attributes of a qualified extension' => [
                "::: toc\nq :spoiler[*b*]{#s .c lang=de}\n:::\n\n= A\n", ['carve.spoiler', $placement],
                '<p>q <span id="s" class="c" lang="de"><strong>b</strong></span></p>',
            ],
            'a claimed block in a placed contents list' => [
                "::: toc\n::: details \"D :foo[Z]\"\nq\n:::\n:::\n\n= A\n", [Details::bundle(), $placement],
                '<p><strong>D <span class="ext-foo">Z</span></strong></p>',
            ],
            'attributes of a claimed code block with a caption' => [
                "::: toc\n{#m .c k=v}\n```math\nx\n```\n^ cap\n:::\n\n= A\n", [MathBlock::bundle(), $placement],
                '<figure id="m" class="c" k="v">',
            ],
            'id of a paragraph that becomes empty' => [
                "::: toc\n{#p}\n:index[Z]\n:::\n\n= A\n", ['carve.indexTerm', $placement], '<p id="p"></p>',
            ],
            'id of a paragraph that keeps only a line break' => [
                "::: toc\n{#p}\n:index[Z]\n:index[Y]\n:::\n\n= A\n", ['carve.indexTerm', $placement], '<p id="p">',
            ],
            'event handler of a claimed block' => [
                "> ::: toc\n> {onclick=x}\n> ::: details\n> q\n> :::\n> :::\n\n= A\n",
                [Details::bundle()->withoutRenderers(), $placement],
                "<div class=\"toc\">\n    <div>\n      <p>q</p>",
            ],
            'semantic key of the semantic span bundle' => [
                "```\na <1>\n```\n<1> :foo[Z]{dfn=q}\n", [SemanticSpan::bundle(), CodeCallouts::bundle()->withoutRenderers()],
                '<span class="ext-foo" DFN="q">Z</span>',
            ],
            'semantic key of a host' => [
                "```\na <1>\n```\n<1> :foo[Z]{mark=v}\n",
                [new Bundle([self::markKey()]), CodeCallouts::bundle()->withoutRenderers()],
                '<span class="ext-foo" MARK="v">Z</span>',
            ],
            'key that is not semantic in this render' => [
                "```\na <1>\n```\n<1> :foo[Z]{dfn=q}\n", [CodeCallouts::bundle()->withoutRenderers()],
                '<span class="ext-foo" dfn="q">Z</span>',
            ],
            'semantic key in a callout list' => [
                "```\na <1>\n```\n<1> :foo[Z]{abbr=q}\n", [CodeCallouts::bundle()->withoutRenderers()],
                '<span class="ext-foo" ABBR="q">Z</span>',
            ],
            'attributes in a glossary' => [
                "::: glossary\n:foo[Z]{.c}\n:::\n", [Glossary::bundle()->withoutRenderers()], '<span class="ext-foo c">Z</span>',
            ],
            'attributes in an index' => [
                "a :index[t]\n\n::: index\n:foo[Z]{.c}\n:::\n", [IndexTerms::bundle()->withoutRenderers()],
                '<span class="ext-foo c">Z</span>',
            ],
            'title of a cross-reference in a claimed block' => [
                "{#a}\n= A :foo[Z]\n\n::: details\nq </#a>\n:::\n",
                [Details::bundle()->withoutRenderers(), Navigation::headingNumbers()],
                '<p>q <a href="#a">Section 1 - A <span class="ext-foo">Z</span></a></p>',
            ],
        ];
    }

    private static function markKey(): ExtensionDefinition
    {
        return new ExtensionDefinition('x.keys', '1', semanticKeys: [
            new SemanticKey('abbr', 'title'), new SemanticKey('time', 'datetime'), new SemanticKey('kbd'), new SemanticKey('mark'),
        ]);
    }

    /**
     * @param string $source
     * @param list<\MarkupCarve\Carve\Extension\Bundle|string> $extensions
     * @param string $html
     */
    #[DataProvider('cases')]
    public function testTheFallbackIsCoreContent(string $source, array $extensions, string $html): void
    {
        $transforms = [];
        foreach ($extensions as $extension) {
            array_push($transforms, ...($extension instanceof Bundle ? $extension->transforms() : []));
        }
        $result = Carve::renderWithDocumentTransforms($source, $transforms, ...Opts::render(['extensions' => $extensions]));

        self::assertStringContainsString($html, $result->html);
        self::assertNotContains(
            DiagnosticCode::ExtensionTransformFailed,
            array_map(static fn (Diagnostic $entry): object => $entry->code, $result->diagnostics),
        );
    }

    /**
     * C2-H-116: a reserved key in a fallback is dropped with a report, and leaves no div behind.
     */
    public function testAReservedAttributeIsReported(): void
    {
        $result = self::placed('data-marker=x', false);

        self::assertStringContainsString("<div class=\"toc\">\n  <div>\n    <p>q</p>", $result->html);
        self::assertContains(
            'carrier-attribute-dropped',
            array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    public function testAStyleThatTheRenderStripsKeepsTheDiv(): void
    {
        $source = 'style="color: red"';

        self::assertStringContainsString("<div class=\"toc\">\n  <div>\n    <p>q</p>", self::placed($source, true)->html);
        self::assertStringContainsString("  <div style=\"color: red\">\n    <p>q</p>", self::placed($source, false)->html);
    }

    /**
     * C2-H-034, C2-H-035: a block in a tight item keeps its paragraph, and an authored paragraph beside it stays bare.
     */
    public function testALoweredBlockInATightItemKeepsItsParagraph(): void
    {
        $alone = self::rendered("::: toc\n- ::: details\n  q\n  :::\n- > b\n:::\n\n= A\n", false)->html;
        $beside = self::rendered("::: toc\n- ::: details\n  q\n  :::\n- b\n:::\n\n= A\n", false)->html;

        self::assertStringContainsString('<li><p>q</p></li>', $alone);
        self::assertStringContainsString('<li>b</li>', $beside);
    }

    private static function placed(string $attributes, bool $stripsStyle): RenderResult
    {
        return self::rendered("::: toc\n{" . $attributes . "}\n::: details\nq\n:::\n:::\n\n= A\n", $stripsStyle);
    }

    private static function rendered(string $source, bool $stripsStyle): RenderResult
    {
        $placement = Navigation::tocPlacement();

        return Carve::renderWithDocumentTransforms(
            $source,
            $placement->transforms(),
            ...Opts::render(['extensions' => [Details::bundle()->withoutRenderers(), $placement], 'stripAuthoredStyle' => $stripsStyle]),
        );
    }
}
