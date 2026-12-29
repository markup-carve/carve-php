<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use LogicException;

/**
 * The pinned lint data of `spec/data` with the rulings newer than the pin from `spec/ahead`. An entry of `spec/ahead` that
 * the pin already states is stale: generating the tables refuses it, and it has to leave the file.
 *
 * @internal
 */
final class SpecLintData
{
    public function __construct(private readonly string $root)
    {
    }

    public static function shipped(): self
    {
        return new self(dirname(__DIR__, 2));
    }

    /**
     * The lint model: a newer rule replaces the pinned rule of its id in place, or stands at its place by id.
     *
     * @throws \LogicException
     *
     * @return array<string, mixed>
     */
    public function model(): array
    {
        $model = $this->read('/spec/data/lint-model.json');
        $rules = $this->rows($model);
        foreach ($this->rows($this->read('/spec/ahead/lint-model.json')) as $newer) {
            $at = array_keys(array_column($rules, 'id'), $newer['id'], true);
            if (count($at) > 1) {
                throw new LogicException('spec/ahead: the pin has several rules for ' . $newer['id']);
            }
            if ($at !== [] && $rules[$at[0]] === $newer) {
                throw new LogicException('spec/ahead: the pin already states ' . $newer['id']);
            }
            if ($at === []) {
                $rules = self::insert($rules, $newer);
            } else {
                array_splice($rules, $at[0], 1, [$newer]);
            }
        }

        return ['rules' => $rules] + $model;
    }

    /**
     * The rule catalog with the rows of the rules the pin does not have.
     *
     * @throws \LogicException
     *
     * @return array<string, mixed>
     */
    public function catalog(): array
    {
        $catalog = $this->read('/spec/data/lint-rules.json');
        $rules = $this->rows($catalog);
        foreach ($this->rows($this->read('/spec/ahead/lint-rules.json')) as $newer) {
            if (in_array($newer['id'], array_column($rules, 'id'), true)) {
                throw new LogicException('spec/ahead: the pin already has ' . $newer['id']);
            }
            $rules = self::insert($rules, $newer);
        }

        return ['rules' => $rules] + $catalog;
    }

    /**
     * The short fix of each rule for `lint --llms`.
     *
     * @return array<string, string>
     */
    public function guidance(): array
    {
        return array_filter(
            $this->read('/spec/ahead/lint-guidance.json') + $this->read('/spec/data/lint-guidance.json'),
            is_string(...),
        );
    }

    /**
     * Puts a row in front of the first row of a later id.
     *
     * @phpstan-param list<array{id: string}&array<string, mixed>> $rows
     * @phpstan-param array{id: string}&array<string, mixed> $row
     *
     * @return list<array{id: string}&array<string, mixed>>
     */
    private static function insert(array $rows, array $row): array
    {
        $at = 0;
        while (isset($rows[$at]) && strcmp($rows[$at]['id'], $row['id']) < 0) {
            $at++;
        }
        array_splice($rows, $at, 0, [$row]);

        return $rows;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws \LogicException
     *
     * @return list<array{id: string}&array<string, mixed>>
     */
    private function rows(array $data): array
    {
        $rows = [];
        foreach (is_array($data['rules'] ?? null) ? $data['rules'] : [] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                throw new LogicException('Lint data with a rule that has no id');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $file): array
    {
        $data = json_decode((string)file_get_contents($this->root . $file), true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }
}
