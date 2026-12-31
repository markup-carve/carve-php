<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class ColdBinaryRenderTest extends TestCase
{
    public function testCommandWordTakesPrecedenceOverSameNamedFile(): void
    {
        $directory = sys_get_temp_dir() . '/carve-cold-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory));
        file_put_contents($directory . '/render', "FILE\n");
        try {
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'render'], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, $directory);
            self::assertIsResource($process);
            fwrite($pipes[0], "STDIN\n");
            fclose($pipes[0]);
            $actual = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process));
            self::assertSame("<p>STDIN</p>\n", $actual);
            self::assertSame('', $errors);
        } finally {
            unlink($directory . '/render');
            rmdir($directory);
        }
    }

    public function testDefaultFileRenderMatchesGeneralCommand(): void
    {
        $child = tmpfile();
        self::assertIsResource($child);
        $childPath = stream_get_meta_data($child)['uri'];
        self::assertIsString($childPath);
        fwrite($child, "child *strong*.\n");
        $sources = [
            "- first\n- second\n",
            "A [link](https://example.test) and [^n].\n\n[^n]: A note.\n",
            "head\n\n{{ " . basename($childPath) . " }}\n",
            "head\n\n{{ absent-" . basename($childPath) . " }}\n",
        ];
        foreach ($sources as $source) {
            $main = tmpfile();
            self::assertIsResource($main);
            $path = stream_get_meta_data($main)['uri'];
            self::assertIsString($path);
            fwrite($main, $source);
            $this->assertBinaryMatchesCommand($path);
            $this->assertBinaryMatchesCommand("file://$path");
            fclose($main);
        }
        foreach (["[link](https://example.test)\n", "Text[^n].\n\n[^n]: Note.\n", "| a^[n] | b |\n+c | d |\n"] as $body) {
            ftruncate($child, 0);
            rewind($child);
            fwrite($child, $body);
            $main = tmpfile();
            self::assertIsResource($main);
            $path = stream_get_meta_data($main)['uri'];
            self::assertIsString($path);
            fwrite($main, "head\n\n{{ " . basename($childPath) . " }}\n");
            $this->assertBinaryMatchesCommand($path);
            fclose($main);
        }
        fclose($child);
    }

    private function assertBinaryMatchesCommand(string $path): void
    {
        $stdin = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($stdin);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = Command::main([$path], $stdin, $out, $err);
        rewind($out);
        rewind($err);
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', $path], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $actual = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame($code, proc_close($process));
        self::assertSame(stream_get_contents($out), $actual);
        self::assertSame(stream_get_contents($err), $errors);
    }
}
