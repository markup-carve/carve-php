<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The format output of the PHP writer against carve-js (`fixtures/carve-js.jsonl`, written by `js-trace.mjs` from
 * `fixtures/inputs.jsonl`). Inputs in `held.txt` do not match yet; a held input that matches fails, so the list only
 * shrinks. Inputs marked `slow` there run only with `PLANNER_TRACE_SLOW=1`.
 */
final class PlannerTraceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<mixed>}>
     */
    public static function rows(): iterable
    {
        $inputs = PlannerTrace::inputs(__DIR__ . '/fixtures/inputs.jsonl');
        foreach (explode("\n", (string)file_get_contents(__DIR__ . '/fixtures/carve-js.jsonl')) as $line) {
            $row = $line === '' ? null : json_decode($line, true);
            if (is_array($row) && is_string($row['input'] ?? null) && isset($inputs[$row['input']])) {
                yield $row['input'] => [$row['input'], $inputs[$row['input']], $row];
            }
        }
    }

    /**
     * @param string $id
     * @param string $input
     * @param array<mixed> $expected
     */
    #[DataProvider('rows')]
    public function testRoundsMatchCarveJs(string $id, string $input, array $expected): void
    {
        $held = self::held();
        if (($held[$id] ?? '') === 'slow' && getenv('PLANNER_TRACE_SLOW') !== '1') {
            $this->markTestSkipped('slow input, run with PLANNER_TRACE_SLOW=1');
        }
        // C2-W-146 (carve#8355) adds the slash escape in the definition-shaped text.
        if ($id === 'CC-1662') {
            $expected['output'] = '9f1f9bdf';
        }
        $actual = PlannerTrace::php($input);
        $same = self::rounds($actual) === self::rounds($expected);
        if (($held[$id] ?? 'slow') !== 'slow') {
            $this->assertFalse($same, "{$id} now matches carve-js: remove it from held.txt");

            return;
        }
        $this->assertSame(self::rounds($expected), self::rounds($actual), $id);
    }

    /**
     * The compared part of a trace: the output. Since the C2-W-088 Stage B procedure (carve#6579 ruling B) neither
     * engine repairs in rounds, so the rounds of the older traces are no longer compared.
     *
     * @param array<mixed> $trace
     *
     * @return array<mixed>
     */
    private static function rounds(array $trace): array
    {
        return [$trace['output'] ?? null];
    }

    /**
     * @return array<string, string> The held inputs, each with its note (`slow` or `held`).
     */
    private static function held(): array
    {
        $held = [];
        foreach (explode("\n", (string)file_get_contents(__DIR__ . '/held.txt')) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            $held[(string)$parts[0]] = (string)($parts[1] ?? 'held');
        }

        return $held;
    }
}
