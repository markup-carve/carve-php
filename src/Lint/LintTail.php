<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Option\RuleState;

/**
 * Work split from the engine class without changing its call contract.
 *
 * @internal
 */
trait LintTail
{
/**
 * A leaf block starts its first line's text, and each break ends where the next line's text starts.
 *
 * @param string $type
 * @param \MarkupCarve\Carve\Ast\Value\Position $pos
 * @param \MarkupCarve\Carve\Lint\Context $c
 *
 * @return void
 */
    private static function markContent(string $type, Position $pos, Context $c): void
    {
        $break = $type === 'soft_break' || $type === 'hard_break';
        if (!$break && !isset(self::CONTENT_TYPES[$type])) {
            return;
        }
        $line = $c->lines[($break ? $pos->endLine : $pos->startLine) - 1] ?? null;
        $at = $break ? $pos->endOffset : $pos->startOffset;
        // A caption's paragraph starts behind the caption's own marker, which stays part of the line's text.
        if ($line !== null && ($line->content === null || $at < $line->content)) {
            $line->content = $at;
        }
    }

    /**
     * Reads what the claims can hide from a lint: the containers open at each bare colon run, and the control comments.
     */
    public function readUnclaimed(Document $tree, Context $claimed): void
    {
        $context = new Context($claimed->source, [], self::catalog());
        $context->colonRunsOnly = true;
        $claimed->sourceControls = $this->place($tree, $context, null);
        if (!str_contains($claimed->source, ':::')) {
            return;
        }
        $no = static fn (): bool => false;
        $skip = static function (): void {
        };

        $claimed->sourceColonRuns = (new DataModel($context, $skip, $no, $no, $no, $no, false, '', false))->bareColonRuns();
    }

    /**
     * C2-B-216: the findings no control comment suppresses.
     *
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<int, array<array{0: string, 1: array<string>}>> $controls
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function filter(Context $c, array $controls): array
    {
        $controls = $c->sourceControls ?? $controls;
        $byLine = [];
        foreach ($c->diagnostics as $i => $diagnostic) {
            $byLine[$c->findingLines[$i]][] = $diagnostic;
        }
        $state = [];
        $out = [];
        $count = count($c->lines);
        for ($line = 1; $line <= $count; $line++) {
            foreach ($controls[$line] ?? [] as [$kind, $ids]) {
                if ($kind === 'disable' || $kind === 'enable') {
                    foreach ($ids === [] ? array_keys(Tables::LINT_CATALOG) : $ids as $id) {
                        $state[$id] = $kind === 'disable';
                    }
                }
            }
            foreach ($byLine[$line] ?? [] as $diagnostic) {
                if (!self::suppressed($diagnostic->code->value, $line, $controls, $state)) {
                    $out[] = $diagnostic;
                }
            }
        }

        return $out;
    }

    /**
     * @param string $id
     * @param int $line
     * @param array<int, array<array{0: string, 1: array<string>}>> $controls
     * @param array<string, bool> $state
     *
     * @return bool
     */
    private static function suppressed(string $id, int $line, array $controls, array $state): bool
    {
        foreach ($controls[$line] ?? [] as [$kind, $ids]) {
            if ($kind === 'disable-line' && ($ids === [] || in_array($id, $ids, true))) {
                return true;
            }
        }
        foreach ($controls[$line - 1] ?? [] as [$kind, $ids]) {
            if ($kind === 'disable-next-line' && ($ids === [] || in_array($id, $ids, true))) {
                return true;
            }
        }

        return ($state[$id] ?? false) === true;
    }

    /**
     * @return array<string, array{severity: string, default: string|null, status: string|null}>
     */
    public static function catalog(): array
    {
        return Tables::LINT_CATALOG;
    }

    /**
     * C2-H-137, C2-W-109: the options are checked before any value is read.
     *
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private static function validate(array $options): void
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, ['rules', 'platforms', 'upgrade', 'includes', 'extensions', 'headingIds'], true)) {
                throw new CarveOptionError($name, 'unknown option');
            }
        }
        $platforms = $options['platforms'] ?? null;
        if ($platforms !== null && (!is_array($platforms) || !array_is_list($platforms) || array_diff($platforms, ['github']) !== [])) {
            throw new CarveOptionError('platforms', 'not a list of supported platform names');
        }
        if (isset($options['upgrade']) && !is_bool($options['upgrade'])) {
            throw new CarveOptionError('upgrade', 'not a boolean');
        }
        $rules = $options['rules'] ?? null;
        if ($rules === null) {
            return;
        }
        if (!is_array($rules) || ($rules !== [] && array_is_list($rules))) {
            throw new CarveOptionError('rules', 'not a map');
        }
        foreach ($rules as $name => $value) {
            if (!isset(Tables::LINT_CATALOG[$name]) || !is_string($value) || RuleState::tryFrom($value) === null) {
                throw new CarveOptionError('rules', 'invalid rule ' . $name);
            }
        }
    }
}
