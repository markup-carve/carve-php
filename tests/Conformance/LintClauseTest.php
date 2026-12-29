<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\LintCaseAssertions;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LintClauseTest extends TestCase
{
    use LintCaseAssertions;

    /**
     * Cases of a ruling this engine has not implemented yet; the run fails as soon as one passes.
     *
     * @var array<string, string>
     */
    private const KNOWN_FAIL = [
        'CC-717' => 'carve#8881: the next pin splits the row over two rules',
        'CC-1819' => 'carve#8881: the next pin splits the row over two rules',
    ];

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            if (($case['kind'] ?? null) === 'lint') {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testPinnedLintClause(array $case): void
    {
        if (in_array($case['id'], ['CC-813', 'CC-891'], true)) {
            $this->markTestSkipped('The pinned cases disagree on this diagnostic range; see _SPEC_GAPS.md.');
        }
        $owner = self::KNOWN_FAIL[$case['id']] ?? null;
        if ($owner !== null) {
            try {
                $this->checkLintCase($case);
            } catch (AssertionFailedError) {
                $this->addToAssertionCount(1);

                return;
            }
            $this->fail($case['id'] . ' passes now: remove it from KNOWN_FAIL (' . $owner . ')');
        }
        $this->checkLintCase($case);
    }
}
