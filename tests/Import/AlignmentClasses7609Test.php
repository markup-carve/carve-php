<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class AlignmentClasses7609Test extends TestCase
{
    public function testTheSharedParagraphAndExistingClassCases(): void
    {
        self::assertSame(
            "{.align-right}\nx\n",
            Carve::importDocument(
                '<p style="text-align:right">x</p>',
                new Options(),
                new PhpImport(alignmentClasses: ['right' => 'align-right']),
            )->source,
        );
        self::assertSame(
            "{.lead .align-center}\n== x\n",
            Carve::importDocument(
                '<h2 class="lead" align="center">x</h2>',
                new Options(),
                new PhpImport(alignmentClasses: ['center' => 'align-center']),
            )->source,
        );
    }

    public function testEffectiveDeclarationKeepsOtherStylesAndDuplicatesAnExistingClass(): void
    {
        $source = Carve::importDocument(
            '<p class="align-left" style="text-align:right; color:red; text-align:left !important; text-align:center">x</p>',
            new Options(),
            new PhpImport(alignmentClasses: ['left' => 'align-left', 'right' => 'align-right']),
        )->source;
        self::assertSame("{.align-left .align-left style=color:red}\nx\n", $source);
    }

    public function testUnsupportedFinalDeclarationOverridesAnEarlierMappedValue(): void
    {
        $html = '<p style="text-align:left; text-align:bogus">x</p>';
        $mapped = Carve::importDocument($html, new Options(), new PhpImport(alignmentClasses: ['left' => 'align-left']));
        self::assertSame(Carve::importDocument($html)->source, $mapped->source);
    }

    public function testUnsupportedStyleOverridesAnAuthoredAlign(): void
    {
        $html = '<p align="right" style="text-align:justify">x</p>';
        $mapped = Carve::importDocument($html, new Options(), new PhpImport(alignmentClasses: ['right' => 'align-right']));
        self::assertSame(Carve::importDocument($html)->source, $mapped->source);
    }
}
