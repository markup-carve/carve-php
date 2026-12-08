<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Writer\CompareSession;
use MarkupCarve\Carve\Writer\TextWriteContext;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6038: the kind rounds past the C2-I-118 cap reuse the bare form, its read-back and the clean group write
 * that the checks before them already made.
 */
final class CappedWindowReuseTest extends TestCase
{
    public function testTheWindowFormReadsBackAndIsStable(): void
    {
        $source = self::shape(960);
        $formatted = Carve::format($source);
        $this->assertStringContainsString('\\[', $formatted);
        $this->assertSame(self::tree($source), self::tree($formatted));
        $this->assertSame($formatted, Carve::format($formatted));
    }

    public function testAnEmptyScopeReusesAReadThatDefinesNothing(): void
    {
        $source = "[a][x] b\n";
        $compare = new CompareSession(new TextWriteContext());
        $compare->memoized(function () use ($source, $compare): void {
            $plain = $compare->read($source);
            $this->assertSame($plain, $compare->read($source, ['scope' => ['linkKeys' => [], 'abbreviations' => []]]));
        });
    }

    public function testAnEmptyScopeReadsADefiningSourceAgain(): void
    {
        foreach (["[x]\n\n[x]: /u\n", "HTML\n\n*[HTML]: Hyper\n"] as $source) {
            $compare = new CompareSession(new TextWriteContext());
            $compare->memoized(function () use ($source, $compare): void {
                $plain = $compare->read($source);
                $this->assertNotSame($plain, $compare->read($source, ['scope' => ['linkKeys' => [], 'abbreviations' => []]]));
            });
        }
    }

    private static function shape(int $n): string
    {
        $parts = ['[a ', '*[a](u)*', "[x]: /u\n"];
        $text = '';
        for ($i = 0; $i < $n; $i++) {
            $text .= $parts[$i % 3];
        }

        return $text;
    }

    private static function tree(string $source): string
    {
        return (string)json_encode(self::unplaced(json_decode(Engine::toJson($source), true)));
    }

    private static function unplaced(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || preg_match('/(Line|Offset|Column)$|^(pos|srcByteLength)$/', $key) !== 1) {
                $out[$key] = self::unplaced($item);
            }
        }

        return $out;
    }
}
