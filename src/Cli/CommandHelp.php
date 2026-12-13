<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The text of `carve COMMAND --help` (C2-T-007), from the rows of `data/cli.json`.
 *
 * @phpstan-import-type FlagRow from \MarkupCarve\Carve\Cli\CliCatalog
 *
 * @internal
 */
final class CommandHelp
{
    /**
     * @var int
     */
    private const COLUMN = 30;

    /**
     * `import` also reads the formats of C2-T-003.
     *
     * @var list<string>
     */
    private const EXTRA_FROM = ['markdown', 'gfm', 'djot'];

    /**
     * @var list<string>
     */
    private const LAST = ['help', 'version'];

    public static function text(string $command): string
    {
        $rows = self::rows($command);
        $merge = $command === 'merge';
        $text = 'Usage: carve ' . $command . ($merge ? ' [--json] BASE OURS THEIRS' : ' [FLAG...] [FILE...]') . "\n\n"
            . CliCatalog::get()->helpOf($command) . ".\n"
            . ($merge ? 'All three files are required.' : 'Use - or omit FILE to read standard input' . self::writeNote($rows) . '.')
            . "\n\nFlags:\n";
        foreach ($rows as $row) {
            $text .= self::line($row['short'] ?? null, $row['name'] . self::value($row), self::helpFor($command, $row));
        }
        $switch = self::firstSwitch($rows);

        return $switch === null ? $text : $text
            . "\nA flag without a value, except --help and --version, also has a --no- form that turns it off,\n"
            . 'such as --no-' . $switch . ".\n";
    }

    /**
     * @param string $command
     * @param array{name: string, help: string, help_for?: array<string, string>} $row
     */
    private static function helpFor(string $command, array $row): string
    {
        if ($command === 'import' && $row['name'] === 'output') {
            return 'Write the imported result to this path (a directory with --directory)';
        }

        return $row['help_for'][$command] ?? $row['help'];
    }

    /**
     * The rows by name, then `--help` and `--version`.
     *
     * @return list<FlagRow>
     */
    private static function rows(string $command): array
    {
        $rows = CliCatalog::get()->rowsOf($command);
        if ($command !== 'import' && $command !== 'merge') {
            $rows[] = [
                'name' => 'option',
                'commands' => [],
                'kind' => 'option',
                'help' => 'Set an option by its library name; repeatable',
            ];
        }
        $key = static fn (array $row): array => [in_array($row['name'], self::LAST, true), $row['name']];
        usort($rows, static fn (array $a, array $b): int => $key($a) <=> $key($b));

        return $rows;
    }

    /**
     * @param list<FlagRow> $rows
     */
    private static function writeNote(array $rows): string
    {
        return in_array('write', array_column($rows, 'name'), true) ? '; --write needs a file' : '';
    }

    /**
     * @param list<FlagRow> $rows
     */
    private static function firstSwitch(array $rows): ?string
    {
        foreach ($rows as $row) {
            if ($row['kind'] === 'switch' && !in_array($row['name'], self::LAST, true)) {
                return $row['name'];
            }
        }

        return null;
    }

    /**
     * @param array{name: string, kind: string, values?: list<string>} $row
     */
    private static function value(array $row): string
    {
        $extra = $row['name'] === 'from' ? self::EXTRA_FROM : [];

        return match ($row['kind']) {
            'switch' => '',
            'option' => ' NAME=JSON',
            'enum' => ' <' . implode('|', [...$row['values'] ?? [], ...$extra]) . '>',
            default => ' <' . $row['kind'] . '>',
        };
    }

    private static function line(?string $short, string $long, string $help): string
    {
        $left = '  ' . ($short === null ? '    ' : $short . ', ') . '--' . $long;

        return (strlen($left) > self::COLUMN - 2
            ? $left . "\n" . str_repeat(' ', self::COLUMN)
            : str_pad($left, self::COLUMN)) . $help . "\n";
    }
}
