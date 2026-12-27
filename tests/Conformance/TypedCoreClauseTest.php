<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Json\AnnotationRangesReader;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use MarkupCarve\Carve\Test\Support\ClauseHost;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TypedCoreClauseTest extends TestCase
{
    /**
     * Cases of a ruling this engine has not implemented yet; the run fails as soon as one passes.
     *
     * @var array<string, string>
     */
    private const KNOWN_FAIL = [
        'CC-1233' => 'carve#8878: a panel takes the attributes of its tab, stated after the pinned spec',
        'CC-3341' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3342' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3343' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3344' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3345' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3346' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3347' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3348' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3349' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3350' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3351' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3352' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3353' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3354' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3355' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3356' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3357' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3571' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-3572' => 'carve-php#6886: extension renderer output checks of carve#7839 (C2-X-083 to C2-X-086)',
        'CC-9087' => 'carve#8723, carve#8743: images behind notes and delimiters that stay open',
        'CC-9088' => 'carve#8723, carve#8743: images behind notes and delimiters that stay open',
        'CC-9089' => 'carve#8723, carve#8743: images behind notes and delimiters that stay open',
    ];

    /**
     * The files of the running case, for the positions of an entry in an included file.
     *
     * @var array<string, mixed>
     */
    private array $files = [];

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            if (in_array($case['kind'] ?? null, ['parse', 'render', 'tree'], true)) {
                $out[$case['clauses'][0] . '/' . $case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testC2TypedCoreClause(array $case): void
    {
        $owner = self::KNOWN_FAIL[$case['id']] ?? null;
        if ($owner !== null) {
            try {
                $this->check($case);
            } catch (AssertionFailedError|CarveOptionError) {
                $this->addToAssertionCount(1);

                return;
            }
            self::fail($case['id'] . ' passes now: remove it from KNOWN_FAIL (' . $owner . ')');
        }
        $this->check($case);
    }

    /**
     * @param array<string, mixed> $case
     */
    private function check(array $case): void
    {
        SnippetExpander::$testLimits = $case['host']['limits'] ?? null;
        try {
            $this->checkCase($case);
        } finally {
            SnippetExpander::$testLimits = null;
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function checkCase(array $case): void
    {
        $expected = $case['expected'];
        if ($case['kind'] === 'tree') {
            $this->tree($case, $expected);

            return;
        }
        $source = $case['input'] ?? hex2bin(str_replace(' ', '', $case['inputBytes'] ?? ''));
        $options = Corpus::caseOptions($case);
        if (isset($expected['refusal'])) {
            $this->expectException(Throwable::class);
            if ($case['kind'] === 'parse') {
                Carve::parse($source, Opts::of($options));
            } elseif (isset($case['tree'])) {
                $node = TreeReader::read(json_encode($case['tree'], JSON_THROW_ON_ERROR), $options);
                HtmlRenderer::render($node, Options::from($options));
            } else {
                Carve::render($source, ...Opts::render($options));
            }

            return;
        }
        if (isset($expected['children'])) {
            $json = Carve::encodeTree(Carve::parse($source, Opts::of(Corpus::parseOptions($options))));
            $actual = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
            if (in_array('C2-N-081', $case['clauses'], true)) {
                self::assertTrue(TreeEquality::equal($expected['children'], $actual['children']));
            } else {
                $children = self::compared($expected['children'], $actual['children']);
                self::assertSame(Corpus::sorted($expected['children']), Corpus::sorted($children));
            }
        }
        if (isset($expected['html'])) {
            if (isset($case['host']['documentTransforms'])) {
                $result = Carve::renderWithDocumentTransforms(
                    Opts::doc($case['tree'] ?? $source),
                    ClauseHost::documentTransforms($case),
                    ...Opts::render($options),
                );
                self::assertSame($expected['html'], $result->html);
            } elseif (isset($case['tree'])) {
                $node = TreeReader::read(json_encode($case['tree'], JSON_THROW_ON_ERROR), $options);
                self::assertSame($expected['html'], HtmlRenderer::render($node, Options::from($options)));
            } else {
                self::assertSame($expected['html'], Carve::renderWithDiagnostics($source, ...Opts::render($options))->html);
            }
        }
        if (isset($expected['diagnostics']) || isset($expected['notReported'])) {
            $this->files = $case['files'] ?? [];
            $this->diagnostics($source, $expected, self::actualDiagnostics($case, $source, $options));
        }
    }

    /**
     * An expectation with positions (CC-2505) checks them; the rest compare without.
     *
     * @param mixed $expected
     * @param mixed $actual
     *
     * @return mixed
     */
    private static function compared(mixed $expected, mixed $actual): mixed
    {
        return Corpus::hasPositions($expected) ? Corpus::positionsAsExpected($expected, $actual) : Corpus::withoutPositions($actual);
    }

    /**
     * @param array<string, mixed> $case
     * @param string|null $source
     * @param array<string, mixed> $options
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function actualDiagnostics(array $case, ?string $source, array $options): array
    {
        if (isset($case['host']['documentTransforms'])) {
            $result = Carve::renderWithDocumentTransforms(
                Opts::doc($case['tree'] ?? $source),
                ClauseHost::documentTransforms($case),
                ...Opts::render($options),
            );

            return $result->diagnostics;
        }
        if (!isset($case['tree'])) {
            return $case['kind'] === 'parse'
                ? Carve::parseWithDiagnostics($source, Opts::of($options))->diagnostics
                : Carve::renderWithDiagnostics($source, ...Opts::render($options))->diagnostics;
        }
        $node = TreeReader::read(json_encode($case['tree'], JSON_THROW_ON_ERROR), $options);
        [, $log] = HtmlRenderer::renderWithLog($node, Options::from($options));
        $losses = new Findings();
        foreach ($log->entries as $entry) {
            $losses->add($entry['code'], $entry['node']);
        }
        $paths = $losses->finish($node);

        return array_map(
            static fn (array $entry, Diagnostic $path): Diagnostic => new Diagnostic(
                new RecordCode(
                    $entry['code'],
                ),
                Severity::from($entry['severity']),
                Channel::from($entry['channel']),
                $entry['message'],
                $path->path . (isset($entry['field']) ? '/' . $entry['field'] : ''),
            ),
            $log->entries,
            $paths,
        );
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $expected
     */
    private function tree(array $case, array $expected): void
    {
        $json = $case['json'] ?? json_encode($case['tree'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $options = Corpus::caseOptions($case);
        if (array_key_exists('annotations', $case)) {
            $options['annotations'] = $case['annotations'];
        }
        if (isset($expected['refusal'])) {
            // The typed reader also applies the rules of the registered extensions (C2-X-038).
            try {
                $ranges = isset($options['annotations'])
                    ? (new AnnotationRangesReader())->fromJson((string)json_encode($options['annotations'])) : null;
                Carve::decodeTree($json, Opts::of(array_diff_key($options, ['annotations' => true])), $ranges);
            } catch (CarveTreeError $error) {
                $path = $expected['refusal']['path'] ?? null;
                $same = $path === '' ? $error->path === '' : str_starts_with($error->path, $path ?? '');
                self::assertTrue($same, 'refused at ' . $error->path);
                self::assertSame($expected['refusal']['reason'] ?? $error->reason->value, $error->reason->value);

                return;
            }
            self::fail('the reader accepts the tree');
        }
        $tree = TreeReader::read($json, $options);
        self::assertNotNull($tree);
        if (isset($expected['tree'])) {
            $actual = json_decode(TreeEncoder::json($tree, null), true, 4096, JSON_THROW_ON_ERROR);
            self::assertSame(Corpus::sorted($expected['tree']), Corpus::sorted($actual));
        }
    }

    /**
     * @param string|null $source
     * @param array<string, mixed> $expected
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $actual
     */
    private function diagnostics(?string $source, array $expected, array $actual): void
    {
        $codes = array_map(static fn (Diagnostic $d): string => $d->code->value, $actual);
        foreach ($expected['notReported'] ?? [] as $code) {
            self::assertNotContains($code, $codes);
        }
        foreach ($expected['diagnostics'] ?? [] as $item) {
            if (is_string($item)) {
                self::assertContains($item, $codes);

                continue;
            }
            $match = array_filter($actual, static fn (Diagnostic $d): bool => $d->code->value === $item['code']);
            self::assertNotEmpty($match, $item['code']);
            $found = false;
            foreach ($match as $entry) {
                if ($this->diagnosticMatches($source, $item, $entry)) {
                    $found = true;

                    break;
                }
            }
            self::assertTrue($found, $item['code'] . ' at the stated location and channel');
        }
        // An empty list states that the call reports nothing (CC-1069, CC-1100).
        if (($expected['diagnosticsComplete'] ?? false) || ($expected['diagnostics'] ?? null) === []) {
            self::assertCount(count($expected['diagnostics']), $actual);
        }
    }

    /**
     * @param string|null $source
     * @param array<string, mixed> $item
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     */
    private function diagnosticMatches(?string $source, array $item, Diagnostic $entry): bool
    {
        if (isset($item['severity']) && $item['severity'] !== $entry->severity->value) {
            return false;
        }
        if (isset($item['channel']) && $item['channel'] !== $entry->channel->value) {
            return false;
        }
        if (isset($item['path']) && $item['path'] !== $entry->path) {
            return false;
        }
        if (isset($item['file']) && $item['file'] !== $entry->file) {
            return false;
        }
        if (
            isset($item['range']) && $item['range'] !== [
                'startOffset' => $entry->range?->startOffset,
                'endOffset' => $entry->range?->endOffset,
            ]
        ) {
            return false;
        }
        if (isset($item['messageWhen']) && !self::messageMatchesVariant($item['messageWhen'], $entry)) {
            return false;
        }
        if ($entry->file !== null && is_string($this->files[$entry->file]['text'] ?? null)) {
            $source = $this->files[$entry->file]['text'];
        }
        if (
            isset($item['line'], $item['column']) && ($entry->range === null
            || self::sourcePosition($source ?? '', $entry->range->startOffset) !== [$item['line'], $item['column']])
        ) {
            return false;
        }
        if (
            isset($item['endLine'], $item['endColumn']) && ($entry->range === null
            || self::sourcePosition($source ?? '', $entry->range->endOffset) !== [$item['endLine'], $item['endColumn']])
        ) {
            return false;
        }

        return true;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function sourcePosition(string $source, int $offset): array
    {
        $prefix = substr($source, 0, $offset);
        $line = substr_count($prefix, "\n") + 1;
        $last = strrpos($prefix, "\n");
        $column = mb_strlen(substr($prefix, $last === false ? 0 : $last + 1)) + 1;

        return [$line, $column];
    }

    private static function messageMatchesVariant(string $when, Diagnostic $entry): bool
    {
        foreach (Tables::MESSAGES[$entry->code->value] ?? [] as $variant) {
            if (!is_array($variant) || ($variant['when'] ?? null) !== $when) {
                continue;
            }
            $parts = preg_split('/\$\{[^}]+\}/', $variant['text']) ?: [];
            $pattern = implode('.*?', array_map(static fn (string $part): string => preg_quote($part, '~'), $parts));

            return preg_match('~^' . $pattern . '$~su', $entry->message) === 1;
        }

        return false;
    }
}
