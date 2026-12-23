<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopy;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedStandIns;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#8594: a snippet copy in the fallback of a claimed extension is core content (C2-X-022, C2-N-091).
 */
final class SnippetInFallback8594Test extends TestCase
{
    /**
     * @var string
     */
    private const GLOSSARY = "\n\n::: glossary\n:: API\n: An.\n:::\n";

    /**
     * @var string
     */
    private const RENDERED = "\n<div class=\"glossary\">\n  <dl class=\"glossary\">\n    <dt id=\"gloss-API\">API</dt>\n"
        . "    <dd>An.</dd>\n  </dl>\n</div>";

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function copies(): array
    {
        $api = '<a href="#gloss-API" class="term">API</a>';

        return [
            'claimed extension' => [':term[API]', ':term[{{ $s }}]', '<span class="term">' . $api . '</span>'],
            'core extension' => [
                ':b[API]', ':term[{{ $s }}]', '<a href="#gloss-API" class="term"><span class="ext-b">API</span></a>',
            ],
            'below another node' => [
                ':term[API]', ':term[*{{ $s }}*]', '<span class="term"><strong>' . $api . '</strong></span>',
            ],
            'inside the copy' => ['*:term[API]*', ':term[{{ $s }}]', '<span class="term"><strong>' . $api . '</strong></span>'],
            'nested use' => [
                ':term[{{ $t }}]', ':term[{{ $s }}]', '<span class="term"><span class="term"><span class="ext-b">T</span></span></span>',
            ],
        ];
    }

    #[DataProvider('copies')]
    public function testTheSlotKeepsTheExtension(string $definition, string $use, string $html): void
    {
        $source = '{$s}: ' . $definition . "\n\n" . '{$t}: :b[T]' . "\n\nSee " . $use . '.' . self::GLOSSARY;
        $expected = '<p>See ' . $html . '.</p>' . self::RENDERED;
        self::assertSame($expected, Carve::render($source, ...self::options()));
        $read = Opts::of(['extensions' => ['carve.glossary', 'carve.term']]);
        $tree = Carve::parse($source, $read);
        self::assertSame($expected, Carve::render($tree, ...self::options()));
        self::assertSame($expected, Carve::render(Carve::decodeTree(Carve::encodeTree($tree), $read), ...self::options()));
        // The reader refuses a fallback that holds an extension node, and an origin.
        self::assertStringNotContainsString('"origin"', Carve::encodeTree(Carve::renderView($source, ...self::options())->tree()));
    }

    public function testTheFallbackHoldsTheSpanWithItsOrigin(): void
    {
        $term = $this->inline('{$s}: :b[API]{.k}' . "\n\n" . 'See :term[{{ $s }}].', 1);
        $core = $term['fallback'][0];
        self::assertSame(['span', ['ext-b', 'k'], 's'], [$core['type'], $core['attrs']['classes'], $core['origin']['name']]);
        $slot = $term['slots']['text'][0];
        self::assertSame(['inline_extension', 'b', 's'], [$slot['type'], $slot['name'], $slot['origin']['name']]);
    }

    public function testACopiedClaimHasNoPositions(): void
    {
        foreach ([1, 3] as $at) {
            $term = $this->inline('{$s}: :term[API]' . "\n\n" . 'A {{ $s }} b {{ $s }}.', $at);
            self::assertSame([['type' => 'text', 'value' => 'API']], $term['fallback']);
            self::assertSame([['type' => 'text', 'value' => 'API']], $term['slots']['text']);
        }
    }

    /**
     * The copies nest more than the 32 extension nodes a reader takes (C2-X-031), as the view held before the transform.
     */
    public function testManyNestedCopies(): void
    {
        [$open, $close] = [str_repeat(':term[', 17), str_repeat(']', 17)];
        $source = '{$s0}: ' . $open . '{{ $s1 }}' . $close . "\n" . '{$s1}: ' . $open . 'API' . $close . "\n";
        self::assertSame(
            '<p>See ' . str_repeat('<span class="term">', 33) . '<a href="#gloss-API" class="term">API</a>'
            . str_repeat('</span>', 33) . '.</p>' . self::RENDERED,
            Carve::render($source . "\n" . 'See {{ $s0 }}.' . self::GLOSSARY, ...self::options()),
        );
    }

    public function testADiffTheExportsAndLint(): void
    {
        $source = '{$s}: :term[API]' . "\n\n" . 'See :term[{{ $s }}].' . self::GLOSSARY;
        $options = Opts::of(['extensions' => ['carve.glossary', 'carve.term']]);
        $before = Carve::parse($source, $options);
        $after = Carve::parse(str_replace('s}: :term[API]', 's}: :term[REST]', $source), $options);
        self::assertStringContainsString(
            '<ins class="carve-diff"><span class="term"><span class="term">REST</span></span></ins>',
            Carve::renderDiff($before, $after, ...self::options()),
        );
        self::assertStringStartsWith('See API.', Carve::writeTo('plain', $before, $options));
        self::assertSame([], Carve::lint($source, $options));
    }

    /**
     * C2-N-094: a copied claim is charged with the nodes of its slots and fallback, and its source.
     */
    public function testACopiedClaimIsChargedWhole(): void
    {
        $tree = Carve::parse('{$s}: :term[API]' . "\n", Opts::of(['extensions' => ['carve.term']]));
        $definition = $tree->children[0];
        self::assertInstanceOf(SnippetDefinition::class, $definition);
        $copier = new TypedMarkdownCopy(new TypedMarkdownCopyRefs($tree, Options::from([])), new TypedStandIns());
        foreach (
            [
                $copier->inlines(...), static fn (array $nodes): array => $copier->inFallback(
                    static fn (): array => $copier->inlines($nodes),
                ),
            ] as $copy
        ) {
            $copier->reset();
            $copy($definition->children);
            self::assertSame([3, 54], [$copier->count, $copier->bytes]);
        }
    }

    /**
     * A diff runs the transforms on the engine's tree, whose copies have to pass the same reader.
     */
    public function testADiffReadsTheCopies(): void
    {
        foreach (self::copies() as [$definition, $use]) {
            $source = '{$s}: ' . $definition . "\n\n" . '{$t}: :b[T]' . "\n\nSee " . $use . '.' . self::GLOSSARY;
            $options = Opts::of(['extensions' => ['carve.glossary', 'carve.term']]);
            $after = str_replace('See', 'Now', $source);
            $diff = Carve::renderDiff(Carve::parse($source, $options), Carve::parse($after, $options), ...self::options());
            self::assertStringContainsString('<del class="carve-diff">See</del><ins class="carve-diff">Now</ins>', $diff);
        }
    }

    /**
     * markup-carve/carve-php#7734: two copies of 150 spans nest past the 512 levels json_encode() writes by default.
     */
    public function testTheCommandWritesADeepRenderView(): void
    {
        [$open, $close] = [str_repeat('[', 150), str_repeat(']{.x}', 150)];
        $source = '{$s0}: ' . $open . '{{ $s1 }}' . $close . "\n" . '{$s1}: ' . $open . 'API' . $close . "\n\n" . 'See {{ $s0 }}.';
        [$status, $json] = $this->ast($source, []);
        self::assertSame(0, $status);
        self::assertSame(Carve::renderView($source)->json() . "\n", $json);
        [$status, $bare] = $this->ast($source, ['--no-positions']);
        self::assertSame(0, $status);
        self::assertStringNotContainsString('"pos"', $bare);
        self::assertSame(600, substr_count($bare, '"span"'));
    }

    /**
     * @param string $source
     * @param array<string> $flags
     *
     * @return array{int, string}
     */
    private function ast(string $source, array $flags): array
    {
        $in = fopen('php://temp', 'w+');
        $out = fopen('php://temp', 'w+');
        $err = fopen('php://temp', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $source);
        rewind($in);
        $status = Command::main(['ast', '--view', 'render', '--no-includes', ...$flags], $in, $out, $err);
        rewind($out);

        return [$status, (string)stream_get_contents($out)];
    }

    /**
     * The inline node at `$at` of the paragraph below the one definition of `$source`, as the render view writes it.
     *
     * @return array<string, mixed>
     */
    private function inline(string $source, int $at): array
    {
        $view = json_decode(Carve::renderView($source, ...self::options())->json(), true, flags: JSON_THROW_ON_ERROR);

        return $view['children'][1]['children'][$at];
    }

    /**
     * @return array<mixed>
     */
    private static function options(): array
    {
        $extensions = ['carve.glossary', 'carve.term'];

        return Opts::render(['extensions' => $extensions, 'renderers' => array_fill_keys($extensions, 'standard')]);
    }
}
