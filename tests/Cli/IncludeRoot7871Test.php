<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7871 (option 1): C2-T-018 refuses an empty `--include-root`, or one that names no directory, before any
 * document is read, also for a document without includes.
 */
final class IncludeRoot7871Test extends TestCase
{
    private string $cwd;

    private string $dir;

    protected function setUp(): void
    {
        $this->cwd = (string)getcwd();
        $this->dir = sys_get_temp_dir() . '/carve-7871-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/a.crv', "a\n");
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        unlink($this->dir . '/a.crv');
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{array<string>, string}>
     */
    public static function refused(): array
    {
        return [
            'empty, CC-3433' => [['ast', '--include-root=', 'a.crv'], 'the include root is empty'],
            'file, CC-3434' => [['ast', '--include-root', 'a.crv', 'a.crv'], 'the include root is not a directory: a.crv'],
            'missing, CC-3435' => [['render', '--include-root', 'nodir', 'a.crv'], 'the include root cannot be read: nodir'],
            'file with standard input, CC-3436' => [['lint', '--include-root', 'a.crv'], 'the include root is not a directory: a.crv'],
            'empty before a missing entry, CC-3437' => [['render', '--include-root=', 'missing.crv'], 'the include root is empty'],
            'flatten' => [['flatten', '--include-root', 'a.crv', 'a.crv'], 'the include root is not a directory: a.crv'],
            'diagnostics, separate empty value' => [['diagnostics', '--include-root', '', 'a.crv'], 'the include root is empty'],
            'with --no-includes' => [['render', '--no-includes', '--include-root=', 'a.crv'], 'the include root is empty'],
        ];
    }

    /**
     * @param array<string> $args
     * @param string $message
     */
    #[DataProvider('refused')]
    public function testTheRootIsRefusedWithUsage(array $args, string $message): void
    {
        self::assertSame([2, '', 'carve[usage]: ' . $message . "\n"], self::callCli($args));
    }

    public function testADirectoryRootIsAccepted(): void
    {
        self::assertSame([0, "<p>a</p>\n", ''], self::callCli(['render', '--include-root', '.', 'a.crv']));
    }

    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args): array
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "b\n");
        rewind($in);
        $code = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
