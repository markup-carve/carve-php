<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-H-219: `renderDiff` resolves and transforms each tree as `render` does, then compares them (#7749). The expected
 * output is that of carve-js.
 */
final class DiffDocumentTransformsTest extends TestCase
{
    /**
     * @var string
     */
    private const GLOSSARY = "\n\n::: glossary\n:: API\n: An.\n:::\n";

    /**
     * @var string
     */
    private const GLOSSARY_HTML = "\n" . '<div class="glossary">' . "\n" . '  <dl class="glossary">' . "\n"
        . '    <dt id="gloss-API">API</dt>' . "\n    <dd>An.</dd>\n  </dl>\n</div>";

    /**
     * @var string
     */
    private const SEE_NOW = '<del class="carve-diff">See</del><ins class="carve-diff">Now</ins>';

    /**
     * @var string
     */
    private const LINK = '<a href="#gloss-API" class="term">API</a>';

    /**
     * @return array<string, array{string, string, array<string>, array<string, bool|int>, string}>
     */
    public static function diffs(): array
    {
        $glossary = ['carve.glossary', 'carve.term'];
        $copy = '{$s}: *:term[API]*' . "\n\n";
        $template = '<template data-carve-snippets>{$s}: *:term[API]*</template>' . "\n";
        $second = static fn (string $tag): string => '<del class="carve-diff">' . "\n  <" . $tag
            . '><span class="section-number">2</span> One</' . $tag . ">\n</del>\n" . '<ins class="carve-diff">' . "\n  <" . $tag
            . ' id="Two"><span class="section-number">2</span> Two</' . $tag . ">\n</ins>";

        return [
            'ticket' => [
                'See :term[API].' . self::GLOSSARY, 'Now :term[API].' . self::GLOSSARY, $glossary, [],
                '<p>' . self::SEE_NOW . ' ' . self::LINK . '.</p>' . self::GLOSSARY_HTML,
            ],
            'in a list item' => [
                '- See :term[API]' . self::GLOSSARY, '- Now :term[API]' . self::GLOSSARY, $glossary, [],
                "<ul>\n  <li>" . self::SEE_NOW . ' ' . self::LINK . "</li>\n</ul>" . self::GLOSSARY_HTML,
            ],
            'one definition block under roundtrip' => [
                $copy . 'See {{ $s }}.' . self::GLOSSARY, $copy . 'Now {{ $s }}.' . self::GLOSSARY, $glossary, ['roundtrip' => true],
                $template . '<p>' . self::SEE_NOW . ' <strong>' . self::LINK . '</strong>.</p>' . self::GLOSSARY_HTML,
            ],
            'equal trees under roundtrip' => [
                $copy . 'See {{ $s }}.' . self::GLOSSARY, $copy . 'See {{ $s }}.' . self::GLOSSARY, $glossary, ['roundtrip' => true],
                $template . '<p>See <strong data-carve-snippet="1:inline:$s">' . self::LINK . '</strong>.</p>' . self::GLOSSARY_HTML,
            ],
            'heading numbers' => [
                "= A\n\n= One\n", "= A\n\n= Two\n", ['carve.headingNumbers'], ['sections' => false],
                '<h1 id="A"><span class="section-number">1</span> A</h1>' . "\n" . $second('h1'),
            ],
            'heading shift applied once' => [
                "= A\n\n= One\n", "= A\n\n= Two\n", ['carve.headingNumbers'], ['sections' => false, 'headingShift' => 1],
                '<h2 id="A"><span class="section-number">1</span> A</h2>' . "\n" . $second('h2'),
            ],
        ];
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<string> $extensions
     * @param array<string, bool|int> $more
     * @param string $html
     */
    #[DataProvider('diffs')]
    public function testADiffComparesTheTransformedTrees(string $before, string $after, array $extensions, array $more, string $html): void
    {
        $read = Opts::of(['extensions' => $extensions]);
        $options = Opts::of(['extensions' => $extensions, 'renderers' => array_fill_keys($extensions, 'standard')] + $more);
        self::assertSame($html, Carve::renderDiff(Carve::parse($before, $read), Carve::parse($after, $read), $options));
    }

    /**
     * DR-044: the full render moves the note reference out of the link, so its targets come in another order.
     */
    #[TestWith(['', 'fn1'])]
    #[TestWith(["= fn1\n\n", 'fn1-2'])]
    public function testANoteAndATermInAChangedLinkKeepTheirTargets(string $heading, string $note): void
    {
        $rest = "](/v)\n\n[^1]: n" . self::GLOSSARY;
        $read = Opts::of(['extensions' => ['carve.glossary']]);
        $options = Opts::of([
            'extensions' => ['carve.glossary'],
            'renderers' => ['carve.glossary' => 'standard', 'carve.term' => 'standard'],
        ]);
        self::assertStringContainsString(
            'x<a id="fnref1" href="#' . $note . '" role="doc-noteref"><sup>1</sup></a> <a href="#gloss-API" class="term">API</a>',
            Carve::renderDiff(
                Carve::parse($heading . '[l x[^1] :term[API]' . $rest, $read),
                Carve::parse($heading . '[l n x[^1] :term[API]' . $rest, $read),
                $options,
            ),
        );
    }

    public function testATransformRunsOncePerTree(): void
    {
        $runs = 0;
        $counting = self::transform(static function (Document $view) use (&$runs): Document {
            $runs++;

            return $view;
        });
        Carve::renderDiff(Carve::parse("A b\n\n- c\n"), Carve::parse("A d\n\n- e\n"), new Options(extensions: [$counting]));
        self::assertSame(2, $runs);
    }

    public function testAFailedTransformIsALossUnderStrictLosses(): void
    {
        $failing = self::transform(static fn (Document $view): Document => throw new RuntimeException('no'));
        [$before, $after] = [Carve::parse("A\n"), Carve::parse("B\n")];
        self::assertSame(
            '<p><del class="carve-diff">A</del><ins class="carve-diff">B</ins></p>',
            Carve::renderDiff($before, $after, new Options(extensions: [$failing])),
        );
        $this->expectException(CarveRenderError::class);
        Carve::renderDiff($before, $after, new Options(extensions: [$failing], strictLosses: true));
    }

    public function testATransformThatFailsOnTheOldTreeIsALossToo(): void
    {
        $failing = self::transform(static fn (Document $view): Document => str_contains((string)json_encode($view), '"A"')
            ? throw new RuntimeException('no') : $view);
        $this->expectException(CarveRenderError::class);
        Carve::renderDiff(Carve::parse("A\n"), Carve::parse("B\n"), new Options(extensions: [$failing], strictLosses: true));
    }

    /**
     * A transform may read what the comparison of two trees leaves out.
     */
    public function testATransformThatReadsTheSourceLengthMakesAChange(): void
    {
        $length = self::transform(static fn (Document $view): Document => $view->withChildren(
            Carve::parse((string)$view->srcByteLength)->children,
        ));
        self::assertSame(
            '<p><del class="carve-diff">2</del><ins class="carve-diff">3</ins></p>',
            Carve::renderDiff(Carve::parse("A\n"), Carve::parse("\nA\n"), new Options(extensions: [$length])),
        );
    }

    /**
     * The shift ran before the transform, so a heading the transform adds below level six is no loss of the shift.
     */
    public function testADeepHeadingATransformAddsIsNoLossOfTheShift(): void
    {
        $adding = self::transform(static fn (Document $view): Document => $view->withChildren(
            [...$view->children, new Heading([new Text('Deep')], 7)],
        ));
        $options = new Options(extensions: [$adding], headingShift: 1, strictLosses: true);
        $after = Carve::parse("B\n");
        $deep = substr(Carve::render($after, $options), strlen('<p>B</p>'));
        self::assertStringContainsString('Deep', $deep);
        self::assertSame(
            '<p><del class="carve-diff">A</del><ins class="carve-diff">B</ins></p>' . $deep,
            Carve::renderDiff(Carve::parse("A\n"), $after, $options),
        );
    }

    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Ast\Node\Document $run
     */
    private static function transform(Closure $run): ExtensionDefinition
    {
        return new ExtensionDefinition('m.t', '1', documentTransform: $run);
    }
}
