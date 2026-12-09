<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Named snippets on the readonly path (C2-N-090 to C2-N-094, C2-H-214): each use writes the copy the engine's
 * expansion pass makes.
 */
final class TypedSnippetRenderTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        $def = static fn (string $name, string $body): string => '{$' . $name . '}: ' . $body . "\n\n";
        $use = static fn (string $name): string => '{{ $' . $name . ' }}';

        return [
            'an inline use' => [$def('v', '*2.4* "final"') . 'Release ' . $use('v') . ".\n", null],
            // C2-H-215, C2-H-216: carriers on the copies and a template for the run of definitions.
            'roundtrip' => [$def('v', 'x') . 'a ' . $use('v') . "\n", new Options(roundtrip: true)],
            'roundtrip on one element, a block use and a nested use' => [
                $def('v', '*x* {{ $w }}') . $def('w', '[l](/u)') . 'a ' . $use('w') . "\n\n" . $use('v') . "\n",
                new Options(roundtrip: true),
            ],
            'a definition with attributes is a span' => ["{.ver data-k=v}\n" . $def('v', 'x') . 'A ' . $use('v') . ".\n", null],
            'a copy drops authored ids' => [
                $def('v', '[s]{#sid .c} and [l](u){#lid}') . $use('v') . ' and ' . $use('v') . "\n",
                null,
            ],
            'a block use among the document blocks' => [$def('v', 'block _body_') . $use('v') . "\n", new Options(sourceLines: true)],
            'nested uses' => [$def('a', 'A ' . $use('b')) . $def('b', 'B') . 'x ' . $use('a') . "\n", null],
            'a cycle and an unresolved use write their spelling' => [
                $def('a', 'loop ' . $use('a')) . $use('a') . ' ' . $use('zz') . "\n",
                null,
            ],
            'uses in a list, a quote and a div' => [
                $def('v', 'V') . '- one ' . $use('v') . "\n- two\n\n> q " . $use('v') . "\n\n::: note\nn " . $use('v') . "\n:::\n",
                null,
            ],
            'a definition alone writes nothing' => [$def('v', 'unused') . "Text.\n", null],
            'a block use in a list item is laid out as its copy' => [$def('v', 'x') . '- ' . $use('v') . "\n", null],
            // C2-N-092: a reference in a definition resolves in each copy.
            'a reference in a definition' => ['{$v}: [ref][r]' . "\n\n" . '[r]: /ref' . "\n\n" . 'x {{ $v }}' . "\n", null],
            'a task item names its box with the copy' => [
                $def('v', '*X* "q"') . '- [ ] task ' . $use('v') . "\n" . '- [x] ' . $use('v') . ' and ' . $use('zz') . "\n",
                null,
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testAUseWritesTheEngineCopy(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $internal = $options === null ? null : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);

        $internal ??= (new OptionsConverter(new Options()))->toInternalFor(['parse', 'resolve', 'render']);
        $html = (new TypedHtmlRenderer($internal))->render($doc);

        self::assertNotNull($html);
        self::assertSame(Engine::render(TypedSources::input($doc), $options ?? []), $html);
        self::assertSame($html, Carve::render($doc, $options));
        $host = new PhpRender(xhtml: true);
        self::assertSame(Engine::render(TypedSources::input($doc), $options ?? [], $host), Carve::render($doc, $options, $host));
    }

    /**
     * A use in a caption feeds its number and label: the engine's.
     *
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function enginePathDocuments(): array
    {
        return [
            'a use in a caption' => ['{$v}: 2.4' . "\n\n| a |\n" . '^ Upgrade {{ $v }}' . "\n", null],
        ];
    }

    #[DataProvider('enginePathDocuments')]
    public function testWhatAParseCannotStandForTakesTheEnginePath(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $internal = (new OptionsConverter($options ?? new Options()))->toInternalFor(['parse', 'resolve', 'render']);

        self::assertNull((new TypedHtmlRenderer($internal))->render($doc));
        self::assertSame(Engine::render(TypedSources::input($doc), $options ?? []), Carve::render($doc, $options));
    }

    /**
     * C2-N-093: a refused use is a loss, so a render that reports losses takes the engine path.
     */
    public function testARefusedUseIsTheEnginePathsLoss(): void
    {
        $doc = Carve::parse('A {{ $missing }}.' . "\n");
        $strict = new Options(strictLosses: true);

        $internal = (new OptionsConverter($strict))->toInternalFor(['parse', 'resolve', 'render']);
        self::assertNull((new TypedHtmlRenderer($internal))->render($doc));
        $expected = Engine::renderWithDiagnostics(TypedSources::input($doc), []);
        $result = Carve::renderWithDiagnostics($doc);
        self::assertNotSame([], $result->diagnostics);
        self::assertSame($expected->html, $result->html);
        self::assertEquals($expected->diagnostics, $result->diagnostics);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<array{0: string, 1: string}>}>
     */
    public static function unresolvedOnly(): array
    {
        return [
            'one use' => [
                'a {{ $missing }}' . "\n",
                '<p>a {{ $missing }}</p>',
                [['/children/0/children/1', 'No snippet is named "$missing". Wrote the use as text.']],
            ],
            'two uses and a paragraph' => [
                'a {{ $x }} b {{ $y }}' . "\n\n" . 'c' . "\n",
                '<p>a {{ $x }} b {{ $y }}</p>' . "\n" . '<p>c</p>',
                [
                    ['/children/0/children/1', 'No snippet is named "$x". Wrote the use as text.'],
                    ['/children/0/children/3', 'No snippet is named "$y". Wrote the use as text.'],
                ],
            ],
        ];
    }

    /**
     * C2-N-093: when no use expands, the unresolved uses are reported first, in document order, from the readonly
     * nodes. The expected records are the engine path's on typed-api 259e6920.
     *
     * @param string $source
     * @param string $html
     * @param array<array{0: string, 1: string}> $entries
     */
    #[DataProvider('unresolvedOnly')]
    public function testUnresolvedUsesAreReportedFromReadonlyNodes(string $source, string $html, array $entries): void
    {
        $result = Carve::renderWithDiagnostics($source);

        self::assertNotNull((new ReadonlyHtml())->ofSource($source, null, true));
        self::assertSame($html, $result->html);
        self::assertSame($entries, array_map(
            static fn (Diagnostic $d): array => [$d->path, $d->message],
            $result->diagnostics,
        ));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function lossesAfterACopy(): array
    {
        return [
            'a loss inside the copy is at the definition (CC-3337)' => [
                '{$v}{c}: []{data-carve-raw=l}' . "\n" . '{{ $v }}' . "\n",
                '<p c=""><span></span></p>',
                '/children/0/children/0',
            ],
            'a loss after a copy of several nodes keeps its authored index (CC-3338)' => [
                '{$v}: *a* `b` c' . "\n\n" . 'x {{ $v }} [y](javascript:c)' . "\n",
                '<p>x <strong>a</strong> <code>b</code> c <a href="">y</a></p>',
                '/children/1/children/3/href',
            ],
        ];
    }

    /**
     * C2-N-091, C2-N-093: a render loss after a use expanded names its node in the authored tree, so the readonly
     * renderer reports it. The expected records are the engine path's on typed-api d2ffd0b5.
     */
    #[DataProvider('lossesAfterACopy')]
    public function testALossAfterACopyIsReportedFromReadonlyNodes(string $source, string $html, string $path): void
    {
        $result = Carve::renderWithDiagnostics($source);

        self::assertNotNull((new ReadonlyHtml())->ofSource($source, null, true));
        self::assertSame($html, $result->html);
        self::assertSame([$path], array_map(static fn (Diagnostic $d): string => $d->path, $result->diagnostics));
        $expected = Engine::renderWithDiagnostics($source, []);
        self::assertSame($expected->html, $result->html);
        self::assertEquals($expected->diagnostics, $result->diagnostics);
    }

    /**
     * C2-N-094: a block use pays for its paragraph too, so a block use the budget no longer admits after inline uses of
     * the same definition is refused as on the engine path.
     */
    public function testABlockUsePaysForItsOwnWrapper(): void
    {
        $source = '{$v}: ' . str_repeat('a', 9964) . "\n\n" . str_repeat('{{ $v }} ', 99) . "\n\n" . '{{ $v }}' . "\n";
        $doc = Carve::parse($source);

        $html = Carve::render($doc);

        self::assertSame(Engine::render(TypedSources::input($doc), []), $html);
        self::assertStringEndsWith('<p>{{ $v }}</p>', $html);
    }

    /**
     * C2-N-094: a task label that would read more copies than the budgets admit takes the engine path, where the
     * expansion pass refuses the uses, instead of expanding them all.
     */
    public function testATaskLabelPastTheBudgetTakesTheEnginePath(): void
    {
        $defs = [];
        for ($level = 0; $level < 8; $level++) {
            $defs[] = '{$s' . $level . '}: ' . str_repeat('x{{ $s' . ($level + 1) . ' }} ', 8);
        }
        $source = implode("\n\n", $defs) . "\n\n" . '{$s8}: leaf' . "\n\n" . '- [ ] task {{ $s0 }}' . "\n";
        $doc = Carve::parse($source);

        $internal = (new OptionsConverter(new Options()))->toInternalFor(['parse', 'resolve', 'render']);
        self::assertNull((new TypedHtmlRenderer($internal))->render($doc));
        self::assertSame(Engine::render(TypedSources::input($doc), []), Carve::render($doc));
    }
}
