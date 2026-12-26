<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use Error;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Node as EngineNode;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-X-050: a claim whose transform fails keeps its core node and names its extension, in both claim passes.
 */
final class FailedClaimTransform7917Test extends TestCase
{
    /**
     * @return array<string, array{\UnitEnum, string, list<string>}>
     */
    public static function claims(): array
    {
        $inline = InlineExtensionForm::Inline;

        return [
            'inline' => [$inline, "a :foo[b]{#i .k}\n", ['/children/0/children/1']],
            'inline in a heading' => [$inline, "= a :foo[b]\n", ['/children/0/children/1']],
            'nested inline' => [$inline, "a :foo[b :foo[c]]\n", ['/children/0/children/1', '/children/0/children/1/children/1']],
            'leaf' => [BlockExtensionForm::Leaf, "::foo[b]\n", ['/children/0']],
            'div' => [BlockExtensionForm::Div, "::: foo\nb\n:::\n", ['/children/0']],
            'nested div' => [BlockExtensionForm::Div, ":::: foo\n::: foo\nb\n:::\n::::\n", ['/children/0', '/children/0/children/0']],
            'fence' => [BlockExtensionForm::Fence, "```foo\nb\n```\n", ['/children/0']],
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Enum\BlockExtensionForm|\MarkupCarve\Carve\Ast\Enum\InlineExtensionForm $form
     * @param string $source
     * @param list<string> $paths
     */
    #[DataProvider('claims')]
    public function testAThrowingTransformLeavesTheTreeWithoutTheExtension(
        BlockExtensionForm|InlineExtensionForm $form,
        string $source,
        array $paths,
    ): void {
        $calls = 0;
        $extension = self::extension('o.x', $form, 'foo', static function () use (&$calls): never {
            $calls++;

            throw new RuntimeException('boom');
        });
        $message = 'The extension o.x transform failed: boom; the core source node was retained';
        $expected = array_map(static fn (string $path): array => [$path, $message], $paths);

        $parsed = Carve::parseWithDiagnostics($source, new Options(extensions: [$extension]));
        $this->assertEquals(Carve::parse($source), $parsed->tree);
        $this->assertSame($expected, self::failures($parsed->diagnostics));
        $this->assertCount($calls, $paths);

        foreach ([[$extension], [$extension, self::enginePath()]] as $extensions) {
            $calls = 0;
            $options = new Options(extensions: $extensions);
            $rendered = Carve::renderWithDiagnostics($source, $options);
            $this->assertSame(Carve::render($source), $rendered->html);
            $failures = self::failures($rendered->diagnostics);
            // A view of engine nodes is a copy, whose findings have no paths.
            $this->assertSame(count($extensions) === 1 ? $expected : array_fill(0, count($paths), [null, $message]), $failures);
            $this->assertCount($calls, $paths);
            $this->assertSame($rendered->html, Carve::render($source, $options));
        }
    }

    public function testOneOfTwoEqualClaimsFails(): void
    {
        $calls = 0;
        $extension = self::extension('o.x', InlineExtensionForm::Inline, 'foo', static function () use (&$calls): InlineExtension {
            $calls++;

            return $calls === 1 ? throw new RuntimeException('boom')
                : new InlineExtension([], 'o.x', '1', fallback: [new Text('fallback')]);
        });
        foreach ([[$extension], [$extension, self::enginePath()]] as $extensions) {
            $calls = 0;
            $result = Carve::renderWithDiagnostics("a :foo[b] :foo[b]\n", new Options(extensions: $extensions));

            $this->assertSame('<p>a <span class="ext-foo">b</span> fallback</p>', $result->html);
            $this->assertCount(1, self::failures($result->diagnostics));
            $this->assertSame(2, $calls);
        }
    }

    public function testAnErrorOfPhpFailsTheTransform(): void
    {
        $transforms = [
            static fn (): never => throw new Error('boom'),
            static fn (int $claim): ?Text => null,
            static fn (Claim $claim, Claim $second): ?Text => null,
        ];
        foreach ($transforms as $transform) {
            $options = new Options(extensions: [self::extension('o.x', InlineExtensionForm::Inline, 'foo', $transform)]);
            $result = Carve::parseWithDiagnostics("a :foo[b]\n", $options);

            $this->assertEquals(Carve::parse("a :foo[b]\n"), $result->tree);
            $this->assertCount(1, self::failures($result->diagnostics));
        }
    }

    public function testAClaimInsideAFailedOneRuns(): void
    {
        $extensions = [
            self::extension('o.x', BlockExtensionForm::Div, 'foo', static fn (): never => throw new RuntimeException('boom')),
            self::extension('o.y', InlineExtensionForm::Inline, 'bar', static fn (): InlineExtension => self::inline('o.y', [])),
        ];
        $result = Carve::parseWithDiagnostics("::: foo\n:bar[b]\n:::\n", new Options(extensions: $extensions));

        $this->assertStringContainsString('"name":"o.y"', Carve::encodeTree($result->tree));
        $this->assertCount(1, self::failures($result->diagnostics));
    }

    public function testAThrowInTheResultOfAClaimKeepsThatResult(): void
    {
        $extensions = [
            self::extension('o.x', InlineExtensionForm::Inline, 'foo', static fn (): InlineExtension => self::inline('o.x', [
                new InlineExtension([new Text('q')], 'bar'),
            ])),
            self::extension('o.y', InlineExtensionForm::Inline, 'bar', static fn (): never => throw new RuntimeException('boom')),
        ];
        $this->assertNestedFailure($extensions, 'boom');
    }

    /**
     * @param list<\MarkupCarve\Carve\Extension\ExtensionDefinition> $extensions
     * @param string $reason
     */
    private function assertNestedFailure(array $extensions, string $reason): void
    {
        $start = 'The extension o.y transform failed: ' . $reason;
        $parsed = Carve::parseWithDiagnostics("a :foo[b]\n", new Options(extensions: $extensions));
        $this->assertCount(1, $parsed->diagnostics);
        $this->assertSame('/children/0/children/1/children/0', $parsed->diagnostics[0]->path);
        $this->assertStringStartsWith($start, $parsed->diagnostics[0]->message);
        $this->assertStringContainsString('"name":"bar"', Carve::encodeTree($parsed->tree));

        $engine = Carve::renderWithDiagnostics("a :foo[b]\n", new Options(extensions: [...$extensions, self::enginePath()]));
        $failures = self::failures($engine->diagnostics);
        $this->assertCount(1, $failures);
        $this->assertStringStartsWith($start, $failures[0][1]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{string|null, string}>
     */
    private static function failures(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $entry): array => [$entry->path, $entry->message],
            array_filter($diagnostics, static fn (Diagnostic $entry): bool => $entry->code->value === 'extension-transform-failed'),
        ));
    }

    /**
     * A document transform on engine nodes, which the typed render leaves to the engine and its claim pass.
     */
    private static function enginePath(): ExtensionDefinition
    {
        return new ExtensionDefinition('x.read', '1', documentTransform: new EngineViewTransform(
            static fn (EngineNode $tree): EngineNode => $tree,
        ));
    }

    private static function extension(
        string $name,
        BlockExtensionForm|InlineExtensionForm $form,
        string $source,
        Closure $transform,
    ): ExtensionDefinition {
        return new ExtensionDefinition($name, '1', matcher: new Matcher($form, $source), transform: $transform);
    }

    /**
     * @param string $name
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private static function inline(string $name, array $children): InlineExtension
    {
        return new InlineExtension($children, $name, '1', fallback: []);
    }
}
