<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\OptionErrorReason;

/**
 * Refuses an option the export of a target does not read; `useColors` of the ANSI export is checked by its caller.
 *
 * @internal
 */
final class ExportOptionNames
{
    /**
     * The options every export reads, beside the target's own.
     *
     * @var array<string>
     */
    private const OPTIONS = ['smartTypography', 'strictLosses', 'allowLosses', 'maxLosses', 'urlPolicy', 'extensions', 'profile'];

    /**
     * C2-T-005: refuses an option that `--option` names and neither the export nor the parse before it reads.
     *
     * @param string $target
     * @param array<int, string> $names
     * @param bool $parses False for a tree as input, which no parse reads.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function checkNamed(string $target, array $names, bool $parses): void
    {
        $read = [
            ...self::OPTIONS,
            'headingShift',
            ...($parses ? ['includes', 'headingIds'] : []),
            ...($target === 'markdown' ? ['social', 'roundtrip'] : []),
        ];
        foreach (array_diff($names, $read) as $name) {
            throw new CarveOptionError($name, 'not read by the ' . $target . ' export', OptionErrorReason::UnreadOption);
        }
    }

    /**
     * @param string $target
     * @param array<int, string> $names
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function check(string $target, array $names): void
    {
        foreach ($names as $name) {
            // C2-H-209: the Markdown export reads `headingShift`; the plain-text and ANSI exports refuse it.
            if ($name === 'headingShift' && $target !== 'markdown') {
                throw new CarveOptionError('headingShift', 'not read by the ' . $target . ' export', OptionErrorReason::UnreadOption);
            }
            // C2-H-126: the Markdown export reads `social`; the plain-text and ANSI exports refuse it as unknown.
            $own = $target === 'markdown' ? ['headingShift', 'social'] : ['headingShift'];
            if (!in_array($name, [...self::OPTIONS, ...$own], true)) {
                throw new CarveOptionError($name, 'unknown option', OptionErrorReason::UnknownOption);
            }
        }
    }
}
