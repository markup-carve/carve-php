<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-053: a run that ends before it has a product leaves the file `--output` names as it was.
 */
final class OutputFileKeptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-kept-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        file_put_contents($this->dir . '/out', "old\n");
        file_put_contents($this->dir . '/good.crv', "good\n");
        file_put_contents($this->dir . '/loss.crv', "[x](javascript:x)\n");
        file_put_contents($this->dir . '/loss.html', '<p>a<script>x</script></p>');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    /**
     * @param int $status
     * @param array<string> $args
     */
    #[TestWith([2, ['render', 'missing.crv']])]
    #[TestWith([2, ['render', 'missing.crv', 'good.crv']])]
    #[TestWith([2, ['fmt', 'missing.crv']])]
    #[TestWith([2, ['flatten', 'missing.crv']])]
    #[TestWith([2, ['render', '--from-ast', 'good.crv']])]
    #[TestWith([1, ['render', '--strict-losses', 'loss.crv']])]
    #[TestWith([2, ['import', '--from', 'html', 'missing.html']])]
    #[TestWith([1, ['import', '--from', 'html', '--strict-losses', 'loss.html']])]
    public function testAFailedRunKeepsTheFile(int $status, array $args): void
    {
        self::assertSame($status, $this->carve($args));
        self::assertSame("old\n", file_get_contents($this->dir . '/out'));
    }

    /**
     * C2-T-017: what the files before a failure gave is written.
     */
    public function testTheProductsBeforeAFailureAreWritten(): void
    {
        self::assertSame(2, $this->carve(['render', 'good.crv', 'missing.crv']));
        self::assertSame("<p>good</p>\n", file_get_contents($this->dir . '/out'));
    }

    public function testAnEmptyProductBeforeAFailureIsWrittenToo(): void
    {
        file_put_contents($this->dir . '/empty.crv', '');

        self::assertSame(2, $this->carve(['render', '--to', 'markdown', 'empty.crv', 'missing.crv']));
        self::assertSame('', file_get_contents($this->dir . '/out'));
    }

    public function testAnIncompleteWriteIsAnError(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('needs /dev/full');
        }
        unlink($this->dir . '/out');
        symlink('/dev/full', $this->dir . '/out');

        self::assertSame(2, $this->carve(['render', 'good.crv']));
    }

    public function testTheInputMayBeTheOutput(): void
    {
        file_put_contents($this->dir . '/out', "* a\n");

        self::assertSame(0, $this->carve(['fmt', 'out']));
        self::assertNotSame('', file_get_contents($this->dir . '/out'));
    }

    public function testALinkAndThePermissionsStay(): void
    {
        rename($this->dir . '/out', $this->dir . '/target');
        chmod($this->dir . '/target', 0640);
        symlink($this->dir . '/target', $this->dir . '/out');

        self::assertSame(0, $this->carve(['render', 'good.crv']));
        self::assertTrue(is_link($this->dir . '/out'));
        self::assertSame("<p>good</p>\n", file_get_contents($this->dir . '/target'));
        self::assertSame(0640, fileperms($this->dir . '/target') & 0777);
    }

    /**
     * @param array<string> $args The command with files of the test's folder, which hold a dot or name the output.
     */
    private function carve(array $args): int
    {
        $args = array_map(fn (string $arg): string => preg_match('/^\w+\.\w+$|^out$/', $arg) ? $this->dir . '/' . $arg : $arg, $args);
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }

        return Command::main([...$args, '-o', $this->dir . '/out'], ...$streams);
    }
}
