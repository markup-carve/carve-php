<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class FenceAttributesTest extends TestCase
{
    public function testCommentBeforeOpenerKeepsTheLintRange(): void
    {
        $source = "{.a}\n%% comment\n::: note {kbd=x}\na\n:::";
        $findings = Carve::lint($source);
        $this->assertCount(1, $findings);
        $this->assertSame('semantic-attribute-outside-span', $findings[0]->code->value);
        $this->assertSame(strpos($source, 'kbd'), $findings[0]->range?->startOffset);
    }

    public function testPlacementWarningsAndOpaqueComments(): void
    {
        foreach (
            [
                ":::: figure\n::: figure {.x}\nx\n:::\n::::" => 'figure-group-nested',
                "> ::: footnotes{.x}\n> :::" => 'footnotes-placement-in-container',
            ] as $source => $expected
        ) {
            $codes = [];
            foreach (Carve::lint($source) as $finding) {
                $codes[] = $finding->code->value;
            }
            $this->assertContains($expected, $codes);
        }
        foreach (Carve::lint("{.a}\n%%%\n{kbd=x}\n%%%") as $finding) {
            $this->assertNotSame('semantic-attribute-outside-span', $finding->code->value);
        }
    }

    public function testOpenerMatchesFinalAttributeLine(): void
    {
        foreach (['', '> ', '> > ', '- ', '  '] as $prefix) {
            foreach (['::: note', '::: toc', '::: card', '```js', '```'] as $head) {
                foreach (['', ' "Title"', ' [group]', ' "T{x}" [a{b}]'] as $meta) {
                    $this->checkRuns($prefix, $head, $meta);
                }
            }
        }
    }

    /**
     * @param string $prefix
     * @param string $head
     * @param string $meta
     *
     * @return void
     */
    private function checkRuns(string $prefix, string $head, string $meta): void
    {
        $next = $prefix === '- ' ? '  ' : $prefix;
        $start = $prefix . "{#old .first k=old}\n" . $next;
        $body = "\n" . $next . "x\n" . $next . substr($head, 0, 3) . "\n";
        foreach (['', ' '] as $gap) {
            foreach (['{.x}', '{#new}', '{k=v}{.x}', '{:de}', '{title="a } b"}'] as $attrs) {
                $input = $start . $head . $meta . $gap . $attrs . $body;
                $above = $start . $attrs . "\n" . $next . $head . $meta . $body;
                $this->assertSame(Carve::render($above), Carve::render($input), $input);
                $this->assertSame(Carve::format($above), Carve::format($input), $input);
                $this->assertSame([], Carve::parseWithDiagnostics($input)->diagnostics, $input);
            }
        }
    }
}
