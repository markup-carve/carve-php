<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class Help8147Test extends TestCase
{
    /**
     * @param list<string> $args
     *
     * @return array{int, string, string}
     */
    private static function call(array $args): array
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

    public function testHelpSaysWhatTheCommandAndEachFlagDo(): void
    {
        $help = <<<'HELP'
            Usage: carve fmt [FLAG...] [FILE...]

            Print the source in canonical form, or rewrite the files with --write.
            Use - or omit FILE to read standard input; --write needs a file.

            Flags:
                  --align-tables          Pad table cells to the width of their column
                  --check                 Write nothing; show the first changed line and exit 1 if a file differs
                  --diff                  Write nothing; show the changes as a unified diff
                  --extension-options <json>
                                          Renderer options of the standard extensions, by extension name
                  --extensions <json>     Standard extensions to turn on
                  --from-ast              Read the files as JSON trees instead of Carve source
                  --normalize             Write one standard spelling where fmt would keep the author's
                  --option NAME=JSON      Set an option by its library name; repeatable
              -o, --output <path>         Write the result to this file instead of standard output
              -w, --write                 Replace the files instead of printing the result
              -h, --help                  Show this help
              -V, --version               Show the engine name and version

            A flag without a value, except --help and --version, also has a --no- form that turns it off,
            such as --no-align-tables.

            HELP;

        self::assertSame([0, $help, ''], self::call(['fmt', '--help']));
    }

    public function testHelpDescribesAFlagAsTheCommandReadsIt(): void
    {
        $replaces = "--write                 Replace the files instead of printing the result\n";
        self::assertStringContainsString('--write                 With --fix, replace the files', self::call(['lint', '--help'])[1]);
        $fix = self::call(['fix', '--help'])[1];
        self::assertStringContainsString($replaces, $fix);
        self::assertStringNotContainsString('      --fix ', $fix);
        self::assertStringContainsString(
            '--output <path>         Write the imported result to this path (a directory for directory import)',
            self::call(['import', '--help'])[1],
        );
        $merge = self::call(['merge', '--help'])[1];
        self::assertStringStartsWith("Usage: carve merge [--json | --keep-layout] BASE OURS THEIRS\n", $merge);
        self::assertStringContainsString("--json                  Print the merge result as JSON\n", $merge);
    }
}
