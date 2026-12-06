<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Test\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Shared import fixtures at the pinned spec commit. A known failure must keep failing until its cause is fixed.
 *
 * @phpstan-type JsonValue null|bool|int|float|string|array<string, JsonValue>|list<JsonValue>
 */
final class ImportFixturesTest extends TestCase
{
    /**
     * @var array<string, true>
     */
    public const KNOWN_FAIL = [
        'example-41' => true,
        'row-adapters-generic' => true,
        'row-elements-body' => true,
        'row-elements-html' => true,
        'ticket-carve-7257' => true,
        'ticket-carve-7441' => true,
        'ticket-carve-7515' => true,
        'ticket-carve-7681' => true,
        'ticket-carve-7683' => true,
        'ticket-carve-7686-table' => true,
        'ticket-carve-js-6165' => true,
        'ticket-carve-js-6191' => true,
        'ticket-carve-php-6396' => true,
        'ticket-carve-php-6495' => true,
        'ticket-carve-php-6554' => true,
        'ticket-carve-php-6562' => true,
        'ticket-carve-php-6567' => true,
    ];

    /**
     * @return array<string, array{0: array<string, JsonValue>}>
     */
    public static function cases(): array
    {
        $out = [];
        $manifest = Corpus::file('conformance/import/manifest.json');
        foreach ($manifest['formats'] as $format => $entry) {
            foreach ($entry['files'] as $file) {
                $data = Corpus::file('conformance/import/' . $file);
                foreach ($data['cases'] as $case) {
                    $out[$case['id']] = [$case];
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, JsonValue> $case
     */
    #[DataProvider('cases')]
    public function testFixture(array $case): void
    {
        $mismatches = $this->mismatches($case);
        if (isset(self::KNOWN_FAIL[$case['id']])) {
            $this->assertNotSame([], $mismatches, $case['id'] . ' passes now: remove its expected failure');

            return;
        }
        $this->assertSame([], $mismatches, $case['id'] . ': ' . json_encode($mismatches));
    }

    public function testKnownFailuresBelongToThePinnedManifest(): void
    {
        $manifest = Corpus::file('conformance/import/manifest.json');
        $baseline = [];
        foreach ($manifest['formats'] as $entry) {
            $baseline = [...$baseline, ...$entry['expectedFails']['php']];
        }
        $this->assertSame([], array_diff(array_keys(self::KNOWN_FAIL), $baseline));
        $this->assertSame([], array_diff(array_keys(self::KNOWN_FAIL), array_keys(self::cases())));
    }

    /**
     * @param array<string, JsonValue> $case
     *
     * @return array<string>
     */
    private function mismatches(array $case): array
    {
        if ($case['format'] !== 'html') {
            return ['unsupported fixture format: ' . $case['format']];
        }
        $expected = $case['expected'];
        try {
            $result = HtmlImporter::import($case['input'], $case['options']);
        } catch (Throwable $error) {
            return $this->refusalMismatches($expected, $error);
        }
        if (isset($expected['refusal'])) {
            return ['expected refusal ' . $expected['refusal']];
        }
        $out = [];
        $tree = Corpus::withoutPositions($result->document);
        foreach (['srcByteLength', 'extensions', 'data'] as $field) {
            if (!array_key_exists($field, $expected['tree'])) {
                unset($tree[$field]);
            }
        }
        if (Corpus::sorted($expected['tree']) !== Corpus::sorted($tree)) {
            $out[] = 'tree differs: got ' . json_encode($tree);
        }
        if (isset($expected['carve']) && $expected['carve'] !== $result->source) {
            $out[] = 'carve differs: got ' . json_encode($result->source);
        }

        return [...$out, ...$this->lossMismatches($expected, $result->diagnostics)];
    }

    /**
     * @param array<string, JsonValue> $expected
     * @param \Throwable $error
     *
     * @return array<string>
     */
    private function refusalMismatches(array $expected, Throwable $error): array
    {
        $classes = [
            'import-input-invalid' => ImportInputError::class,
            'import-limit' => ImportLimitError::class,
            'option-invalid' => OptionError::class,
        ];
        $class = $classes[$expected['refusal'] ?? ''] ?? null;
        if ($class !== null && $error instanceof $class) {
            return [];
        }

        return ['threw ' . $error::class . ': ' . $error->getMessage()];
    }

    /**
     * @param array<string, JsonValue> $expected
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $actual
     *
     * @return array<string>
     */
    private function lossMismatches(array $expected, array $actual): array
    {
        $used = [];
        $out = [];
        foreach ($expected['losses'] as $loss) {
            $found = false;
            foreach ($actual as $index => $diagnostic) {
                if (!isset($used[$index]) && $this->lossMatches($loss, $diagnostic)) {
                    $used[$index] = true;
                    $found = true;

                    break;
                }
            }
            if (!$found) {
                $out[] = 'missing loss ' . json_encode($loss);
            }
        }
        if (($expected['lossesComplete'] ?? false) && count($used) !== count($actual)) {
            $out[] = 'extra losses: ' . json_encode(array_map(static fn (Diagnostic $d): array => $d->toArray(), $actual));
        }

        return $out;
    }

    /**
     * @param array{code: string, path?: string, range?: array{startOffset: int, endOffset: int}} $loss
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $diagnostic
     */
    private function lossMatches(array $loss, Diagnostic $diagnostic): bool
    {
        if ($loss['code'] !== $diagnostic->code) {
            return false;
        }
        if (isset($loss['path']) && $loss['path'] !== $diagnostic->path) {
            return false;
        }

        return !isset($loss['range']) || $loss['range'] === [
            'startOffset' => $diagnostic->startOffset,
            'endOffset' => $diagnostic->endOffset,
        ];
    }
}
