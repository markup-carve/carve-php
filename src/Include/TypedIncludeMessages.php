<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\Message;
use function is_array;

/**
 * The messages of include failures (C2-N-013: a message never shows a host path).
 *
 * @internal
 */
final readonly class TypedIncludeMessages
{
    public function __construct(private int $depthLimit, private int $byteLimit, private int $countLimit)
    {
    }

    public function failure(DiagnosticCode $code, IncludeNode $node): string
    {
        return Message::fill($code->value, ['path' => $this->shownPath($node->path)] + $this->slots($code, $node));
    }

    /**
     * The message of `include-budget` for an include past the count cap (C2-N-067).
     */
    public function countSpent(IncludeNode $node): string
    {
        $slots = ['path' => $this->shownPath($node->path), 'limit' => $this->countLimit];

        return Message::fill(DiagnosticCode::IncludeBudget->value, $slots, 1);
    }

    private function shownPath(string $path): string
    {
        return str_starts_with($path, '/') ? '[absolute path]'
            : (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $path) === 1 ? '[URI]' : $path);
    }

    /**
     * @return array<string, string|int>
     */
    private function slots(DiagnosticCode $code, IncludeNode $node): array
    {
        return match ($code) {
            DiagnosticCode::IncludeOptionInvalid => [
                'option' => $node->invalid[0] ?? '',
                'reason' => 'is not a valid option',
            ],
            DiagnosticCode::IncludeSelectionConflict => ['reason' => $this->conflictReason($node)],
            DiagnosticCode::IncludeDepth => ['limit' => $this->depthLimit],
            DiagnosticCode::IncludeBudget => ['limit' => $this->byteLimit],
            DiagnosticCode::IncludeSection => ['name' => $node->section ?? ''],
            DiagnosticCode::IncludeRegionInvalid => [
                'name' => $node->options->region ?? '',
                'reason' => 'is missing or its markers do not pair',
            ],
            DiagnosticCode::IncludeColsInvalid => ['reason' => 'names a column the table does not have'],
            DiagnosticCode::IncludeColsDuplicate => ['name' => $this->duplicateColumn($node->options?->cols)],
            default => [],
        };
    }

    private function conflictReason(IncludeNode $node): string
    {
        $options = $node->options;
        if ($node->section !== null && $options?->code !== null) {
            return 'a section and @code exclude each other';
        }

        return $options?->rows !== null || $options?->cols !== null
            ? '@rows and @cols need a code include of a csv or tsv table' : 'a directive takes at most one selection';
    }

    /**
     * @param array<string>|string|null $cols
     */
    private function duplicateColumn(array|string|null $cols): string
    {
        $seen = [];
        $list = is_array($cols) ? $cols : ($cols === null ? [] : explode(',', $cols));
        foreach ($list as $name) {
            $name = trim($name);
            if (isset($seen[$name])) {
                return $name;
            }
            $seen[$name] = true;
        }

        return '';
    }
}
