<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedTreeCheck;
use MarkupCarve\Carve\Merge\MergeResult;
use MarkupCarve\Carve\Merge\TreeMerge;
use MarkupCarve\Carve\Preservation\TablePreservation;
use MarkupCarve\Carve\Preservation\TablePreservationOptions;
use MarkupCarve\Carve\Preservation\TableTarget;
use MarkupCarve\Carve\ReversiblePatch\ReversiblePatcher;
use MarkupCarve\Carve\ReversiblePatch\TreeChangeSummary;
use stdClass;
use function in_array;

/**
 * The tree merge, reversible patch, source patch and table preservation calls of `Carve` (C2-T-063 to C2-T-075) on
 * readonly trees and typed options.
 *
 * @internal
 */
final class TreeChanges
{
    public function merge(Document $base, Document $ours, Document $theirs, ?TypedOptions $options): MergeResult
    {
        $reader = $this->checkedReader($options, $base, $ours, $theirs);

        return (new TreeMerge())->merge(
            Carve::encodeTree($base),
            Carve::encodeTree($ours),
            Carve::encodeTree($theirs),
            static fn (string $json): Document => TreeReader::document($json, $reader),
        );
    }

    public function patcher(?TypedOptions $options, Document ...$trees): ReversiblePatcher
    {
        $reader = $this->checkedReader($options, ...$trees);

        return new ReversiblePatcher(
            static fn (Document $tree): string => Carve::encodeTree($tree),
            static fn (string $json): Document => TreeReader::document($json, $reader),
        );
    }

    /**
     * @return array<\MarkupCarve\Carve\ReversiblePatch\TreeChange>
     */
    public function summary(Document $before, Document $after, ?TypedOptions $options): array
    {
        $this->checkedReader($options, $before, $after);
        $old = json_decode(Carve::encodeTree($before), false, 100000, JSON_THROW_ON_ERROR);
        $new = json_decode(Carve::encodeTree($after), false, 100000, JSON_THROW_ON_ERROR);

        return $old instanceof stdClass && $new instanceof stdClass ? (new TreeChangeSummary($old, $new))->changes() : [];
    }

    public function tablePreservation(
        TableTarget $target,
        ?TypedOptions $options,
        ?TablePreservationOptions $run,
    ): TablePreservation {
        $settings = ($run ?? new TablePreservationOptions())->toArray() + (new OptionsConverter($options))->toSelectedArray();

        return new TablePreservation($target, $settings, $options, $run);
    }

    /**
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param array<string> $allowed
     *
     * @throws \MarkupCarve\Carve\CarveOptionError An option outside `$allowed`.
     */
    public function only(?TypedOptions $options, array $allowed): TypedOptions
    {
        foreach (array_keys((new OptionsConverter($options))->toSelectedArray()) as $name) {
            if (!in_array($name, $allowed, true)) {
                throw new CarveOptionError($name, 'unknown option', OptionErrorReason::UnknownOption);
            }
        }

        return $options ?? TypedOptions::defaults();
    }

    /**
     * Validates each tree with the tree options of `$options` and returns the reader options.
     *
     * @return array{extensions?: array<\MarkupCarve\Carve\Extension\ExtensionDefinition|string>}
     */
    private function checkedReader(?TypedOptions $options, Document ...$trees): array
    {
        foreach ($trees as $tree) {
            Carve::validateTree($tree, $options);
        }
        if ($options !== null) {
            (new OptionsConverter($options))->assertFor(['tree']);
        }

        return (new TypedTreeCheck($options === null ? [] : $options->extensions))->reader();
    }
}
