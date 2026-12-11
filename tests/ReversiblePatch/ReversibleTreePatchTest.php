<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ReversiblePatch;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\PatchOp;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversiblePatchReason;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatchReader;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * C2-T-070 to C2-T-072, and the staged reversible-tree-patch cases of `restore-capabilities.json`.
 */
final class ReversibleTreePatchTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function sourceCases(): array
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/restore-capabilities.json'), true);
        self::assertIsArray($data);
        $out = [];
        foreach ($data['cases'] as $case) {
            if ($case['kind'] === 'reversible-tree-patch' && is_string($case['input']['before'] ?? null)) {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('sourceCases')]
    public function testSourceCasesReplayBothDirections(array $case): void
    {
        $before = Carve::parse($case['input']['before']);
        $after = Carve::parse($case['input']['after']);
        $patch = (new ReversibleTreePatchReader())->fromJson((string)json_encode(Carve::createReversibleTreePatch($before, $after)));
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward), $after));
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($after, $patch, PatchDirection::Inverse), $before));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function treeCases(): array
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/restore-capabilities.json'), true);
        self::assertIsArray($data);
        $out = [];
        foreach ($data['cases'] as $case) {
            if ($case['kind'] === 'reversible-tree-patch' && is_array($case['input']['before'] ?? null)) {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('treeCases')]
    public function testTreeCasesSummarizeAndReplay(array $case): void
    {
        $before = Carve::decodeTree((string)json_encode($case['input']['before']));
        $after = Carve::decodeTree((string)json_encode($case['input']['after']));
        $sorted = static function (array $records): array {
            return array_map(static function (array $record): array {
                ksort($record);

                return $record;
            }, $records);
        };
        $this->assertSame($sorted($case['expected']['summary']), $sorted(TreeFixture::summary($before, $after)));
        $patch = Carve::createReversibleTreePatch($before, $after);
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward), $after));
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($after, $patch, PatchDirection::Inverse), $before));
    }

    public function testCc3195EqualTreesGiveAnEmptyTwoWayPatch(): void
    {
        $tree = Carve::parse("a\n");
        $patch = Carve::createReversibleTreePatch($tree, Carve::parse("a\n"));
        $this->assertSame([], $patch->forward);
        $this->assertSame([], $patch->inverse);
        $this->assertSame($patch->beforeFingerprint, $patch->afterFingerprint);
        $this->assertSame([], Carve::summarizeTreeChanges($tree, $tree));
    }

    public function testCc3196ATextEditIsOneFieldChange(): void
    {
        $this->assertSame(
            [['kind' => 'changed', 'path' => '/children/0/children/0', 'nodeType' => 'text', 'field' => 'value']],
            TreeFixture::summary(Carve::parse("a\n"), Carve::parse("b\n")),
        );
    }

    public function testCc3197AHeadingEditChangesItsTextAndGeneratedIdNotTheDocument(): void
    {
        $this->assertSame(
            [
                ['kind' => 'changed', 'path' => '/children/0', 'nodeType' => 'heading', 'field' => 'generatedId'],
                ['kind' => 'changed', 'path' => '/children/0/children/0', 'nodeType' => 'text', 'field' => 'value'],
            ],
            TreeFixture::summary(Carve::parse("# A\n"), Carve::parse("# B\n")),
        );
    }

    public function testCc3198AndCc3199AnAddedParagraphIsRemovedByTheInverse(): void
    {
        $short = Carve::parse("a\n\nb\n");
        $long = Carve::parse("a\n\nb\n\nc\n");
        $this->assertSame([['kind' => 'added', 'path' => '/children/2', 'nodeType' => 'paragraph']], TreeFixture::summary($short, $long));
        $this->assertSame([['kind' => 'removed', 'path' => '/children/2', 'nodeType' => 'paragraph']], TreeFixture::summary($long, $short));
        $patch = Carve::createReversibleTreePatch($short, $long);
        $this->assertSame(PatchOp::Add, $patch->forward[0]->op);
        $this->assertSame(PatchOp::Remove, $patch->inverse[0]->op);
    }

    public function testCc3200AnIdentityBoundReorderIsAMove(): void
    {
        $before = TreeFixture::identified("a\n\nb\n");
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->children = array_reverse($tree->children);
        });
        $kinds = array_column(TreeFixture::summary($before, $after), 'kind');
        $this->assertContains('moved', $kinds);
        $patch = Carve::createReversibleTreePatch($before, $after);
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward), $after));
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($after, $patch, PatchDirection::Inverse), $before));
    }

    public function testCc3201IdenticalSiblingsExchangedInventNoMove(): void
    {
        $before = Carve::parse("a\n\na\n");
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->children = array_reverse($tree->children);
        });
        $this->assertSame([], TreeFixture::summary($before, $after));
        $patch = Carve::createReversibleTreePatch($before, $after);
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward), $after));
    }

    public function testCc3202ALinkDestinationIsAnHrefChange(): void
    {
        $this->assertSame(
            [['kind' => 'changed', 'path' => '/children/0/children/0', 'nodeType' => 'link', 'field' => 'href']],
            TreeFixture::summary(Carve::parse("[x](/a)\n"), Carve::parse("[x](/b)\n")),
        );
    }

    public function testCc3203PositionsBindThePatchButNotTheSummary(): void
    {
        $before = Carve::parse("a\n");
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            unset($tree->children[0]->pos);
        });
        $patch = Carve::createReversibleTreePatch($before, $after);
        $this->assertNotSame($patch->beforeFingerprint, $patch->afterFingerprint);
        $this->assertSame([], Carve::summarizeTreeChanges($before, $after));
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward), $after));
        $this->assertTrue(TreeFixture::same(Carve::applyReversibleTreePatch($after, $patch, PatchDirection::Inverse), $before));
    }

    public function testCc3204AnIdentityEditIsAFieldChange(): void
    {
        $before = TreeFixture::identified("a\n");
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->children[0]->id = 'other';
        });
        $this->assertSame(
            [['kind' => 'changed', 'path' => '/children/0', 'nodeType' => 'paragraph', 'field' => 'id']],
            TreeFixture::summary($before, $after),
        );
        $patch = Carve::createReversibleTreePatch($before, $after);
        $this->assertNotSame($patch->beforeFingerprint, $patch->afterFingerprint);
    }

    public function testCc3205AndCc3206AnExtensionFieldNeedsItsDeclaration(): void
    {
        $definition = new ExtensionDefinition('org.example.case', '1');
        $options = ['extensions' => [$definition]];
        $before = Carve::decodeTree(self::extensionTree(1), Opts::of($options));
        $after = Carve::decodeTree(self::extensionTree(2), Opts::of($options));
        $patch = Carve::createReversibleTreePatch($before, $after, Opts::of($options));
        $this->assertTrue(TreeFixture::same(
            Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward, Opts::of($options)),
            $after,
        ));
        $this->assertSame(
            [['kind' => 'changed', 'path' => '/children/0', 'nodeType' => 'block_extension', 'field' => 'props']],
            array_map(
                static fn ($change): array => $change->jsonSerialize(),
                Carve::summarizeTreeChanges($before, $after, Opts::of($options)),
            ),
        );
        try {
            Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward);
            $this->fail('replayed without the declaration');
        } catch (CarveTreeError $error) {
            $this->assertSame('/extensions/0', $error->path);
        }
    }

    public function testCc3207AnUnrelatedTreeIsStale(): void
    {
        $patch = Carve::createReversibleTreePatch(Carve::parse("a\n"), Carve::parse("b\n"));
        $other = Carve::parse("else\n");
        $json = Carve::encodeTree($other);
        $this->assertRefused(
            '',
            ReversiblePatchReason::StaleInput,
            static fn () => Carve::applyReversibleTreePatch($other, $patch, PatchDirection::Forward),
        );
        $this->assertSame($json, Carve::encodeTree($other));
    }

    public function testCc3208AWrongFinalFingerprintReturnsNoTree(): void
    {
        $before = Carve::parse("a\n");
        $patch = Carve::createReversibleTreePatch($before, Carve::parse("b\n"));
        $corrupt = new ReversibleTreePatch($patch->forward, $patch->inverse, $patch->beforeFingerprint, $patch->beforeFingerprint);
        $this->assertRefused(
            '/afterFingerprint',
            ReversiblePatchReason::ResultFingerprintMismatch,
            static fn () => Carve::applyReversibleTreePatch($before, $corrupt, PatchDirection::Forward),
        );
        $inverse = new ReversibleTreePatch($patch->forward, $patch->inverse, $patch->afterFingerprint, $patch->afterFingerprint);
        $this->assertRefused(
            '/beforeFingerprint',
            ReversiblePatchReason::ResultFingerprintMismatch,
            static fn () => Carve::applyReversibleTreePatch(Carve::parse("b\n"), $inverse, PatchDirection::Inverse),
        );
    }

    public function testCc3209RemovingARequiredFieldIsRefusedAtTheResultPath(): void
    {
        $before = Carve::parse("a\n");
        $patch = new ReversibleTreePatch(
            Opts::operations([['op' => 'remove', 'path' => '/children/0/children/0/value']]),
            [],
            Carve::treeFingerprint($before),
            Carve::treeFingerprint($before),
        );
        $error = $this->assertRefused(
            null,
            ReversiblePatchReason::ReplayRefused,
            static fn () => Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward),
        );
        $this->assertStringStartsWith('/result/children/0/children/0', $error->path);
        $bad = new ReversibleTreePatch(
            Opts::operations([['op' => 'remove', 'path' => '/children/9']]),
            [],
            $patch->beforeFingerprint,
            $patch->afterFingerprint,
        );
        $this->assertRefused(
            '/forward/0/path',
            ReversiblePatchReason::ReplayRefused,
            static fn () => Carve::applyReversibleTreePatch($before, $bad, PatchDirection::Forward),
        );
    }

    public function testMalformedVersionFieldsDifferFromUnsupportedVersions(): void
    {
        $patch = Carve::createReversibleTreePatch(Carve::parse("a\n"), Carve::parse("a\n"))->jsonSerialize();
        $this->assertRefused(
            '/version',
            ReversiblePatchReason::InvalidPatch,
            static fn () => (new ReversibleTreePatchReader())->fromArray([]),
        );
        $this->assertRefused('', ReversiblePatchReason::InvalidPatch, static fn () => (new ReversibleTreePatchReader())->fromJson('[]'));
        $this->assertRefused(
            '/version',
            ReversiblePatchReason::InvalidPatch,
            static fn () => (new ReversibleTreePatchReader())->fromArray(['version' => '2'] + $patch),
        );
        $this->assertRefused(
            '/version',
            ReversiblePatchReason::UnsupportedVersion,
            static fn () => (new ReversibleTreePatchReader())->fromArray(['version' => 1] + $patch),
        );
        $this->assertRefused(
            '/version',
            ReversiblePatchReason::UnsupportedVersion,
            static fn () => new ReversibleTreePatch([], [], $patch['beforeFingerprint'], $patch['afterFingerprint'], 1),
        );
        $this->assertSame(
            2,
            (new ReversibleTreePatchReader())->fromJson(
                '{"version":2.0,"forward":[],"inverse":[],"beforeFingerprint":"'
                . $patch['beforeFingerprint']
                . '","afterFingerprint":"'
                . $patch['afterFingerprint']
                . '"}',
            )->version,
        );
        $this->assertRefused(
            '/beforeFingerprint',
            ReversiblePatchReason::InvalidPatch,
            static fn () => (new ReversibleTreePatchReader())->fromArray(['beforeFingerprint' => 'sha256:00', 'forward' => null] + $patch),
        );
        $this->assertRefused(
            '/inverse',
            ReversiblePatchReason::InvalidPatch,
            static fn () => (new ReversibleTreePatchReader())->fromArray(['inverse' => ['op' => 'remove']] + $patch),
        );
    }

    public function testMalformedOperationsAreRefusedBeforeEitherReplay(): void
    {
        $tree = Carve::parse("a\n");
        $fingerprint = Carve::treeFingerprint($tree);
        $cases = [
            '/inverse/0/op' => [null],
            '/inverse/0/from' => [['op' => 'copy', 'path' => '/children']],
            '/inverse/0/path' => [['op' => 'remove', 'path' => '/children/~2']],
        ];
        foreach ($cases as $path => $inverse) {
            $this->assertRefused(
                $path,
                ReversiblePatchReason::InvalidPatch,
                static fn () => self::read([], $inverse, $fingerprint),
            );
        }
        $cyclic = new stdClass();
        $cyclic->self = $cyclic;
        $this->assertRefused(
            '/forward/0/value',
            ReversiblePatchReason::InvalidPatch,
            static fn () => self::read([['op' => 'replace', 'path' => '/children/0', 'value' => $cyclic]], [], $fingerprint),
        );
        $this->assertRefused(
            '/forward/0/op',
            ReversiblePatchReason::InvalidPatch,
            static fn () => self::read([['op' => 'swap', 'path' => '']], [], $fingerprint),
        );
    }

    public function testTheDirectionIsRequiredAndChecked(): void
    {
        $tree = Carve::parse("a\n");
        $patch = Carve::createReversibleTreePatch($tree, $tree);
        $this->expectException(CarveOptionError::class);
        Carve::applyReversibleTreePatch($tree, $patch, Opts::direction('backward'));
    }

    /**
     * A readonly tree is read before any of these calls; the reader refuses an invalid one as a tree.
     */
    public function testInvalidTreesAreRefusedAsTrees(): void
    {
        try {
            Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"text","value":""}]}');
            $this->fail('an invalid tree was accepted');
        } catch (CarveTreeError $error) {
            $this->assertSame([TreeErrorReason::MisplacedNode, '/children/0'], [$error->reason, $error->path]);
        }
    }

    public function testTheInputTreeIsNotChanged(): void
    {
        $before = Carve::parse("a\n\nb\n");
        $after = Carve::parse("b\n\nc\n\nd\n");
        $json = Carve::encodeTree($before);
        $patch = Carve::createReversibleTreePatch($before, $after);
        Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward);
        Carve::summarizeTreeChanges($before, $after);
        $this->assertSame($json, Carve::encodeTree($before));
    }

    private static function extensionTree(int $value): string
    {
        return (string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'org.example.case', 'version' => '1', 'required' => true, 'slots' => []]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'org.example.case',
                    'version' => '1',
                    'props' => ['n' => $value],
                    'children' => [],
                    'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]]],
                ],
            ],
        ]);
    }

    /**
     * Operations as decoded PHP values reach a patch through the reader.
     *
     * @param array<mixed> $forward
     * @param array<mixed> $inverse
     * @param string $fingerprint
     */
    private static function read(array $forward, array $inverse, string $fingerprint): ReversibleTreePatch
    {
        return (new ReversibleTreePatchReader())->fromArray([
            'version' => ReversibleTreePatch::VERSION,
            'forward' => $forward,
            'inverse' => $inverse,
            'beforeFingerprint' => $fingerprint,
            'afterFingerprint' => $fingerprint,
        ]);
    }

    private function assertRefused(?string $path, ReversiblePatchReason $reason, Closure $call): CarveReversiblePatchError
    {
        try {
            $call();
        } catch (CarveReversiblePatchError $error) {
            $this->assertSame($reason, $error->reason);
            if ($path !== null) {
                $this->assertSame($path, $error->path);
            }

            return $error;
        }
        $this->fail('not refused: ' . $reason->value);
    }
}
