<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use RuntimeException;

/**
 * Stored engine output for tests that used the engine as their oracle (#6658, maintainer ruling 2026-12-09): the
 * values were recorded from the engine before its delete, and the tests compare the typed path against them.
 *
 * A name is `<TestClass>/<fixture>`, stored as `tests/fixtures/engine-oracle/<TestClass>/<fixture>.json`.
 */
final class EngineOracleFixture
{
    private const DIR = __DIR__ . '/../fixtures/engine-oracle/';

    /**
     * @var array<string, array<mixed>>
     */
    private static array $loaded = [];

    /**
     * @throws \RuntimeException
     *
     * @return array<mixed>
     */
    public static function load(string $name): array
    {
        if (isset(self::$loaded[$name])) {
            return self::$loaded[$name];
        }
        $path = self::path($name);
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new RuntimeException('No engine-oracle fixture ' . $name);
        }
        $data = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Engine-oracle fixture ' . $name . ' is not an array');
        }

        return self::$loaded[$name] = $data;
    }

    /**
     * @param string $name
     * @param array<mixed> $data
     */
    public static function record(string $name, array $data): void
    {
        $path = self::path($name);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR,
            4096,
        );
        file_put_contents($path, $json . "\n");
        self::$loaded[$name] = $data;
    }

    private static function path(string $name): string
    {
        if (preg_match('~^[A-Za-z0-9_]+/[A-Za-z0-9_.-]+$~', $name) !== 1) {
            throw new RuntimeException('Engine-oracle fixture names are <TestClass>/<fixture>: ' . $name);
        }

        return self::DIR . $name . '.json';
    }
}
