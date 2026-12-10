<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class AlignmentClasses6666Test extends TestCase
{
    public function testTheTypedHtmlOptionMapsStylesAcrossElementKinds(): void
    {
        $html = '<p class="existing text-center" style="color:red; TEXT-ALIGN: Center">one</p>'
            . '<div style="text-align:right"><p>two <span style="text-align:left">three</span></p></div>';
        $host = new PhpImport(alignmentClasses: ['center' => 'text-center', 'right' => 'text-right', 'left' => 'text-left']);
        $source = Carve::importDocument($html, new Options(), $host)->source;

        self::assertStringContainsString('{.existing .text-center}', $source);
        self::assertStringNotContainsString('.text-center .text-center', $source);
        self::assertStringContainsString('::: text-right', $source);
        self::assertStringContainsString('[three]{.text-left}', $source);
        self::assertStringNotContainsString('color:red', $source);
    }

    public function testMissingMappingLeavesTheDefaultImportAndTableAlignmentIntact(): void
    {
        $html = '<p style="text-align: center;">one</p><table><tr><td style="text-align: center;">two</td></tr></table>';
        $default = Carve::importDocument($html)->source;
        $mapped = Carve::importDocument($html, new Options(), new PhpImport(alignmentClasses: ['right' => 'text-right']))->source;

        self::assertSame($default, $mapped);
        self::assertStringNotContainsString('text-right', $mapped);
    }

    public function testUnknownAlignmentAndInvalidClassAreRefused(): void
    {
        foreach ([['justify' => 'text-justify'], ['center' => 'two classes'], ['left' => ''], ['center' => "a\0b"]] as $map) {
            try {
                new PhpImport(alignmentClasses: $map);
                self::fail('invalid alignment class mapping was accepted');
            } catch (CarveOptionError $error) {
                self::assertSame('alignmentClasses', $error->option);
                self::assertSame(OptionErrorReason::InvalidValue, $error->reason);
            }
        }
    }

    public function testTheMappingBelongsToHtmlImportOnly(): void
    {
        $this->expectException(CarveOptionError::class);
        new PhpImport(from: ImportFormat::Gfm, alignmentClasses: ['center' => 'text-center']);
    }

    public function testAHostClassNameMayUseCarveQuotedClassSyntax(): void
    {
        $source = Carve::importDocument(
            '<p style="text-align:center">x</p>',
            new Options(),
            new PhpImport(alignmentClasses: ['center' => 'sm:text-center']),
        )->source;

        self::assertSame("{class=\"sm:text-center\"}\nx\n", $source);
    }

    public function testTheLastAlignmentDeclarationControlsTheClass(): void
    {
        $host = new PhpImport(alignmentClasses: ['left' => 'text-left']);
        $source = Carve::importDocument(
            '<p style="text-align:left; text-align:justify">x</p>',
            new Options(),
            $host,
        )->source;

        self::assertStringNotContainsString('text-left', $source);
        self::assertStringContainsString('text-align:left; text-align:justify', $source);
    }

    public function testImportantAlignmentTakesPriorityAndUnknownValuesKeepTheStyle(): void
    {
        $host = new PhpImport(alignmentClasses: ['left' => 'text-left', 'right' => 'text-right']);
        $left = Carve::importDocument(
            '<p style="text-align:left!important; text-align:right">x</p>',
            new Options(),
            $host,
        )->source;
        $right = Carve::importDocument(
            '<p style="text-align:left; text-align:right !important">x</p>',
            new Options(),
            $host,
        )->source;
        $unmapped = Carve::importDocument(
            '<p style="text-align:left; text-align:justify!important">x</p>',
            new Options(),
            $host,
        )->source;

        self::assertStringContainsString('.text-left', $left);
        self::assertStringContainsString('.text-right', $right);
        self::assertStringNotContainsString('.text-left', $unmapped);
        self::assertStringContainsString('text-align:justify!important', $unmapped);
    }

    public function testInvalidCssDeclarationDoesNotOverrideValidAlignment(): void
    {
        $source = Carve::importDocument(
            '<p style="text-align:left; text-align:bogus">x</p>',
            new Options(),
            new PhpImport(alignmentClasses: ['left' => 'text-left']),
        )->source;

        self::assertSame("{.text-left}\nx\n", $source);
    }

    public function testQuotedCssSemicolonDoesNotCreateAnAlignment(): void
    {
        $html = '<p style=\'--label:"foo; text-align:right; bar"; color:red\'>x</p>';
        $source = Carve::importDocument(
            $html,
            new Options(),
            new PhpImport(alignmentClasses: ['right' => 'text-right']),
        )->source;

        self::assertSame(Carve::importDocument($html)->source, $source);
    }

    public function testMappedStyleOverridesAuthoredAlignAttribute(): void
    {
        $source = Carve::importDocument(
            '<p align="right" style="text-align: center;">x</p>',
            new Options(),
            new PhpImport(alignmentClasses: ['center' => 'text-center']),
        )->source;

        self::assertSame("{.text-center}\nx\n", $source);
    }

    public function testEscapedSemicolonDoesNotCreateAnAlignment(): void
    {
        $html = '<p style="--label:foo\\; text-align:right; color:red">x</p>';
        $source = Carve::importDocument(
            $html,
            new Options(),
            new PhpImport(alignmentClasses: ['right' => 'text-right']),
        )->source;

        self::assertSame(Carve::importDocument($html)->source, $source);
    }

    public function testImageAndTableKeepPlacementAlign(): void
    {
        $host = new PhpImport(alignmentClasses: ['center' => 'text-center']);
        $cases = [
            '<img src="a.png" alt="a" align="right" style="text-align:center">',
            '<table align="right" style="text-align:center"><tr><td>x</td></tr></table>',
        ];
        foreach ($cases as $html) {
            $source = Carve::importDocument($html, new Options(), $host)->source;
            self::assertStringContainsString('align=right', $source);
            self::assertStringContainsString('.text-center', $source);
        }
    }

    public function testCssAllResetsAlignmentAccordingToOrderAndPriority(): void
    {
        $host = new PhpImport(alignmentClasses: ['left' => 'text-left']);
        $cases = [
            ['text-align:left; all:initial', false],
            ['all:initial; text-align:left', true],
            ['text-align:left!important; all:initial', true],
            ['text-align:left; all:initial!important', false],
            ['text-align:left; all:bogus', true],
        ];
        foreach ($cases as [$style, $mapped]) {
            $html = '<p style="' . $style . '">x</p>';
            $source = Carve::importDocument($html, new Options(), $host)->source;
            self::assertSame($mapped, str_contains($source, '.text-left'), $style);
            if (!$mapped) {
                self::assertStringContainsString('style="' . $style . '"', $source);
            }
        }
    }

    public function testGeneratedAlignmentClassDoesNotChooseTheDivKind(): void
    {
        foreach (['toc', 'tabs', 'code-group'] as $class) {
            $result = Carve::importDocument(
                '<div style="text-align:center"><p>x</p></div>',
                new Options(),
                new PhpImport(alignmentClasses: ['center' => $class]),
            );

            self::assertInstanceOf(Div::class, $result->tree->children[0]);
            self::assertStringContainsString($class, $result->source);
        }

        $authored = Carve::importDocument(
            '<div class="toc" style="text-align:center"><p>x</p></div>',
            new Options(),
            new PhpImport(alignmentClasses: ['center' => 'text-center']),
        );
        self::assertInstanceOf(Directive::class, $authored->tree->children[0]);
        self::assertStringContainsString('text-center', $authored->source);
    }
}
