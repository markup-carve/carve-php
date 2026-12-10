<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TreeReader;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class FastTreeValidatorParityTest extends TestCase
{
    /**
     * @var int
     */
    private const SEED = 208415;

    public function testCorpusAndSeededMutationsMatchSchemaOracle(): void
    {
        $seeds = [];
        $allSeeds = [];
        $corpus = 0;
        foreach (self::corpus() as $json) {
            $outcome = self::compare($json);
            $allSeeds[] = $json;
            $corpus++;
            if ($outcome[0] === 'accept' && substr_count($json, '"type"') <= 12) {
                $seeds[] = json_decode($json, true, TreeReader::JSON_DEPTH, JSON_THROW_ON_ERROR);
            }
        }
        self::assertGreaterThan(100, $corpus);
        self::assertNotEmpty($seeds);
        mt_srand(self::SEED);
        $count = max(20000, (int)(getenv('CARVE_TREE_MUTATIONS') ?: 20000));
        for ($i = 0; $i < $count; $i++) {
            $tree = $i < count($allSeeds)
                ? json_decode($allSeeds[$i], true, TreeReader::JSON_DEPTH, JSON_THROW_ON_ERROR)
                : $seeds[mt_rand(0, count($seeds) - 1)];
            self::mutate($tree, $i);
            self::compare(json_encode(self::envelope($tree, $i), JSON_THROW_ON_ERROR, TreeReader::JSON_DEPTH));
        }
        self::assertGreaterThanOrEqual(20000, $count);
    }

    public function testEnvelopeDocumentMustBeADocumentNode(): void
    {
        self::assertSame(
            ['reject', TreeErrorReason::NotATree, ''],
            self::compare('{"astVersion":"3.0","document":{"type":"text","value":"x"}}'),
        );
        self::assertSame('accept', self::compare(
            '{"astVersion":"3.0","document":{"type":"document","astVersion":"3.0","children":[]}}',
        )[0]);
    }

    /**
     * Every fourth case reads as an envelope; every twelfth puts a child node where the document belongs.
     *
     * @param array<string, mixed> $tree
     * @param int $iteration
     *
     * @return array<string, mixed>
     */
    private static function envelope(array $tree, int $iteration): array
    {
        if ($iteration % 4 !== 0) {
            return $tree;
        }
        $document = $iteration % 12 === 0 && is_array($tree['children'][0] ?? null) ? $tree['children'][0] : $tree;

        return ['astVersion' => is_string($tree['astVersion'] ?? null) ? $tree['astVersion'] : '3.0', 'document' => $document];
    }

    /**
     * @return iterable<string>
     */
    private static function corpus(): iterable
    {
        foreach (glob(dirname(__DIR__, 2) . '/spec/trees/*.json') ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach ($data['trees'] ?? [] as $entry) {
                yield json_encode($entry['tree'], JSON_THROW_ON_ERROR, TreeReader::JSON_DEPTH);
            }
        }
        $refused = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/refused-trees.json'), true);
        foreach ($refused['trees'] as $entry) {
            yield json_encode($entry['tree'], JSON_THROW_ON_ERROR, TreeReader::JSON_DEPTH);
        }
        foreach (glob(dirname(__DIR__, 2) . '/spec/conformance/{*.json,examples/import/*.json}', GLOB_BRACE) ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            foreach (self::inputs($data) as $input) {
                yield Carve::encodeTree(Carve::parse($input));
            }
        }
        foreach (glob(dirname(__DIR__, 2) . '/bench/fixtures/*') ?: [] as $file) {
            yield Carve::encodeTree(Carve::parse((string)file_get_contents($file)));
        }
    }

    /**
     * @return iterable<string>
     */
    private static function inputs(mixed $value): iterable
    {
        if (!is_array($value)) {
            return;
        }
        if (isset($value['input']) && is_string($value['input'])) {
            yield $value['input'];
        }
        foreach ($value as $item) {
            yield from self::inputs($item);
        }
    }

    /**
     * @return array{string, string, string}|array{string, string}
     */
    private static function compare(string $json): array
    {
        $actual = self::outcome(static fn () => TreeReader::read($json));
        $expected = self::outcome(static function () use ($json) {
            $decoded = json_decode($json, false, TreeReader::JSON_DEPTH, JSON_THROW_ON_ERROR);
            $checked = (new ReflectionMethod(TreeReader::class, 'checked'))->invoke(null, $decoded, [], false);
            $node = TreeDecoder::consume($checked);
            $node->layout['jsonByteLength'] = strlen($json);

            return $node;
        });
        self::assertSame($expected, $actual, 'Differential mismatch for ' . substr($json, 0, 400));

        return $actual;
    }

    /**
     * @return array{string, \MarkupCarve\Carve\Json\TreeErrorReason, string}|array{string, string}
     */
    private static function outcome(callable $read): array
    {
        try {
            return ['accept', TreeEncoder::json($read(), null)];
        } catch (CarveTreeError $error) {
            return ['reject', $error->reason, $error->path];
        }
    }

    /**
     * @param array<string, mixed> $tree
     * @param int $iteration
     */
    private static function mutate(array &$tree, int $iteration): void
    {
        if ($iteration % 997 === 0) {
            $child = ['type' => 'paragraph', 'children' => []];
            for ($depth = 0; $depth < 201; $depth++) {
                $child = ['type' => 'block_quote', 'children' => [$child]];
            }
            $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$child]];

            return;
        }
        $paths = [];
        self::nodePaths($tree, [], $paths);
        $path = $paths === [] ? [] : $paths[mt_rand(0, count($paths) - 1)];
        $node = &$tree;
        foreach ($path as $part) {
            $node = &$node[$part];
        }
        $keys = array_keys($node);
        if ($keys === []) {
            $node['unexpected'] = true;

            return;
        }
        $key = $keys[mt_rand(0, count($keys) - 1)];
        self::changeField($tree, $node, $key, $iteration % 10);
    }

    /**
     * @param array<string, mixed> $tree
     * @param array<string, mixed> $node
     * @param string|int $key
     * @param int $operation
     */
    private static function changeField(array &$tree, array &$node, string|int $key, int $operation): void
    {
        switch ($operation) {
            case 0:
                unset($node[$key]);

                break;
            case 1:
                $node[$key . '_renamed'] = $node[$key];
                unset($node[$key]);

                break;
            case 2:
                $node[$key] = 123;

                break;
            case 3:
                $node['children'] = ['wrong child'];

                break;
            case 4:
                $node['unexpected/~'] = true;

                break;
            case 5:
                $node['dir'] = 'sideways';

                break;
            case 6:
                $node['level'] = -1;

                break;
            case 7:
                $node['pos'] = ['startLine' => 0];

                break;
            case 8:
                $tree['astVersion'] = '99.0';

                break;
            default:
                $node['type'] = mt_rand(0, 1) ? 'unknown_node' : 'text';
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, string|int> $path
     * @param array<array<int, string|int>> $paths
     */
    private static function nodePaths(array $node, array $path, array &$paths): void
    {
        if (isset($node['type'])) {
            $paths[] = $path;
        }
        foreach (['children', 'columns', 'fallback'] as $field) {
            $list = $node[$field] ?? null;
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $i => $child) {
                if (is_array($child)) {
                    self::nodePaths($child, [...$path, $field, $i], $paths);
                }
            }
        }
        if (isset($node['document']) && is_array($node['document'])) {
            self::nodePaths($node['document'], [...$path, 'document'], $paths);
        }
    }
}
