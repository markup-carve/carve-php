<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a leaf block takes its authored source where the group then reads back, also where the reported loss stands
 * on another node, and before any lazy line does.
 */
final class AuthoredLeafRestoreTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'sign in a nested item' => ["[^\u{E9}]: ---->\n- *\n - +\n", "[^\u{E9}]: ---->\n- *\n\n  - +\n"],
            'sign below a text item' => ["[^e]: ---->\n- a\n - +\n", "[^e]: ---->\n- a\n\n  - +\n"],
            'lazy lines beside a comment item' => ["[^f]: *d\n- */\n*b*\\*\n - %%\n", "[^f]: *d\n- */\n*b*\\*\n\n  - %%\n"],
            'lazy lines beside a text item' => ["[^f]: *d\n- */\n*b*\\*\n - x\n", "[^f]: *d\n- */\n*b*\\*\n\n  - x\n"],
            'fuzz input 3133' => [
                "[^f]: ^[note]\\*\$`m`_e_--%% c %%word\n- {.c}--/i/\\**b*{.c}/i/\n- [s]{#i}[s]{#i}*b*\\*[^f]\n  - %% c %%x`c`\n",
                "[^f]: ^[note]\\*\$`m`_e_--%% c %%word\n- {.c}--/i/\\**b*{.c}/i/\n- [s]{#i}[s]{#i}*b*\\*[^f]\n\n  - %% c %%x`c`\n",
            ],
        ];
    }

    #[DataProvider('sources')]
    public function testFormat(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }
}
