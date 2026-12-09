<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyDiff;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-219 to C2-H-221: `renderDiff` shapes the readonly diff writes itself.
 */
final class ReadonlyDiffShapesTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function notePairs(): array
    {
        $nested = "a [^1] b\n\n[^1]: see [^2]\n\n[^2]: two\n";

        return [
            'a note added inside a note' => ["x\n", $nested],
            'a note removed from inside a note' => [$nested, "x\n"],
            'a nested note added to a note' => ["a [^1] b\n\n[^1]: see\n", $nested],
            'a link beside a note whose note holds a note' => [
                "See [x](/u) and [^1].\n\n[^1]: more [^2]\n\n[^2]: two\n",
                "a {#c#} b\n",
            ],
        ];
    }

    /**
     * A note definition writes nothing in place, and a fragment holds only the notes its marks reach.
     */
    #[DataProvider('notePairs')]
    public function testNotesInsideNotesMatchTheEngineDiff(string $before, string $after): void
    {
        $old = Carve::parse($before);
        $new = Carve::parse($after);

        $html = (new ReadonlyDiff())->of($old, $new, null);

        self::assertNotNull($html);
        self::assertSame(Engine::renderDiff(TypedSources::internal($old), TypedSources::internal($new), []), $html);
    }

    /**
     * A description list that nests a description list is replaced as a whole, as carve-js 0.2.0 writes it; the
     * engine path threw on it.
     */
    public function testANestedDescriptionListIsReplacedWhole(): void
    {
        $html = Carve::renderDiff(Carve::parse(":: t\n: d\n"), Carve::parse(":: t\n: :: inner\n  : innerd\n"));

        self::assertSame(
            <<<'HTML'
            <del class="carve-diff">
              <dl>
                <dt>t</dt>
                <dd>d</dd>
              </dl>
            </del>
            <ins class="carve-diff">
              <dl>
                <dt>t</dt>
                <dd>
                  <dl>
                    <dt>inner</dt>
                    <dd>innerd</dd>
                  </dl>
                </dd>
              </dl>
            </ins>
            HTML,
            $html,
        );
    }

    /**
     * A description that opens with a block other than a paragraph is compared block by block, as carve-js writes it
     * (DR-019, markup-carve/carve#7954). Under the comment profile the engine path threw on it (markup-carve/carve#7955).
     */
    public function testADescriptionOpeningWithAQuoteIsComparedBlockByBlock(): void
    {
        $before = Carve::parse(":: t\n: > quote\n");
        $after = Carve::parse(":: t\n: d\n\n  second paragraph\n");

        self::assertSame(
            <<<'HTML'
            <dl>
              <dt>t</dt>
              <dd>
                <del class="carve-diff">
                  <blockquote><p>quote</p></blockquote>
                </del>
                <ins class="carve-diff">
                  <p>d</p>
                </ins>
                <ins class="carve-diff">
                  <p>second paragraph</p>
                </ins>
              </dd>
            </dl>
            HTML,
            (new ReadonlyDiff())->of($before, $after, null),
        );
        self::assertNotNull((new ReadonlyDiff())->of($before, $after, new Options(profile: RenderProfile::Comment)));
    }

    /**
     * C2-H-208: the diff's renderers shift each heading once, as carve-js 0.2.0 writes it; the engine path shifted the
     * fragments a second time.
     */
    public function testAHeadingShiftAppliesOnce(): void
    {
        $html = Carve::renderDiff(
            Carve::parse("# Title\n\nOld.\n"),
            Carve::parse("Intro.\n\n# Title\n\nNew.\n"),
            new Options(headingShift: 2),
        );

        self::assertSame(
            <<<'HTML'
            <ins class="carve-diff">
              <p>Intro.</p>
            </ins>
            <section id="Title">
              <h3>Title</h3>
              <p><del class="carve-diff">Old</del><ins class="carve-diff">New</ins>.</p>
            </section>
            HTML,
            $html,
        );
    }

    /**
     * @return array<string, array{string, string, \MarkupCarve\Carve\Generated\Options}>
     */
    public static function optionPairs(): array
    {
        return [
            'roundtrip' => ["A *b* c.\n", "A *d* c.\n\n> q\n", new Options(roundtrip: true)],
            'an extension' => [
                "Text.\n",
                ":::: tabs\n::: tab \"One\"\nBody.\n:::\n::::\n",
                Opts::render(['extensions' => ['carve.tabs']])[0] ?? new Options(),
            ],
        ];
    }

    /**
     * Roundtrip carriers and extensions are written by the diff's renderers, as the engine writes them.
     */
    #[DataProvider('optionPairs')]
    public function testOptionsTheRenderersApplyKeepTheReadonlyDiff(string $before, string $after, Options $options): void
    {
        $old = Carve::parse($before);
        $new = Carve::parse($after);

        $html = (new ReadonlyDiff())->of($old, $new, $options);

        self::assertNotNull($html);
        self::assertSame(
            Engine::renderDiff(
                TypedSources::internal($old),
                TypedSources::internal($new),
                (new OptionsConverter($options))->toSelectedArray(),
            ),
            $html,
        );
    }

    /**
     * C2-H-130: a fragment with a loss under `strictLosses` refuses the diff, as `render()` refuses the tree.
     */
    public function testALossUnderStrictLossesThrowsAsTheEngineDoes(): void
    {
        $options = new Options(strictLosses: true, profile: RenderProfile::Comment);
        $before = Carve::parse("a\n");
        $after = Carve::parse("# Heading\n");

        $engine = null;
        try {
            Engine::renderDiff(
                TypedSources::internal($before),
                TypedSources::internal($after),
                (new OptionsConverter($options))->toSelectedArray(),
            );
        } catch (CarveRenderError $e) {
            $engine = $e;
        }
        self::assertNotNull($engine);
        $this->expectException(CarveRenderError::class);
        (new ReadonlyDiff())->of($before, $after, $options);
    }
}
