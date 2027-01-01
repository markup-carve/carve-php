<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup as TypedDiffMarkup;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * The notes section of the array-backed render diff, at the directive that places it (C2-H-158) or behind the blocks.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Step from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
trait DiffRendererNotes
{
    /**
     * The sections: the old one with the after options and title ids, the old one inert, and the new one.
     *
     * @var array{live: string, old: string, next: string}
     */
    private array $sections = ['live' => '', 'old' => '', 'next' => ''];

    /**
     * Whether no block so far placed the section of that side.
     */
    private bool $oldUnplaced = true;

    private bool $nextUnplaced = true;

    private function readNotes(): void
    {
        $this->sections['next'] = $this->noteSection(false);
        $this->oldTargets->titlesOf = $this->nextTargets;
        $this->sections['live'] = $this->noteSection(true);
        $this->oldTargets->titlesOf = null;
        if ($this->sections['live'] !== '') {
            $this->sections['old'] = $this->markup->inert($this->noteSection(true, true));
        }
    }

    private function noteSection(bool $old, bool $deleted = false): string
    {
        $doc = $old ? $this->old : $this->next;
        $wire = ($this->options['profile'] ?? RenderProfile::Full->value) === RenderProfile::Full->value
            ? $doc : DiffTaskLabels::strip($doc);
        $targets = $old ? $this->oldTargets : $this->nextTargets;
        $targets->section = '';
        Engine::render($wire, $deleted ? $this->oldOptions() : $this->options, fragment: $targets);

        return $targets->section;
    }

    /**
     * C2-H-219: an annotation of the render, such as a source line, makes no change.
     */
    private function bothSections(): string
    {
        $markup = new TypedDiffMarkup();
        $same = $markup->unannotated($this->sections['live']) === $markup->unannotated($this->sections['next']);

        return $same ? $this->sections['next'] : $this->markup->replaced($this->sections['old'], $this->sections['next']);
    }

    /**
     * The sections that no directive placed.
     */
    private function notesBehind(): string
    {
        if ($this->oldUnplaced && $this->nextUnplaced) {
            return $this->bothSections();
        }

        return $this->markup->replaced(
            $this->oldUnplaced ? $this->sections['old'] : '',
            $this->nextUnplaced ? $this->sections['next'] : '',
        );
    }

    /**
     * @phpstan-param Step $step
     *
     * @param array<string, Json> $step
     * @param string|null $template What a definition writes for its run.
     */
    private function documentStep(array $step, ?string $template): string
    {
        return $this->inFiles($step['old'] ?? null, $step['next'] ?? null, fn (): string => $this->stepInFile($step, $template));
    }

    /**
     * @phpstan-param Step $step
     *
     * @param array<string, Json> $step
     * @param string|null $template
     */
    private function stepInFile(array $step, ?string $template): string
    {
        if ($template !== null) {
            return self::equal($step['old'] ?? null, $step['next'] ?? null) ? $template : $this->markup->mark('new', $template, true);
        }
        $old = $step['old'] ?? null;
        $next = $step['next'] ?? null;
        $before = $old !== null && $this->oldUnplaced && $this->sections['live'] !== '' ? $this->placed($old, true) : null;
        $after = $next !== null && $this->nextUnplaced && $this->sections['next'] !== '' ? $this->placed($next, false) : null;
        if ($before === null && $after === null) {
            $html = $this->blockStep($step);
        } else {
            $this->oldUnplaced = $this->oldUnplaced && $before === null;
            $this->nextUnplaced = $this->nextUnplaced && $after === null;
            $html = $old !== null && $next !== null && $before !== null && $after !== null
                ? $this->placedPair($old, $next)
                : $this->markup->replaced(
                    $before !== null ? $this->withSection($before, $this->sections['old'])
                        : ($old === null ? '' : $this->fragment($old, true)),
                    $after !== null ? $this->withSection($after, $this->sections['next'])
                        : ($next === null ? '' : $this->fragment($next)),
                );
        }

        return $html;
    }

    /**
     * The fragment of a block that places the notes, with the place of the section; null for any other block.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<string, Json> $node
     * @param bool $deleted
     */
    private function placed(array $node, bool $deleted): ?string
    {
        if (NodeType::tryFrom($node['type']) !== NodeType::Directive) {
            return null;
        }
        $html = $this->fragment($node, $deleted, places: true);

        return str_contains($html, DiffFragmentTargets::PLACE) ? $html : null;
    }

    /**
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     *
     * @param array<string, Json> $old
     * @param array<string, Json> $next
     */
    private function placedPair(array $old, array $next): string
    {
        $blocks = $this->blockSteps($old['children'] ?? [], $next['children'] ?? []);

        return $blocks . ($blocks === '' ? '' : "\n") . $this->bothSections();
    }

    /**
     * `$html` with `$section` at its place.
     */
    private function withSection(string $html, string $section): string
    {
        return str_replace(DiffFragmentTargets::PLACE, $section, $html);
    }
}
