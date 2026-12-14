<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class StageBReconciledTicketsTest extends TestCase
{
    public function testReconciledWriterForms(): void
    {
        $cases = [
            ["{\\#a#} {#z}\n", "\\{\\#a#} {\\#z}\n"],
            ["\\^[][^]\n", "^\\[]\\[^]\n"],
            ["[^][^a\\]\n", "\\[^]\\[^a]\n"],
            ["x[[^](/u)\n", "x[[^](/u)\n"],
            [".*{*b*\\**}x*z\n", ".{*\\{*b*}**}x*z\n"],
            ["x{#a\\---} \\*s*\n", "x{#a\\---} \\*s*\n"],
            ["\\*s* x{#a\\_--} *s*\n", "\\*s* x{#a\\_--} *s*\n"],
            ["x{#a\\_--} \\*s*\n", "x{#a\\_--} \\*s*\n"],
            ["x{#a\\_\\--}\n", "x{#a\\_-\\-}\n"],
            ["x{#a\\-w} #b\\_\n", "x{#a\\-w} #b\\_\n"],
            ["x{#a\\-w}\n\n\\---\n", "x{#a\\-w}\n\n\\---\n"],
            ["/\\`\\/`\n", "\\/\\`/`\n"],
            ["---\n---\n\t[a]: l\ne[a]\n", "---\n---\n\n\\[a]: l\ne[a]\n"],
            ["/\\{//a/\n", "/\\{//a/\n"],
        ];

        foreach ($cases as [$source, $expected]) {
            self::assertSame($expected, Carve::format($source), $source);
            self::assertSame($expected, Carve::format($expected), $expected);
        }
    }
}
