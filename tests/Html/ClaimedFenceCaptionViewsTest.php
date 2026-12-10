<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-062, C2-H-066: a tree or a changed view holding a claimed fence with a caption numbers the caption, and a panel
 * of a numbered group, through the extension node on readonly nodes, as the engine does.
 */
final class ClaimedFenceCaptionViewsTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function fences(): array
    {
        $claimed = ['extensions' => ['carve.fencedRender.mermaid'], 'renderers' => ['carve.fencedRender.mermaid' => 'standard']];
        $figure = "{#f .w}\n```mermaid\nA --> B\n```\n^ Figure #: A *diagram*\n\nSee </#f>.\n";
        $group = "::: figure\n{#p}\n```mermaid\nx\n```\n^ one\n\n```mermaid\ny\n```\n^ two\n:::\n^ Figure #: all\n\n</#p>\n";

        return [
            'numbered fence, parsed' => [$figure, $claimed, 'parsed'],
            'numbered fence, decoded' => [$figure, $claimed, 'decoded'],
            'numbered fence without a renderer, decoded' => [$figure, ['extensions' => ['carve.fencedRender.mermaid']], 'decoded'],
            'fence panel of a numbered group, parsed' => [$group, $claimed, 'parsed'],
            'fence panel of a numbered group, decoded' => [$group, $claimed, 'decoded'],
            'numbered fence under a shift' => [$figure, [...$claimed, 'headingShift' => 1], 'parsed'],
            'numbered fence under sourceLines and a shift' => [
                $figure,
                [...$claimed, 'headingShift' => 1, 'sourceLines' => true],
                'source',
            ],
            'numbered fence without a renderer under sourceLines and a shift' => [
                $figure,
                ['extensions' => ['carve.fencedRender.mermaid'], 'headingShift' => 1, 'sourceLines' => true],
                'parsed',
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $map
     * @param string $form
     */
    #[DataProvider('fences')]
    public function testTheCaptionIsNumberedOnReadonlyNodes(string $source, array $map, string $form): void
    {
        [$options, $host] = Opts::render($map);
        $parseOptions = Opts::of(Corpus::parseOptions($map));
        $input = match ($form) {
            'source' => $source,
            'parsed' => Carve::parse($source, $parseOptions),
            default => Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $parseOptions)), $parseOptions),
        };
        if ($input instanceof Document) {
            $rendered = (new ReadonlyHtml())->result($input, $options, $host);
            self::assertNotNull($rendered);
            $engine = Engine::renderWithDiagnostics(TypedSources::input($input), $options ?? [], $host);
            self::assertSame(self::encoded($engine), self::encoded($rendered));
        }
        $append = new DocumentTransform(
            'append',
            static fn (Document $view): Document => $view->withChildren([...$view->children, new Paragraph([new Text('After.')])]),
        );
        $readonly = (new ReadonlyTransforms())->of($input, [$append], $options, $host);
        self::assertNotNull($readonly);
        $engine = Engine::renderWithDocumentTransforms(TypedSources::input($input), [$append], $options ?? [], $host);
        self::assertSame(self::encoded($engine), self::encoded($readonly));
        self::assertStringContainsString('Figure 1', $readonly->html);
    }

    private static function encoded(RenderResult $result): string
    {
        return (string)json_encode([$result->html, $result->diagnostics, $result->suppressedDiagnostics]);
    }
}
