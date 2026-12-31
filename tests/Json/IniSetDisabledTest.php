<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use PHPUnit\Framework\TestCase;

/**
 * Hosts disable `ini_set()`: writing a tree and rendering a width must not need it.
 */
final class IniSetDisabledTest extends TestCase
{
    public function testATreeIsWrittenAndRenderedWithoutIniSet(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'use MarkupCarve\Carve\Carve;'
            . 'echo strlen(Carve::encodeEnvelope(Carve::parse("Hello"))) > 0 ? "written" : "empty";'
            . 'echo Carve::render("{widths=7}\n| a |\n");';
        $command = [PHP_BINARY, '-d', 'disable_functions=ini_set', '-d', 'serialize_precision=17', '-r', $code];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $this->assertSame(0, proc_close($process), $output);
        $this->assertStringStartsWith('written', $output);
        $this->assertStringContainsString('<col style="width: 7%;">', $output);
    }
}
