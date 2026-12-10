<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;

/**
 * The known failures of `tests/HELD.md`. A held case still runs: it is skipped while an assertion fails and fails once it
 * passes, so its line goes the moment the case is fixed. Any other error still fails it.
 */
final class Held
{
    /**
     * @var array<string, string>|null
     */
    private static ?array $reasons = null;

    /**
     * Runs `$case`, which asserts the expected behavior of `$id`, and holds its failure when HELD.md names `$id`.
     *
     * @param string $id
     * @param \Closure(): void $case
     */
    public static function run(string $id, Closure $case): void
    {
        $reason = self::reasons()[$id] ?? null;
        if ($reason === null) {
            $case();

            return;
        }
        try {
            $case();
        } catch (SkippedTest|IncompleteTest $e) {
            throw $e;
        } catch (AssertionFailedError) {
            Assert::markTestSkipped('held: ' . $reason);
        }
        Assert::fail($id . ' now passes, remove it from HELD.md');
    }

    /**
     * @return array<string, string>
     */
    private static function reasons(): array
    {
        if (self::$reasons === null) {
            $reasons = [];
            foreach (file(__DIR__ . '/../HELD.md', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $reasons[$parts[0]] = trim($parts[1]);
                }
            }
            self::$reasons = $reasons;
        }

        return self::$reasons;
    }
}
