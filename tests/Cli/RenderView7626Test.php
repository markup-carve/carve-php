<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class RenderView7626Test extends TestCase
{
    /**
     * Runs the CLI with the ruled block-use sample.
     *
     * @param list<string> $args
     *
     * @return array{int, string, string}
     */
    private static function call(array $args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, "{\$v}: X\n\n{{ \$v }}\n");
        rewind($in);
        $status = Command::main([...$args, '-'], $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testRenderViewKeepsBlockUsePosition(): void
    {
        [$status, $out, $err] = self::call(['ast', '--view', 'render']);
        $this->assertSame([0, ''], [$status, $err]);
        $paragraph = json_decode($out, true, 512, JSON_THROW_ON_ERROR)['children'][1];
        $this->assertSame($paragraph['origin']['use'], $paragraph['pos']);
        $this->assertArrayNotHasKey('pos', $paragraph['children'][0]);
    }

    public function testNoPositionsKeepsOriginUse(): void
    {
        [$status, $out] = self::call(['ast', '--view', 'render', '--no-positions']);
        $this->assertSame(0, $status);
        $paragraph = json_decode($out, true, 512, JSON_THROW_ON_ERROR)['children'][1];
        $this->assertArrayNotHasKey('pos', $paragraph);
        $this->assertSame(3, $paragraph['origin']['use']['startLine']);
    }

    public function testRenderViewRefusesEnvelope(): void
    {
        [$status, , $err] = self::call(['ast', '--view', 'render', '--envelope']);
        $this->assertSame(2, $status);
        $this->assertStringContainsString('--envelope needs --view parsed', $err);
    }
}
