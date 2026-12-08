<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The flags of each command from `data/cli.json`: the shared rows plus the `engine_flags` rows naming carve-php
 * (C2-T-003, C2-T-008). The engine offers no other flag.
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
     * @var array<string, string>
     */
    private array $shortFlags = [];

    private function __construct(string $path)
    {
        /** @var array{commands: list<array{name: string, flags_of?: string}>, flags: list<array{name: string, commands: list<string>, short?: string}>, engine_flags: list<array{name: string, commands: list<string>, short?: string, engines: list<string>}>} $catalog */
        $catalog = json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $rows = $catalog['flags'];
        foreach ($catalog['engine_flags'] as $row) {
            if (in_array(self::ENGINE, $row['engines'], true)) {
                $rows[] = $row;
            }
        }
        foreach ($catalog['commands'] as $command) {
            $sources = [$command['name'], $command['flags_of'] ?? $command['name']];
            foreach ($rows as $row) {
                if (array_intersect($sources, $row['commands']) !== []) {
                    $this->flagsByCommand[$command['name']][] = $row['name'];
                }
            }
        }
        foreach ($rows as $row) {
            if (isset($row['short'])) {
                $this->shortFlags[$row['short']] = $row['name'];
            }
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
        return $this->flagsByCommand[$command] ?? [];
    }

    /**
     * The long name of a short flag such as `-o`, or null.
     */
    public function longName(string $short): ?string
    {
        return $this->shortFlags[$short] ?? null;
    }
}
