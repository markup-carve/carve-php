<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class AttributeSuffixTest extends TestCase
{
    public function testIncompleteAssignmentsRemainLiteral(): void
    {
        foreach ([2, 4096] as $n) {
            $input = str_repeat('{a=x', $n) . str_repeat(' b', $n) . '!';
            self::assertSame('<p>' . $input . '</p>', Carve::render($input));
        }
        self::assertSame('<p><span a="x{b=y" c="">x</span></p>', Carve::render('[x]{a=x{b=y c}'));
        self::assertSame('<p>{a=x{b=y c! <span a="z">x</span></p>', Carve::render('{a=x{b=y c! [x]{a=z}'));
    }

    public function testLintChecksTheSameCandidatesInsideStrongText(): void
    {
        $text = '*p ' . str_repeat('{a=x', 1024) . str_repeat(' b', 1024) . '! end*';
        self::assertSame([], Carve::lint($text));
    }

    public function testFailureAppliesToNestedBareValuesOnly(): void
    {
        $text = '{a=x{b=y k="a{c=z}" d=v{e=w bare!';
        $end = strlen($text);
        $memo = new AttributeMemo();
        $attrs = new Attrs();
        self::assertSame(AttributeParser::FAILED, AttributeParser::read($text, 0, $end, $attrs, true, $memo));
        self::assertTrue($attrs->isEmpty());
        self::assertSame(AttributeParser::FAILED, $memo->failure(7, $end));
        self::assertSame(AttributeParser::FAILED, $memo->failure((int)strpos($text, 'w'), $end));
        self::assertNull($memo->failure((int)strpos($text, 'z'), $end));
        self::assertSame(18, AttributeParser::read($text, 13, $end, $attrs, true, $memo));
    }

    public function testRunOutAndSuccessRespectTheReadLimit(): void
    {
        $text = '{a=x{b=y c}';
        $memo = new AttributeMemo();
        $attrs = new Attrs();
        self::assertSame(AttributeParser::RAN_OUT, AttributeParser::readRun($text, 0, 10, $attrs, true, $memo));
        self::assertSame(AttributeParser::RAN_OUT, AttributeParser::read($text, 4, 10, $attrs, true, $memo));
        self::assertSame(11, AttributeParser::read($text, 0, 11, $attrs, true, $memo));
        self::assertSame(11, AttributeParser::read($text, 4, 11, $attrs, true, $memo));
    }

    public function testSpacedOpenersReuseDirectlyParsedValues(): void
    {
        $text = str_repeat('{ a=x', 4096) . '{b=y bare!';
        $memo = new AttributeMemo();
        self::assertSame(AttributeParser::FAILED, AttributeParser::read($text, 0, strlen($text), new Attrs(), true, $memo));
        self::assertSame(AttributeParser::FAILED, $memo->failure(9, strlen($text)));
        self::assertSame('<p>' . $text . '</p>', Carve::render($text));
    }

    public function testDenseNonKeysFitInOneValueSpan(): void
    {
        $text = 'p {a=x' . str_repeat('{0=', 1100000) . 'x';
        self::assertSame('<p>' . $text . '</p>', Carve::render($text));
    }

    public function testManyShortValuesCanStillFormOneBlock(): void
    {
        $text = '[x]{' . str_repeat('a={ ', 10000) . '}';
        self::assertSame('<p><span a="{">x</span></p>', Carve::render($text));
    }

    public function testPendingSpansUseConstantSpace(): void
    {
        $memo = new AttributeMemo();
        $before = memory_get_usage();
        for ($i = 0; $i < 100000; $i++) {
            $memo->unquoted('{', 4 * $i);
        }
        self::assertLessThan(65536, memory_get_usage() - $before);
        self::assertFalse($memo->needsReplay(400001, 400001));
        self::assertNull($memo->failure(4, 400001));
    }

    public function testSparseFailuresDoNotAllocateTheGap(): void
    {
        $memo = new AttributeMemo();
        $source = '{a={0 ! ' . str_repeat('x', 4000000) . ' {b={0 !';
        $end = strlen($source);
        $before = memory_get_usage();
        foreach ([0, $end - 7] as $at) {
            self::assertSame(AttributeParser::FAILED, AttributeParser::read($source, $at, $end, new Attrs(), true, $memo));
            self::assertSame(AttributeParser::FAILED, $memo->failure($at + 3, $end));
        }
        self::assertLessThan(65536, memory_get_usage() - $before);
    }

    public function testDeniedAttributeAfterRejectedProbesInALabel(): void
    {
        $text = '[`' . str_repeat('{ a=x', 4000) . ' b!`](u){ping=ftp:x}';
        $options = new Options(urlPolicy: new UrlPolicy(allow: ['https']));
        $finding = Carve::renderWithDiagnostics($text, $options)->diagnostics[0];
        self::assertSame('destination-denied', $finding->code->value);
        self::assertSame(strrpos($text, 'ftp:x'), $finding->range?->startOffset);
    }
}
