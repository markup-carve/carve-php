<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Lint\Linter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SlashEmphasisAcrossLinesTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function cases(): array
    {
        return [
            'bare slash across lines' => ["open /help\nand his/ her account", ['slash-emphasis-across-lines']],
            'braced slash across lines' => ["an {/italic phrase that\nwraps/} here", []],
            'same-line slash' => ['an /italic/ word and his/her account', []],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testSlashEmphasisLint(string $source, array $expected): void
    {
        $codes = [];
        foreach (Linter::lint($source, ['rules' => ['slash-emphasis-across-lines' => 'on']]) as $diagnostic) {
            if ($diagnostic->code->value === 'slash-emphasis-across-lines') {
                $codes[] = $diagnostic->code->value;
            }
        }

        self::assertSame($expected, $codes);
    }
}
