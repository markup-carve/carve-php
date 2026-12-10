<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyRenderView;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\EngineOracleOutputs;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * C2-T-054: the render view of an unchanged `parse()` result, read from its readonly nodes where resolving it again
 * changes nothing.
 */
final class ReadonlyRenderViewTest extends TestCase
{
    use EngineOracleOutputs;

    public function testClauseCasesMatchTheEngineView(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() as $id => $case) {
            if (!is_string($case['input'] ?? null) || ($case['options'] ?? []) !== []) {
                continue;
            }
            try {
                $doc = Carve::parse($case['input']);
                $expected = $this->engineOutput((string)$id);
            } catch (Throwable) {
                continue;
            }
            $json = (new ReadonlyRenderView())->of($doc, null, null);
            if ($json === null) {
                continue;
            }
            $taken++;
            self::assertSame($expected, self::engineDigest($json), (string)$id);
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
        self::assertSame($this->engineOutput(), $json);
        self::assertSame($json, Carve::renderView(Carve::parse($source), $options, $host)->json());
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function expandedDocuments(): array
    {
        return [
            'a snippet copy with a note' => ['{$v}: X[^n]' . "\n\n" . 'A {{ $v }}.' . "\n\n[^n]: N.\n", null],
        ];
    }

    /**
     * A copy of a definition with a note reference numbers the notes again: the view is resolved again after the
     * expansion, as the engine resolves it.
     */
    #[DataProvider('expandedDocuments')]
    public function testWhatTheRenderChangesIsResolvedAgain(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);

        self::assertSame($this->engineOutput(), (new ReadonlyRenderView())->of($doc, $options, null));
        self::assertSame($this->engineOutput(), Carve::renderView($doc, $options)->json());
    }

    /**
     * C2-X-053: the view comes before the document transforms, so an extension that registers one still parses on the
     * typed claim pass.
     */
    public function testTheViewOfAnExtensionWithATransformTakesTheReadonlyPath(): void
    {
        $source = "*[doe]: exp\n\nSee :cite[doe].\n\n::: references\n:: doe\n: Doe.\n:::\n";
        [$options, $host] = Opts::render(['extensions' => ['carve.cite'], 'renderers' => ['carve.cite' => 'standard']]);

        $json = (new ReadonlyRenderView())->ofSource($source, $options, $host);

        self::assertNotNull($json);
        self::assertSame($this->engineOutput(), $json);
    }
}
