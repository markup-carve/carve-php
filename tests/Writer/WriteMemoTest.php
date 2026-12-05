<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\PlanSession;
use MarkupCarve\Carve\Writer\TextWriteContext;
use PHPUnit\Framework\TestCase;

/**
 * carve#6852: the memo of the traced writes keys every input and gives back the write state a hit skips.
 */
final class WriteMemoTest extends TestCase
{
    public function testAHitGivesTheResultAndTheTextStateOfTheWrite(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $writes = 0;
        $write = static function () use (&$writes, $text): array {
            $writes++;
            $text->undecided = true;

            return ['written', true];
        };
        $outer = $text->writeState();
        try {
            [$first, $second] = $memo->scoped(static function () use ($write, $memo, $text): array {
                $first = $memo->remember('bare', ['tree', 'escapes'], $write);
                $text->undecided = false;

                return [$first, $memo->remember('bare', ['tree', 'escapes'], $write)];
            });
            $this->assertSame(['written', true], $first);
            $this->assertSame(['written', true], $second);
            $this->assertSame(1, $writes);
            $this->assertTrue($text->undecided);
        } finally {
            $text->restoreWriteState($outer);
        }
    }

    public function testOtherInputsOrAnotherTextStateWriteAgain(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $writes = 0;
        $write = static function () use (&$writes): array {
            $writes++;

            return [$writes, false];
        };
        $outer = $text->writeState();
        try {
            $memo->scoped(static function () use ($write, $memo, $text): void {
                $memo->remember('bare', ['tree', 'a'], $write);
                $memo->remember('bare', ['tree', 'b'], $write);
                $text->conservative = true;
                $memo->remember('bare', ['tree', 'a'], $write);
            });
            $this->assertSame(3, $writes);
        } finally {
            $text->restoreWriteState($outer);
        }
    }

    public function testInputsWithClosuresAreKeyedByTheirObjects(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $writes = 0;
        $write = static function () use (&$writes): array {
            $writes++;

            return ['x', false];
        };
        $generator = static fn (string $page): string => '/w/' . $page;
        $other = static fn (string $page): string => '/v/' . $page;
        $memo->scoped(static function () use ($write, $generator, $other, $memo): void {
            $memo->remember('bare', [['extensions' => [$generator]]], $write);
            $memo->remember('bare', [['extensions' => [$generator]]], $write);
            $memo->remember('bare', [['extensions' => [$other]]], $write);
        });
        $this->assertSame(2, $writes);
    }

    public function testOutsideAScopeNothingIsKept(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $writes = 0;
        $write = static function () use (&$writes): array {
            $writes++;

            return ['x', false];
        };
        $memo->remember('bare', ['tree'], $write);
        $memo->remember('bare', ['tree'], $write);
        $this->assertSame(2, $writes);
    }

    public function testAProbeHitGivesItsResultAndChargeWithinTheBudget(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $runs = 0;
        $run = static function () use (&$runs, $text): array {
            $runs++;
            $text->undecided = true;

            return [['escapes'], 40];
        };
        $outer = $text->writeState();
        try {
            $results = $memo->scoped(static function () use ($run, $memo, $text): array {
                $first = $memo->probe(['inlines'], 100, $run);
                $text->undecided = false;
                $second = $memo->probe(['inlines'], 40, $run);

                return [$first, $second];
            });
            $this->assertSame([[['escapes'], 40], [['escapes'], 40]], $results);
            $this->assertSame(1, $runs);
            $this->assertTrue($text->undecided);
        } finally {
            $text->restoreWriteState($outer);
        }
    }

    public function testAProbePastTheBudgetLeftRunsAgainAndIsNotKept(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $runs = 0;
        $run = static function () use (&$runs): array {
            $runs++;

            return [[], 40];
        };
        $memo->scoped(static function () use ($run, $memo): void {
            $memo->probe(['inlines'], 100, $run);
            $memo->probe(['inlines'], 39, $run);
            $memo->probe(['other'], 39, $run);
            $memo->probe(['other'], 100, $run);
        });
        $this->assertSame(4, $runs);
    }

    public function testAProbeHoldingTooManyValuesIsNotKept(): void
    {
        $text = new TextWriteContext();
        $memo = new PlanSession($text);
        $runs = 0;
        $run = static function () use (&$runs): array {
            $runs++;

            return [array_fill(0, 70_000, true), 0];
        };
        $memo->scoped(static function () use ($run, $memo): void {
            $memo->probe(['inlines'], 100, $run);
            $memo->probe(['inlines'], 100, $run);
        });
        $this->assertSame(2, $runs);
    }

    /**
     * carve-php#6081: a leaf takes the same content probe in more than one round, and a repeated paragraph takes the
     * probes of the first one.
     */
    public function testRepeatedProbesGiveTheFormOfTheRounds(): void
    {
        $p = '^[/\`[`[/[^]]][<] and [cfa \[b0][k] text \/x0 [c][]';
        $q = '^[/\`[`[/[^]]][<] and [dge \[h0][k] text \/y0 [c][]';
        $defs = "[<]: /u\n\n[k]: /k\n\n[c]: /c\n";
        $p2 = '^\[\/\`[\`\[\/\[^\]\]][<] and [cfa \[b0][k] text \/x0 [c][]';
        $q2 = '^\[\/\`[\`\[\/\[^\]\]][<] and [dge \[h0][k] text \/y0 [c][]';
        $this->assertSame(
            $p2 . "\n\n" . $q2 . "\n\n" . $p2 . "\n\n" . $defs,
            Carve::format($p . "\n\n" . $q . "\n\n" . $p . "\n\n" . $defs),
        );
    }
}
