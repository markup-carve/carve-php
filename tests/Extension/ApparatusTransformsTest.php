<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The glossary and index transforms on readonly nodes (carve-php#6658, stage X2c).
 */
final class ApparatusTransformsTest extends TestCase
{
    public function testATermThatHoldsALinkedUseKeepsItsGeneratedId(): void
    {
        $html = Carve::render(
            "See :term[Foo].\n\n::: glossary\n:: Foo :term[Bar]\n: one\n\n:: Bar\n: two\n:::\n",
            ...Opts::render([
                'extensions' => ['carve.glossary', 'carve.term'],
                'renderers' => ['carve.glossary' => 'standard', 'carve.term' => 'standard'],
            ]),
        );

        self::assertStringContainsString('<dt id="gloss-Foo">Foo <a href="#gloss-Bar" class="term">Bar</a></dt>', $html);
        self::assertStringContainsString('<p>See <a href="#gloss-Foo" class="term">Foo</a>.</p>', $html);
    }

    public function testTheBackLinkLabelReadsTheTermAsItIsWritten(): void
    {
        $html = Carve::render(
            "A :index[\"Hi\"] here.\n\n::: index\n:::\n",
            ...Opts::render([
                'extensions' => ['carve.index', 'carve.indexTerm'],
                'renderers' => ['carve.index' => 'standard', 'carve.indexTerm' => 'standard'],
                'smartTypography' => false,
            ]),
        );

        self::assertStringContainsString('aria-label="Back to &quot;Hi&quot;"', $html);
    }
}
