<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyDiff;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-219: `renderDiff` of trees that are not their own render views, compared on views resolved again on readonly
 * nodes.
 */
final class UnparsedRenderDiffTest extends TestCase
{
    public function testDecodedTreesMatchTheEngineDiff(): void
    {
        $options = new Options(headingIds: HeadingIds::Lower);
        $before = self::decoded("# Intro\n\nOld text.\n");
        $after = self::decoded("# Intro\n\nNew text.\n\nSee [](#intro).\n");

        $html = (new ReadonlyDiff())->of($before, $after, $options);

        self::assertNotNull($html);
        self::assertSame(self::engineDiff($before, $after, $options), $html);
        self::assertSame($html, Carve::renderDiff($before, $after, $options));
    }

    /**
     * A snippet copy is compared as the view holds it; the engine refused the origin of the copy in its own view.
     * The expected HTML is carve-js 0.2.0's.
     */
    public function testSnippetCopiesAreComparedInTheirView(): void
    {
        $before = self::decoded('{$v}: X[^n]' . "\n\n" . 'A {{ $v }}.' . "\n\n[^n]: N.\n");
        $after = self::decoded('{$v}: X[^n]' . "\n\n" . 'B {{ $v }}.' . "\n\n[^n]: N.\n");

        $mark = '<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>';
        self::assertSame(
            <<<HTML
            <p><del class="carve-diff">A</del><ins class="carve-diff">B</ins> X{$mark}.</p>
            <section role="doc-endnotes" aria-label="Footnotes">
              <hr>
              <ol>
                <li id="fn1">
                  <p>N.<a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>
                </li>
              </ol>
            </section>
            HTML,
            Carve::renderDiff($before, $after),
        );
    }

    /**
     * A use the expansion refuses is a loss, which `strictLosses` refuses (C2-H-130), as `render()` refuses the tree.
     */
    public function testARefusedUseUnderStrictLossesThrowsAsRenderDoes(): void
    {
        $options = new Options(strictLosses: true);
        $before = self::decoded("a\n");
        $after = self::decoded('a {{ $missing }}' . "\n");

        $this->expectException(CarveRenderError::class);
        (new ReadonlyDiff())->of($before, $after, $options);
    }

    private static function decoded(string $source): Document
    {
        return Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));
    }

    private static function engineDiff(Document $before, Document $after, Options $options): string
    {
        return Engine::renderDiff(
            TypedSources::internal($before),
            TypedSources::internal($after),
            (new OptionsConverter($options))->toSelectedArray(),
        );
    }
}
