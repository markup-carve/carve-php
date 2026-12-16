<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class DestinationRange8275Test extends TestCase
{
    public function testTheRangeIncludesEscapesInTheDestination(): void
    {
        foreach (
            [
                '[a](file:a\)b)' => 'file:a\)b',
                '![a](file:a\(b "caption")' => 'file:a\(b',
                '> [é](file:a\\\\b)' => 'file:a\\\\b',
                '[a](file:(b))' => 'file:(b)',
                '| [a](file:a\|b) |' => 'file:a\|b',
                '[file:x](file:x)' => 'file:x',
                '[a](file:a\)b) file:a)b' => 'file:a\)b',
            ] as $input => $raw
        ) {
            $start = (int)strpos($input, '](') + 2;
            foreach ([Carve::renderWithDiagnostics($input), Engine::renderWithDiagnostics($input)] as $result) {
                $range = $result->diagnostics[0]->range;
                self::assertNotNull($range);
                self::assertSame($start, $range->startOffset, $input);
                self::assertSame($start + strlen($raw), $range->endOffset, $input);
            }
        }
    }

    public function testTheEnclosingLinkHasItsOwnRange(): void
    {
        $input = '[![a](file:a\(b\))](file:a(b))';
        foreach ([Carve::renderWithDiagnostics($input), Engine::renderWithDiagnostics($input)] as $result) {
            self::assertSame(20, $result->diagnostics[0]->range?->startOffset);
            self::assertSame(29, $result->diagnostics[0]->range->endOffset);
            self::assertSame(6, $result->diagnostics[1]->range?->startOffset);
            self::assertSame(17, $result->diagnostics[1]->range->endOffset);
        }
    }

    public function testEscapedClosingBracketInImageAlt(): void
    {
        $input = '![a\](file:a\(b\))](file:a(b))';
        foreach ([Carve::renderWithDiagnostics($input), Engine::renderWithDiagnostics($input)] as $result) {
            self::assertSame(20, $result->diagnostics[0]->range?->startOffset);
            self::assertSame(29, $result->diagnostics[0]->range->endOffset);
        }
    }

    public function testAutolinkWithAnApparentTailInItsTitle(): void
    {
        $input = '<file:x>{title="](file:x)"}';
        foreach ([Carve::renderWithDiagnostics($input), Engine::renderWithDiagnostics($input)] as $result) {
            self::assertSame(1, $result->diagnostics[0]->range?->startOffset);
            self::assertSame(7, $result->diagnostics[0]->range->endOffset);
        }
    }

    public function testApparentTailsInsideALongLabel(): void
    {
        $label = '[`' . str_repeat('](file:', 2000) . '`]';
        $result = Carve::renderWithDiagnostics($label . '(file:x)');
        self::assertSame(strlen($label) + 1, $result->diagnostics[0]->range?->startOffset);
    }

    public function testTransformedLabelsUseTheAuthoredSource(): void
    {
        $external = new Options(extensions: [Navigation::externalLinks()], urlPolicy: new UrlPolicy(deny: ['http']));
        $policy = new Options(extensions: [Navigation::linkPolicy(deniedSchemes: ['data'])]);
        foreach (
            [
                ['<http://x.org>{title="](http://x.org)"}', $external, 1, 13],
                ['[![a\](file:a\(b\))](data:b)](file:a(b))', $policy, 30, 39],
                ["{\$v}: bar\n\n[![a](file:x){{ \$v }}](file:x)", new Options(), 34, 40],
            ] as [$input, $options, $start, $end]
        ) {
            foreach ([Carve::renderWithDiagnostics($input, $options), Engine::renderWithDiagnostics($input, $options)] as $result) {
                self::assertSame($start, $result->diagnostics[0]->range?->startOffset);
                self::assertSame($end, $result->diagnostics[0]->range->endOffset);
            }
        }
    }

    public function testCopiesShareTheRangeOfTheAuthoredLink(): void
    {
        $input = '{$v}: [a](file:x ""' . str_repeat(' ', 40000) . ")\n\n" . str_repeat('{{ $v }} ', 50);
        foreach ([Carve::renderWithDiagnostics($input), Engine::renderWithDiagnostics($input)] as $result) {
            self::assertCount(50, $result->diagnostics);
            foreach ($result->diagnostics as $loss) {
                self::assertSame(10, $loss->range?->startOffset);
                self::assertSame(16, $loss->range->endOffset);
            }
        }
    }
}
