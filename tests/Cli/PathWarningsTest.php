<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-039: `carve[CATEGORY]:` is the first line of a failure, so no PHP warning about a path comes before it.
 */
final class PathWarningsTest extends TestCase
{
    /**
     * @return array<string, array{array<string>, string}>
     */
    public static function runs(): array
    {
        $root = dirname(__DIR__, 2);
        $outside = dirname($root) . '/outside.crv';
        $good = $root . '/README.md';
        $runs = [];
        foreach ([$outside, 'nope://x'] as $path) {
            $unreadable = 'carve[input-unreadable]: ' . $path . ': cannot be read';
            $runs += [
                'cold render ' . $path => [[$path], $unreadable],
                'render ' . $path => [['render', $path], $unreadable],
                'import ' . $path => [['import', '--from', 'html', $path], $unreadable],
                'merge ' . $path => [['merge', $path, $good, $good], $unreadable],
                'git merge ' . $path => [['git', 'merge', $path, $good, $good], 'carve git: "Error: ' . $path . ': cannot be read"'],
                'include root ' . $path => [
                    ['render', '--include-root', $path, $good],
                    'carve[usage]: the include root cannot be read: ' . $path,
                ],
            ];
        }
        $unwritable = 'carve[output-unwritable]: ' . $outside . ': cannot be written';
        $runs['render output'] = [['render', $good, '-o', $outside], $unwritable];
        $runs['import output'] = [['import', '--from', 'html', '-o', $outside, '--report-losses', $outside . '.json'], $unwritable];
        // A file as the parent refuses the folder for every user, root included.
        $runs['directory import'] = [
            ['import', '--from', 'gfm', '--directory', $root . '/docs', '--output', $good . '/x/y'],
            'carve[input-invalid]: cannot create output parent: ' . $good . '/x',
        ];

        return $runs;
    }

    /**
     * @param array<string> $args
     * @param string $line
     */
    #[DataProvider('runs')]
    public function testTheFailureLineComesFirst(array $args, string $line): void
    {
        $root = dirname(__DIR__, 2);
        $command = [
            PHP_BINARY, '-d', 'open_basedir=' . $root, '-d', 'display_errors=stderr', '-d', 'log_errors=0',
            $root . '/bin/carve', ...$args,
        ];
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);

        self::assertSame(2, proc_close($process));
        self::assertSame('', $out);
        self::assertSame($line, strtok($err, "\n"));
    }
}
