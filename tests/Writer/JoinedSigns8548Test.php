<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8548 (C2-W-090, C2-W-117): a text that joins the sign beside it takes a backslash, and an alt text that loses a
 * carriage return has its own loss.
 */
final class JoinedSigns8548Test extends TestCase
{
    /**
     * @return array<int, array{string, string, list<string>}>
     */
    public static function writes(): array
    {
        return [
            ['<----\--->', "<----\\--->\n", []],
            ['<----\---', "<----\\---\n", []],
            ['----\--->', "----\\--->\n", []],
            ['--\>-\<--', "--\\>-\\<--\n", []],
            ["*[a]: Alpha\n\nz\\---->", "*[a]: Alpha\n\nz\\---->\n", []],
            ["<----\\--->...\r", "<----\\--->...\r\n", ['field-unspellable /children/0/children/3/value']],
            [
                "![x\r\r\ny](u)\\---->x\r",
                "![x\r\ny](u)\\---->x\r\n",
                ['field-unspellable /children/0/children/0/alt', 'field-unspellable /children/0/children/3/value'],
            ],
            ["![x\r\r\ny](u)", "![x\r\ny](u)\n", ['field-unspellable /children/0/children/0/alt']],
        ];
    }

    /**
     * @param string $input
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('writes')]
    public function testAWriteFromTheTreeKeepsTheSigns(string $input, string $source, array $losses): void
    {
        $result = Carve::writeWithDiagnostics(Carve::parse($input));

        self::assertSame([$source, $losses], [$result->source, self::losses($result)]);
    }

    public function testAFormatReportsOnlyTheCarriageReturns(): void
    {
        $arrow = Carve::formatWithDiagnostics("<----\\--->\r");
        $image = Carve::formatWithDiagnostics("![x\r\r\ny](u)\\---->x\r");

        self::assertSame(["<----\\--->\r\n", ['field-unspellable /children/0/children/2/value']], [$arrow->source, self::losses($arrow)]);
        self::assertSame("![x\r\ny](u)\\---->x\r\n", $image->source);
        self::assertSame(
            ['field-unspellable /children/0/children/0/alt', 'field-unspellable /children/0/children/3/value'],
            self::losses($image),
        );
    }

    /**
     * @return array<string>
     */
    private static function losses(WriteResult $result): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value . ' ' . $d->path, $result->diagnostics);
    }
}
