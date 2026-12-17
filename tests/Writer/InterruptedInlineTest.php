<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\TestCase;

final class InterruptedInlineTest extends TestCase
{
    public function testSplitAfterCodeReportsTheMissingImage(): void
    {
        $tree = Carve::decodeTree(<<<'JSON'
        {"type":"document","astVersion":"3.0","children":[{"type":"block_quote","children":[{"type":"paragraph","children":[
          {"type":"code","value":"c\n| d"},{"type":"image","src":"u","alt":"a\n\nb"}
        ]}]}]}
        JSON);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame("> `c\n> | d`![a\n>\n> b](u)\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/children/1', $result->diagnostics[0]->path);
        $this->expectException(CarveWriteError::class);
        Carve::write($tree);
    }

    public function testIntactMultilineImageDoesNotLoseCode(): void
    {
        $tree = Carve::decodeTree(<<<'JSON'
        {"type":"document","astVersion":"3.0","children":[{"type":"block_quote","children":[{"type":"paragraph","children":[
          {"type":"code","value":"c\n| d"},{"type":"image","src":"u","alt":"a\nb"}
        ]}]}]}
        JSON);
        self::assertSame("> `c\n> | d`![a\n> b](u)\n", Carve::write($tree));
    }

    public function testDisplacedCodeRetainsItsLineFeed(): void
    {
        $tree = Carve::decodeTree(<<<'JSON'
        {"type":"document","astVersion":"3.0","children":[{"type":"block_quote","children":[{"type":"paragraph","children":[
          {"type":"strong","children":[{"type":"code","value":"c\n| d"},{"type":"image","src":"u","alt":"a\n\nb"}]}
        ]}]}]}
        JSON);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame("> *`c\n> | d`![a\n>\n> b](u)*\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/children/0', $result->diagnostics[0]->path);
    }

    public function testEarlierSplitShiftsLaterCode(): void
    {
        $paragraph = <<<'JSON'
        {"type":"paragraph","children":[{"type":"strong","children":[
          {"type":"code","value":"c\n| d"},{"type":"image","src":"u","alt":"a\n\nb"}
        ]}]}
        JSON;
        $tree = Carve::decodeTree(<<<JSON
        {"type":"document","astVersion":"3.0","children":[{"type":"block_quote","children":[$paragraph,$paragraph]}]}
        JSON);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame(['structure-unspellable', 'structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/children/0', $result->diagnostics[0]->path);
        self::assertSame('/children/0/children/1/children/0', $result->diagnostics[1]->path);
    }
}
