<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-059, C2-W-124: a line comment in a line of a line block is left out, and only it is reported (carve#8731).
 */
final class LineBlockComments8731Test extends TestCase
{
    /**
     * @param string $host
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $line
     * @param string $source
     * @param list<string> $losses The paths below the line, with the first letter of the code.
     */
    #[DataProvider('lines')]
    public function testLeavesTheCommentOut(string $host, array $line, string $source, array $losses): void
    {
        $block = new LineBlock([new Line($line)]);
        [$hosted, $depth] = match ($host) {
            'quote' => [new BlockQuote([$block]), 3],
            'div' => [new Div([$block]), 3],
            'item' => [new ListNode([new ListItem([$block])], new ListNodeMarkerBullet(BulletChar::Hyphen), ListSpacing::Tight), 4],
            default => [$block, 2],
        };
        $written = Carve::writeWithDiagnostics(new Document([$hosted]));
        $below = strlen(str_repeat('/children/0', $depth) . '/children/');
        $found = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value[0] . ' ' . substr((string)$entry->path, $below),
            $written->diagnostics,
        );

        self::assertSame([$source, $losses], [$written->source, $found]);
        self::assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{string, list<\MarkupCarve\Carve\Ast\InlineContent>, string, list<string>}>
     */
    public static function lines(): iterable
    {
        $text = static fn (string $value): Text => new Text($value);
        $comment = static fn (string $value): Comment => new Comment(CommentForm::Line, $value);

        yield 'a comment before a strong that its backslash escaped' => [
            'document',
            [$comment('x\\'), new Strong([$text('a')])],
            "::: |\n*a*\n:::\n",
            ['s 0'],
        ];

        yield 'a comment at the end of a strong' => [
            'document',
            [$text('a '), new Strong([$text('b'), $comment('x')])],
            "::: |\na *b*\n:::\n",
            ['s 1/children/1'],
        ];

        yield 'a comment before a text' => [
            'document',
            [$comment('x'), $text('a')],
            "::: |\na\n:::\n",
            ['s 0'],
        ];

        yield 'a comment between two texts' => [
            'document',
            [$text('a'), $comment('x'), $text('b')],
            "::: |\nab\n:::\n",
            ['s 1'],
        ];

        yield 'several comments beside a code span' => [
            'document',
            [$comment('x'), $comment('y'), $text('a'), $comment('x'), new Code('b')],
            "::: |\na`b`\n:::\n",
            ['s 0', 's 1', 's 3'],
        ];

        yield 'comments in an emphasis and a link text' => [
            'document',
            [new Emphasis([$text('a'), $comment('x')]), $text(' '), new Link([$comment('x'), $text('b')], href: '/u')],
            "::: |\n/a/ [b](/u)\n:::\n",
            ['s 0/children/1', 's 2/children/0'],
        ];

        yield 'a comment in a span and one behind it' => [
            'document',
            [new Span([$comment('x\\'), $text('a')], attrs: new Attributes(classes: ['k'])), $comment('x')],
            "::: |\n[a]{.k}\n:::\n",
            ['s 0/children/0', 's 1'],
        ];

        yield 'a comment behind an escaped text' => [
            'document',
            [$text('*a*'), $comment('x\\'), new Code('b')],
            "::: |\n\\*a*`b`\n:::\n",
            ['s 1'],
        ];

        yield 'a comment between two blanks' => [
            'document',
            [$text('a '), $comment('x'), $text(' b')],
            "::: |\na  b\n:::\n",
            ['s 1'],
        ];

        yield 'a comment alone' => [
            'document',
            [$comment('x')],
            "::: |\n\n:::\n",
            ['s 0'],
        ];

        yield 'a comment alone in a strong' => [
            'document',
            [new Strong([$comment('x')]), $text('a')],
            "::: |\na\n:::\n",
            ['s 0', 's 0/children/0'],
        ];

        yield 'a comment behind a blank' => [
            'document',
            [$text('a '), $comment('x')],
            "::: |\na\n:::\n",
            ['s 1'],
        ];

        yield 'a comment behind an empty text' => [
            'document',
            [$text(''), $comment('x')],
            "::: |\n\n:::\n",
            ['s 1'],
        ];

        yield 'a comment at the end of a line in a block quote' => [
            'quote',
            [$text('a'), $comment('x')],
            "> ::: |\n> a\n%% x\n> :::\n",
            [],
        ];

        yield 'comments before, in and behind a strong in a block quote' => [
            'quote',
            [$comment('x\\'), new Strong([$text('a'), $comment('x')]), $comment('y')],
            "> ::: |\n> *a*\n%% y\n> :::\n",
            ['s 0', 's 1/children/1'],
        ];

        yield 'a comment at the end of a line in a list item' => [
            'item',
            [$text('a'), $comment('x')],
            "- ::: |\n  a\n%% x\n  :::\n",
            [],
        ];

        yield 'comments before, in and behind a strong in a list item' => [
            'item',
            [$comment('x\\'), new Strong([$text('a'), $comment('x')]), $comment('y')],
            "- ::: |\n  *a*\n%% y\n  :::\n",
            ['s 0', 's 1/children/1'],
        ];

        yield 'a comment at the end of a line in a div' => [
            'div',
            [$text('a'), $comment('x')],
            "::::\n::: |\na\n:::\n::::\n",
            ['s 1'],
        ];

        yield 'comments before, in and behind a strong in a div' => [
            'div',
            [$comment('x\\'), new Strong([$text('a'), $comment('x')]), $comment('y')],
            "::::\n::: |\n*a*\n:::\n::::\n",
            ['s 0', 's 1/children/1', 's 2'],
        ];

        yield 'a comment alone in a block quote' => [
            'quote',
            [$comment('x')],
            "> ::: |\n>\n> :::\n",
            ['s 0'],
        ];

        yield 'two comments with a blank between them' => [
            'quote',
            [$text('a'), $comment('x'), $text(' '), $comment('y')],
            "> ::: |\n> a\n%% x\n%% y\n> :::\n",
            [],
        ];

        yield 'a comment at the end of small caps' => [
            'quote',
            [new SmallCaps([$text('a '), $comment('x')])],
            "> ::: |\n> a\n%% x\n> :::\n",
            ['s 0', 'f 0/children/0/value'],
        ];

        yield 'a blank before an emptied strong' => [
            'quote',
            [$text('a '), new Strong([$comment('x')]), $comment('y')],
            "> ::: |\n> a\n%% y\n> :::\n",
            ['f 0/value', 's 1', 's 1/children/0'],
        ];

        yield 'a hard break before small caps' => [
            'quote',
            [new HardBreak(), new SmallCaps([$comment('x')])],
            "> ::: |\n> \\\n%% x\n> :::\n",
            ['s 1'],
        ];

        yield 'joined code spans before a hard break and a comment' => [
            'quote',
            [new Code('c'), new Code(' c'), $text(' '), new HardBreak(), $comment('y')],
            "> ::: |\n> `c c` \\\n%% y\n> :::\n",
            ['s 1'],
        ];

        yield 'a comment before an empty strong' => [
            'quote',
            [$text('a'), $comment('x'), new Strong([])],
            "> ::: |\n> a\n%% x\n> :::\n",
            ['s 2'],
        ];

        yield 'a comment before small caps that hold another one' => [
            'quote',
            [$text('a'), $comment('x'), new SmallCaps([$comment('y')])],
            "> ::: |\n> a\n%% x\n%% y\n> :::\n",
            ['s 2'],
        ];

        yield 'a blank and an emptied node in small caps' => [
            'quote',
            [new SmallCaps([$text('a '), new SmallCaps([$comment('x')])])],
            "> ::: |\n> a\n%% x\n> :::\n",
            ['s 0', 'f 0/children/0/value', 's 0/children/1'],
        ];

        yield 'a comment in an extension with brackets' => [
            'quote',
            [new InlineExtension([$text('a'), $comment('x')], 'kbd')],
            "> ::: |\n> :kbd[a]\n> :::\n",
            ['s 0/children/1'],
        ];

        yield 'a comment in the unused fallback of an extension with brackets' => [
            'document',
            [new InlineExtension([$text('a')], 'kbd', fallback: [$comment('x')])],
            "::: |\n:kbd[a]\n:::\n",
            [],
        ];

        yield 'a comment in an extension with brackets and an empty fallback' => [
            'document',
            [new InlineExtension([$text('a'), $comment('x')], 'kbd', fallback: [])],
            "::: |\n:kbd[a]\n:::\n",
            ['s 0/children/1'],
        ];

        yield 'a comment before an empty collapsed reference' => [
            'quote',
            [$text('a'), $comment('x'), new Link([], key: 'k', namespace: 'link', refForm: RefForm::Collapsed)],
            "> ::: |\n> a\n%% x\n> :::\n",
            ['s 2'],
        ];

        yield 'a comment before small caps that hold a blank' => [
            'quote',
            [$text('a'), $comment('x'), new SmallCaps([$text(' ')])],
            "> ::: |\n> a\n%% x\n> :::\n",
            ['s 2'],
        ];

        yield 'a blank in small caps between two comments' => [
            'quote',
            [$text('a'), $comment('x'), new SmallCaps([$text(' ')]), $comment('y')],
            "> ::: |\n> a\n%% x\n%% y\n> :::\n",
            ['s 2'],
        ];
    }

    public function testLeavesTheCommentOutOfTheFallbackOfARefusedSource(): void
    {
        $line = [

            'type' => 'line',
            'children' => [
                ['type' => 'text', 'value' => 'p'],
                ['type' => 'comment', 'form' => 'line', 'value' => 'x'],
                ['type' => 'text', 'value' => 'q'],
            ],
        ];
        $written = Writer::writeWithDiagnostics([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'carve.div', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'carve.div',
                    'version' => '1',
                    'children' => [],
                    'source' => ['form' => 'div', 'name' => 'div', 'body' => "x  \n"],
                    'fallback' => [['type' => 'line_block', 'children' => [$line]]],
                ],
            ],
        ]);

        self::assertSame("::: |\npq\n:::\n", $written->source);
        self::assertSame(
            ['/children/0', '/children/0/fallback/0/children/0/children/1'],
            array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics),
        );
    }

    public function testKeepsTheCommentBeforeARefusedInlineSourceWithAnEmptyFallback(): void
    {
        $source = new InlineExtensionSource(InlineExtensionForm::Inline, 'empty', 'z');
        $line = new Line([
            new Text('a'),
            new Comment(CommentForm::Line, 'x'),
            new InlineExtension([], 'ex.empty', '1', fallback: [], source: $source),
        ]);
        $written = Carve::writeWithDiagnostics(
            new Document([new BlockQuote([new LineBlock([$line])])], extensions: [new DocumentExtensionsItem('ex.empty', false, '1', [])]),
        );

        self::assertSame("> ::: |\n> a\n%% x\n> :::\n", $written->source);
        self::assertSame(
            ['/children/0/children/0/children/0/children/2'],
            array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics),
        );
    }
}
