<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6394: C2-B-016 makes a description mark below a description list read differently also behind a blank
 * line, so the paragraph there is repaired in one group with the list, whatever a later reference needs.
 */
final class HtmlColonParagraphBeforeReference6394Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'reproduction' => ['<dl><dt>t</dt></dl><p>:  a</p><p>[r][]</p>', ":: t\n\n\\:  a\n\n\\[r]\\[]\n"],
            'one space' => ['<dl><dt>t</dt></dl><p>: a</p><p>[r][]</p>', ":: t\n\n\\: a\n\n\\[r]\\[]\n"],
            'description' => ['<dl><dt>t</dt><dd>d</dd></dl><p>:  a</p><p>[r][]</p>', ":: t\n: d\n\n\\:  a\n\n\\[r]\\[]\n"],
            'later admonition' => [
                '<dl><dt>t</dt></dl><p>:  a</p><div class="note"><p>n</p></div><p>[r][]</p>',
                ":: t\n\n\\:  a\n\n{.note}\n:::\nn\n:::\n\n\\[r]\\[]\n",
            ],
            'behind a comment' => ['<dl><dt>t</dt></dl><!--c--><p>:  a</p><p>[r][]</p>', ":: t\n\n\\:  a\n\n\\[r]\\[]\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testEscape(string $html, string $expected): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($expected, $result->source);
    }
}
