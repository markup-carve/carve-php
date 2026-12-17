<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class FenceAttributesTest extends TestCase
{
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
