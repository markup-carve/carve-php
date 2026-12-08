<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * C2-T-062: the `lint --llms` summary of a run, grouped by rule.
 *
 * @internal
 */
final class LintSummary
{
    /**
     * @var string
     */
    private const RULES = '/spec/data/lint-rules.json';

    /**
     * @var string
     */
    private const GUIDANCE = '/spec/data/lint-guidance.json';

    /**
     * @var int
     */
    private const MAX_GROUPS = 20;

    /**
     * @var int
     */
    private const MAX_BYTES = 3900;

    /**
     * @var int
     */
    private const MAX_LOCATIONS = 8;

    /**
     * @var int
     */
    private const MAX_GUIDANCE = 160;

    /**
     * @var int
     */
    private const GUIDANCE_KEEP = 76;

    /**
     * @var int
     */
    private const MAX_FILE = 80;

    /**
     * @var array<string>
     */
    private const VERBS = [
        'use', 'change', 'add', 'remove', 'link', 'check', 'give', 'write', 'close', 'escape',
        'replace', 'rename', 'move', 'make', 'set', 'mark', 'wrap', 'enable', 'disable',
        'open', 'delete', 'quote', 'separate', 'indent', 'correct', 'specify', 'choose',
    ];

    /**
     * @var array<string, array{clauses: list<string>, message: string}>
     */
    private array $rules = [];

    /**
     * @var array<string, string>
     */
    private array $guidance;

    public function __construct()
    {
        $root = dirname(__DIR__, 2);
        /** @var array{rules: list<array{id: string, clauses: list<string>, messages?: list<string|array{text: string}>}>} $catalog */
        $catalog = json_decode((string)file_get_contents($root . self::RULES), true, 64, JSON_THROW_ON_ERROR);
        foreach ($catalog['rules'] as $row) {
            $first = $row['messages'][0] ?? '';
            $this->rules[$row['id']] = ['clauses' => $row['clauses'], 'message' => is_string($first) ? $first : $first['text']];
        }
        /** @var array<string, string> $guidance */
        $guidance = json_decode((string)file_get_contents($root . self::GUIDANCE), true, 8, JSON_THROW_ON_ERROR);
        $this->guidance = $guidance;
    }

    /**
     * The summary of a run from the `{file, diagnostics}` record of each file, as `lint --json` writes it.
     *
     * @param array<array<string, mixed>> $records
     * @param int $fileCount The files of the run.
     */
    public function ofRecords(array $records, int $fileCount): string
    {
        $findings = [];
        /** @var array<array{file: string, diagnostics: list<array{code: string, line?: int, column?: int, file?: string}>}> $lintRecords */
        $lintRecords = $records;
        foreach ($lintRecords as $record) {
            foreach ($record['diagnostics'] as $row) {
                $findings[] = new LintSummaryFinding(
                    $row['code'],
                    $row['line'] ?? null,
                    $row['column'] ?? null,
                    $row['file'] ?? ($fileCount > 1 ? $record['file'] : null),
                );
            }
        }

        return $this->summary($findings);
    }

    /**
     * @param array<\MarkupCarve\Carve\Cli\LintSummaryFinding> $findings
     */
    public function summary(array $findings): string
    {
        if ($findings === []) {
            return 'No lint findings.';
        }
        $groups = [];
        foreach ($findings as $finding) {
            $groups[$finding->code][] = $finding;
        }
        ksort($groups, SORT_STRING);
        $count = count($findings);
        $text = $count . ' lint finding' . ($count === 1 ? '' : 's') . ' across ' . count($groups)
            . ' rule' . (count($groups) === 1 ? '' : 's') . '.';
        $shown = 0;
        foreach ($groups as $code => $entries) {
            $row = $this->groupRow((string)$code, $entries);
            if ($shown === self::MAX_GROUPS || strlen($text) + 1 + strlen($row) > self::MAX_BYTES) {
                break;
            }
            $text .= "\n" . $row;
            $shown++;
        }
        if ($shown < count($groups)) {
            $text .= "\nTruncated: " . (count($groups) - $shown) . ' rules omitted.';
        }

        return $text;
    }

    /**
     * @param string $code
     * @param array<\MarkupCarve\Carve\Cli\LintSummaryFinding> $entries
     */
    private function groupRow(string $code, array $entries): string
    {
        $rule = $this->rules[$code] ?? null;
        $clauses = $rule !== null && $rule['clauses'] !== [] ? implode(', ', $rule['clauses']) : 'clause unavailable';
        $fix = $this->guidance[$code] ?? $this->shortGuidance($rule['message'] ?? '', $code);
        $locations = [];
        foreach (array_slice($entries, 0, self::MAX_LOCATIONS) as $entry) {
            if ($entry->line !== null && $entry->column !== null) {
                $locations[] = ($entry->file !== null ? $this->shortFile($entry->file) . ':' : '') . $entry->line . ':' . $entry->column;
            }
        }
        $more = count($entries) > self::MAX_LOCATIONS ? ', +' . (count($entries) - self::MAX_LOCATIONS) . ' more' : '';

        return $code . ' (' . count($entries) . ') [' . $clauses . "]\n  Fix: " . $fix . "\n  At: " . implode(', ', $locations) . $more;
    }

    private function shortGuidance(string $message, string $code): string
    {
        $remedy = null;
        foreach (array_reverse(preg_split('/[.;]\s+/u', trim($message)) ?: []) as $sentence) {
            $first = preg_split('/\s+/u', trim($sentence))[0] ?? '';
            if (in_array(strtolower($first), self::VERBS, true)) {
                $remedy = $sentence;

                break;
            }
        }
        $line = $remedy !== null && !str_contains($remedy, '${')
            ? (string)preg_replace('/\s+/u', ' ', trim($remedy))
            : 'Check ' . $code . ' at the listed positions against its clause.';
        if (mb_strlen($line, 'UTF-8') <= self::MAX_GUIDANCE) {
            return $line;
        }

        return mb_substr($line, 0, self::GUIDANCE_KEEP, 'UTF-8') . ' ... ' . mb_substr($line, -self::GUIDANCE_KEEP, null, 'UTF-8');
    }

    private function shortFile(string $file): string
    {
        $escaped = implode('', array_map($this->escapeChar(...), mb_str_split($file, 1, 'UTF-8')));
        if (mb_strlen($escaped, 'UTF-8') <= self::MAX_FILE) {
            return $escaped;
        }

        return mb_substr($escaped, 0, 25, 'UTF-8') . '...' . mb_substr($escaped, -50, null, 'UTF-8');
    }

    private function escapeChar(string $char): string
    {
        $named = ['\\' => '\\\\', "\n" => '\n', "\r" => '\r', "\t" => '\t'][$char] ?? null;
        if ($named !== null) {
            return $named;
        }
        $code = mb_ord($char, 'UTF-8');
        $control = $code <= 0x1F || ($code >= 0x7F && $code <= 0x9F) || $code === 0x61C
            || ($code >= 0x200E && $code <= 0x200F) || ($code >= 0x2028 && $code <= 0x202E)
            || ($code >= 0x2066 && $code <= 0x2069);

        return $control ? sprintf('\u%04X', $code) : $char;
    }
}
