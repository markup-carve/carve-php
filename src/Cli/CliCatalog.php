<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The flags of each command from `data/cli.json`: the shared rows plus the `engine_flags` rows naming carve-php
 * (C2-T-003, C2-T-008). The engine offers no other flag.
 *
 * @phpstan-type FlagRow array{name: string, commands: list<string>, kind: string, help: string,
 *     help_for?: array<string, string>, values?: list<string>, short?: string}
 *
 * @internal
 */
final class CliCatalog
{
    /**
     * @var string
     */
    private const ENGINE = 'carve-php';

    private static ?self $instance = null;

    /**
     * @var array<string, list<string>>
     */
    private array $flagsByCommand = [];

    /**
     * The commands each command takes its flags from.
     *
     * @var array<string, list<string>>
     */
    private array $sources = [];

    /**
     * The shared rows and this engine's rows.
     *
     * @var list<FlagRow>
     */
    private array $rows;

    /**
     * What each command does, by name.
     *
     * @var array<string, string>
     */
    private array $commandHelp = [];

    private function __construct(string $path)
    {
        /** @var array{commands: list<array{name: string, help: string, flags_of?: string}>, flags: list<FlagRow>, engine_flags: list<array{name: string, commands: list<string>, kind: string, help: string, help_for?: array<string, string>, values?: list<string>, short?: string, engines: list<string>}>} $catalog */
        $catalog = json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $this->rows = $catalog['flags'];
        foreach ($catalog['engine_flags'] as $row) {
            if (in_array(self::ENGINE, $row['engines'], true)) {
                $this->rows[] = $row;
            }
        }
        foreach ($catalog['commands'] as $command) {
            $this->sources[$command['name']] = [$command['name'], $command['flags_of'] ?? $command['name']];
            $this->commandHelp[$command['name']] = $command['help'];
        }
    }

    public static function get(): self
    {
        return self::$instance ??= new self(dirname(__DIR__, 2) . '/spec/data/cli.json');
    }

    /**
     * @return list<string> The flag names `command` takes, without `--`.
     */
    public function flagsOf(string $command): array
    {
        if (!isset($this->flagsByCommand[$command])) {
            $sources = $this->sources[$command] ?? [];
            $this->flagsByCommand[$command] = [];
            foreach ($this->rows as $row) {
                if (array_intersect($sources, $row['commands']) !== []) {
                    $this->flagsByCommand[$command][] = $row['name'];
                }
            }
        }

        return $this->flagsByCommand[$command];
    }

    /**
     * The rows of the flags `command` takes, without `--fix` on `fix`, which is that flag (C2-T-049), and without
     * `--llms`, which a fix refuses (C2-T-062).
     *
     * @return list<FlagRow>
     */
    public function rowsOf(string $command): array
    {
        $sources = $this->sources[$command] ?? [];

        $rows = [];
        foreach ($this->rows as $row) {
            $refused = $row['name'] === $command || ($command === 'fix' && $row['name'] === 'llms');
            if (!$refused && array_intersect($sources, $row['commands']) !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function helpOf(string $command): string
    {
        return $this->commandHelp[$command] ?? '';
    }

    /**
     * The long name of a short flag such as `-o`, or null.
     */
    public function longName(string $short): ?string
    {
        foreach ($this->rows as $row) {
            if (($row['short'] ?? null) === $short) {
                return $row['name'];
            }
        }

        return null;
    }
}
