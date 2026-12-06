<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7422: a table cell reference whose key holds a pipe is written inline, as the 0.1 importers wrote it.
 */
final class GfmTableCellPipeReference7422Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function shapes(): array
    {
        return [
            'definition before the table' => [
                "[a|b]: /u\n\n| [t][a\\|b] |\n|---|\n",
                "|= [t](/u) |\n\n[a|b]: /u\n",
            ],
            'definition after the table' => [
                "| [t][a\\|b] |\n|---|\n\n[a|b]: /u\n",
                "|= [t](/u) |\n\n[a|b]: /u\n",
            ],
            'beside a reference without a pipe' => [
                "[a|b]: /u\n\n| [t][a\\|b] | [t] [x] |\n|---|---|\n\n[x]: /v\n",
                "|= [t](/u) |= [t] [x] |\n\n[a|b]: /u\n\n[x]: /v\n",
            ],
            'image with a title' => [
                "[a|b]: /u \"T\"\n\n| ![t][a\\|b] |\n|---|\n",
                "|= ![t](/u \"T\") |\n\n[a|b]: /u \"T\"\n",
            ],
            'quoted table' => [
                "[a|b]: /u\n\n> | [t][a\\|b] |\n> |---|\n",
                "> |= [t](/u) |\n\n[a|b]: /u\n",
            ],
            'body row of a listed table' => [
                "[a|b]: /u\n\n- | x |\n  |---|\n  | [t][a\\|b] |\n",
                "- |= x |\n  | [t](/u) |\n\n[a|b]: /u\n",
            ],
            'collapsed form' => [
                "[a|b]: /u\n\n| [a\\|b][] |\n|---|\n",
                "|= [a\\|b](/u) |\n\n[a|b]: /u\n",
            ],
            'shortcut form' => [
                "[a|b]: /u\n\n| [a\\|b] |\n|---|\n",
                "|= [a\\|b](/u) |\n\n[a|b]: /u\n",
            ],
            'paragraph keeps the reference' => [
                "[a|b]: /u\n\n[t][a|b]\n",
                "[t][a|b]\n\n[a|b]: /u\n",
            ],
        ];
    }

    #[DataProvider('shapes')]
    public function testCellReferenceWithADecodedPipeIsWrittenInline(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
