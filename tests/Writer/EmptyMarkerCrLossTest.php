<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-124: a marker that holds only a CR loses its text to the line ending. The report names that text, not
 * the list around it or an item whose content reads back, whether or not another line also ends in a CR.
 */
final class EmptyMarkerCrLossTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}> The input, its write and the losses without `children`.
     */
    public static function inputs(): iterable
    {
        $marker = 'structure-unspellable /0/0/0/0';
        $second = 'field-unspellable /0/1/0/0/value';
        $third = 'field-unspellable /0/2/0/0/value';

        yield 'three items' => ["- \r\r\n- a\r\r\n- }", "- \r\n- a\r\n- }\n", [$marker, $second]];
        yield 'two items' => ["- \r\r\n- }", "- \r\n- }\n", [$marker]];
        yield 'a final CR' => ["- \r\r\n- }\r", "- \r\n- }\r\n", [$marker, $second]];
        yield 'a CR on each line' => ["- \r\r\n- a\r\r\n- }\r\r\n", "- \r\n- a\r\n- }\r\n", [$marker, $second, $third]];
        yield 'an ordered list' => ["1. \r\r\n2. a\r\r\n3. }", "1. \r\n2. a\r\n3. }\n", [$marker, $second]];
        yield 'an emphasis' => ["- \r\r\n- a\r\r\n- *b*", "- \r\n- a\r\n- *b*\n", [$marker, $second]];
        yield 'a paragraph behind the list' => [
            "- \r\r\n- a\r\r\n- }\n\nx\r", "- \r\n- a\r\n- }\n\nx\r\n", [$marker, $second, 'field-unspellable /1/0/value'],
        ];

        yield 'a later marker' => [
            "- a\r\r\n- \r\r\n- }", "- a\r\n- \r\n- }\n",
            ['field-unspellable /0/0/0/0/value', 'structure-unspellable /0/1/0/0'],
        ];

        yield 'a list in a quote' => [
            "> - \r\r\n> - a\r\r\n> - }", "> - \r\n> - a\r\n> - }\n",
            ['structure-unspellable /0/0/0/0/0', 'field-unspellable /0/0/1/0/0/value'],
        ];

        yield 'descriptions' => [
            ":: t\n: \r\r\n: a\r\r\n: }", ":: t\n: \r\n: a\r\n: }\n",
            ['structure-unspellable /0/1/0/0', 'field-unspellable /0/2/0/0/value'],
        ];

        // The items become lines of one paragraph, so marks of two items must not pair there.
        yield 'a mark in each of two items' => ["- \r\r\n- *b\r\r\n- c*", "- \r\n- \\*b\r\n- c*\n", [$marker, $second]];
        yield 'a backtick in each of two items' => ["- \r\r\n- `a\r\r\n- `b", "- \r\n- \\`a\r\n- \\`b\n", [$marker, $second]];
        yield 'a backtick in front of a code span' => [
            "- \r\r\n- a\r\r\n- \\`\n- `b`", "- \r\n- a\r\n- \\`\n- `b`\n", [$marker, $second],
        ];

        // The rest of these items does not read back, so the list is lost as well.
        yield 'a code block' => [
            "- \r\r\n- a\r\r\n- [\n- ```js\n  x\n  y\n  ```", "- \r\n- a\r\n- \\[\n- ```js\n  x\n  y\n  ```\n",
            ['structure-unspellable /0', $marker, $second, 'structure-unspellable /0/2/0/0'],
        ];

        yield 'a paragraph with attributes' => [
            "- \r\r\n- a\r\r\n- {.k}\n  *x*", "- \r\n- a\r\n- {.k}\n  *x*\n",
            ['structure-unspellable /0', $marker, $second, 'structure-unspellable /0/2/0/0'],
        ];

        yield 'an escaped emphasis in a nested list' => [
            "- = _q_ \r\n  - \r\r\n  - \\*z*\r\r\n", "- = \\_q_\n\n  - \r\n  - \\*z*\r\n",
            ['structure-unspellable /0/0/1/0/0/0', 'field-unspellable /0/0/1/1/0/0/value'],
        ];

        // C2-W-146: the escapes that lint asks for stay.
        yield 'an escaped opener' => ["- \r\r\n- a\r\r\n- \\*2024", "- \r\n- a\r\n- \\*2024\n", [$marker, $second]];
        yield 'an escaped tag' => ["- \r\r\n- a\r\r\n- \\<u>", "- \r\n- a\r\n- \\<u>\n", [$marker, $second]];
        yield 'an escaped opener in two items' => ["- \r\r\n- \\*2024", "- \r\n- \\*2024\n", [$marker]];

        // The box becomes text of the paragraph.
        yield 'a task' => ["- \r\r\n- a\r\r\n- [x] }", "- \r\n- a\r\n- [x] }\n", [$marker, $second, 'field-unspellable /0/2/task']];
        yield 'a task in two items' => ["- \r\r\n- [x] }", "- \r\n- [x] }\n", [$marker, 'field-unspellable /0/1/task']];
        yield 'a task that ends in a CR' => [
            "- \r\r\n- [ ] a\r\r\n- }", "- \r\n- [ ] a\r\n- }\n", [$marker, 'field-unspellable /0/1/task', $second],
        ];

        yield 'a task that reads back behind the marker' => [
            "- a\n- \r\r\n- [x] b\n", "- a\n- \r\n- [x] b\n", ['structure-unspellable /0/1/0/0'],
        ];

        yield 'a task behind a blank and a CR' => [
            "- \r\r\n- a \r\r\n- [x] b\n", "- \r\n- a\r\n- [x] b\n", [$marker, $second, 'field-unspellable /0/2/task'],
        ];

        yield 'a CR behind a strong' => ["- \r\r\n- *b*\r\r\n- }", "- \r\n- *b*\r\n- }\n", [$marker, 'field-unspellable /0/1/0/1/value']];
        yield 'a private-use character' => ["- \r\r\n- a\r\r\n- \u{E000}", "- \r\n- a\r\n- \u{E000}\n", [$marker, $second]];

        yield 'a lost heading in front of the list' => [
            "= \r\n\n- \r\r\n- a\r\r\n- }", "=\n\n- \r\n- a\r\n- }\n",
            ['structure-unspellable /1/0/0/0', 'field-unspellable /1/1/0/0/value'],
        ];

        // The heading is a structural loss, so the audit of the whole document names the list as well.
        yield 'a lost heading behind the list' => [
            "- \r\r\n- a\r\r\n- }\n\n= \r", "- \r\n- a\r\n- }\n\n= \r\n",
            ['structure-unspellable /0', $marker, $second, 'structure-unspellable /1'],
        ];

        yield 'a list that reads back beside one that does not' => [
            "- \r\r\n- a\r\r\n- }\n\np\n\n- \r\r\n- `a\r\r\n- `b", "- \r\n- a\r\n- }\n\np\n\n- \r\n- \\`a\r\n- \\`b\n",
            [$marker, $second, 'structure-unspellable /2/0/0/0', 'field-unspellable /2/1/0/0/value'],
        ];

        yield 'CRs in a quote' => [
            "> \r\r\n> a\r\r\n> }", "> \r\n> a\r\n> }\n", ['field-unspellable /0/0/0/value', 'field-unspellable /0/0/2/value'],
        ];

        yield 'CRs in a paragraph' => ["\r\r\na\r\r\n}", "\r\na\r\n}\n", ['field-unspellable /0/0/value', 'field-unspellable /0/2/value']];
        yield 'a lone CR inside a line' => ["- a\rb\n- }", "- a\rb\n- }\n", []];
        yield 'CRLF lines' => ["- x\r\n- a\r\n- }", "- x\n- a\n- }\n", []];
        yield 'blank CRLF lines' => ["- x\r\n\r\n- a\r\n\r\n- }", "- x\n\n- a\n\n- }\n", []];
        yield 'CRLF CRLF in a quote' => ["> a\r\n\r\n> }", "> a\n\n> }\n", []];
        yield 'CRLF CRLF between paragraphs' => ["a\r\n\r\n}", "a\n\n}\n", []];
    }

    /**
     * @param string $input
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('inputs')]
    public function testReportsOnlyWhatIsLost(string $input, string $source, array $losses): void
    {
        $written = Carve::formatWithDiagnostics($input);

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
    }

    public function testKeepsTheTextOfTheOtherItems(): void
    {
        $input = "- \r\r\n- a\r\r\n- }";

        self::assertSame("<ul>\n  <li>\r</li>\n  <li>a\r</li>\n  <li>}</li>\n</ul>", Carve::render($input));
        self::assertSame("<p>-\n- a\n- }</p>", Carve::render(Carve::formatWithDiagnostics($input)->source));
    }
}
