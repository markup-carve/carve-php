<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TypeRatchetTest extends TestCase
{
    public function testAnUncountedSuppressionCannotEnterTheBaseline(): void
    {
        $this->expectException(RuntimeException::class);
        (new TypeRatchet())->phpstanBaselineCount("parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#error#'\n");
    }

    public function testAnInlineSuppressionCannotEnterTheBaseline(): void
    {
        $this->expectException(RuntimeException::class);
        (new TypeRatchet())->phpstanBaselineCount("parameters:\n\tignoreErrors:\n\t\t- '#error#'\n");
    }

    public function testStaticMethodsInAnonymousClassesCountAsSourceDebt(): void
    {
        $counts = (new TypeRatchet())->count(__DIR__ . '/fixtures');

        self::assertSame(1, $counts['source']['static_methods']);
    }

    public function testKindComparesCountEachStringLiteralAKindIsComparedWith(): void
    {
        $counts = (new TypeRatchet())->count(__DIR__ . '/fixtures');

        self::assertSame(7, $counts['source']['kind_compares']);
        self::assertSame(0, $counts['source']['files_over_800_lines']);
    }

    public function testAnUnterminatedLastLineCountsTowardTheFileLimit(): void
    {
        $directory = sys_get_temp_dir() . '/carve-ratchet-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/long.php';
        file_put_contents($file, "<?php\n" . str_repeat("\n", 799) . '// line 801');
        try {
            $counts = (new TypeRatchet())->count($directory);
        } finally {
            unlink($file);
            rmdir($directory);
        }

        self::assertSame(1, $counts['source']['files_over_800_lines']);
    }

    public function testOnlyADifferenceTheBaseHasTooIsInherited(): void
    {
        $counts = static fn (int $mixed): array => ['source' => ['mixed' => $mixed]];
        $ratchet = new TypeRatchet();

        self::assertSame([], $ratchet->ownDifferences($counts(12), $counts(12), null, null));
        self::assertSame(['source.mixed'], $ratchet->ownDifferences($counts(12), $counts(10), null, null));
        self::assertSame([], $ratchet->ownDifferences($counts(12), $counts(10), $counts(10), $counts(12)));
        self::assertSame(['source.mixed'], $ratchet->ownDifferences($counts(13), $counts(10), $counts(10), $counts(12)));
        self::assertSame(['source.mixed'], $ratchet->ownDifferences($counts(12), $counts(10), $counts(12), $counts(12)));
        self::assertSame(['source.mixed'], $ratchet->ownDifferences($counts(12), [], $counts(12), $counts(12)));
    }

    public function testStaticPropertiesAndStaticVariablesCountAsSourceDebt(): void
    {
        $counts = (new TypeRatchet())->count(__DIR__ . '/fixtures');

        self::assertSame(2, $counts['source']['static_properties']);
        self::assertSame(0, $counts['public']['static_properties']);
    }
}
