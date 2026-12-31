<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * `fmt` expands no includes, so the folder of an input never stops it.
 */
final class FormatIncludeRootTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-fmt-root-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        file_put_contents($this->dir . '/part.crv', "part\n");
        file_put_contents($this->dir . '/in.crv', "# a\n\n{{ part.crv }}\n\n{{ none.crv }}\n");
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    /**
     * PHP drops a `..` behind a missing folder, so it reads the last path, whose folder does not resolve.
     */
    #[TestWith(['DIR/in.crv'])]
    #[TestWith(['file://DIR/in.crv'])]
    #[TestWith(['FILE://localhostDIR/in.crv'])]
    #[TestWith(['DIR/none/../in.crv'])]
    #[TestWith(['file://DIR/none/../in.crv'])]
    public function testFmtReadsThePath(string $path): void
    {
        $path = str_replace('DIR', $this->dir, $path);
        $formatted = "= a\n\n{{ part.crv }}\n\n{{ none.crv }}\n";

        self::assertSame([0, $formatted, ''], $this->carve(['fmt', $path]));
        self::assertSame(1, $this->carve(['fmt', '--check', $path])[0]);
        self::assertSame([0, '', ''], $this->carve(['fmt', '--write', $path]));
        self::assertStringEqualsFile($this->dir . '/in.crv', $formatted);
    }

    #[TestWith(['fmt'])]
    #[TestWith(['render'])]
    public function testAMissingFileIsNamedByItsPath(string $command): void
    {
        $path = 'file://' . $this->dir . '/none.crv';

        self::assertSame([2, '', "carve[input-unreadable]: {$path}: cannot be read\n"], $this->carve([$command, $path]));
    }

    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private function carve(array $args): array
    {
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }
        $status = Command::main($args, ...$streams);
        rewind($streams[1]);
        rewind($streams[2]);

        return [$status, (string)stream_get_contents($streams[1]), (string)stream_get_contents($streams[2])];
    }
}
