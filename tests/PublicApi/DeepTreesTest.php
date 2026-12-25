<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\PatchOperationReader;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatchReader;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7842: a tree nests deeper than the 512 levels PHP reads and writes by default, and an include chain or
 * snippet copies nest deeper than `json_decode()` reads at all.
 */
final class DeepTreesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, \MarkupCarve\Carve\Options|null}>
     */
    public static function documents(): iterable
    {
        yield 'the nesting one file may hold' => [str_repeat('> ', 200) . self::spans(200, 'x') . "\n", null];
        yield 'an include chain' => ["{{ 1.crv }}\n", self::chain(9)];
    }

    #[DataProvider('documents')]
    public function testTreeJsonReadsBack(string $source, ?Options $options): void
    {
        $tree = Carve::parse($source, $options);
        $json = Carve::encodeTree($tree);
        $envelope = Carve::encodeEnvelope($tree);
        Carve::validateTree($tree);
        Carve::validateTree($json);
        self::assertSame($json, Carve::encodeTree(Carve::decodeTree($json)));
        self::assertSame($json, Carve::encodeTree(Carve::decodeTree($envelope)));
        self::assertSame($json, Carve::encodeTree(Carve::migrateTree($json)->tree));
        self::assertSame($json, Carve::encodeTree(Carve::migrateTree($envelope)->tree));
        self::assertSame($json, Carve::encodeTree(Carve::smartTypographyTree($tree)));
        self::assertSame($json, Carve::encodeTree(Carve::renderView($source, $options)->tree()));
    }

    #[DataProvider('documents')]
    public function testChangesOfATreeApply(string $source, ?Options $options): void
    {
        $tree = Carve::parse($source, $options);
        $flat = Carve::parse("x\n");
        $patch = (string)json_encode(Carve::diffTree($flat, $tree), 0, DeepJson::DEPTH);
        $patched = Carve::applyPatch($flat, (new PatchOperationReader())->fromJson($patch));
        self::assertSame(Carve::encodeTree($tree), Carve::encodeTree($patched));

        $ours = Carve::mergeTree($flat, $tree, $flat)->tree;
        $theirs = Carve::mergeTree($flat, $flat, $tree)->tree;
        self::assertNotNull($ours);
        self::assertNotNull($theirs);
        self::assertSame(Carve::encodeTree($ours), Carve::encodeTree($theirs));

        $stored = (string)json_encode(Carve::createReversibleTreePatch($tree, $flat), 0, DeepJson::DEPTH);
        $reversible = (new ReversibleTreePatchReader())->fromJson($stored);
        $applied = Carve::applyReversibleTreePatch($tree, $reversible, PatchDirection::Forward);
        self::assertSame(Carve::treeFingerprint($flat), Carve::treeFingerprint($applied));
    }

    public function testSourceCallsTakeTheNestingOneFileMayHold(): void
    {
        $source = str_repeat('> ', 200) . self::spans(200, 'x') . "\n";
        $tree = Carve::parse($source);
        $json = Carve::encodeTree($tree);
        self::assertSame(Carve::render($source), Carve::render(Carve::decodeTree($json)));
        self::assertSame(Carve::format($source), Carve::write(Carve::decodeTree($json)));
        self::assertSame([], Carve::lint($source));
        self::assertNotSame([], Carve::summarizeTreeChanges($tree, Carve::parse("x\n")));
        self::assertSame($json, Carve::encodeTree(Carve::createEditorSession($source, null, $tree)->snapshot()->tree));
        $parsed = Carve::parseWithLayout($source);
        $patch = Carve::createSourcePatch(new SourceSnapshot($source, $parsed->tree, $parsed->layout), Carve::parse("x\n"))->patch;
        self::assertNotNull($patch);
        self::assertSame("x\n", Carve::applySourcePatch($source, $patch));
        self::assertSame(200, substr_count(Carve::encodeTree(Carve::importDocument(Carve::render($source))->tree), '"span"'));
    }

    /**
     * @return iterable<string, array{int, int, string}> The snippets, the spans of each and the md5 of the carve-js diff.
     */
    public static function snippetChains(): iterable
    {
        yield 'the reported document' => [3, 100, '12b8313371'];
        yield 'past the levels json_decode() reads' => [9, 200, 'dab3e78032'];
    }

    #[DataProvider('snippetChains')]
    public function testADiffOfNestedSnippetCopiesRendersWithAnExtension(int $snippets, int $spans, string $hash): void
    {
        $source = self::snippets($snippets, $spans);
        $old = Carve::parse($source);
        $next = Carve::parse("x\n");
        $expected = Carve::renderDiff($old, $next);
        foreach ($snippets > 3 ? [Name::Citations] : [Name::Citations, Name::Autolink, Name::HeadingNumbers] as $name) {
            $html = Carve::renderDiff($old, $next, new Options(extensions: [$name]));
            self::assertSame($expected, $html, $name->value);
            self::assertSame($hash, substr(md5($html), 0, 10), $name->value);
        }
        $options = new Options(extensions: [Name::Citations]);
        self::assertSame(Carve::render($source), Carve::renderDiff($old, Carve::parse($source), $options));
        $comment = new Options(extensions: [Name::Citations], profile: RenderProfile::Comment);
        self::assertSame('2151ab7b6e', substr(md5(Carve::renderDiff($old, $next, $comment)), 0, 10));
    }

    public function testTheViewOfNestedSnippetCopiesReadsAsATree(): void
    {
        $source = self::snippets(9, 200);
        // The spans of the nine definitions and those of the copies at the one use.
        self::assertSame(2 * 9 * 200, substr_count(Carve::encodeTree(Carve::renderView($source)->tree()), '"span"'));
        $transform = new DocumentTransform('same', static fn (Document $view): Document => $view);
        self::assertSame(Carve::render($source), Carve::renderWithDocumentTransforms($source, [$transform])->html);
    }

    public function testTheProseMirrorBridgeTakesTheNestingOneFileMayHold(): void
    {
        $source = str_repeat('> - ', 66) . self::spans(100, 'x') . "\n";
        $json = (new ProseMirrorRenderer())->renderJson(Carve::parse($source));
        self::assertSame(Carve::format($source), (new ProseMirrorToCarve())->convert($json));
    }

    public function testAnOpaqueValueNestsAsDeepAsATree(): void
    {
        self::assertTrue((new JsonValue(str_repeat('{"a":[', 2000) . '1' . str_repeat(']}', 2000)))->isNonEmptyObject());
    }

    public function testATreeAtTheDepthLimitKeepsItsEnvelopeAndPatch(): void
    {
        $lists = DeepJson::TREE_DEPTH - 2;
        $json = '{"astVersion":"3.0","children":[],"data":{"org.example.x":' . str_repeat('[', $lists) . str_repeat(']', $lists)
            . '},"extensions":[{"name":"org.example.x","version":"1","required":false,"slots":[]}],"type":"document"}';
        $tree = Carve::decodeTree($json);
        self::assertStringContainsString(str_repeat('[', $lists), Carve::encodeEnvelope($tree));
        $flat = Carve::parse('');
        $patch = (string)json_encode(Carve::diffTree($flat, $tree), 0, DeepJson::DEPTH);
        $patched = Carve::applyPatch($flat, (new PatchOperationReader())->fromJson($patch));
        self::assertSame(Carve::treeFingerprint($tree), Carve::treeFingerprint($patched));
    }

    private static function spans(int $levels, string $content): string
    {
        return str_repeat('[', $levels) . $content . str_repeat(']{.x}', $levels);
    }

    private static function snippets(int $count, int $spans): string
    {
        $source = '';
        for ($i = 0; $i < $count; $i++) {
            $source .= '{$s' . $i . '}: ' . self::spans($spans, $i < $count - 1 ? '{{ $s' . ($i + 1) . ' }}' : 'x') . "\n";
        }

        return $source . "\n" . '{{ $s0 }}' . "\n";
    }

    private static function chain(int $files): Options
    {
        $resolver = static function (IncludeRequest $request) use ($files): IncludeResponse {
            $file = (int)$request->path;
            $content = $file < $files ? '{{ ' . ($file + 1) . '.crv }}' : 'x';

            return new IncludeResponse(str_repeat('> ', 199) . $content . "\n", $request->path);
        };

        return new Options(includes: new Includes(resolver: $resolver));
    }
}
