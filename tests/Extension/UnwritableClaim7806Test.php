<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Node as EngineNode;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-051: a claim whose source record the writer cannot give without a loss keeps its core node, in both claim passes.
 */
final class UnwritableClaim7806Test extends TestCase
{
    /**
     * @var string
     */
    private const MESSAGE = 'The extension o.y transform failed: the writer cannot return this source without a loss report; '
        . 'the core source node was retained';

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>}>
     */
    public static function unwritable(): iterable
    {
        yield 'a line feed in a text' => [[new Text("a\nb")]];
        yield 'an empty text' => [[new Text('')]];
        yield 'an empty superscript' => [[new Superscript([])]];
        yield 'an abbreviation without a definition' => [[new Abbreviation('API', 'abbr', 'exp')]];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $content
     */
    #[DataProvider('unwritable')]
    public function testTheCoreNodeStaysWithAReport(array $content): void
    {
        $extensions = [
            self::claiming('o.x', 'foo', [new InlineExtension($content, 'bar')]),
            self::claiming('o.y', 'bar', [new Text('y')]),
        ];

        $parsed = Carve::parseWithDiagnostics("a :foo[b]\n", new Options(extensions: $extensions));
        $tree = json_decode(Carve::encodeTree($parsed->tree), true);
        self::assertSame('bar', $tree['children'][0]['children'][1]['children'][0]['name']);
        self::assertSame([['/children/0/children/1/children/0', self::MESSAGE]], self::failures($parsed->diagnostics));

        $engine = new Options(extensions: [...$extensions, self::enginePath()]);
        $rendered = Carve::renderWithDiagnostics("a :foo[b]\n", $engine);
        self::assertSame([self::MESSAGE], array_column(self::failures($rendered->diagnostics), 1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writable(): iterable
    {
        yield 'a reference to a heading' => ["= Some\n\n:foo[[a][Some]]\n"];
        yield 'a reference to a heading with its own id' => ["{#i}\n= Some\n\n:foo[[a][Some]]\n"];
        yield 'a reference to a heading with markup' => [":foo[[a *b*][]]\n\n= a *b*\n"];
        yield 'a reference to a definition' => [":foo[[a][r]]\n\n[r]: /u\n"];
        yield 'an abbreviation' => ["*[API]: exp\n\n:foo[API]\n"];
        yield 'an abbreviation beside other text' => ["*[API]: exp\n\n*[B]: other\n\n:foo[an API or `B` and *API*]\n"];
        yield 'an abbreviation as link text' => ["*[API]: exp\n\n[API]: /u\n\n:foo[[API]]\n"];
        yield 'a reference to the first of two headings with one id' => [":foo[[x][First]]\n\n{#hello}\n= First\n\n{#hello}\n= Second\n"];
        yield 'a reference to the second of two headings with one id' => [":foo[[x][Second]]\n\n{#hello}\n= First\n\n{#hello}\n= Second\n"];
        yield 'a reference without a target' => [":foo[[a][none]]\n"];
    }

    #[DataProvider('writable')]
    public function testAClaimThatReadsBackInItsDocumentStays(string $source): void
    {
        $extension = self::claiming('o.x', 'foo', [new Text('x')]);

        $parsed = Carve::parseWithDiagnostics($source, new Options(extensions: [$extension]));
        self::assertSame([], self::failures($parsed->diagnostics));
        self::assertStringContainsString('"o.x"', Carve::encodeTree($parsed->tree));

        $engine = new Options(extensions: [$extension, self::enginePath()]);
        self::assertSame([], self::failures(Carve::renderWithDiagnostics($source, $engine)->diagnostics));
    }

    /**
     * @param string $name
     * @param string $match
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private static function claiming(string $name, string $match, array $children): ExtensionDefinition
    {
        return new ExtensionDefinition(
            $name,
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, $match),
            transform: static fn (): InlineExtension => new InlineExtension($children, $name, version: '1', fallback: [new Text('f')]),
        );
    }

    private static function enginePath(): ExtensionDefinition
    {
        return new ExtensionDefinition('o.engine', '1', documentTransform: new EngineViewTransform(
            static fn (EngineNode $document): EngineNode => $document,
        ));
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
}
