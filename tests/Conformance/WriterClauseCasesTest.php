<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use BackedEnum;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Layout\CarveLayoutError;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutReader;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenSource;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Every `format` and `write` clause case of the pinned spec (conformance/README.md, "Diagnostics", "Layout and writing").
 */
final class WriterClauseCasesTest extends TestCase
{
    /**
     * Cases that fail at the pin, by id, with the ticket or lane that owns the fix. A listed case that passes fails
     * the run, so remove it with the fix. An id above the pin's last case waits for the pin move that brings it.
     *
     * @var array<string, string>
     */
    private const KNOWN_FAIL = [
        'CC-8692' => 'carve-php#7806: the key of a collapsed image behind an open note is lost before a lost CR',
        'CC-9340' => 'carve#8736: the span behind a lost blank at the start of a heading keeps too few escapes',
        'CC-9341' => 'carve#8736: the span behind a lost blank at the start of a line of a term keeps too few escapes',
        'CC-9345' => 'carve#8736: a no-break space at the end of a cell is written as an escape',
        'CC-9389' => 'carve-php#7806: a link beside a cell that a code span takes in is reported instead of the columns',
        'CC-9390' => 'carve#8736: a lost comment in a span also reports the span',
        'CC-9392' => 'carve#8736: a lost comment in the emphasis of a caption also reports the emphasis',
        'CC-9433' => 'carve#8736: a lost soft break with attributes in a caption is reported twice',
        'CC-9502' => 'carve#8736: a lost soft break at the start of a paragraph leaves a blank line',
        'CC-9530' => 'carve-php#7806: a reference without a definition stays live in front of a link after a loss',
        'CC-9539' => 'carve#8736: a lost empty text between soft breaks is reported at its value',
        'CC-9545' => 'carve-php#7806: a strong around a blank line takes a backslash in front of its first asterisk',
    ];

    /**
     * Cases whose complete record gains the entry of C2-W-167, a clause that the pin does not hold yet. The pin move that
     * brings the entry fails these cases, so empty the list with it.
     *
     * @var list<string>
     */
    private const LOST_EXTENSION_LIST = ['CC-8780', 'CC-8782'];

    /**
     * @var array<string>
     */
    private const DIAGNOSTIC_FIELDS = [
        'code', 'severity', 'channel', 'path', 'file', 'line', 'column', 'endLine', 'endColumn', 'range',
    ];

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $id => $case) {
            if (in_array($case['kind'] ?? null, ['format', 'write'], true)) {
                $out[$id] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     *
     * @return void
     */
    #[DataProvider('cases')]
    public function testClauseCase(array $case): void
    {
        if (in_array($case['id'], self::LOST_EXTENSION_LIST, true)) {
            array_unshift($case['expected']['diagnostics'], ['code' => 'field-unspellable', 'path' => '/extensions']);
        }
        $mismatches = self::mismatches($case);
        $owner = self::KNOWN_FAIL[$case['id']] ?? null;
        if ($owner === null) {
            $this->assertSame([], $mismatches, $case['id'] . ': ' . $case['summary']);

            return;
        }
        $this->assertNotSame([], $mismatches, $case['id'] . ' passes now: remove it from KNOWN_FAIL (' . $owner . ')');
    }

    public function testKnownFailListNamesCasesOfThePin(): void
    {
        $cases = Corpus::clauseCases();
        $this->assertNotSame([], self::cases());
        $last = max(array_map(static fn (string $id): int => (int)substr($id, 3), array_keys($cases)));
        foreach (self::KNOWN_FAIL as $id => $owner) {
            $this->assertNotSame('', trim($owner), $id . ' names no owner');
            if (isset($cases[$id])) {
                $this->assertContains($cases[$id]['kind'] ?? null, ['format', 'write'], $id);

                continue;
            }
            $this->assertGreaterThan($last, (int)substr($id, 3), $id . ' is not a case of the pin');
        }
    }

    /**
     * @param array<string, mixed> $case
     *
     * @return array<string> What differs from `expected`; empty when the case holds.
     */
    public static function mismatches(array $case): array
    {
        $expected = $case['expected'];
        $options = $case['options'] ?? [];
        try {
            $result = $case['kind'] === 'format'
                ? Carve::formatWithDiagnostics($case['input'], Opts::of($options))
                : Carve::writeWithDiagnostics(Opts::doc($case['tree']), Opts::of($options), self::layout($case));
        } catch (Throwable $error) {
            if (!isset($expected['refusal'])) {
                return ['threw ' . $error::class . ': ' . $error->getMessage()];
            }

            return self::refusalMismatches($expected['refusal'], $error);
        }
        if (isset($expected['refusal'])) {
            if ($case['kind'] !== 'write') {
                return ['no refusal'];
            }
            // A `write` refusal is a throw of `write`; `writeWithDiagnostics` reports the same losses instead.
            try {
                Carve::write(Opts::doc($case['tree']), Opts::of($options), self::layout($case));
            } catch (Throwable $error) {
                return [
                    ...self::refusalMismatches($expected['refusal'], $error),
                    ...self::diagnosticMismatches($expected, $error instanceof CarveWriteError ? $error->diagnostics : []),
                    ...self::diagnosticMismatches($expected, $result->diagnostics),
                ];
            }

            return ['no refusal'];
        }
        $out = [];
        $sameLosses = self::diagnosticMismatches(
            ['diagnostics' => self::statedLosses($expected), 'diagnosticsComplete' => true],
            WrittenSource::losses($result->diagnostics),
            $case['input'] ?? '',
        ) === [];
        $rule = WrittenSource::ofEngine($options);
        if (array_key_exists('carve', $expected) && !$rule->conforms($expected['carve'], $result->source, $sameLosses)) {
            $out[] = 'carve: expected ' . json_encode($expected['carve']) . ', got ' . json_encode($result->source);
        }

        return [...$out, ...self::diagnosticMismatches($expected, $result->diagnostics, $case['input'] ?? '')];
    }

    /**
     * @param array<string, mixed> $refusal
     * @param \Throwable $error
     *
     * @return array<string>
     */
    private static function refusalMismatches(array $refusal, Throwable $error): array
    {
        $classes = [
            'CarveLayoutError' => CarveLayoutError::class,
            'CarveOptionError' => CarveOptionError::class,
            'CarveWriteError' => CarveWriteError::class,
        ];
        $class = $classes[$refusal['error']] ?? null;
        if ($class === null) {
            return ['refusal ' . $refusal['error'] . ' has no runner mapping'];
        }
        if (!$error instanceof $class) {
            return ['refusal: expected ' . $refusal['error'] . ', got ' . $error::class . ': ' . $error->getMessage()];
        }
        $fielded = $error instanceof CarveOptionError || $error instanceof CarveLayoutError;
        if (isset($refusal['path']) && (!$fielded || $error->path !== $refusal['path'])) {
            return ['refusal path: expected ' . $refusal['path'] . ', got ' . json_encode($error->path ?? null)];
        }
        if (isset($refusal['reason']) && (!$error instanceof CarveLayoutError || $error->reason->value !== $refusal['reason'])) {
            return ['refusal reason: expected ' . $refusal['reason'] . ', got ' . $error->getMessage()];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $actual
     * @param string $source
     *
     * @return array<string>
     */
    private static function diagnosticMismatches(array $expected, array $actual, string $source = ''): array
    {
        $out = [];
        $listed = $expected['diagnostics'] ?? [];
        $ordered = ($expected['diagnosticsOrdered'] ?? false) === true;
        $used = [];
        foreach ($listed as $index => $entry) {
            $entry = is_string($entry) ? ['code' => $entry] : $entry;
            $unknown = array_diff(array_keys($entry), self::DIAGNOSTIC_FIELDS);
            if ($unknown) {
                $out[] = 'diagnostic field ' . implode(', ', $unknown) . ' has no runner mapping';

                continue;
            }
            if ($ordered) {
                if (!isset($actual[$index]) || !self::entryMatches($entry, $actual[$index], $source)) {
                    $out[] = 'diagnostic ' . $index . ': expected ' . json_encode($entry) . ', got '
                        . json_encode(isset($actual[$index]) ? self::summary($actual[$index]) : null);
                }

                continue;
            }
            $found = self::firstUnused($entry, $actual, $used, $source);
            if ($found === null) {
                $out[] = 'missing diagnostic ' . json_encode($entry);

                continue;
            }
            $used[$found] = true;
        }
        if (($expected['diagnosticsComplete'] ?? false) === true && count($actual) !== count($listed)) {
            $out[] = 'diagnostics: expected ' . count($listed) . ' entries, got '
                . json_encode(array_map(self::summary(...), $actual));
        }
        $codes = array_map(static fn (Diagnostic $d): string => $d->code->value, $actual);
        foreach ($expected['notReported'] ?? [] as $code) {
            if (in_array($code, $codes, true)) {
                $out[] = 'reported ' . $code;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $actual
     * @param array<int, bool> $used
     * @param string $source
     *
     * @return int|null
     */
    private static function firstUnused(array $entry, array $actual, array $used, string $source): ?int
    {
        foreach ($actual as $at => $diagnostic) {
            if (!isset($used[$at]) && self::entryMatches($entry, $diagnostic, $source)) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $diagnostic
     * @param string $source
     *
     * @return bool
     */
    private static function entryMatches(array $entry, Diagnostic $diagnostic, string $source): bool
    {
        foreach ($entry as $field => $value) {
            $range = $diagnostic->range;
            $actual = match ($field) {
                'line', 'column' => $range === null ? null : Carve::positionOf($source, $range->startOffset)->{$field},
                'range' => $range === null ? null : ['startOffset' => $range->startOffset, 'endOffset' => $range->endOffset],
                'endLine' => $range === null ? null : Carve::positionOf($source, $range->endOffset)->line,
                'endColumn' => $range === null ? null : Carve::positionOf($source, $range->endOffset)->column,
                default => $diagnostic->{$field},
            };
            if (($actual instanceof BackedEnum || $actual instanceof RecordCode ? $actual->value : $actual) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $diagnostic
     *
     * @return array<string, string|null>
     */
    private static function summary(Diagnostic $diagnostic): array
    {
        return [
            'code' => $diagnostic->code->value,
            'severity' => $diagnostic->severity->value,
            'channel' => $diagnostic->channel->value,
            'path' => $diagnostic->path,
        ];
    }

    /**
     * The sidecar read from the JSON a host stores; the write calls check it again (C2-W-001).
     *
     * @param array<string, mixed> $case
     */
    private static function layout(array $case): ?Layout
    {
        $layout = $case['layout'] ?? null;

        return is_array($layout)
            ? (new LayoutReader())->fromJson((string)json_encode($layout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            : null;
    }

    /**
     * @param array<string, mixed> $expected
     *
     * @return array<string|array<string, mixed>>
     */
    private static function statedLosses(array $expected): array
    {
        return array_values(array_filter(
            $expected['diagnostics'] ?? [],
            static fn (string|array $entry): bool => WrittenSource::isLoss(is_string($entry) ? $entry : $entry['code']),
        ));
    }
}
