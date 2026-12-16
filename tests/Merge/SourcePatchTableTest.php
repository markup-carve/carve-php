<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Merge;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\PatchOp;
use MarkupCarve\Carve\Json\PatchOperation;
use MarkupCarve\Carve\Json\PatchValue;
use MarkupCarve\Carve\SourcePatch\SourceEdit;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use PHPUnit\Framework\TestCase;

final class SourcePatchTableTest extends TestCase
{
    public function testOnlyEditedCellChanges(): void
    {
        $sources = [
            "|a|b|\n|c|d|\n|e|f|\n",
            "| a | b |\n| c | d |\n| e | f |\n",
            "|= A |= B |\n|c| d  |\n| e |f|",
            "\u{FEFF}|α|β|\r\n|c|d|\r\n|e|f|\r\n",
            "> |a|b|\n> |c|d|\n> |e|f|\n",
            "- |a|b|\n  |c|d|\n  |e|f|\n",
        ];
        foreach ($sources as $source) {
            $desired = str_replace('f', 'z', $source);
            $offset = (int)strpos($source, 'f');
            $parsed = Carve::parseWithLayout($source);
            $snapshot = new SourceSnapshot($source, $parsed->tree, $parsed->layout);
            $result = Carve::createSourcePatch($snapshot, Carve::parse($desired));
            $this->assertNotNull($result->patch);
            $this->assertEquals([new SourceEdit($offset, $offset + 1, 'z')], $result->patch->edits, $source);
            $this->assertSame($desired, Carve::applySourcePatch($source, $result->patch));
        }
    }

    public function testDisjointEditsPreserveRepeatedRows(): void
    {
        $source = "|a|b|\n|c|d|\n|c|d|\n|e|f|\n";
        $desired = str_replace(['a', 'f'], ['longer', 'é'], $source);
        $this->assertSame($desired, $this->patch($source, $desired));
    }

    public function testRowExpansionPreservesNeighborsAndDerivedSpans(): void
    {
        $source = "|a|b|\n|c|d|\n|e|f|\n";
        foreach (['*new*', '', 'x\\|y', '^'] as $value) {
            $applied = $this->patch($source, str_replace('d', $value, $source));
            $this->assertStringStartsWith("|a|b|\n", $applied);
            $this->assertStringEndsWith("\n|e|f|\n", $applied);
        }
    }

    public function testContinuedRowUsesItsLayoutRange(): void
    {
        $source = "|a|b|\n|c|d|\n+ more | words |\n|e|f|\n";
        $applied = $this->patch($source, str_replace('d', 'z', $source));
        $this->assertStringStartsWith("|a|b|\n", $applied);
        $this->assertStringEndsWith("\n|e|f|\n", $applied);
    }

    public function testExpandingOneTableRetainsVerifiedEditsInAnother(): void
    {
        $source = "|a|b|\n|c|d|\n\n|e|f|\n|g|h|\n";
        $desired = str_replace(['d', '|e|f|'], ['z', "{.new}\n|e|x|"], $source);
        $this->assertStringStartsWith("|a|b|\n|c|z|\n", $this->patch($source, $desired));
    }

    public function testSplitBlockKeepsVerifiedRowsOnBothSides(): void
    {
        $source = "|a|b|\n|c|d|\n|k|l|\n\n|e|f|\n|g|h|\n|i|j|\n\n|m|n|\n|o|p|\n|q|r|\n";
        $desired = str_replace(['d', 'h', 'p'], ['', '\\\\', ''], $source);
        $applied = $this->patch($source, $desired);
        $this->assertStringStartsWith("|a|b|\n| c | |\n|k|l|\n\n", $applied);
        $this->assertStringEndsWith("\n\n|m|n|\n| o | |\n|q|r|\n", $applied);
    }

    public function testRetriesKeepHostIdsAcrossASplit(): void
    {
        $source = "|a|b|\n|c|d|\n|k|l|\n\n|e|f|\n|g|h|\n|i|j|\n";
        $desired = str_replace(['d', 'h'], ['', '\\\\'], $source);
        $applied = $this->patch($source, $desired, true);
        $this->assertStringStartsWith("|a|b|\n| c | |\n|k|l|\n\n", $applied);
    }

    public function testKeepVerifiedRowsBetweenSplitBlocks(): void
    {
        $source = "|a|b|\n|c|d|\n|k|l|\n\n|e|f|\n|g|h|\n|i|j|\n\n|m|n|\n|o|p|\n|q|r|\n";
        $desired = str_replace(['d', 'h', 'p'], ['\\\\', '', '\\\\'], $source);
        $this->assertStringContainsString("\n\n|e|f|\n| g | |\n|i|j|\n\n", $this->patch($source, $desired));
    }

    public function testLastRowKeepsItsInlineCommentOnce(): void
    {
        $source = "|a|b|\n|c|d| %% note\n+ more | words |\n";
        $desired = str_replace('d|', '*z*|', $source);
        $this->assertSame("|a|b|\n| c more | *z* words | %% note\n+ |\n", $this->patch($source, $desired));
    }

    public function testContinuedRowKeepsInterveningComments(): void
    {
        foreach (["\n%% note", ' %% note', "\n%% first\n%% second"] as $comment) {
            $source = "|a|b|\n|c|d|" . $comment . "\n+ more | words |\n|e|f|\n";
            $desired = str_replace('d|', '*z*|', $source);
            $this->assertSame("|a|b|\n| c more | *z* words |" . $comment . "\n|e|f|\n", $this->patch($source, $desired));
        }
    }

    public function testHostIdsDoNotRewriteEscapedText(): void
    {
        $source = "|a\\!|b|\n|c|d|\n|e|f|\n";
        $desired = str_replace('f', 'z', $source);
        $this->assertSame($desired, $this->patch($source, $desired, true));
    }

    private function identified(Document $tree): Document
    {
        $path = '/children/0/children/0/children/0/children/0/children/0/children/0/id';

        return Carve::applyPatch($tree, [new PatchOperation(PatchOp::Add, $path, new PatchValue('"first"'))]);
    }

    private function patch(string $source, string $desired, bool $identified = false): string
    {
        $parsed = Carve::parseWithLayout($source);
        $tree = $identified ? $this->identified($parsed->tree) : $parsed->tree;
        $target = Carve::parse($desired);
        $snapshot = new SourceSnapshot($source, $tree, $parsed->layout);
        $result = Carve::createSourcePatch($snapshot, $identified ? $this->identified($target) : $target);
        $this->assertNotNull($result->patch);

        return Carve::applySourcePatch($source, $result->patch);
    }
}
