<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use RuntimeException;

/**
 * The engine outputs a test compared the typed path against, read from its `EngineOracleFixture` in call order (#6658,
 * maintainer ruling 2026-12-09). The n-th call in a test (and data set) reads the n-th output that test recorded.
 */
trait EngineOracleOutputs
{
    private int $engineOracleCalls = 0;

    /**
     * @param string|null $label Names the call instead of its place in the test, for loops over changing inputs.
     *
     * @throws \RuntimeException
     */
    private function engineOutput(?string $label = null): mixed
    {
        $name = $this->engineOracleFixture();
        $key = $this->engineOracleKey($label);
        $outputs = EngineOracleFixture::load($name);
        if (!array_key_exists($key, $outputs)) {
            throw new RuntimeException('No engine output ' . $key . ' in ' . $name);
        }

        return $outputs[$key];
    }

    /**
     * Whether the engine output of a labeled call was recorded: an input added after the engine's delete has none.
     */
    private function hasEngineOutput(string $label): bool
    {
        $key = $this->name() . ' ' . $this->dataName() . ' ' . $label;

        return array_key_exists($key, EngineOracleFixture::load($this->engineOracleFixture()));
    }

    /**
     * The SHA-256 of a value's JSON, stored instead of the value where a loop's outputs would make the fixture too large.
     */
    private static function engineDigest(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR, 4096));
    }

    private function engineOracleKey(?string $label = null): string
    {
        return $this->name() . ' ' . $this->dataName() . ' ' . ($label ?? $this->engineOracleCalls++);
    }

    private function engineOracleFixture(): string
    {
        return substr(static::class, (int)strrpos(static::class, '\\') + 1) . '/outputs';
    }
}
