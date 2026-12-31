<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-101: a directory is no readable input (carve-php#7975).
 */
final class DirectoryInput7975Test extends TestCase
{
    /**
     * @return array<string, array{array<string>}>
     */
    public static function commands(): array
    {
        $cases = [
            'no command' => [[__DIR__]],
            'import' => [['import', '--from', 'html', __DIR__]],
            'merge' => [['merge', __DIR__, __FILE__, __FILE__]],
        ];
        foreach (['render', 'ast', 'diagnostics', 'lint', 'fix', 'flatten', 'fmt', 'migrate-ast'] as $command) {
            $cases[$command] = [[$command, __DIR__]];
        }

        return $cases;
    }

    /**
     * @param array<string> $args
     */
    #[DataProvider('commands')]
    public function testADirectoryIsRefused(array $args): void
    {
        self::assertSame([2, '', 'carve[input-unreadable]: ' . __DIR__ . ": is a directory\n"], self::callCli($args));
    }

    public function testAMissingFileKeepsItsMessage(): void
    {
        foreach ([['render', 'nope.crv'], ['import', '--from=html', 'nope.crv'], ['merge', 'nope.crv', 'b', 'c']] as $args) {
            self::assertSame([2, '', "carve[input-unreadable]: nope.crv: cannot be read\n"], self::callCli($args));
        }
    }

    public function testAMergeTakesNoStream(): void
    {
        self::assertSame(
            [2, '', "carve[usage]: php://stdin: a stream wrapper is not a file path\n"],
            self::callCli(['merge', __FILE__, 'php://stdin', __FILE__]),
        );
    }

    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
