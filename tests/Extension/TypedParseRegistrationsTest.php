<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A document transform runs on the render view (C2-X-053) and semantic keys apply in the HTML (C2-X-066), so a
 * registration that brings only those leaves the parse to the typed parse (carve-php#6658, stage C1b).
 */
final class TypedParseRegistrationsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function registrations(): array
    {
        return [
            'glossary, claimed term' => ["Use :term[cache] here.\n\n::: glossary\ncache\n: A store.\n:::\n", ['carve.glossary']],
            'glossary, no term' => ["# Title\n\nPlain text.\n", ['carve.glossary']],
            'index, claimed marker' => ["# A\n\nText:index[alpha].\n\n::: index\n:::\n", ['carve.index']],
            'index marker in a heading' => ["# Upgrade :index[alpha]\n\n# Upgrade\n\nSee [Upgrade][].\n", ['carve.index']],
            'a claim in a claim' => ["Use :index[a :term[b]] and :term[c :index[d]].\n", ['carve.index', 'carve.glossary']],
            'parse finding, nothing claimed' => ["> i) :::\n\t>   :: term\n", ['carve.glossary']],
            'smart quotes' => ["# \"Quoted\" title\n\nIt's \"here\".\n", ['carve.smartQuotes']],
            'code callouts' => ["```js\nfoo(); <1>\n```\n\n<1> The call.\n", ['carve.codeCallouts']],
            'semantic span' => ["On [Monday]{time=2026-01-05} and [HTML]{abbr=\"HyperText\"}.\n", ['carve.semanticSpan']],
            'table of contents' => ["# One\n\n## Two\n\ntext\n", ['carve.toc']],
            'all four' => [
                "Use :term[cache]:index[cache].\n\n```js\nx(); <1>\n```\n\n<1> Call.\n\n[k]{kbd}\n",
                ['carve.glossary', 'carve.index', 'carve.codeCallouts', 'carve.semanticSpan'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $extensions
     */
    #[DataProvider('registrations')]
    public function testTheParseIsTheTypedParse(string $source, array $extensions): void
    {
        $options = new Options(extensions: Opts::standard(...$extensions));
        $parse = new TypedParse(
            (new OptionsConverter($options))->toInternalFor(['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Unresolved,
        );

        self::assertTrue($parse->takes($source) || $parse->takesClaimed());
        $typed = Carve::encodeTree($parse->parse($source, true)->tree);
        self::assertSame($typed, Carve::encodeTree(Carve::parse($source, $options)));
        self::assertSame(Carve::encodeTree(TypedSources::typed(Engine::parse($source, $options), $source)), $typed);
        self::assertSame(Engine::render($source, $options), Carve::render(Carve::parse($source, $options), $options));
    }

    /**
     * A claimed source takes the typed parse with its layout too (`parseWithLayout()`, lint).
     */
    public function testAClaimedSourceKeepsItsLayoutOnTheTypedParse(): void
    {
        $source = "Use :term[cache] here.\n\n::: glossary\ncache\n: A store.\n:::\n";
        $options = new Options(extensions: Opts::standard('carve.glossary'));
        $engine = Engine::parseWithLayout($source, $options);
        $typed = Carve::parseWithLayout($source, $options);

        self::assertSame(Carve::encodeTree(TypedSources::typed($engine->tree, $source)), Carve::encodeTree($typed->tree));
        self::assertEquals((new LayoutDecoder())->layout($engine->layout), $typed->layout);
    }

    public function testATreeWithoutPositionsHasNoneInAClaimedCaptionedFence(): void
    {
        $source = "```math\ny=2\n```\n^ Equation #: fenced\n";
        $doc = Carve::parse($source, new Options(extensions: Opts::standard('carve.mathBlock')), false);

        // C2-A-138: the caption and the fallback block included.
        foreach ((new NodeWalker($doc))->walk() as $node) {
            self::assertInstanceOf(Node::class, $node);
            self::assertFalse(property_exists($node, 'pos') && $node->pos !== null, $node->type()->value . ' keeps pos');
        }
        self::assertStringContainsString('"caption"', Carve::encodeTree($doc));
    }

    /**
     * @return array<string, array{0: array<string>}>
     */
    public static function captionedFences(): array
    {
        return [
            'a core fence' => [[]],
            'a claimed fence' => [['carve.mathBlock']],
        ];
    }

    /**
     * C2-H-062: the block inside the figure carries the line of its own opening markup, below the attribute line, in a
     * render of the parsed tree as in the render of the source.
     *
     * @param array<string> $extensions
     */
    #[DataProvider('captionedFences')]
    public function testATreeRenderWritesTheOwnLineOfACaptionedBlock(array $extensions): void
    {
        $source = "{#e}\n```math\ny=2\n```\n^ Equation #: fenced\n";
        $parse = new Options(extensions: Opts::standard(...$extensions));
        $render = new Options(extensions: Opts::standard(...$extensions), sourceLines: true);
        $html = Carve::render(Carve::parse($source, $parse), $render);

        self::assertStringContainsString('<pre data-source-line="2">', $html);
        self::assertSame(Carve::render($source, $render), $html);
    }
}
