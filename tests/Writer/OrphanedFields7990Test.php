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
            'item behind an empty paragraph' => $item(['type' => 'paragraph', 'children' => [self::strong()]], $paragraph),
            'item behind a paragraph' => $item(['type' => 'paragraph', 'children' => [self::text('y')]], $paragraph),
            default => $paragraph,
        };
        // The text with a blank in front is a loss of its own.
        $beside = ['type' => 'paragraph', 'children' => [self::text(' x')]];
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
        yield 'line feed behind an empty paragraph at a marker' => [[$feed], 'item behind an empty paragraph', true];
        yield 'line feed in a later block of an item' => [[$feed], 'item behind a paragraph', false];
        yield 'carriage return behind a marker' => [[self::text("\r\nb")], 'item', false];
        yield 'nested empty strong' => [[self::strong(self::strong())], 'root', false];
        yield 'comment and text' => [[$comment, $break, $b], 'root', true];
        yield 'comment that takes the text' => [[$comment, $b], 'root', false];
        yield 'comment that takes a part of the text' => [[$comment, self::text("b\nc")], 'root', true];
        yield 'comment that a break in a strong ends' => [[$comment, self::strong($break, $b)], 'root', true];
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
