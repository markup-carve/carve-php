<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use RuntimeException;

/**
 * The clause cases of a `spec/0.2/conformance` directory. A specification that splits them holds one file per lead
 * clause in `clause-cases/`; an older pin holds `clause-cases.json`.
 */
final class ClauseCaseFiles
{
    /**
     * @var list<array<string, mixed>>|null
     */
    private static ?array $pinned = null;

    /**
     * Every clause case, by the number of its id where the cases are split over files.
     *
     * @param string|null $directory The pinned corpus by default.
     *
     * @return list<array<string, mixed>>
     */
    public static function read(?string $directory = null): array
    {
        return $directory === null
            ? self::$pinned ??= self::load(dirname(__DIR__, 2) . '/spec/conformance')
            : self::load($directory);
    }

    /**
     * @param string $directory
     *
     * @throws \RuntimeException
     *
     * @return list<array<string, mixed>>
     */
    private static function load(string $directory): array
    {
        $split = $directory . '/clause-cases';
        if (!is_dir($split)) {
            return self::cases($directory . '/clause-cases.json');
        }
        $names = array_filter(scandir($split) ?: [], static fn (string $name): bool => str_ends_with($name, '.json'));
        if ($names === []) {
            throw new RuntimeException('No clause case files: ' . $split);
        }
        $cases = array_merge(...array_map(static fn (string $name): array => self::cases($split . '/' . $name), array_values($names)));
        usort($cases, static fn (array $a, array $b): int => (int)substr($a['id'], 3) <=> (int)substr($b['id'], 3));

        return $cases;
    }

    /**
     * @param string $file
     *
     * @throws \RuntimeException
     *
     * @return list<array<string, mixed>>
     */
    private static function cases(string $file): array
    {
        $data = json_decode((string)file_get_contents($file), true, 4096, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['cases'] ?? null)) {
            throw new RuntimeException('No clause cases: ' . $file);
        }

        return array_values($data['cases']);
    }
}
