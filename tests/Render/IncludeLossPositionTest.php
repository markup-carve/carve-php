<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class IncludeLossPositionTest extends TestCase
{
    public function testLossBelongsToTheDirectiveEvenWhenWrittenAsALeadParagraph(): void
    {
        foreach (['> ', '- ', '1. ', ":: term\n: ", '> - ', "- first\n\n  "] as $prefix) {
            $source = $prefix . "{{ a }}\n";
            $tree = Carve::parse($source, positions: false);
            $result = Carve::renderWithDiagnostics($source);
            [$cause, $loss] = $result->diagnostics;
            self::assertSame('include-unresolved', $loss->code->value);
            self::assertSame(strlen($prefix), $loss->range?->startOffset);
            self::assertSame(strlen($source) - 1, $loss->range?->endOffset);
            self::assertSame($cause->path, $loss->path);
            $supplied = Carve::renderWithDiagnostics($tree);
            self::assertSame($result->html, $supplied->html);
            self::assertSame($cause->path, $supplied->diagnostics[0]->path);
            self::assertNull($supplied->diagnostics[0]->range);
        }
    }
}
