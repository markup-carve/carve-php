<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriterTicket6728Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function regionLines(): array
    {
        return [
            'tab end marker' => ["- e\n%%\t#endregion\n", "- e\n\n%% \t#endregion\n"],
            'two tabs' => ["- e\n%%\t\t#endregion\n", "- e\n\n%% \t\t#endregion\n"],
            'named end marker' => ["- e\n%%\t#endregion name\n", "- e\n\n%% \t#endregion name\n"],
            'start marker' => ["- e\n%%\t#region name\n", "- e\n\n%% \t#region name\n"],
        ];
    }

    #[DataProvider('regionLines')]
    public function testRegionLineClosesTheList(string $input, string $expected): void
    {
        $result = Writer::formatWithDiagnostics($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
