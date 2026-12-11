<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\SchemaValidator;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\HeldRefusedTrees;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\PositionChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The tree gate (`ast.md`, "The tree gate"; `trees/README.md`), on the trees this engine builds.
 */
final class TreeGateTest extends TestCase
{
    /**
     * @var array
     */
    private const SCHEMA_REASONS = [
        TreeErrorReason::InvalidEnvelope,
        TreeErrorReason::InvalidExtension,
        TreeErrorReason::InvalidValue,
        TreeErrorReason::MisplacedNode,
        TreeErrorReason::NotATree,
        TreeErrorReason::UnknownField,
        TreeErrorReason::UnknownNodeType,
        TreeErrorReason::UnsupportedVersion,
    ];

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, string>}>
     */
    public static function sources(): array
    {
        $out = [];
        foreach (['syntax-blocks', 'syntax-inline', 'html', 'writer'] as $chapter) {
            foreach (Corpus::file('trees/examples-' . $chapter . '.json')['trees'] as $entry) {
                $out[$entry['id']] = [$entry['source'], $entry['options'] ?? [], []];
            }
        }
        foreach (Corpus::clauseCases() as $id => $case) {
            if (
                isset($case['input']) && !isset($case['expected']['refusal'])
                && (!isset($case['kind']) || in_array($case['kind'], ['parse', 'render'], true))
            ) {
                $files = [];
                foreach ($case['files'] ?? [] as $name => $file) {
                    $files[$name] = $file['text'] ?? hex2bin(str_replace(' ', '', $file['bytes'] ?? ''));
                }
                $options = Corpus::parseOptions(Corpus::caseOptions($case));
                $out[$id] = [$case['input'], $options, $files];
            }
        }

        return $out;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function refused(): array
    {
        $out = [];
        foreach (Corpus::refusedTrees() as $id => $entry) {
            if (!isset(HeldRefusedTrees::IDS[$id])) {
                $out[$id] = [$entry];
            }
        }

        return $out;
    }

    public function testHeldRefusedTreesAreStillAccepted(): void
    {
        $this->assertSame([], array_diff_key(HeldRefusedTrees::IDS, Corpus::refusedTrees()), 'A held id names no refused tree');
        foreach (Corpus::refusedTrees() as $id => $entry) {
            if (isset(HeldRefusedTrees::IDS[$id])) {
                HeldRefusedTrees::assertStillAccepted($id, $entry['tree']);
            }
        }
    }

    public function testC2A132PayloadLimitCountsAllAlternatives(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'org.example.case', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'org.example.case',
                    'version' => '1',
                    'children' => [],
                    'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]]],
                    'payload' => [
                        ['format' => 'text/plain', 'value' => str_repeat('x', 4194304)],
                        ['format' => 'application/json', 'value' => str_repeat('y', 4194304)],
                    ],
                ],
            ],
        ];
        $this->assertNotNull(TreeReader::read(json_encode($tree, JSON_THROW_ON_ERROR)));
        $tree['children'][0]['payload'][1]['value'] .= 'y';
        try {
            TreeReader::read(json_encode($tree, JSON_THROW_ON_ERROR));
        } catch (CarveTreeError $error) {
            $this->assertSame(TreeErrorReason::InvalidExtension, $error->reason);
            $this->assertSame('/children/0/payload', $error->path);
            $this->assertStringStartsWith('extension-payload-bytes', $error->getMessage());

            return;
        }
        $this->fail('The combined payload was accepted');
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function supplied(): array
    {
        $out = [];
        foreach (Corpus::file('trees/nodes.json')['trees'] as $entry) {
            $out[$entry['clauses'][0] . '/' . $entry['id']] = [$entry['tree']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $tree
     */
    #[DataProvider('supplied')]
    public function testC2A017SuppliedPositiveTreeIsRead(array $tree): void
    {
        $this->assertNotNull(TreeReader::read(json_encode($tree, JSON_THROW_ON_ERROR)));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function includeTrees(): array
    {
        $out = [];
        foreach (Corpus::file('trees/examples-includes.json')['trees'] as $entry) {
            if (isset(CorpusTest::HELD[$entry['id']])) {
                continue;
            }
            $out[$entry['id']] = [$entry];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('includeTrees')]
    public function testC2N019IncludeTreeMeetsFixtureAndPositions(array $entry): void
    {
        $files = $entry['files'];
        $resolver = static function (array $request) use ($files): array {
            $text = $files[$request['path']] ?? null;

            return $text === null ? ['error' => 'not-found'] : ['text' => $text, 'id' => $request['path']];
        };
        $options = $entry['options'] ?? [];
        $includes = is_array($options['includes'] ?? null) ? $options['includes'] : [];
        $options['includes'] = $includes + ['resolver' => $resolver];
        $json = Carve::encodeTree(Carve::parse($entry['source'], Opts::of($options)));
        $tree = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
        $this->assertSame(Corpus::sorted($entry['tree']), Corpus::sorted($tree));
        $this->assertSame([], (new PositionChecker($entry['source'], $files))->failures($tree));
        $this->assertNotNull(TreeReader::read($json));
    }

    /**
     * C2-A-021, C2-A-139 to C2-A-159: the engine's tree of every source meets the schema and the position invariants.
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, string> $files
     *
     * @return void
     */
    #[DataProvider('sources')]
    public function testC2A139TreeMeetsSchemaAndPositions(string $source, array $options, array $files): void
    {
        $json = Carve::encodeTree(Carve::parse($source, Opts::of($options)));
        $schema = self::schema();
        $validator = new SchemaValidator($schema);
        $this->assertTrue($validator->valid(json_decode($json, false), $schema), implode("\n", array_slice($validator->errors, -3)));
        $tree = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
        $this->assertSame([], (new PositionChecker($source, $files))->failures($tree));
        $this->assertNotNull(TreeReader::read($json));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function positionTrees(): array
    {
        $out = [];
        foreach (Corpus::file('trees/positions.json')['trees'] as $entry) {
            $out[$entry['id']] = [$entry];
        }

        return $out;
    }

    /**
     * C2-A-145: the positioned trees of its exemptions pass the position check, and an entry with `fails` is reported.
     *
     * @param array<string, mixed> $entry
     *
     * @return void
     */
    #[DataProvider('positionTrees')]
    public function testC2A145PositionTreeIsCheckedAsTheSpecChecksIt(array $entry): void
    {
        $failures = (new PositionChecker($entry['source'], $entry['files'] ?? []))->failures($entry['tree']);
        if (isset($entry['fails'])) {
            $this->assertNotSame([], array_filter($failures, static fn (string $f): bool => str_contains($f, '(' . $entry['fails'] . ')')));
        } else {
            $this->assertSame([], $failures);
        }
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return void
     */
    #[DataProvider('refused')]
    public function testC2A018RefusedTreeIsRefused(array $entry): void
    {
        try {
            TreeReader::read(json_encode($entry['tree'], JSON_THROW_ON_ERROR));
        } catch (CarveTreeError $error) {
            // A schema refusal carries the validator's first error, `$.path: keyword`, as its detail.
            $bySchema = str_starts_with($error->getMessage(), '$');
            $this->assertSame($entry['refusedBy'] === 'schema', $bySchema, $error->getMessage());
            if ($bySchema) {
                $this->assertContains($error->reason, self::SCHEMA_REASONS, $error->getMessage());
            }

            return;
        }
        $this->fail($entry['id'] . ' is accepted');
    }

    public function testC2L023EqualPairHasEqualTrees(): void
    {
        $plain = static function (string $id): mixed {
            $example = Corpus::examples()[$id];
            $json = Carve::encodeTree(Carve::parse($example['input'], Opts::of($example['options'])));
            $tree = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
            unset($tree['srcByteLength']);

            return Corpus::sorted(Corpus::withoutPositions($tree));
        };
        $this->assertSame($plain('syntax-blocks-267'), $plain('syntax-blocks-268'));
    }

    private static function schema(): stdClass
    {
        static $schema = null;
        if (!$schema instanceof stdClass) {
            $schema = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/ast-schema.json'), false);
            assert($schema instanceof stdClass);
        }

        return $schema;
    }
}
