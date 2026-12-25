<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-091: a copied caption changes nothing in the code blocks behind it (markup-carve/carve-php 7783).
 */
final class CopiedCaptionClaims7783Test extends TestCase
{
    public function testALaterFenceKeepsItsClaim(): void
    {
        $block = "```mermaid\ngraph\n```\n";
        $options = Opts::of(['extensions' => [FencedRender::mermaid()]]);
        foreach ([':term[a]', ':foo[a]', '*:foo[:bar[b]]* c'] as $directive) {
            $source = '{$s}: ' . $directive . "\n\n" . $block . '^ Cap {{ $s }}' . "\n\n" . $block . '^ Cap ' . $directive . "\n";
            [$first, $second] = explode("\n</figure>\n", Carve::render($source, $options) . "\n");

            self::assertStringContainsString('class="mermaid"', $first);
            self::assertSame($first, $second);
        }
    }
}
