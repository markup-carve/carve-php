<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyRenderView;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * C2-T-054: the render view of an unchanged `parse()` result, read from its readonly nodes where resolving it again
 * changes nothing.
 */
final class ReadonlyRenderViewTest extends TestCase
{
    public function testClauseCasesMatchTheEngineView(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() as $id => $case) {
            if (!is_string($case['input'] ?? null) || ($case['options'] ?? []) !== []) {
                continue;
            }
            try {
                $doc = Carve::parse($case['input']);
                $expected = self::engineView($case['input'], null, null);
            } catch (Throwable) {
                continue;
            }
            $json = (new ReadonlyRenderView())->of($doc, null, null);
            if ($json === null) {
                continue;
            }
            $taken++;
            self::assertSame($expected, $json, (string)$id);
        }
        self::assertGreaterThan(1000, $taken);
    }

    public function testOptionsTheViewDoesNotReadKeepTheReadonlyPath(): void
    {
        $source = "# Title\n\nSome *text* and a [link](https://e.com).\n";
        $options = new Options(sections: true, smartTypography: false, profile: RenderProfile::Comment);
        $host = new PhpRender(xhtml: true);

        $json = (new ReadonlyRenderView())->of(Carve::parse($source), $options, $host);

        self::assertNotNull($json);
        self::assertSame(self::engineView($source, $options, $host), $json);
        self::assertSame($json, Carve::renderView(Carve::parse($source), $options, $host)->json);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function expandedDocuments(): array
    {
        return [
            'a snippet use' => ['{$v}: X' . "\n\n" . 'A {{ $v }}.' . "\n", null],
            'an include' => ["{{ other.crv }}\n", null],
            'a heading shift' => ["# A\n", new Options(headingShift: 1)],
        ];
    }

    /**
     * A snippet use expands, an include resolves and a heading shift moves levels in the view: the engine's.
     */
    #[DataProvider('expandedDocuments')]
    public function testWhatTheRenderChangesTakesTheEnginePath(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);

        self::assertNull((new ReadonlyRenderView())->of($doc, $options, null));
        self::assertSame(self::engineView($source, $options, null), Carve::renderView($doc, $options)->json);
    }

    private static function engineView(string $source, ?Options $options, ?PhpRender $host): string
    {
        $doc = Carve::parse($source);

        return TreeEncoder::renderViewJson(Engine::renderView(TypedSources::input($doc), $options ?? [], $host), $source);
    }
}
