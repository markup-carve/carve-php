<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117 (carve-php#7990): the attributes and the language of a paragraph are reported where they do not read back, also
 * beside another loss, and are not reported where they do.
 */
final class OrphanedFields7990Test extends TestCase
{
    /**
     * @param string $blocks The children of the document as JSON.
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('tickets')]
    public function testTheTicketShapesAreReported(string $blocks, string $source, array $losses): void
    {
        $this->assertSame([$source, $losses], self::write($blocks));
    }

    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function tickets(): iterable
    {
        yield 'text that starts with a line feed' => [
            '[{"type":"paragraph","attrs":{"id":"a"},"children":[{"type":"text","value":"\nb"}]}]',
            "{#a}\n\nb\n",
            ['field-unspellable /children/0/attrs', 'field-unspellable /children/0/children/0/value'],
        ];

        yield 'only an empty strong' => [
            '[{"type":"paragraph","children":[{"type":"text","value":"x"}]},'
                . '{"type":"paragraph","attrs":{"id":"a"},"children":[{"type":"strong","children":[]}]}]',
            "x\n\n{#a}\n",
            ['field-unspellable /children/1/attrs', 'structure-unspellable /children/1/children/0'],
        ];

        yield 'only a line comment beside another loss' => [
            '[{"type":"paragraph","children":[{"type":"text","value":" x"}]},'
                . '{"type":"paragraph","attrs":{"id":"a"},"children":[{"type":"comment","form":"line","value":"k"}]}]',
            " x\n\n{#a}\n%% k\n",
            [
                'field-unspellable /children/0/children/0/value',
                'field-unspellable /children/1/attrs',
                'structure-unspellable /children/1/children/0',
            ],
        ];

        yield 'caption paragraph with attributes and a language' => [
            '[{"type":"block_quote","caption":{"type":"caption","children":[{"type":"paragraph","attrs":{"id":"q"},"lang":"fr",'
                . '"children":[{"type":"text","value":"z"}]}]},'
                . '"children":[{"type":"paragraph","children":[{"type":"text","value":"y"}]}]}]',
            "> y\n^ z\n",
            ['field-unspellable /children/0/caption/children/0/attrs', 'field-unspellable /children/0/caption/children/0/lang'],
        ];

        yield 'caption paragraph with an empty text in front of a strong' => [
            '[{"type":"block_quote","caption":{"type":"caption","children":[{"type":"paragraph","attrs":{"id":"a"},'
                . '"children":[{"type":"text","value":""},{"type":"strong","children":[{"type":"text","value":"b"}]}]}]},'
                . '"children":[{"type":"paragraph","children":[{"type":"text","value":"y"}]}]}]',
            "> y\n^ *b*\n",
            [
                'field-unspellable /children/0/caption/children/0/attrs',
                'field-unspellable /children/0/caption/children/0/children/0/value',
            ],
        ];
    }

    /**
     * @param array<array<string, mixed>> $inlines
     * @param string $container
     * @param bool $isKept
     */
    #[DataProvider('leads')]
    public function testAFieldIsReportedExactlyWhereItDoesNotReadBack(array $inlines, string $container, bool $isKept): void
    {
        $paragraph = ['type' => 'paragraph', 'attrs' => ['id' => 'a'], 'lang' => 'fr', 'children' => $inlines];
        $item = static fn (array ...$blocks): array => [
            'type' => 'list',
            'marker' => ['kind' => 'bullet', 'char' => '-'],
            'spacing' => 'tight',
            'children' => [['type' => 'list_item', 'children' => $blocks]],
        ];
        $block = match ($container) {
            'quote' => ['type' => 'block_quote', 'children' => [$paragraph]],
            'item' => $item($paragraph),
            'footnote' => ['type' => 'footnote', 'key' => 'f', 'namespace' => 'footnote', 'children' => [$paragraph]],
            'item behind an empty paragraph' => $item(['type' => 'paragraph', 'children' => [self::strong()]], $paragraph),
            'item behind a paragraph' => $item(['type' => 'paragraph', 'children' => [self::text('y')]], $paragraph),
            default => $paragraph,
        };
        // The text with a blank in front is a loss of its own.
        $reference = ['type' => 'footnote_ref', 'key' => 'f', 'namespace' => 'footnote'];
        $beside = ['type' => 'paragraph', 'children' => [self::text(' x'), ...($container === 'footnote' ? [$reference] : [])]];
        [$source, $losses] = self::write((string)json_encode([$beside, $block]));

        $html = Carve::render($source);
        $this->assertSame([$isKept, $isKept], [str_contains($html, ' id="a"'), str_contains($html, ' lang="fr"')]);
        $fields = array_map(
            static fn (string $loss): string => (string)strrchr($loss, '/'),
            array_filter($losses, static fn (string $loss): bool => preg_match('~/(?:attrs|lang)$~', $loss) === 1),
        );
        $this->assertSame($isKept ? [] : ['/attrs', '/lang'], array_values($fields));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, bool}>
     */
    public static function leads(): iterable
    {
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'k'];
        $break = ['type' => 'soft_break'];
        $caps = static fn (array $text): array => ['type' => 'small_caps', 'children' => [$text]];
        $b = self::text('b');
        $feed = self::text("\nb");

        yield 'text' => [[$b], 'root', true];
        yield 'line feed in a quote' => [[$feed], 'quote', false];
        yield 'line feed behind a blank' => [[self::text(" \nb")], 'root', false];
        yield 'line feed in small caps' => [[$caps($feed)], 'root', false];
        yield 'line feed in a strong' => [[self::strong($feed)], 'root', true];
        yield 'line feed behind a marker' => [[$feed], 'item', true];
        yield 'line feed behind the marker of a footnote' => [[$feed], 'footnote', true];
        yield 'line feed behind a marker and a ruby without pairs' => [[['type' => 'ruby', 'pairs' => []], $feed], 'item', false];
        yield 'comment behind a ruby without pairs and an empty text in small caps' => [
            [['type' => 'ruby', 'pairs' => []], $caps(self::text('')), $comment],
            'root',
            false,
        ];

        yield 'break in small caps behind a comment' => [[$comment, $break, $caps($break), $b], 'root', false];
        yield 'comment that takes small caps with a line feed' => [[$comment, $caps($feed)], 'root', false];
        yield 'line feed behind an empty paragraph at a marker' => [[$feed], 'item behind an empty paragraph', true];
        yield 'line feed in a later block of an item' => [[$feed], 'item behind a paragraph', false];
        yield 'carriage return behind a marker' => [[self::text("\r\nb")], 'item', false];
        yield 'nested empty strong' => [[self::strong(self::strong())], 'root', false];
        yield 'comment and text' => [[$comment, $break, $b], 'root', true];
        yield 'comment that takes the text' => [[$comment, $b], 'root', false];
        yield 'comment that takes a part of the text' => [[$comment, self::text("b\nc")], 'root', true];
        yield 'comment that a break in a strong ends' => [[$comment, self::strong($break, $b)], 'root', true];
        yield 'comment that an alt text ends' => [
            [$comment, ['type' => 'image', 'src' => 'u', 'alt' => "k\nv"]],
            'root',
            true,
        ];

        $link = ['type' => 'link', 'href' => "a\nb", 'children' => [$b]];
        $reference = ['type' => 'link', 'key' => 'r', 'namespace' => 'link', 'refForm' => 'full'];

        yield 'comment that a destination ends' => [[$comment, $link], 'root', true];
        yield 'comment in front of a reference to a destination with a line feed' => [[$comment, $reference + $link], 'root', false];
        yield 'comment that an image source ends' => [[$comment, ['type' => 'image', 'src' => "a\nb", 'alt' => 'i']], 'root', true];
        yield 'comment that a reference key ends' => [[$comment, ['key' => "a\nb"] + $reference + $link], 'root', true];
        yield 'comment that a mention ends' => [[$comment, ['type' => 'mention', 'kind' => 'user', 'target' => "a\nb"]], 'root', true];
        yield 'comment in front of a block comment with a line feed' => [
            [$comment, ['type' => 'comment', 'form' => 'block', 'value' => "a\nb"]],
            'root',
            false,
        ];

        $shortcut = ['key' => "r\ns", 'refForm' => 'shortcut', 'href' => 'u'] + $reference + $link;

        yield 'comment in front of a reference that writes no key' => [[$comment, $shortcut], 'root', false];
        yield 'comment that a strong with two breaks ends' => [[$comment, self::strong($break, $break, $b)], 'root', false];
        yield 'comment in a strong behind a comment' => [[$comment, self::strong($break, $comment)], 'root', false];
        yield 'comment in a strong between a comment and text' => [
            [$comment, self::strong($break, $comment, $break, $b)],
            'root',
            true,
        ];

        yield 'comment in front of code whose blank line is written as blanks' => [
            [$comment, ['type' => 'code', 'value' => "a\n\nb"], $break, $b],
            'root',
            true,
        ];

        yield 'comment in front of code whose second line would be a comment' => [
            [$comment, ['type' => 'code', 'value' => "a\n%% b"]],
            'root',
            false,
        ];

        $code = static fn (string $value): array => ['type' => 'code', 'value' => $value];

        yield 'comment in front of code spans with a blank line between them' => [[$comment, $code("a\n\n"), $code("\nb")], 'root', false];
        yield 'escaped comment in front of code spans with a blank line between them' => [
            [self::text(''), $comment, $code("a\n"), $code("\nb")],
            'root',
            true,
        ];

        yield 'comment that code with a carriage return in a blank line ends' => [[$comment, $code("a\n\r \nb")], 'root', true];
        yield 'comment in front of a raw span with a blank line' => [
            [$comment, ['type' => 'raw_inline', 'format' => 'html', 'value' => "a\n\n%% b"]],
            'root',
            false,
        ];

        yield 'ruby without pairs' => [[['type' => 'ruby', 'pairs' => []]], 'root', false];
        yield 'abbreviation without a key' => [
            [['type' => 'abbreviation', 'key' => '', 'namespace' => 'abbr', 'expansion' => 'e']],
            'root',
            false,
        ];

        yield 'block comment' => [[['form' => 'block'] + $comment], 'root', false];
        yield 'block comment that takes the text' => [[['form' => 'block'] + $comment, $b], 'root', false];
        yield 'block comment and text' => [[['form' => 'block'] + $comment, $break, $b], 'root', true];

        $pair = ['type' => 'ruby_pair', 'base' => [$b], 'annotation' => [self::text("a\nb")]];

        yield 'comment that a ruby annotation ends' => [[$comment, ['type' => 'ruby', 'pairs' => [$pair]]], 'root', true];
        yield 'carriage returns that are text' => [[self::text("\r\r\nb")], 'root', true];
        yield 'carriage return and a line comment' => [[self::text("\r"), $comment], 'root', true];
        yield 'carriage return of a line ending' => [[self::text("\r"), $feed], 'root', false];

        yield 'escaped comment with a line feed in its value' => [
            [self::text(''), ['type' => 'comment', 'form' => 'line', 'value' => "k\nv"]],
            'root',
            true,
        ];

        yield 'comment and a blank line' => [[$comment, $break, $feed], 'root', false];
        yield 'two comments' => [[$comment, $break, $comment], 'root', false];
        yield 'comment behind an empty strong' => [[self::strong(), $comment], 'root', false];
        yield 'comment that is escaped behind an empty text' => [[self::text(''), $comment], 'root', true];
    }

    public function testEachCommentInFrontOfTheTextIsReportedOnce(): void
    {
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'k'];
        $break = ['type' => 'soft_break'];
        $blocks = [
            ['type' => 'paragraph', 'children' => [self::text(' x')]],
            ['type' => 'paragraph', 'children' => [$comment, $break, $comment, $break, self::text('b')]],
        ];

        $losses = [
            'field-unspellable /children/0/children/0/value',
            'structure-unspellable /children/1/children/0',
            'structure-unspellable /children/1/children/2',
        ];
        $this->assertSame([" x\n\n%% k\n%% k\nb\n", $losses], self::write((string)json_encode($blocks)));
    }

    public function testACommentThatTakesTextIsReportedByItsValue(): void
    {
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'k'];
        $blocks = [
            ['type' => 'paragraph', 'children' => [self::text(' x')]],
            ['type' => 'paragraph', 'attrs' => ['id' => 'a'], 'children' => [$comment, self::text('b')]],
        ];

        $losses = [
            'field-unspellable /children/0/children/0/value',
            'field-unspellable /children/1/attrs',
            'field-unspellable /children/1/children/0/value',
            'field-unspellable /children/1/children/1/value',
        ];
        $this->assertSame([" x\n\n{#a}\n%% kb\n", $losses], self::write((string)json_encode($blocks)));
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed>|null $item The attributes of the item around the paragraph, null for none.
     */
    #[DataProvider('escapedLeads')]
    public function testTheFieldsAboveAnEscapedCommentAreNotReported(array $attributes, ?array $item): void
    {
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'k'];
        $block = ['type' => 'paragraph', 'attrs' => $attributes, 'children' => [self::text(''), $comment]];
        if ($item !== null) {
            $block = [
                'type' => 'list',
                'marker' => ['kind' => 'bullet', 'char' => '-'],
                'spacing' => 'tight',
                'children' => [['type' => 'list_item', 'attrs' => $item, 'children' => [$block]]],
            ];
        }
        $beside = ['type' => 'paragraph', 'children' => [self::text(' x')]];
        [$source, $losses] = self::write((string)json_encode([$beside, $block]));

        $this->assertStringContainsString('\%% k', $source);
        $this->assertStringContainsString(' id="a"', Carve::render($source));
        $this->assertSame([], preg_grep('~/attrs$~', $losses));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>|null}>
     */
    public static function escapedLeads(): iterable
    {
        yield 'a line feed in a value' => [['id' => 'a', 'keyValues' => [['title', "l\nm"]]], null];
        yield 'a brace in a value' => [['id' => 'a', 'keyValues' => [['title', 'l {m']]], null];
        yield 'an item with attributes' => [['id' => 'a'], ['id' => 'i']];
    }

    public function testACommentInFrontOfANodeThatWritesNothingIsReported(): void
    {
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'k'];
        $children = [$comment, ['type' => 'ruby', 'pairs' => []], ['type' => 'soft_break'], self::text('b')];
        $blocks = [
            ['type' => 'paragraph', 'children' => [self::text(' x')]],
            ['type' => 'paragraph', 'children' => $children],
        ];

        $losses = [
            'field-unspellable /children/0/children/0/value',
            'structure-unspellable /children/1/children/0',
            'structure-unspellable /children/1/children/1',
        ];
        $this->assertSame([" x\n\n%% k\nb\n", $losses], self::write((string)json_encode($blocks)));
    }

    public function testACommentAboveOneThatTakesTwoNodesIsReported(): void
    {
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'k'];
        $children = [$comment, ['type' => 'soft_break'], $comment, self::strong(self::text('b')), self::text('c')];
        $blocks = [
            ['type' => 'paragraph', 'children' => [self::text(' x')]],
            ['type' => 'paragraph', 'children' => $children],
        ];

        [$source, $losses] = self::write((string)json_encode($blocks));
        $this->assertSame(" x\n\n%% k\n%% k{*b*}c\n", $source);
        $this->assertContains('structure-unspellable /children/1/children/0', $losses);
        $this->assertContains('field-unspellable /children/1/children/2/value', $losses);
    }

    /**
     * @return array{string, array<string>}
     */
    private static function write(string $blocks): array
    {
        $written = Carve::writeWithDiagnostics(
            Carve::decodeTree('{"type":"document","astVersion":"3.0","children":' . $blocks . '}'),
        );

        $losses = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        );

        return [$written->source, $losses];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function strong(array ...$children): array
    {
        return ['type' => 'strong', 'children' => $children];
    }
}
