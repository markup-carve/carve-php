<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class StanzaPrefix8338Test extends TestCase
{
    public function testStanzaContinuationsKeepTheirContainer(): void
    {
        $cases = [
            [
                "<blockquote><div class=\"line-block\" data-carve-line-block=\"\"><p><code>a\n%% c\nb</code></p></div></blockquote>",
                "> ::: |\n> `a\n> %% c\n> b`\n> :::\n",
                '/children/0/children/0/children/0/children/0',
            ],
            [
                "<blockquote><div class=\"line-block\" data-carve-line-block=\"\"><p><code>x</code><code>a\n\nb</code></p>"
                    . '</div></blockquote>',
                "> ::: |\n> `xa\n>\n> b`\n> :::\n",
                '/children/0/children/0/children/0/children/1',
            ],
            [
                "<blockquote><div class=\"line-block\" data-carve-line-block=\"\"><p><em><code>a\n%% c\nb</code></em></p>"
                    . '</div></blockquote>',
                "> ::: |\n> /`a\n> %% c\n> b`/\n> :::\n",
                '/children/0/children/0/children/0/children/0/children/0',
            ],
            [
                "<ul><li><div class=\"line-block\" data-carve-line-block=\"\"><p><code>a\n%% c\nb</code></p></div></li></ul>",
                "- ::: |\n  `a\n  %% c\n  b`\n  :::\n",
                '/children/0/children/0/children/0/children/0/children/0',
            ],
            [
                "<blockquote><ul><li><div class=\"line-block\" data-carve-line-block=\"\"><p><code>a\n\nb</code></p></div>"
                    . '</li></ul></blockquote>',
                "> - ::: |\n>   `a\n>\n>   b`\n>   :::\n",
                '/children/0/children/0/children/0/children/0/children/0/children/0',
            ],
        ];
        foreach ($cases as [$html, $source, $path]) {
            $result = Carve::importDocument($html);
            self::assertSame($source, $result->source);
            self::assertCount(1, $result->diagnostics);
            self::assertSame('structure-unspellable', $result->diagnostics[0]->code->value);
            self::assertSame($path, $result->diagnostics[0]->path);
        }
    }
}
