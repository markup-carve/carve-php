<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\RenderError;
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
        'test-html-027800ddc6' => true,
        'test-html-053e004a45' => true,
        'test-html-0a8c4cdbd9' => true,
        'test-html-0ca7146bee' => true,
        'test-html-0cad2bf203' => true,
        'test-html-1552df2c8c' => true,
        'test-html-1722ca90ea' => true,
        'test-html-1b36449aa2' => true,
        'test-html-1c703b8b0b' => true,
        'test-html-252f2b78d9' => true,
        'test-html-2a20950088' => true,
        'test-html-3fa0c7a9e3' => true,
        'test-html-671e0b23b4' => true,
        'test-html-717ca194f9' => true,
        'test-html-7937729430' => true,
        'test-html-7e9115347b' => true,
        'test-html-821e1d5b73' => true,
        'test-html-854fe66848' => true,
        'test-html-953a9c86e4' => true,
        'test-html-9c3c1f2148' => true,
        'test-html-b1db8373a8' => true,
        'test-html-b5639e41ad' => true,
        'test-html-b588523fd0' => true,
        'test-html-b925aab139' => true,
        'test-html-cd6add6fb3' => true,
        'test-html-d12f238998' => true,
        'test-html-e58f57c33c' => true,
        'test-html-eb132fee18' => true,
        'test-html-eda1b1fcda' => true,
        'test-html-ee6556c782' => true,
        'test-html-f123b3178e' => true,
        'test-html-f2964cf569' => true,
        'test-html-f92248b601' => true,
        'test-html-f9a0402bef' => true,
        'test-html-fdba892687' => true,
        'ticket-carve-7257' => true,
        'ticket-carve-7681' => true,
        'ticket-carve-7683' => true,
        'ticket-carve-php-6396' => true,
    ];

    /**
     * Cases whose malformed input only the HTML5 parser (`Dom\HTMLDocument`, PHP 8.4) recovers as the fixture expects.
     *
     * @var array<string, true>
     */
    public const HTML5_PARSER = [
        'test-html-23a2a755e6' => true,
        'test-html-25b0fcc313' => true,
        'test-html-3fca90befe' => true,
        'test-html-47661dcf7e' => true,
        'test-html-5e38168e5e' => true,
        'test-html-706b38c8da' => true,
        'test-html-7fc282e811' => true,
        'test-html-8d92c11bd8' => true,
        'test-html-9b4a1199cd' => true,
        'test-html-a79a33640f' => true,
        'test-html-ce2afc9af9' => true,
    ];

    /**
     * Known failures that exhaust memory, so they cannot run in the suite.
     *
     * @var array<string, string>
     */
    public const CRASHES = [
        'test-html-7624cd3f70' => 'carve-php#6687',
    ];

    /**
     * @return array<string, array{0: array<string, JsonValue>}>
     */
    public static function cases(): array
    {
        $out = [];
        $manifest = Corpus::file('conformance/import/manifest.json');
        foreach ($manifest['formats'] as $format => $entry) {
            // The Djot, GFM, CommonMark and BBCode runners land separately (conformance/import/README.md).
            if ($format !== 'html') {
                continue;
            }
            foreach ($entry['files'] as $file) {
                $data = Corpus::file('conformance/import/' . $file);
                foreach ($data['cases'] as $case) {
                    if (isset(self::CRASHES[$case['id']])) {
                        continue;
                    }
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
        if (isset(self::HTML5_PARSER[$case['id']]) && !HtmlParser::html5()) {
            $this->markTestSkipped('the libxml parser recovers this input differently');
        }
        $mismatches = $this->mismatches($case);
        $html5Only = in_array($case['id'], ['ticket-carve-7681', 'ticket-carve-7683'], true);
        if (isset(self::KNOWN_FAIL[$case['id']]) && (!$html5Only || !HtmlParser::html5())) {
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
            $result = HtmlImporter::refuseStrictLosses(HtmlImporter::import($case['input'], $case['options']), $case['options']);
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
            'render-loss' => RenderError::class,
        ];
        $class = $classes[$expected['refusal'] ?? ''] ?? null;
        if ($class !== null && $error instanceof $class) {
            return $error instanceof RenderError && isset($expected['losses'])
                ? $this->lossMismatches($expected, $error->diagnostics)
                : [];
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
