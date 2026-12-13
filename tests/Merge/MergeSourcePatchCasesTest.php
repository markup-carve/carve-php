<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Merge;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Merge\MergeStatus;
use MarkupCarve\Carve\SourcePatch\CarveSourcePatchError;
use MarkupCarve\Carve\SourcePatch\SourceEdit;
use MarkupCarve\Carve\SourcePatch\SourcePatch;
use MarkupCarve\Carve\SourcePatch\SourcePatchStatus;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The staged C2-T-063 to C2-T-069 clause cases of `merge-source-patch.json` that carry concrete inputs.
 */
final class MergeSourcePatchCasesTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    private static function cases(string $kind): array
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/merge-source-patch.json'), true);
        self::assertIsArray($data);
        $out = [];
        foreach ($data['cases'] as $case) {
            if ($case['kind'] === $kind) {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    private static function snapshot(string $source): SourceSnapshot
    {
        $parsed = Carve::parseWithLayout($source);

        return new SourceSnapshot($source, $parsed->tree, $parsed->layout);
    }

    private static function same(Document $a, Document $b): bool
    {
        return TreeEquality::equal(json_decode(Carve::encodeTree($a), true), json_decode(Carve::encodeTree($b), true));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function mergeCases(): array
    {
        return array_filter(self::cases('mergeTree'), static fn (array $row): bool => isset($row[0]['input']));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('mergeCases')]
    public function testMergeTree(array $case): void
    {
        $input = $case['input'];
        $result = Carve::mergeTree(Carve::parse($input['base']), Carve::parse($input['ours']), Carve::parse($input['theirs']));
        if (isset($case['expectedSource'])) {
            $this->assertSame(MergeStatus::Merged, $result->status);
            $this->assertNotNull($result->tree);
            $this->assertTrue(self::same($result->tree, Carve::parse($case['expectedSource'])));
            $this->assertStringNotContainsString('"pos"', Carve::encodeTree($result->tree));

            return;
        }
        $this->assertSame(MergeStatus::Conflicted, $result->status);
        $this->assertNull($result->tree);
        $this->assertSame($case['expectedConflict']['reason'], $result->conflicts[0]->reason->value);
        $this->assertSame($case['expectedConflict']['path'], $result->conflicts[0]->path);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function createCases(): array
    {
        return array_filter(self::cases('createSourcePatch'), static fn (array $row): bool => isset($row[0]['expectedEditCount']));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('createCases')]
    public function testCreateSourcePatch(array $case): void
    {
        $source = $case['source'];
        $target = Carve::parse($case['targetSource']);
        $result = Carve::createSourcePatch(self::snapshot($source), $target);
        $this->assertSame(SourcePatchStatus::Ready, $result->status);
        $this->assertNotNull($result->patch);
        $this->assertCount($case['expectedEditCount'], $result->patch->edits);
        $this->assertTrue(self::same(Carve::parse(Carve::applySourcePatch($source, $result->patch)), $target));
    }

    /**
     * CC-3192: a host identity on an unchanged block is carried into the readback and kept in the fingerprint.
     */
    public function testCreateSourcePatchCarriesSnapshotIdentity(): void
    {
        $source = "a\n\nb\n";
        $parsed = Carve::parseWithLayout($source);
        $json = json_decode(Carve::encodeTree($parsed->tree));
        $json->children[1]->id = 'p-1';
        $tree = Carve::decodeTree((string)json_encode($json));
        $target = json_decode(Carve::encodeTree(Carve::parse("A\n\nb\n")));
        $target->children[1]->id = $json->children[1]->id;
        $removePositions = static function (mixed $value) use (&$removePositions): mixed {
            if (is_array($value)) {
                return array_map($removePositions, $value);
            }
            if (!$value instanceof stdClass) {
                return $value;
            }
            unset($value->pos, $value->srcByteLength);
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = $removePositions($item);
            }

            return $value;
        };
        $targetTree = Carve::decodeTree((string)json_encode($removePositions($target)));
        $result = Carve::createSourcePatch(new SourceSnapshot($source, $tree, $parsed->layout), $targetTree);
        $this->assertSame(SourcePatchStatus::Ready, $result->status);
        $this->assertNotNull($result->patch);
        $this->assertSame(Carve::treeFingerprint($targetTree), $result->patch->targetTreeFingerprint);
        $this->assertSame("A\n\nb\n", Carve::applySourcePatch($source, $result->patch));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function applyCases(): array
    {
        return array_filter(self::cases('applySourcePatch'), static fn (array $row): bool => isset($row[0]['edits']));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('applyCases')]
    public function testApplySourcePatch(array $case): void
    {
        $bytes = static fn (string $hex): string => (string)hex2bin(str_replace(' ', '', $hex));
        $input = isset($case['inputBytes']) ? $bytes($case['inputBytes']) : $case['source'];
        $patch = new SourcePatch(
            $case['version'] ?? 2,
            $case['sourceFingerprint'],
            $case['sourceBytes'],
            Carve::sourceFingerprint('fixture target'),
            array_map(
                static fn (array $e): SourceEdit => new SourceEdit($e['startOffset'], $e['endOffset'], $e['replacement']),
                $case['edits'],
            ),
        );
        if (isset($case['expectedError'])) {
            try {
                Carve::applySourcePatch($input, $patch);
                $this->fail('expected refusal');
            } catch (CarveSourcePatchError $e) {
                $this->assertSame($case['expectedError']['path'], $e->path);
            }

            return;
        }
        $expected = isset($case['expectedBytes']) ? $bytes($case['expectedBytes']) : $case['expectedSource'];
        $this->assertSame($expected, Carve::applySourcePatch($input, $patch));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function formatCases(): array
    {
        return array_filter(self::cases('formatSourcePatch'), static fn (array $row): bool => isset($row[0]['source']));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('formatCases')]
    public function testFormatSourcePatch(array $case): void
    {
        $options = $case['options'] ?? [];
        $result = Carve::formatSourcePatch($case['source'], Opts::of($options));
        $this->assertSame(SourcePatchStatus::Ready, $result->status);
        $this->assertNotNull($result->patch);
        if (isset($case['expectedEditCount'])) {
            $this->assertCount($case['expectedEditCount'], $result->patch->edits);
        }
        $expected = $case['expectedSource'] ?? Carve::format($case['source'], Opts::of($options));
        $this->assertSame($expected, Carve::applySourcePatch($case['source'], $result->patch));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function commandCases(): array
    {
        return array_filter(self::cases('carve merge'), static fn (array $row): bool => isset($row[0]['args']));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('commandCases')]
    public function testMergeCommand(array $case): void
    {
        $dir = sys_get_temp_dir() . '/carve-merge-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $cwd = (string)getcwd();
        foreach ($case['files'] ?? [] as $name => $content) {
            file_put_contents($dir . '/' . $name, $content);
        }
        chdir($dir);
        try {
            [$status, $stdout, $stderr] = self::call($case['args']);
        } finally {
            chdir($cwd);
            foreach (array_keys($case['files'] ?? []) as $name) {
                unlink($dir . '/' . $name);
            }
            rmdir($dir);
        }
        $this->assertSame($case['expectedStatus'], $status);
        if (array_key_exists('expectedStdout', $case)) {
            $this->assertSame($case['expectedStdout'], $stdout);
        }
        if (isset($case['expectedStderrCategory'])) {
            $this->assertStringStartsWith('carve[' . $case['expectedStderrCategory'] . ']:', $stderr);
        }
        if (array_key_exists('expectedStderr', $case)) {
            $this->assertSame($case['expectedStderr'], $stderr);
        }
        if (isset($case['expectedStdoutPrefix'])) {
            $this->assertStringStartsWith($case['expectedStdoutPrefix'], $stdout);
        }
        if (isset($case['expectedReadbackSource'])) {
            $this->assertTrue(TreeEquality::equal(
                json_decode(Carve::encodeTree(Carve::parse($case['expectedReadbackSource'])), true),
                json_decode(Carve::encodeTree(Carve::parse($stdout)), true),
            ));
        }
        if (in_array('--json', $case['args'], true) && $status !== 2) {
            $this->assertStringEndsWith("}\n", $stdout);
            $result = json_decode($stdout, true);
            $this->assertIsArray($result);
            $this->assertSame($status === 0 ? 'merged' : 'conflicted', $result['status']);
            $this->assertSame($status === 0, $result['tree'] !== null);
        }
    }

    /**
     * C2-T-065 `--keep-layout` (carve#7676): OURS byte for byte when the merge leaves its tree alone, and the canonical
     * output with one stderr line when no source patch exists.
     */
    public function testKeepLayoutKeepsOursAndFallsBackWithOneLine(): void
    {
        $dir = sys_get_temp_dir() . '/carve-merge-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $files = [
            'b.crv' => "|= A |\n|  x  |\n\na\n",
            'o.crv' => "|= A |\n|  x  |\n\nb\r\n",
            'h.crv' => "# H\n\n> q\n\na\n",
            't.crv' => "---\n\n> q\n\na\n",
        ];
        foreach ($files as $name => $content) {
            file_put_contents($dir . '/' . $name, $content);
        }
        try {
            $kept = self::call(['merge', '--keep-layout', $dir . '/b.crv', $dir . '/o.crv', $dir . '/b.crv']);
            $plain = self::call(['merge', $dir . '/h.crv', $dir . '/h.crv', $dir . '/t.crv']);
            $fallback = self::call(['merge', '--keep-layout', $dir . '/h.crv', $dir . '/h.crv', $dir . '/t.crv']);
        } finally {
            foreach (array_keys($files) as $name) {
                unlink($dir . '/' . $name);
            }
            rmdir($dir);
        }
        $this->assertSame([0, $files['o.crv'], ''], $kept);
        $this->assertSame([0, $plain[1]], [$fallback[0], $fallback[1]]);
        $this->assertMatchesRegularExpression('/^carve: merge --keep-layout wrote canonical output[^\n]*\n$/', $fallback[2]);
    }

    public function testVersionWinsOverTheMergeCommand(): void
    {
        [$status, $stdout] = self::call(['merge', '--version']);
        $this->assertSame(0, $status);
        $this->assertStringStartsWith('carve-php ', $stdout);
    }

    public function testAFileNamedMergeRendersUnlessThreeOperandsFollow(): void
    {
        $dir = sys_get_temp_dir() . '/carve-merge-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $cwd = (string)getcwd();
        file_put_contents($dir . '/merge', "a\n");
        chdir($dir);
        try {
            [$rendered, $html] = self::call(['merge']);
            [$merged, $source] = self::call(['merge', 'merge', 'merge', 'merge']);
        } finally {
            chdir($cwd);
            unlink($dir . '/merge');
            rmdir($dir);
        }
        $this->assertSame([0, "<p>a</p>\n"], [$rendered, $html]);
        $this->assertSame([0, "a\n"], [$merged, $source]);
    }

    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private static function call(array $args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
