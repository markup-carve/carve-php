<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class NumericSymbols6585Test extends TestCase
{
    public function testNumericJsonObjectKeyIsAValidSymbolName(): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, ":0:\n");
        rewind($in);

        self::assertSame(0, Command::main(['render', '--symbols', '{"0":"S"}', '-'], $in, $out, $err));
        rewind($out);
        rewind($err);
        self::assertSame("<p>S</p>\n", stream_get_contents($out));
        self::assertSame('', stream_get_contents($err));
    }
}
