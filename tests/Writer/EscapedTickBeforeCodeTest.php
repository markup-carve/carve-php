<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6300: a backtick of text behind a backslash is no span closer, so a code span right behind it joins no run.
 * The local read-back of glued runs took it for one and reported the code span lost.
 */
final class EscapedTickBeforeCodeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideTicks(): array
    {
        return [
            'ticket' => [
                '\\[^[\\``[`[[^[^]\\[]x][]\\[' . "\n",
                '\\[^[\\``[`[[^[^]\\[]x][]\\[' . "\n",
            ],
            'strong between' => [
                '\\[^[\\``[`*[[^[^*\\\\` [^]\\[]xa][`x`]\\[' . "\n",
                '\\[^\\[\\``[`*\\[\\[^\\[^*\\\\` [^]\\[]xa][`x`]\\[' . "\n",
            ],
            'escaped backslash run' => [
                '\\[^[\\``[\\\\\\``[[^[][^]\\[]x][]\\\\`\\[' . "\n",
                '\\[^\\[\\``[\\\\\\``[[^[][^]\\[]x][]\\\\`\\[' . "\n",
            ],
            'code span in a note' => [
                '\\[^[\\``[`[[^`[`[^]\\[]x]^[]\\[' . "\n",
                '\\[^\\[\\``[`\\[\\[^`[`\\[^]\\[]x]^[]\\[' . "\n",
            ],
        ];
    }

    #[DataProvider('provideTicks')]
    public function testFormatWritesTheCodeSpanBehindAnEscapedTick(string $source, string $expected): void
    {
        $formatted = Carve::format($source);

        $this->assertSame($expected, $formatted);
        $this->assertSame(Carve::toHtml($source), Carve::toHtml($formatted));
    }
}
