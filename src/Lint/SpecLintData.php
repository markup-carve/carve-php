<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use LogicException;

/**
 * The pinned lint data of `spec/data` with the rulings newer than the pin from `spec/ahead`. A rule of
 * `spec/ahead` that the pin already states is stale: reading the data refuses it, and it has to leave the file.
 *
 * @phpstan-type ModelRule array{id: string, over: string, types?: list<string>}
 * @phpstan-type CatalogRow array{
 *     id: string, clauses: list<string>, default?: string, messages?: list<string|array{text: string}>,
 *     fix?: array{before: string, after: string},
 * }
 *
 * @internal
 */
final class SpecLintData
{
    private readonly string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? dirname(__DIR__, 2);
    }

    /**
     * The rules of the lint model, where a newer rule replaces the pinned rule of its id and record kind in place or stands
     * at its place by id, and the named sets of the model (`text_leaves`, `verbatim_leaves`, ...).
     *
     * @throws \LogicException
     *
     * @return array{rules: list<ModelRule>, sets: array<string, array<string>>}
     */
    public function model(): array
    {
        /** @var array{rules: list<ModelRule>, ...<string, string|list<string>|list<array<string, string>>>} $model */
        $model = json_decode($this->text('data/lint-model.json'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array{rules: list<ModelRule>} $ahead */
        $ahead = json_decode($this->text('ahead/lint-model.json'), true, 512, JSON_THROW_ON_ERROR);
        $rules = $model['rules'];
        foreach ($ahead['rules'] as $newer) {
            $place = $this->placeOf($newer['id'], array_column($rules, 'id'));
            $replaced = 0;
            foreach ($rules as $at => $rule) {
                if ($rule === $newer) {
                    throw new LogicException('spec/ahead: the pin already states ' . $newer['id']);
                }
                if ($rule['id'] === $newer['id'] && $rule['over'] === $newer['over']) {
                    $place = $at;
                    $replaced = 1;
                }
            }
            array_splice($rules, $place, $replaced, [$newer]);
        }
        $sets = [];
        foreach ($model as $name => $value) {
            if (is_array($value) && $value !== [] && array_filter($value, is_string(...)) === $value) {
                $sets[$name] = $value;
            }
        }

        return ['rules' => $rules, 'sets' => $sets];
    }

    /**
     * The rows of the rule catalog, with those of the rules the pin does not have.
     *
     * @throws \LogicException
     *
     * @return list<CatalogRow>
     */
    public function catalog(): array
    {
        /** @var array{rules: list<CatalogRow>} $catalog */
        $catalog = json_decode($this->text('data/lint-rules.json'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array{rules: list<CatalogRow>} $ahead */
        $ahead = json_decode($this->text('ahead/lint-rules.json'), true, 512, JSON_THROW_ON_ERROR);
        $rows = $catalog['rules'];
        foreach ($ahead['rules'] as $newer) {
            $ids = array_column($rows, 'id');
            if (in_array($newer['id'], $ids, true)) {
                throw new LogicException('spec/ahead: the pin already has ' . $newer['id']);
            }
            array_splice($rows, $this->placeOf($newer['id'], $ids), 0, [$newer]);
        }

        return $rows;
    }

    /**
     * The short fix of each rule for `lint --llms`.
     *
     * @return array<string, string>
     */
    public function guidance(): array
    {
        /** @var array<string, string> $pinned */
        $pinned = json_decode($this->text('data/lint-guidance.json'), true, 8, JSON_THROW_ON_ERROR);
        /** @var array<string, string> $ahead */
        $ahead = json_decode($this->text('ahead/lint-guidance.json'), true, 8, JSON_THROW_ON_ERROR);

        return $ahead + $pinned;
    }

    /**
     * The index of the first row of a later id.
     *
     * @param string $id
     * @param list<string> $ids
     */
    private function placeOf(string $id, array $ids): int
    {
        foreach ($ids as $at => $own) {
            if (strcmp($own, $id) > 0) {
                return $at;
            }
        }

        return count($ids);
    }

    private function text(string $file): string
    {
        return (string)file_get_contents($this->root . '/spec/' . $file);
    }
}
