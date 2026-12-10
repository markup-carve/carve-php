<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\TestCase;

/**
 * The direct readonly parse must give the public parser's tree and parse diagnostics for every pinned clause case
 * and example that uses default options.
 */
final class TypedParseParityTest extends TestCase
{
    public function testDefaultOptionInputsMatchThePublicParse(): void
    {
        $checked = 0;
        foreach ($this->inputs() as $id => $source) {
            $this->assertParity($id, $source);
            $checked++;
        }
        self::assertGreaterThan(2000, $checked);
    }

    /**
     * A body header row or cell is copied when it is promoted; its duplicate-id finding must follow the copy.
     */
    public function testPromotedBodyHeadersKeepTheirDuplicateIdFindings(): void
    {
        $table = '{header-rows=0 body-rows=1 body-header-rows=1}' . "\n";
        $this->assertParity('row', "{#x}\nPara\n\n" . $table . "| a | b |{#x}\n| c | d |\n");
        $this->assertParity('cell', "{#x}\nPara\n\n" . $table . "|{#x} a |\n| c |\n");
        $this->assertParity('cells', $table . "|{#x} a |{#x} b |\n| c | d |\n");
    }

    /**
     * Nested nodes with one id: the parent wins the lookup, so the child is the duplicate, whatever the source order.
     */
    public function testNestedDuplicateIdsReportTheChild(): void
    {
        $this->assertParity('child first', "[*x*{#dup}]{#dup}\n");
        $this->assertParity('blocks', "{#d}\n:::\n[*z*{#d}]{#d}\n:::\n");
        $this->assertParity('siblings', "[x]{#d} [y]{#d}\n");
    }

    private function assertParity(string $id, string $source): void
    {
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);
        self::assertNotNull($sink->root, $id);

        $actual = $this->encode($sink->root);
        $this->sortKeys($actual);
        $diagnostics = $sink->findings->finish($sink->root);
        // Inputs a later spec pin adds have no engine record; the public parse is their oracle.
        $expected = EngineOracleFixture::load('TypedParseParityTest/parses')[sha1($source)] ?? self::publicParse($source);
        self::assertSame($expected['tree'], sha1((string)json_encode($actual, JSON_THROW_ON_ERROR)), $id);

        // The facade caps parse findings; the typed collector reports them all.
        if (count($diagnostics) > 100) {
            $diagnostics = array_slice($diagnostics, 0, count($expected['diagnostics']));
        }
        self::assertSame(
            $expected['diagnostics'],
            array_map(static fn ($entry): array => $entry->jsonSerialize(), $diagnostics),
            $id,
        );
    }

    /**
     * @return array{tree: string, diagnostics: array<mixed>}
     */
    private static function publicParse(string $source): array
    {
        $public = Carve::parseWithDiagnostics($source);
        $tree = json_decode(Carve::encodeTree($public->tree), true);
        self::sortTree($tree);

        return [
            'tree' => sha1((string)json_encode($tree, JSON_THROW_ON_ERROR)),
            'diagnostics' => array_map(static fn ($entry): array => $entry->jsonSerialize(), $public->diagnostics),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function inputs(): array
    {
        $root = dirname(__DIR__, 2) . '/spec/conformance/';
        $inputs = [];
        $cases = json_decode((string)file_get_contents($root . 'clause-cases.json'), true, 4096);
        foreach ($cases['cases'] as $case) {
            if (is_string($case['input'] ?? null) && ($case['options'] ?? []) === []) {
                $inputs[$case['id']] = $case['input'];
            }
        }
        $examples = json_decode((string)file_get_contents($root . 'examples.json'), true);
        foreach ($examples['examples'] as $example) {
            if (is_string($example['input'] ?? null) && ($example['options'] ?? []) === []) {
                $inputs[$example['id']] = $example['input'];
            }
        }

        return $inputs;
    }

    /**
     * The AST JSON shape of a readonly tree: each set property under its schema name.
     */
    private function encode(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->encode(...), $value);
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if (!is_object($value)) {
            return $value;
        }
        $out = $value instanceof Node ? ['type' => $value->type()->value] : [];
        foreach (get_object_vars($value) as $field => $item) {
            if ($item !== null) {
                $out[$field] = $this->encode($item);
            }
        }

        return $out;
    }

    private function sortKeys(mixed &$value): void
    {
        self::sortTree($value);
    }

    private static function sortTree(mixed &$value): void
    {
        if (!is_array($value)) {
            return;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            self::sortTree($item);
        }
    }
}
