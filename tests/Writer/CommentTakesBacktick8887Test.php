<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: a backtick in front of a line comment pairs with none that the comment takes in, so no node between
 * them is lost without a report.
 */
final class CommentTakesBacktick8887Test extends TestCase
{
    /**
     * @var array{type: string, src: string, alt: string}
     */
    private const IMAGE = ['type' => 'image', 'src' => 'u', 'alt' => 'a'];

    /**
     * @var array{type: string, form: string, value: string}
     */
    private const COMMENT = ['type' => 'comment', 'form' => 'line', 'value' => 'q'];

    /**
     * @var array{type: string, value: string}
     */
    private const CODE = ['type' => 'code', 'value' => 'b'];

    public function testTheReportsNameWhatTheCommentTakes(): void
    {
        $this->assertSame(
            [
                "\\`x\\`![a](u) %% q`b`*a*\n", [
                    'field-unspellable /children/0/children/2/value',
                    'structure-unspellable /children/0/children/3',
                    'structure-unspellable /children/0/children/4',
                    'field-unspellable /children/0/children/4/children/0/value',
                ],
            ],
            $this->write($this->paragraph(self::text('`x`'), self::IMAGE, self::COMMENT, self::CODE, self::strong(self::text('a')))),
        );
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<array<string, mixed>> $inlines
     */
    #[DataProvider('nodes')]
    public function testTheNodeInFrontStays(string $source, string $html, array $inlines): void
    {
        $written = $this->write($this->paragraph(...$inlines))[0];

        $this->assertSame($source . "\n", $written);
        $this->assertSame("<p>$html</p>", Carve::render($written));
        $this->assertSame("| $source |\n", $this->write($this->table($inlines))[0]);
    }

    /**
     * @return iterable<string, array{string, string, array<array<string, mixed>>}>
     */
    public static function nodes(): iterable
    {
        $image = '<img src="u" alt="a">';
        $text = self::text('`x`');
        $strong = self::strong(self::text('a'));

        yield 'strong text behind code' => [
            '\\`x\\`![a](u) %% q`b`*a*',
            "`x`$image",
            [$text, self::IMAGE, self::COMMENT, self::CODE, $strong],
        ];

        yield 'code in strong text' => [
            '\\`x\\`![a](u) %% q{*`b`*}',
            "`x`$image",
            [$text, self::IMAGE, self::COMMENT, self::strong(self::CODE)],
        ];

        yield 'an image behind code' => [
            '\\`x\\`![a](u) %% q`b`![a](u)',
            "`x`$image",
            [$text, self::IMAGE, self::COMMENT, self::CODE, self::IMAGE],
        ];

        yield 'nothing but the comment' => ['\\`x\\` %% q`b`*a*', '`x`', [$text, self::COMMENT, self::CODE, $strong]];

        yield 'two backticks' => [
            '\\`\\`x\\`\\`![a](u) %% q`` `b``*a*',
            "``x``$image",
            [self::text('``x``'), self::IMAGE, self::COMMENT, ['type' => 'code', 'value' => '`b'], $strong],
        ];

        yield 'a link' => [
            '\\`x\\`[a](u) %% q`b`*a*',
            '`x`<a href="u">a</a>',
            [$text, ['type' => 'link', 'href' => 'u', 'children' => [self::text('a')]], self::COMMENT, self::CODE, $strong],
        ];
    }

    /**
     * The escapes of one block do not depend on the losses of another, nor on a comment that reads back as a block.
     */
    public function testEachBlockIsJudgedAlone(): void
    {
        $taken = [self::text('`x`'), self::IMAGE, self::COMMENT, self::CODE, self::strong(self::text('a'))];
        $braced = ['type' => 'comment', 'form' => 'braced', 'value' => 'q %} r'];
        $blocks = [
            $this->paragraph(...$taken),
            $this->paragraph(self::text('`c`'), $braced),
            $this->paragraph(self::text('a `b')),
        ];
        $source = "\\`x\\`![a](u) %% q`b`*a*\n\n\\`c`{% q %} r %}\n\na `b\n";

        $this->assertSame($source, $this->write(...$blocks)[0]);
        $this->assertSame($source . "\n%% q\n", $this->write(...[...$blocks, $this->paragraph(self::COMMENT)])[0]);
    }

    /**
     * A text can spell a node of the same type as a lost one.
     */
    public function testANodeThatATextSpellsStandsForNoLostNode(): void
    {
        $written = $this->write($this->paragraph(
            self::text('`x`'),
            self::strong(self::text('before')),
            self::COMMENT,
            self::CODE,
            self::strong(self::text('after')),
            self::text(' *foo* {% foo %}'),
        ));

        $this->assertStringStartsWith('\\`x\\`*before* %% q`b`*after*', $written[0]);
        $this->assertSame('<p>`x`<strong>before</strong></p>', Carve::render($written[0]));
    }

    /**
     * A report names one place of a node that the tree holds twice.
     */
    public function testANodeThatStandsTwice(): void
    {
        $comment = new Comment(CommentForm::Line, 'q');
        $first = new Paragraph([new Text('`x`'), $comment, new Code('b'), new Strong([new Text('a')])]);
        $second = new Paragraph([new Text('a'), new Comment(CommentForm::Line, 'z'), $comment]);

        $this->assertSame(
            "\\`x\\` %% q`b`*a*\n\na %% z %% q\n",
            Carve::writeWithDiagnostics(new Document([$first, $second]))->source,
        );
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array{string, array<string>}
     */
    private function write(array ...$blocks): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        return [
            $written->source,
            array_map(static fn (Diagnostic $entry): string => $entry->knownCode()?->value . ' ' . $entry->path, $written->diagnostics),
        ];
    }

    /**
     * @param array<string, mixed> ...$inlines
     *
     * @return array<string, mixed>
     */
    private function paragraph(array ...$inlines): array
    {
        return ['type' => 'paragraph', 'children' => $inlines];
    }

    /**
     * @param array<array<string, mixed>> $inlines
     *
     * @return array<string, mixed>
     */
    private function table(array $inlines): array
    {
        $cell = ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'cell_paragraph', 'children' => $inlines]]];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];

        return ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
    }

    /**
     * @param array<string, mixed> $child
     *
     * @return array<string, mixed>
     */
    private static function strong(array $child): array
    {
        return ['type' => 'strong', 'children' => [$child]];
    }

    /**
     * @return array{type: string, value: string}
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
