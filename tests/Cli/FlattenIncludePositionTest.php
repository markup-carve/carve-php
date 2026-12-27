<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-063: `flatten` reports a failed include at the include node in the file that holds it.
 */
final class FlattenIncludePositionTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'entry.crv' => "Top\n\n{{ nope.crv }}\n",
        'one.crv' => "Top\n\n{{ sub/b.crv }}\n",
        'two.crv' => "Top\n\n{{ sub/c.crv }}\n",
        'sub/b.crv' => "B\n\n{{ nope.crv }}\n",
        'sub/c.crv' => "C\n\nC2\n\n{{ deep/d.crv }}\n",
        'sub/deep/d.crv' => "D\n\nD2\n\nD3\n\n{{ nope.crv }}\n",
    ];

    private string $cwd;

    private string $dir;

    protected function setUp(): void
    {
        $this->cwd = (string)getcwd();
        $this->dir = sys_get_temp_dir() . '/carve-flatten-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/sub/deep', 0777, true);
        foreach (self::FILES as $name => $text) {
            file_put_contents($this->dir . '/' . $name, $text);
        }
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        foreach (array_keys(self::FILES) as $name) {
            unlink($this->dir . '/' . $name);
        }
        rmdir($this->dir . '/sub/deep');
        rmdir($this->dir . '/sub');
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{array<string>, string, string}>
     */
    public static function failures(): array
    {
        return [
            'entry file' => [['entry.crv'], 'entry.crv:3:1', ''],
            'one level deep' => [['one.crv'], 'sub/b.crv:3:1', ' (included from one.crv:3:1)'],
            'two levels deep' => [['two.crv'], 'sub/deep/d.crv:7:1', ' (included from two.crv:3:1 > sub/c.crv:5:1)'],
            'named root' => [['--include-root', '.', 'one.crv'], 'sub/b.crv:3:1', ' (included from one.crv:3:1)'],
        ];
    }

    /**
     * @param array<string> $args
     * @param string $place
     * @param string $chain
     */
    #[DataProvider('failures')]
    public function testTheFailureIsPlacedInTheFileOfTheInclude(array $args, string $place, string $chain): void
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);

        self::assertSame(1, Command::main(['flatten', ...$args], $in, $out, $err));
        rewind($out);
        rewind($err);
        self::assertSame('', stream_get_contents($out));
        self::assertSame(
            'carve[include-unresolved]: ' . $args[array_key_last($args)] . ": include did not expand\n"
            . $place . ': warning include-not-found Include "nope.crv" was not expanded: the file does not exist.' . $chain . "\n",
            stream_get_contents($err),
        );
    }
}
