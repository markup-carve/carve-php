<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Merge;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\LayoutError;
use MarkupCarve\Carve\Merge\ConflictReason;
use MarkupCarve\Carve\Merge\MergeStatus;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\SourcePatch\SourcePatch;
use MarkupCarve\Carve\SourcePatch\SourcePatchError;
use MarkupCarve\Carve\SourcePatch\SourcePatchStatus;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Behavior of `Carve::mergeTree()` and the source patch calls beyond the staged clause cases (C2-T-063 to C2-T-069).
 */
final class MergeSourcePatchTest extends TestCase
{
    /**
     * @param string $source
     * @param array<int, string|null> $ids An id per top-level block, or null for none.
     */
    private static function identified(string $source, array $ids): stdClass
    {
        $json = json_decode(Carve::encodeTree(Carve::parse($source)));
        self::assertInstanceOf(stdClass::class, $json);
        $json->extensions = [(object)['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []]];
        foreach ($ids as $at => $id) {
            if ($id !== null) {
                $json->children[$at]->data = (object)['carve.identity' => (object)['id' => $id]];
            }
        }

        return $json;
    }

    private static function tree(stdClass $json): Node
    {
        return Carve::decodeTree((string)json_encode($json));
    }

    public function testIdentityFollowsAOneSidedMoveAndAnEdit(): void
    {
        $base = self::identified("a\n\nb\n", ['p0', 'p1']);
        $ours = self::identified("b\n\na\n", ['p1', 'p0']);
        $theirs = self::identified("a\n\nb changed\n", ['p0', 'p1']);
        $result = Carve::mergeTree(self::tree($base), self::tree($ours), self::tree($theirs));
        $this->assertSame(MergeStatus::Merged, $result->status);
        $this->assertNotNull($result->tree);
        $this->assertSame("b changed\n\na\n", Carve::write($result->tree));
        $this->assertSame(['id' => 'p1'], json_decode(Carve::encodeTree($result->tree), true)['children'][0]['data']['carve.identity']);
    }

    public function testAReusedInsertionIdentityConflicts(): void
    {
        $base = self::identified("a\n", []);
        $ours = self::identified("a\n\nb\n", [1 => 'new']);
        $theirs = self::identified("a\n\nc\n", [1 => 'new']);
        $result = Carve::mergeTree(self::tree($base), self::tree($ours), self::tree($theirs));
        $this->assertSame(MergeStatus::Conflicted, $result->status);
        $this->assertSame(ConflictReason::IdentityCollision, $result->conflicts[0]->reason);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function deletedMoves(): array
    {
        return [
            'moved then deleted' => ["A\n\nB\n\nC\n", "B\n\nC\n\nA\n", "B\n\nC\n"],
            'deleted then moved' => ["A\n\nB\n\nC\n", "B\n\nC\n", "B\n\nC\n\nA\n"],
            'two siblings' => ["A\n\nB\n", "B\n\nA\n", "B\n"],
            'two siblings opposite deletion' => ["A\n\nB\n", "B\n\nA\n", "A\n"],
            'swap within three siblings' => ["A\n\nB\n\nC\n", "B\n\nA\n\nC\n", "B\n\nC\n"],
            'two moves with one deletion' => ["A\n\nB\n\nC\n\nD\n\nE\n", "C\n\nA\n\nB\n\nE\n\nD\n", "A\n\nB\n\nD\n\nE\n"],
        ];
    }

    #[DataProvider('deletedMoves')]
    public function testDeletingAMovedSiblingConflicts(string $base, string $ours, string $theirs): void
    {
        $result = Carve::mergeTree(Carve::parse($base), Carve::parse($ours), Carve::parse($theirs));
        $this->assertSame(MergeStatus::Conflicted, $result->status);
        $this->assertNull($result->tree);
        $expected = str_contains($base, "E\n") ? '/children/2' : ($theirs === "A\n" ? '/children/1' : '/children/0');
        $this->assertSame($expected, $result->conflicts[0]->path);
        $this->assertSame(ConflictReason::DeleteEdit, $result->conflicts[0]->reason);
    }

    public function testReplacingAMovedSiblingHasAmbiguousPairing(): void
    {
        $result = Carve::mergeTree(
            Carve::parse("A\n\nB\n\nC\n"),
            Carve::parse("B\n\nC\n\nA\n"),
            Carve::parse("A2\n\nX\n\nB\n\nC\n"),
        );
        $this->assertSame(MergeStatus::Conflicted, $result->status);
        $this->assertSame('/children/0', $result->conflicts[0]->path);
        $this->assertSame(ConflictReason::ConcurrentSequenceEdit, $result->conflicts[0]->reason);
    }

    public function testDifferentIdentityCannotReplaceAMovedSibling(): void
    {
        $result = Carve::mergeTree(
            self::tree(self::identified("A\n\nB\n\nC\n", ['a', 'b', 'c'])),
            self::tree(self::identified("B\n\nC\n\nA\n", ['b', 'c', 'a'])),
            self::tree(self::identified("X\n\nB\n\nC\n", ['x', 'b', 'c'])),
        );
        $this->assertSame(MergeStatus::Conflicted, $result->status);
        $this->assertSame('/children/0', $result->conflicts[0]->path);
        $this->assertSame(ConflictReason::ConcurrentSequenceEdit, $result->conflicts[0]->reason);
    }

    /**
     * @return array<string, array{string, string, string, string|null}>
     */
    public static function sequences(): array
    {
        return [
            'move and a deleted sibling' => ["a\n\nb\n\nc\n", "a\n\nc\n", "c\n\na\n\nb\n", "c\n\na\n"],
            'unchanged duplicates' => ["a\n\na\n\nb\n\nc\n", "a\n\na\n\nB\n\nc\n", "a\n\na\n\nb\n\nC\n", "a\n\na\n\nB\n\nC\n"],
            'shared insertions coalesce once' => ["a\n", "a\n\nb\n", "a\n\nb\n\nb\n", "a\n\nb\n\nb\n"],
            'competing moves' => ["a\n\nb\n\nc\n", "b\n\na\n\nc\n", "a\n\nc\n\nb\n", null],
            'ambiguous duplicates' => ["a\n\na\n", "b\n\na\n", "a\n\nc\n", null],
            'duplicate beside an edit' => ["a\n", "a\n\na\n", "A\n", null],
            'move keeps both insertion anchors' => [
                "a\n\nb\n\nc\n\nd\n",
                "d\n\na\n\nb\n\nc\n",
                "a\n\nb\n\nx\n\nc\n\nd\n",
                "d\n\na\n\nb\n\nx\n\nc\n",
            ],
            'move beside a deletion' => ["a\n\nb\n\nc\n", "a\n\nc\n", "a\n\nb\n\nx\n\nc\n", "a\n\nx\n\nc\n"],
            'move and insert on one side' => ["a\n\nb\n\nc\n", "c\n\na\n\nb\n", "c\n\ny\n\na\n\nb\n", "c\n\ny\n\na\n\nb\n"],
        ];
    }

    /**
     * carve#7777: a move by one side that separates the anchors of the other side's insertion.
     *
     * @return array<string, array{string, string, string, array<string>}>
     */
    public static function displacedInsertions(): array
    {
        return [
            'right anchor moved away' => ["a\n\nb\n\nc\n", "c\n\na\n\nb\n", "a\n\nb\n\nx\n\nc\n", ['/children/2']],
            'mirror' => ["a\n\nb\n\nc\n", "a\n\nb\n\nx\n\nc\n", "c\n\na\n\nb\n", ['/children/2']],
            'start edge' => ["a\n\nb\n\nc\n", "b\n\nc\n\na\n", "x\n\na\n\nb\n\nc\n", ['/children/0']],
            'end edge' => ["a\n\nb\n\nc\n", "c\n\na\n\nb\n", "a\n\nb\n\nc\n\nx\n", ['/children/3']],
            'node moved into the gap' => ["a\n\nb\n\nc\n\nd\n", "a\n\nb\n\nd\n\nc\n", "a\n\nb\n\nx\n\nc\n\nd\n", ['/children/2']],
            'two gaps' => ["a\n\nb\n", "x\n\na\n\ny\n\nb\n", "b\n\na\n", ['/children/0', '/children/1']],
            'list items' => ["- a\n- b\n- c\n", "- c\n- a\n- b\n", "- a\n- b\n- x\n- c\n", ['/children/0/children/2']],
        ];
    }

    /**
     * @param string $base
     * @param string $ours
     * @param string $theirs
     * @param array<string> $paths
     */
    #[DataProvider('displacedInsertions')]
    public function testAMoveAcrossAnInsertionGapConflicts(string $base, string $ours, string $theirs, array $paths): void
    {
        $result = Carve::mergeTree(Carve::parse($base), Carve::parse($ours), Carve::parse($theirs));
        $this->assertSame(MergeStatus::Conflicted, $result->status);
        $this->assertNull($result->tree);
        $this->assertSame($paths, array_map(static fn ($conflict): string => $conflict->path, $result->conflicts));
        foreach ($result->conflicts as $conflict) {
            $this->assertSame(ConflictReason::ConcurrentSequenceEdit, $conflict->reason);
        }
    }

    #[DataProvider('sequences')]
    public function testSiblingSequences(string $base, string $ours, string $theirs, ?string $expected): void
    {
        $result = Carve::mergeTree(Carve::parse($base), Carve::parse($ours), Carve::parse($theirs));
        if ($expected === null) {
            $this->assertSame(MergeStatus::Conflicted, $result->status);
            $this->assertSame(ConflictReason::ConcurrentSequenceEdit, $result->conflicts[0]->reason);

            return;
        }
        $this->assertNotNull($result->tree);
        $this->assertSame($expected, Carve::write($result->tree));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function preserved(): array
    {
        return [
            'bom' => ["\u{FEFF}a\n\nb\n", "\u{FEFF}a\n\n"],
            'crlf' => ["a\r\n\r\nb\r\n", "a\r\n\r\n"],
            'comment' => ["- a\n\n%% comment\n\nb\n", "- a\n\n%% comment\n\n"],
        ];
    }

    #[DataProvider('preserved')]
    public function testUnchangedBlocksKeepTheirBytes(string $source, string $unchanged): void
    {
        $target = json_decode(Carve::encodeTree(Carve::parse($source)));
        $target->children[count($target->children) - 1]->children[0]->value = 'changed';
        $result = Carve::createSourcePatch(SourceSnapshot::fromLayout($source, Carve::parseWithLayout($source)), self::tree($target));
        $this->assertSame(SourcePatchStatus::Ready, $result->status);
        $this->assertNotNull($result->patch);
        $this->assertStringStartsWith($unchanged, Carve::applySourcePatch($source, $result->patch));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function targets(): array
    {
        return [
            'table cell' => ["|= A |= B |\n| x | y |\n", "|= A |= B |\n| x | z |\n"],
            'reference' => ["[x][id]\n\n[id]: /a\n", "[x][id]\n\n[id]: /b\n"],
            'list child' => ["- a\n- b\n", "- a\n- c\n"],
            'insert inside' => ["a\n\nb\n", "a\n\nc\n\nb\n"],
            'insert first' => ["a\n\nb\n", "c\n\na\n\nb\n"],
            'insert last' => ["a\n\nb\n", "a\n\nb\n\nc\n"],
            'delete inside' => ["a\n\nb\n\nc\n", "a\n\nc\n"],
            'delete first' => ["a\n\nb\n\nc\n", "b\n\nc\n"],
            'delete last' => ["a\n\nb\n\nc\n", "a\n\nb\n"],
            'append without final line feed' => ['a', "a\n\nb\n"],
        ];
    }

    #[DataProvider('targets')]
    public function testOneChangeReadsBackAsTheTarget(string $source, string $desired): void
    {
        $result = Carve::createSourcePatch(SourceSnapshot::fromLayout($source, Carve::parseWithLayout($source)), Carve::parse($desired));
        $this->assertSame(SourcePatchStatus::Ready, $result->status);
        $this->assertNotNull($result->patch);
        $applied = Carve::applySourcePatch($source, $result->patch);
        $this->assertTrue(TreeEquality::equal(
            json_decode(Carve::encodeTree(Carve::parse($applied)), true),
            json_decode(Carve::encodeTree(Carve::parse($desired)), true),
        ));
    }

    public function testIdentitiesAreCarriedWhenBlocksExchangePlaces(): void
    {
        $source = "a\n\nb\n";
        $parsed = Carve::parseWithLayout($source);
        $snapshot = new SourceSnapshot($source, self::tree(self::identified($source, ['p0', 'p1'])), $parsed->layout);
        $target = self::identified("b\n\na\n", ['p1', 'p0']);
        $result = Carve::createSourcePatch($snapshot, self::tree($target));
        $this->assertNotNull($result->patch);
        $this->assertSame("b\n\na\n", Carve::applySourcePatch($source, $result->patch));
    }

    public function testAStaleLayoutIsRefusedBeforePlanning(): void
    {
        $original = Carve::parseWithLayout("a\n");
        $this->expectException(LayoutError::class);
        Carve::createSourcePatch(new SourceSnapshot("a\n", $original->tree, Carve::parseWithLayout("b\n")->layout), $original->tree);
    }

    public function testAnUnspellableTargetIsUnresolved(): void
    {
        $source = "- a\n- b\n";
        $target = json_decode(Carve::encodeTree(Carve::parse($source)));
        $target->children[0]->children[0]->children = [];
        $result = Carve::createSourcePatch(SourceSnapshot::fromLayout($source, Carve::parseWithLayout($source)), self::tree($target));
        $this->assertSame(SourcePatchStatus::Unresolved, $result->status);
        $this->assertNull($result->patch);
        $this->assertSame('structure-unspellable', $result->diagnostics[0]->code);
    }

    public function testPatchJsonRefusesUnknownFields(): void
    {
        try {
            SourcePatch::fromArray([
                'version' => 2,
                'sourceFingerprint' => '',
                'sourceBytes' => 0,
                'targetTreeFingerprint' => '',
                'edits' => [],
                'extra' => 1,
            ]);
            $this->fail('expected refusal');
        } catch (SourcePatchError $e) {
            $this->assertSame('/extra', $e->path);
        }
        $patch = SourcePatch::fromArray(json_decode((string)json_encode(Carve::formatSourcePatch('a')->patch), true));
        $this->assertSame("a\n", Carve::applySourcePatch('a', $patch));
    }
}
