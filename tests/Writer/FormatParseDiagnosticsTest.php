<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports the unclosed-fence finding assertion in 0.1.18 tests/AttachedCodeFenceBlankTest.php to the 0.2 formatter.
 */
final class FormatParseDiagnosticsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function openFences(): iterable
    {
        yield 'code' => ["```\nq", "```\nq\n```\n", 'unclosed-code-fence'];
        yield 'comment' => ["%%%\nq", "%%%\nq\n%%%\n", 'unclosed-comment-fence'];
        yield 'div' => [":::\nq", ":::\nq\n:::\n", 'unclosed-container-fence'];
    }

    #[DataProvider('openFences')]
    public function testFormatKeepsParseFindingAfterClosingAnOpenFence(string $input, string $source, string $code): void
    {
        $result = Carve::formatWithDiagnostics($input);

        self::assertSame($source, $result->source);
        self::assertSame([$code], $result->codes());
        self::assertSame('parse', $result->diagnostics[0]->channel->value);
        self::assertSame('/children/0', $result->diagnostics[0]->path);
    }

    public function testNestedFindingsStandInDocumentOrder(): void
    {
        $result = Carve::formatWithDiagnostics("- ::: box\n  %%%%\n%% j\n  x\n");

        self::assertSame(
            ['unclosed-container-fence', 'unclosed-comment-fence'],
            $result->codes(),
        );
    }
}
