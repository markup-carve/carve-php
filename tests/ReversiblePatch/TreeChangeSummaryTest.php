<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ReversiblePatch;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * C2-T-073: the semantic change summary, case for case with the carve-js tests of the same contract.
 */
final class TreeChangeSummaryTest extends TestCase
{
    /**
     * Source pairs and the summary carve-js gives for them.
     *
     * @return array<string, array{string, string, array<array<string, string>>}>
     */
    public static function sourcePairs(): array
    {
        $text = static fn (string $path): array => ['kind' => 'changed', 'path' => $path, 'nodeType' => 'text', 'field' => 'value'];
        $paragraph = static fn (string $kind, string $path): array => ['kind' => $kind, 'path' => $path, 'nodeType' => 'paragraph'];
        $moved = static fn (string $from, string $to): array => [
            'kind' => 'moved',
            'path' => $to,
            'nodeType' => 'paragraph',
            'beforePath' => $from,
            'afterPath' => $to,
        ];

        return [
            'unique siblings move' => ["a\n\nb\n\nc\n", "b\n\na\n\nc\n", [$moved('/children/0', '/children/1')]],
            'node type replacement' => [
                "a\n",
                "# A\n",
                [$paragraph('removed', '/children/0'), ['kind' => 'added', 'path' => '/children/0', 'nodeType' => 'heading']],
            ],
            'duplicates are not moved' => [
                "a\n\na\n\nb\n",
                "a\n\nb\n\na\n",
                [$paragraph('removed', '/children/1'), $paragraph('added', '/children/2')],
            ],
            'move beside insertion and edit' => [
                "a\n\nb\n\nc\n",
                "c\n\na changed\n\nb\n\nd\n",
                [$text('/children/1/children/0'), $moved('/children/1', '/children/2'), $paragraph('added', '/children/3')],
            ],
            'edit after insertion' => [
                "a\n\nb\n",
                "x\n\na edited\n\nb\n",
                [$paragraph('added', '/children/0'), $text('/children/1/children/0')],
            ],
            'textless edit after insertion' => [
                "![](/a)\n",
                "x\n\n![](/b)\n",
                [
                    $paragraph('added', '/children/0'),
                    ['kind' => 'changed', 'path' => '/children/1/children/0', 'nodeType' => 'image', 'field' => 'src'],
                ],
            ],
            'duplicates kept beside edit' => ["a\n\na\n\nb\n", "a\n\na\n\nb changed\n", [$text('/children/2/children/0')]],
            'no pairing across an anchor' => [
                "a\n\nb\n",
                "b\n\nc\n",
                [$paragraph('removed', '/children/0'), $paragraph('added', '/children/1')],
            ],
            'aligned edit beside unchanged sibling' => ["a\n\nb\n", "a\n\nc\n", [$text('/children/1/children/0')]],
            'move of a sibling whose path changed' => [
                "a\n\nb\n\nc\n",
                "c\n\nb\n",
                [$moved('/children/2', '/children/0'), $paragraph('removed', '/children/0')],
            ],
            'three-item rotation' => ["a\n\nb\n\nc\n", "c\n\na\n\nb\n", [$moved('/children/2', '/children/0')]],
            'full reversal' => [
                "a\n\nb\n\nc\n",
                "c\n\nb\n\na\n",
                [$moved('/children/2', '/children/0'), $moved('/children/0', '/children/2')],
            ],
            'aligned edit beside duplicates' => ["a\n\na\n", "a\n\nb\n", [$text('/children/1/children/0')]],
            'duplicates after a leading insertion' => ["a\n\na\n", "x\n\na\n\na\n", [$paragraph('added', '/children/0')]],
            'duplicates across an interior insertion' => ["a\n\na\n\nc\n", "a\n\nc\n\na\n\nc\n", [$paragraph('added', '/children/1')]],
            'child of a surviving empty container' => ["> a\n\nb\n", ">\n\nb\n", [$paragraph('removed', '/children/0/children/0')]],
            'astral text pairs by code unit' => [
                "😀 a\n\nb\n",
                "x\n\n😀 b\n\nb\n",
                [$paragraph('added', '/children/0'), $text('/children/1/children/0')],
            ],
        ];
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<array<string, string>> $expected
     */
    #[DataProvider('sourcePairs')]
    public function testSourcePairs(string $before, string $after, array $expected): void
    {
        $this->assertSame($expected, TreeFixture::summary(Carve::parse($before), Carve::parse($after)));
    }

    public function testAMovedIdentityThatChangesTypeUsesTheOldPath(): void
    {
        $before = TreeFixture::identified("a\n\nb\n");
        $heading = json_decode(Carve::encodeTree(Carve::parse("# b\n")))->children[0];
        $after = TreeFixture::edited($before, static function (stdClass $tree) use ($heading): void {
            $tree->children = array_reverse($tree->children);
            $heading->data = (object)['carve.identity' => (object)['id' => 'p1']];
            $tree->children[0] = $heading;
        });
        $this->assertContains(
            ['kind' => 'removed', 'path' => '/children/1', 'nodeType' => 'paragraph'],
            TreeFixture::summary($before, $after),
        );
    }

    public function testExtensionDataNamedPosOrTypeIsSemantic(): void
    {
        foreach ([['pos' => 1], ['type' => 'metadata', 'pos' => 1]] as $meta) {
            $before = TreeFixture::tree("a\n", static function (stdClass $tree) use ($meta): void {
                $tree->extensions = [(object)['name' => 'example.meta', 'version' => '1', 'required' => false, 'slots' => []]];
                $tree->children[0]->data = (object)['example.meta' => (object)$meta];
            });
            $after = TreeFixture::edited($before, static function (stdClass $tree): void {
                $tree->children[0]->data->{'example.meta'}->pos = 2;
            });
            $this->assertNotSame([], Carve::summarizeTreeChanges($before, $after));
        }
    }

    public function testInlineEditsInsideMetadata(): void
    {
        $before = TreeFixture::tree("a\n", static function (stdClass $tree): void {
            $tree->metadata = (object)['title' => [(object)['type' => 'text', 'value' => 'old']]];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->metadata->title[0]->value = 'new';
        });
        $this->assertSame(
            [['kind' => 'changed', 'path' => '/metadata/title/0', 'nodeType' => 'text', 'field' => 'value']],
            TreeFixture::summary($before, $after),
        );
    }

    public function testAScalarArrayIsChangedByItsField(): void
    {
        $before = TreeFixture::tree("a\n", static function (stdClass $tree): void {
            $tree->metadata = (object)['authors' => ['Ada']];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->metadata->authors[] = 'Grace';
        });
        $this->assertSame([['kind' => 'changed', 'path' => '/metadata', 'field' => 'authors']], TreeFixture::summary($before, $after));
    }

    public function testMetadataHeaderRecordsAreDescended(): void
    {
        $block = json_decode(Carve::encodeTree(Carve::parse("old\n")))->children[0];
        $before = TreeFixture::tree("a\n", static function (stdClass $tree) use ($block): void {
            $tree->metadata = (object)['headers' => [(object)['placement' => 'first', 'children' => [$block]]]];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->metadata->headers[0]->children[0]->children[0]->value = 'new';
        });
        $this->assertSame(
            [['kind' => 'changed', 'path' => '/metadata/headers/0/children/0/children/0', 'nodeType' => 'text', 'field' => 'value']],
            TreeFixture::summary($before, $after),
        );
    }

    public function testAnIncompatibleIdentityDeclarationGivesNoMoves(): void
    {
        $before = TreeFixture::identified("a\n\nb\n", '2');
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->children = array_reverse($tree->children);
            foreach ($tree->children as $node) {
                $node->children[0]->value .= '!';
            }
        });
        $this->assertNotContains('moved', array_column(TreeFixture::summary($before, $after), 'kind'));
    }

    public function testPositionsUnderAMetadataFieldNamedData(): void
    {
        $text = json_decode(Carve::encodeTree(Carve::parse("x\n")))->children[0]->children[0];
        $before = TreeFixture::tree("a\n", static function (stdClass $tree) use ($text): void {
            $tree->metadata = (object)['fields' => (object)['data' => (object)['kind' => 'inlines', 'value' => [$text]]]];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            unset($tree->metadata->fields->data->value[0]->pos);
        });
        $this->assertSame([], Carve::summarizeTreeChanges($before, $after));
    }

    /**
     * @return array<string, array{array<string>}>
     */
    public static function keyOrders(): array
    {
        return ['names' => [['Z', 'a']], 'numeric names' => [['10', '2']]];
    }

    /**
     * @param array<string> $keys
     */
    #[DataProvider('keyOrders')]
    public function testChangedKeysFollowTheEncodedTree(array $keys): void
    {
        $before = TreeFixture::tree("x\n", static function (stdClass $tree) use ($keys): void {
            $fields = new stdClass();
            foreach ($keys as $key) {
                $fields->{$key} = (object)['kind' => 'string', 'value' => 'old'];
            }
            $tree->metadata = (object)['fields' => $fields];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree) use ($keys): void {
            foreach ($keys as $key) {
                $tree->metadata->fields->{$key}->value = 'new';
            }
        });
        $this->assertSame(
            array_map(static fn (string $key): string => '/metadata/fields/' . $key, $keys),
            array_column(TreeFixture::summary($before, $after), 'path'),
        );
    }

    public function testAUniqueChildMovedBetweenParents(): void
    {
        $before = Carve::parse("> a\n\n> b\n");
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $tree->children[1]->children[] = array_shift($tree->children[0]->children);
        });
        $this->assertContains(
            [
                'kind' => 'moved',
                'path' => '/children/1/children/1',
                'nodeType' => 'paragraph',
                'beforePath' => '/children/0/children/0',
                'afterPath' => '/children/1/children/1',
            ],
            TreeFixture::summary($before, $after),
        );
    }

    public function testAnIdentityBoundCrossParentMoveKeepsItsFieldEdit(): void
    {
        $before = TreeFixture::tree("> a\n\n> b\n", static function (stdClass $tree): void {
            $tree->extensions = [(object)['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []]];
            $tree->children[0]->children[0]->data = (object)['carve.identity' => (object)['id' => 'moved']];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            $child = array_shift($tree->children[0]->children);
            $child->children[0]->value = 'edited';
            $tree->children[1]->children[] = $child;
        });
        $changes = TreeFixture::summary($before, $after);
        $this->assertContains(
            [
                'kind' => 'moved',
                'path' => '/children/1/children/1',
                'nodeType' => 'paragraph',
                'beforePath' => '/children/0/children/0',
                'afterPath' => '/children/1/children/1',
            ],
            $changes,
        );
        $this->assertContains(
            ['kind' => 'changed', 'path' => '/children/1/children/1/children/0', 'nodeType' => 'text', 'field' => 'value'],
            $changes,
        );
    }

    public function testACrossParentMoveWhenTheParentsSwapPlaces(): void
    {
        $before = TreeFixture::tree("> a\n\n> b\n", static function (stdClass $tree): void {
            $tree->extensions = [(object)['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []]];
            $tree->children[0]->data = (object)['carve.identity' => (object)['id' => 'q0']];
            $tree->children[1]->data = (object)['carve.identity' => (object)['id' => 'q1']];
        });
        $after = TreeFixture::edited($before, static function (stdClass $tree): void {
            [$q0, $q1] = $tree->children;
            array_push($q1->children, ...$q0->children);
            $q0->children = [];
            $tree->children = [$q1, $q0];
        });
        $this->assertSame(
            [
                [
                    'kind' => 'moved',
                    'path' => '/children/0/children/1',
                    'nodeType' => 'paragraph',
                    'beforePath' => '/children/0/children/0',
                    'afterPath' => '/children/0/children/1',
                ],
                [
                    'kind' => 'moved',
                    'path' => '/children/1',
                    'nodeType' => 'block_quote',
                    'beforePath' => '/children/0',
                    'afterPath' => '/children/1',
                ],
            ],
            TreeFixture::summary($before, $after),
        );
    }
}
