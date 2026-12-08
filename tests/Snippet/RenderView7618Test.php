<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class RenderView7618Test extends TestCase
{
    /**
     * Encodes a transient view with its source positions for assertions.
     *
     * @param string $source
     * @param array<string, mixed> $options
     */
    private static function viewJson(string $source, array $options = []): string
    {
        return Carve::renderView($source, ...Opts::render($options))->json();
    }

    public function testNestedBlockCopyMarksOnlyItsParagraphAndNestedRoot(): void
    {
        $source = "{\$inner}: B\n{\$outer}: A {{ \$inner }}\n\n{{ \$outer }}\n";
        $tree = json_decode(self::viewJson($source), true, 512, JSON_THROW_ON_ERROR);
        $paragraph = $tree['children'][2];

        $this->assertSame('outer', $paragraph['origin']['name']);
        $this->assertSame(4, $paragraph['pos']['startLine']);
        $this->assertArrayNotHasKey('origin', $paragraph['children'][0]);
        $this->assertArrayNotHasKey('pos', $paragraph['children'][0]);
        $this->assertSame('inner', $paragraph['children'][1]['origin']['name']);
        $this->assertSame($paragraph['origin'], $paragraph['children'][1]['origin']['parent']);
        $this->assertArrayNotHasKey('pos', $paragraph['children'][1]);
    }

    public function testBlockUsePositionBelongsToParagraph(): void
    {
        $source = "{\$v}: X\n\n{{ \$v }}\n";
        $tree = json_decode(self::viewJson($source), true, 512, JSON_THROW_ON_ERROR);
        $paragraph = $tree['children'][1];

        $this->assertSame($paragraph['origin']['use'], $paragraph['pos']);
        $this->assertArrayNotHasKey('pos', $paragraph['children'][0]);
        $this->assertArrayNotHasKey('origin', $paragraph['children'][0]);
        $this->assertSame('snippet_use', json_decode(Engine::toJson($source), true)['children'][1]['type']);
    }

    public function testTransientOriginCannotEnterInterchangeTree(): void
    {
        $view = Carve::renderView("{\$v}: X\n\n{{ \$v }}\n");
        $this->assertSame('v', json_decode($view->json(), true)['children'][1]['origin']['name']);

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('/children/1/origin');
        Carve::decodeTree($view->json());
    }

    public function testInterchangeErrorPointsToAnInlineCopy(): void
    {
        $view = Carve::renderView("{\$v}: X\n\nA {{ \$v }} B.\n");

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('/children/1/children/1/origin');
        Carve::decodeTree($view->json());
    }

    public function testIncludedDefinitionUsesMainFileForBlockParagraphPosition(): void
    {
        $source = "{{ a.crv }}\n\n{{ \$v }}\n";
        $options = [
            'includes' => [
                'file' => 'main.crv',
                'resolver' => static fn (): array => ['id' => 'a.crv', 'text' => "\n\n\n\n{\$v}: X\n"],
            ],
        ];
        $tree = json_decode(self::viewJson($source, $options), true, 512, JSON_THROW_ON_ERROR);
        $paragraph = $tree['children'][1];

        $this->assertSame($paragraph['origin']['use'], $paragraph['pos']);
        $this->assertArrayNotHasKey('file', $paragraph['pos']);
        $this->assertSame(3, $paragraph['pos']['startLine']);
    }

    public function testViewResolvesReferencesWithRenderTypography(): void
    {
        $source = "# \"Q\"\n\n[„Q“][]\n";
        $tree = json_decode(self::viewJson($source, ['extensions' => [SmartQuotes::bundle('de')]]), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('#Q', $tree['children'][1]['children'][0]['href']);
    }

    public function testHtmlRoundtripCarriersStayOutOfView(): void
    {
        $source = "{\$v}: X\n\nA {{ \$v }} B.\n";

        $this->assertSame(self::viewJson($source), self::viewJson($source, ['roundtrip' => true]));
    }
}
