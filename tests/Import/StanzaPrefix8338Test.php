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
                "> ::: |\n> `xa  b`\n> :::\n",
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
                "> - ::: |\n>   `a  b`\n>   :::\n",
                '/children/0/children/0/children/0/children/0/children/0/children/0/value',
            ],
        ];
        foreach ($cases as [$html, $source, $path]) {
            $result = Carve::importDocument($html);
            self::assertSame($source, $result->source);
            self::assertCount(1, $result->diagnostics);
            $code = str_ends_with($path, '/value') ? 'field-unspellable' : 'structure-unspellable';
            self::assertSame($code, $result->diagnostics[0]->code->value);
            self::assertSame($path, $result->diagnostics[0]->path);
        }
    }
}
