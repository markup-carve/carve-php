<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\AnnotationEndpoint;
use MarkupCarve\Carve\Json\AnnotationRange;
use MarkupCarve\Carve\Json\AnnotationRanges;
use MarkupCarve\Carve\Json\AnnotationRangesReader;
use MarkupCarve\Carve\Json\CarvePatchError;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\PatchOp;
use MarkupCarve\Carve\Json\PatchOperation;
use MarkupCarve\Carve\Json\PatchOperationReader;
use MarkupCarve\Carve\Json\PatchValue;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatchReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The typed tree-patch and annotation-sidecar records of #6881.
 */
final class TypedPatchApiTest extends TestCase
{
    public function testAStoredPatchReadsBackAndApplies(): void
    {
        $before = Carve::parse("a\n", positions: false);
        $after = Carve::parse("b\n\nc\n", positions: false);
        $stored = (string)json_encode(Carve::diffTree($before, $after));
        $patch = (new PatchOperationReader())->fromJson($stored);
        self::assertSame($stored, json_encode($patch));
        self::assertSame(Carve::encodeTree($after), Carve::encodeTree(Carve::applyPatch($before, $patch, Carve::treeFingerprint($before))));
        $one = (new PatchOperationReader())->operationFromJson('{"op":"copy","from":"/children/0","path":"/children/-","value":1}');
        self::assertNull($one->value);
        self::assertSame('/children/0', $one->from);
    }

    /**
     * @return array<string, array{0: \Closure(): mixed, 1: string}>
     */
    public static function refusedOperations(): array
    {
        return [
            'value missing' => [static fn (): PatchOperation => new PatchOperation(PatchOp::Add, '/children/-'), '/value'],
            'value on remove' => [
                static fn (): PatchOperation => new PatchOperation(PatchOp::Remove, '/children/0', new PatchValue('1')),
                '/value',
            ],
            'from missing' => [static fn (): PatchOperation => new PatchOperation(PatchOp::Move, '/children/0'), '/from'],
            'from on add' => [
                static fn (): PatchOperation => new PatchOperation(PatchOp::Add, '/children/-', new PatchValue('1'), '/children/0'),
                '/from',
            ],
            'path no pointer' => [static fn (): PatchOperation => new PatchOperation(PatchOp::Remove, 'children'), '/path'],
            'bad tilde' => [static fn (): PatchOperation => new PatchOperation(PatchOp::Remove, '/a~2'), '/path'],
            'list not JSON' => [static fn (): array => (new PatchOperationReader())->fromJson('[{'), ''],
            'list no list' => [static fn (): array => (new PatchOperationReader())->fromJson('{"op":"remove","path":""}'), ''],
            'entry no object' => [static fn (): array => (new PatchOperationReader())->fromJson('[1]'), '/0'],
            'infinite value' => [
                static fn (): array => (new PatchOperationReader())->fromJson('[{"op":"add","path":"/children/-","value":1e999}]'),
                '/0/value',
            ],
            'infinite value text' => [static fn (): PatchValue => new PatchValue('[1e999]'), ''],
            'infinite digit run' => [static fn (): PatchValue => new PatchValue(str_repeat('9', 400)), ''],
            'unknown op' => [static fn (): array => (new PatchOperationReader())->fromJson('[{"op":"jump","path":""}]'), '/0/op'],
        ];
    }

    /**
     * @param \Closure(): mixed $build
     * @param string $path
     */
    #[DataProvider('refusedOperations')]
    public function testMalformedOperationsAreRefusedWithTheirPath(Closure $build, string $path): void
    {
        try {
            $build();
            self::fail('accepted');
        } catch (CarvePatchError $e) {
            self::assertSame($path, $e->path);
        }
    }

    public function testAValueNestsDeeperThanTheGeneratedJsonValueReader(): void
    {
        $deep = str_repeat('[', 2000) . str_repeat(']', 2000);
        self::assertSame($deep, (new PatchValue($deep))->json);
    }

    public function testAReversiblePatchReadsBackFromItsJsonAndRefusesNonOperations(): void
    {
        $before = Carve::parse("a\n", positions: false);
        $after = Carve::parse("b\n", positions: false);
        $patch = Carve::createReversibleTreePatch($before, $after);
        $read = (new ReversibleTreePatchReader())->fromJson((string)json_encode($patch));
        self::assertEquals($patch, $read);
        $undone = Carve::applyReversibleTreePatch($after, $read, PatchDirection::Inverse);
        self::assertSame(Carve::encodeTree($before), Carve::encodeTree($undone));
        $smuggled = [['op' => 'swap', 'path' => '']];
        try {
            new ReversibleTreePatch($smuggled, [], $patch->beforeFingerprint, $patch->afterFingerprint);
            self::fail('accepted');
        } catch (CarveReversiblePatchError $e) {
            self::assertSame('/forward/0', $e->path);
        }
    }

    public function testADeepReversiblePatchRoundTrips(): void
    {
        $tree = Carve::parse("a\n", positions: false);
        $fingerprint = Carve::treeFingerprint($tree);
        $deep = new PatchValue(str_repeat('[', 700) . str_repeat(']', 700));
        $patch = new ReversibleTreePatch([new PatchOperation(PatchOp::Test, '', $deep)], [], $fingerprint, $fingerprint);
        $read = (new ReversibleTreePatchReader())->fromJson((string)json_encode($patch, 0, PatchValue::DEPTH));
        self::assertSame($deep->json, $read->forward[0]->value?->json);
    }

    public function testTheSidecarRoundTripsAndTakesIntegralOffsets(): void
    {
        $json = '{"ranges":[{"id":"r","start":{"path":"/children/0/children/0","offset":0.0},'
            . '"end":{"path":"/children/0/children/0","offset":1},"data":{"org.example.note":{"a":[1,{}]}}}]}';
        $ranges = (new AnnotationRangesReader())->fromJson($json);
        self::assertSame(0, $ranges->ranges[0]->start->offset);
        self::assertSame(
            '{"ranges":[{"id":"r","start":{"path":"/children/0/children/0","offset":0},'
            . '"end":{"path":"/children/0/children/0","offset":1},"data":{"org.example.note":{"a":[1,{}]}}}]}',
            json_encode($ranges, JSON_UNESCAPED_SLASHES),
        );
        $plain = (new AnnotationRangesReader())->fromJson('{"ranges":[{"id":"r","start":{"path":"/children/0/children/0","offset":0.0},'
            . '"end":{"path":"/children/0/children/0","offset":1}}]}');
        Carve::validateTree(Carve::parse("ab\n", positions: false), annotations: $plain);
    }

    public function testDirectlyBuiltSidecarsAreChecked(): void
    {
        $range = new AnnotationRange('r', new AnnotationEndpoint('/children/0', 0), new AnnotationEndpoint('/children/0', 1));
        foreach (
            [
                '/ranges' => static fn (): AnnotationRanges => new AnnotationRanges(['key' => $range]),
                '/id' => static fn (): AnnotationRange => new AnnotationRange('', $range->start, $range->end),
                '/offset' => static fn (): AnnotationEndpoint => new AnnotationEndpoint('/children/0', -1),
                '/data/org.example.note' => static fn (): AnnotationRange => new AnnotationRange(
                    'r',
                    $range->start,
                    $range->end,
                    ['org.example.note' => 1],
                ),
                '/path' => static fn (): AnnotationEndpoint => new AnnotationEndpoint('children', 0),
                '/ranges/0/data/x~1y' => static fn (): AnnotationRanges => (new AnnotationRangesReader())->fromJson(
                    '{"ranges":[{"id":"r","start":{"path":"","offset":0},"end":{"path":"","offset":0},"data":{"x/y":1e999}}]}',
                ),
            ] as $pointer => $build
        ) {
            try {
                $build();
                self::fail('accepted: ' . $pointer);
            } catch (CarveTreeError $e) {
                self::assertSame(TreeErrorReason::InvalidAnnotations, $e->reason);
                self::assertSame($pointer, $e->path);
                self::assertStringStartsWith('annotation-range-schema at ', $e->getMessage());
            }
        }
    }
}
