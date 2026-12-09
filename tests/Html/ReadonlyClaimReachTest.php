<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Claimed nodes with a caption or with slot copies a resolve touched, which the readonly render writes where it used
 * to take the engine path. The engine path is the reference.
 */
final class ReadonlyClaimReachTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function sources(): array
    {
        $mermaid = ['extensions' => ['carve.fencedRender.mermaid']];
        $standard = $mermaid + ['renderers' => ['carve.fencedRender.mermaid' => 'standard']];

        return [
            // C2-X-027, C2-H-062: the caption of a claimed fence writes the figure.
            'captioned claimed fence' => ["{#f .w}\n```mermaid\nA --> B\n```\n^ Figure #: A *diagram*\n\nSee </#f>.\n", $standard],
            'captioned claimed fence without a renderer' => ["{#f .w}\n```mermaid\nA\n```\n^ Figure #: cap\n", $mermaid],
            // C2-H-064: a captioned claimed fence as a panel of a figure group, and its reference.
            'claimed fence panels' => [
                "::: figure\n{#p}\n```mermaid\nx\n```\n^ one\n\n```mermaid\ny\n```\n^ two\n:::\n^ Figure #: all\n\n</#p>\n",
                $standard + ['xrefDisplay' => true],
            ],
            'claimed fence panels without a renderer' => [
                "::: figure\n{#p}\n```mermaid\nx\n```\n^ one\n\n```py\ny\n```\n^ two\n:::\n^ Figure #: all\n\n</#p>\n",
                $mermaid,
            ],
            // C2-X-032: a note mark and a reference link in the slots of a claimed div.
            'note mark in a claimed div' => [
                "::: details \"x [^1]\"\nb [^1] and [k][]\n:::\n\n[k]: https://k.example\n\n[^1]: foot\n",
                ['extensions' => ['carve.details'], 'renderers' => ['carve.details' => 'standard']],
            ],
            // C2-X-051: a glossary term that is also an abbreviation.
            'abbreviation in a claimed term' => [
                "*[API]: exp\n\nSee :term[API].\n",
                ['extensions' => ['carve.term'], 'renderers' => ['carve.term' => 'standard']],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $map
     */
    #[DataProvider('sources')]
    public function testSourceRendersFromReadonlyNodes(string $source, array $map): void
    {
        [$options, $host] = Opts::render($map);
        $result = (new ReadonlyHtml())->ofSource($source, $options, true, $host);
        $engine = Engine::renderWithDiagnostics($source, $options, $host);

        $this->assertNotNull($result);
        $this->assertSame($engine->html, $result->html);
        $this->assertSame(
            array_map(static fn ($entry): string => (string)json_encode($entry), $engine->diagnostics),
            array_map(static fn ($entry): string => (string)json_encode($entry), $result->diagnostics),
        );
        $this->assertSame($engine->html, (new ReadonlyHtml())->ofSource($source, $options, false, $host)?->html);
    }

    /**
     * C2-X-032: the engine resolves the fallback after the claims and never enters the slots, so `parse()` leaves the
     * slot copies without note numbers, generated heading ids, caption numbers or reference targets.
     */
    public function testParseLeavesSlotCopiesUnresolved(): void
    {
        $source = "::: tabs\n::: tab \"T [^1]\"\n{#h}\n= Head\n\n| a |\n^ Table #: t\n\nsee [k][] [^1]\n:::\n:::\n\n"
            . "[k]: https://k.example \"Tip\"\n\n[^1]: foot\n";
        $options = Opts::render(['extensions' => ['carve.tabs']])[0];
        $tree = Carve::parse($source, $options);
        $engine = TypedSources::typed(Engine::parseWithDiagnostics($source, $options)->tree, $source);

        $this->assertSame(Carve::encodeTree($engine), Carve::encodeTree($tree));
        $slots = json_decode(Carve::encodeTree($tree), true)['children'][0]['slots'] ?? null;
        $this->assertStringNotContainsString('"generatedId"', (string)json_encode($slots));
    }

    /**
     * A field the claim transform set itself on a slot node stays, as on the engine parse; a copy of a claimed node
     * loses what the resolve wrote.
     */
    public function testParseKeepsFieldsTheTransformSet(): void
    {
        $definition = new ExtensionDefinition(
            'shop.note',
            '1',
            matcher: new Matcher(ClaimForm::Inline, 'note'),
            transform: static function (Claim $claim): InlineExtension {
                $node = $claim->typedNode();
                $children = $node instanceof InlineExtension ? $node->children : [];

                return new InlineExtension(
                    children: [],
                    name: 'shop.note',
                    version: '1',
                    slots: new NodeSlots(['text' => [...$children, new FootnoteRef('1', 'footnote', number: 99)]]),
                    fallback: $claim->fallbackInlines(),
                );
            },
        );
        $source = "See :note[x [^1]].\n\n[^1]: foot\n";
        $options = new Options(extensions: [$definition]);
        $tree = Carve::parse($source, $options);
        $engine = TypedSources::typed(Engine::parseWithDiagnostics($source, $options)->tree, $source);

        $this->assertSame(Carve::encodeTree($engine), Carve::encodeTree($tree));
        $this->assertStringContainsString('"number":99', Carve::encodeTree($tree));
    }
}
