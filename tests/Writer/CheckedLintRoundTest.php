<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CheckedLintRoundTest extends TestCase
{
    public function testEscapeRequestsInSeparateGroups(): void
    {
        $this->check('- \<u\> `<code>`' . "\n\n> x <b> and <i>", "- \\<u> `<code>`\n\n> x \\<b> and \\<i>");
        $this->check('^ a <b>' . "\n\n[<a>](x) *2024", "\\^ a \\<b>\n\n[\\<a>](x) \\*2024");
    }

    public function testProtectedMarksBesideARequest(): void
    {
        $code = "= Heading\n\n```\n<a> *b\n```\n\n";
        $this->check($code . 'text <u>', $code . 'text \<u>');
        $this->check("_a _b end_ <a> {k=\"<i>\"}\n\n- \\<u\\>", "\\_a _b end_ \\<a> {k=\"<i>\"}\n\n- \\<u>");
    }

    private function check(string $input, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($input . "\n");
        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($result->source, Carve::format($result->source));
    }
}
