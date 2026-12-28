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
                ['/children/0/children/0/children/0/children/0'],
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
        foreach ($cases as $case) {
            [$html, $source, $path] = $case;
            $marks = $case[3] ?? [];
            $result = Carve::importDocument($html);
            self::assertSame($source, $result->source);
            $code = str_ends_with($path, '/value') ? 'field-unspellable' : 'structure-unspellable';
            $expected = [...array_map(static fn (string $mark): array => ['structure-unspellable', $mark], $marks), [$code, $path]];
            $reported = array_map(static fn ($loss): array => [$loss->code->value, $loss->path], $result->diagnostics);
            self::assertSame($expected, $reported);
        }
    }
}
