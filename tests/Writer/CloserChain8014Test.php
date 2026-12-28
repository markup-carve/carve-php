<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\RoundTrace;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#8014): a repeated kind rescue round escapes every later braced closer of the same mark in one text
 * node, so the rounds do not grow with the number of closers.
 */
final class CloserChain8014Test extends TestCase
{
    protected function tearDown(): void
    {
        RoundTrace::$hook = null;
    }

    public function testEscapesEveryCloserOfTheChain(): void
    {
        WrittenAs::assert('{^{^\\^}^}' . str_repeat('\\^}', 6) . "^}\n", $this->written(6)['source']);
    }

    public function testTakesAsManyRoundsForManyClosersAsForFew(): void
    {
        $few = $this->written(6);
        $many = $this->written(1024);

        WrittenAs::assert('{^{^\\^}^}' . str_repeat('\\^}', 1024) . "^}\n", $many['source']);
        $this->assertSame([0, 0], [$few['losses'], $many['losses']]);
        $this->assertSame($few['rounds'], $many['rounds']);
    }

    public function testGoesOnPastAnEscapedOpener(): void
    {
        $few = $this->written(4, '^}{^x^}');
        $many = $this->written(64, '^}{^x^}');

        WrittenAs::assert('{^{^\\^}^}' . str_repeat('\\^}\\{^x\\^}', 4) . "^}\n", $few['source']);
        $this->assertSame([0, 0], [$few['losses'], $many['losses']]);
        $this->assertSame($few['rounds'], $many['rounds']);
    }

    public function testPlacesNoEscapeTheCandidateDoesNotNeed(): void
    {
        $result = Carve::importDocument("- ,^{^^}w^}w^}^}\\^}^}w^}{^w^\\{^\n", ...Opts::import(['from' => 'djot']));

        WrittenAs::assert("- ,{^{^\\^}w^}w\\^}\\^}\\^}\\^}w\\^}\\{^w^}\\{^\n", $result->source);
    }

    /**
     * @return array{source: string, rounds: int, losses: int}
     */
    private function written(int $n, string $unit = '^}'): array
    {
        $inner = ['type' => 'superscript', 'children' => [['type' => 'text', 'value' => '^}']]];
        $outer = ['type' => 'superscript', 'children' => [$inner, ['type' => 'text', 'value' => str_repeat($unit, $n)]]];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => [$outer]]]];
        $rounds = 0;
        RoundTrace::$hook = static function () use (&$rounds): void {
            $rounds++;
        };
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));
        RoundTrace::$hook = null;

        return ['source' => $written->source, 'rounds' => $rounds, 'losses' => count($written->diagnostics)];
    }
}
