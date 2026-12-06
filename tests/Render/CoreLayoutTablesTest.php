<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\CoreLayout;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class CoreLayoutTablesTest extends TestCase
{
    public function testSimpleTableMatchesTheFullRenderPipeline(): void
    {
        $source = "|= Name |= Value |= Code |\n"
            . "| Alpha | *bold words* | `code` |\n"
            . "| Beta | /soft words/ | x1 |\n";
        $html = CoreLayout::render($source);
        self::assertNotNull($html);
        self::assertSame(Carve::render($source, ...Opts::render(['strictLosses' => false])), $html);
        self::assertSame($html, Carve::render($source));
    }

    public function testAdvancedTableFeaturesUseTheFullPipeline(): void
    {
        foreach (
            [
                "|= A |\n| x |\n^ Caption\n",
                "|= A |\n| x |{.class}\n",
                "|= A |\n| a\\|b |\n",
                "|= A |\n| caf\u{00E9} |\n",
                "|= A |\n| x |\n+ more |\n",
                "| = A |\n| x |\n",
            ] as $source
        ) {
            self::assertNull(CoreLayout::render($source));
        }
    }

    public function testSpaceAfterHeaderMarkerIsTrimmed(): void
    {
        $source = "|=  A |\n| x |\n";
        self::assertSame(Carve::render($source, ...Opts::render(['strictLosses' => false])), CoreLayout::render($source));
    }

    public function testGeneratedSimpleTablesMatchTheFullPipeline(): void
    {
        $atoms = ['alpha', 'r0', 'two words', '*bold*', '/soft/', '`code`', 'a,b', 'end.'];
        for ($case = 0; $case < 100; $case++) {
            $columns = 1 + $case % 5;
            $lines = ['|= ' . implode(' |= ', array_map(static fn (int $c): string => 'H' . $c, range(0, $columns - 1))) . ' |'];
            for ($row = 0, $n = 1 + $case % 4; $row < $n; $row++) {
                $cells = [];
                for ($column = 0; $column < $columns; $column++) {
                    $cells[] = $atoms[($case + $row * 3 + $column * 5) % count($atoms)];
                }
                $lines[] = '| ' . implode(' | ', $cells) . ' |';
            }
            $source = implode("\n", $lines) . "\n";
            self::assertSame(Carve::render($source, ...Opts::render(['strictLosses' => false])), CoreLayout::render($source), $source);
        }
    }
}
