<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-043, C2-W-117: a `{%` of a text in a mark meets a closer behind the mark as well. Beside a loss it takes its
 * backslash, unless a line comment behind it then takes more text than the comment does.
 */
final class CommentCloserOutsideMark8016Test extends TestCase
{
    /**
     * @param string $source
     * @param string $read The texts that the source gives back.
     * @param array<array<string, mixed>> $inlines
     */
    #[DataProvider('trees')]
    public function testTheTextsKeepTheirCharacters(string $source, string $read, array $inlines): void
    {
        [$written] = $this->write($inlines);

        $this->assertSame([$source . "\n", $read], [$written, $this->texts(Carve::parse($written))]);
    }

    /**
     * @return iterable<string, array{string, string, array<array<string, mixed>>}>
     */
    public static function trees(): iterable
    {
        $split = self::text("a\n\nb");
        $closer = self::text("{%%}\n");
        $code = ['type' => 'code', 'value' => 'z'];

        yield 'closer behind the mark' => [
            '{* \\{% %% n*}\\{%%}',
            '{* {%',
            [self::mark('strong', self::text(' {%'), self::line('n')), $closer],
        ];

        yield 'closer behind the mark, more text' => [
            '{-q \\{% k %% n-}\\{%%}',
            '{-q {% k',
            [self::mark('delete', self::text('q {% k'), self::line('n')), $closer],
        ];

        yield 'closer behind the mark, line comment in a mark' => [
            '{- \\{%{* %% n*}-}\\{%%}',
            '{- {%{*',
            [self::mark('delete', self::text(' {%'), self::mark('strong', self::line('n'))), $closer],
        ];

        yield 'closer in the line comment' => [
            "a\n\nb{-q {% k %% m %}-}\\{%%} tail",
            'abq {%%} tail',
            [$split, self::mark('delete', self::text('q {% k'), self::line('m %}')), self::text('{%%}'), self::text(' tail')],
        ];

        yield 'closer in the line comment, nothing behind it' => [
            "a\n\nb{-q \\{% k %% m %}-}",
            'ab{-q {% k',
            [$split, self::mark('delete', self::text('q {% k'), self::line('m %}'))],
        ];

        yield 'two openers in front of a line comment' => [
            "a\n\nb{-\\{% k {% %% m %}-} tail",
            'ab{% k  tail',
            [$split, self::mark('delete', self::text('{% k {%'), self::line('m %}')), self::text(' tail')],
        ];

        yield 'line comment that ends in front of the closer' => [
            "a\n\nb{-\\{% %% n\nx-}%} tail",
            'ab{%x%} tail',
            [
                $split,
                self::mark('delete', self::text('{%'), self::line('n'), ['type' => 'soft_break'], self::text('x')),
                self::text('%} tail'),
            ],
        ];

        yield 'code that holds the closer, a line comment in front of it' => [
            "a\n\nb{*\\{% %% n`%}abc`*}\nsecond `x` more",
            'ab{*{%second  more',
            [
                $split,
                self::mark('strong', self::text('{%'), self::line('n'), ['type' => 'code', 'value' => '%}abc']),
                ['type' => 'soft_break'],
                self::text('second '),
                ['type' => 'code', 'value' => 'x'],
                self::text(' more'),
            ],
        ];

        yield 'node between a line comment and the closer' => [
            "a\n\nb{*\\{% %% n`z`%} and long tail*}",
            'ab{*{%',
            [$split, self::mark('strong', self::text('{%'), self::line('n'), $code, self::text('%} and long tail'))],
        ];

        yield 'line comment in a link' => [
            "a\n\nb{*{%[ %% n](u%})*} tail",
            'ab) tail',
            [
                $split,
                self::mark('strong', self::text('{%'), ['type' => 'link', 'href' => 'u%}', 'children' => [self::line('n')]]),
                self::text(' tail'),
            ],
        ];

        yield 'more nodes behind the closer than text in front of it' => [
            "a\n\nb{-{% kk %% n-}%}![a long alt](s)",
            'ab{-',
            [
                $split,
                self::mark('delete', self::text('{% kk'), self::line('n')),
                self::text('%}'),
                ['type' => 'image', 'src' => 's', 'alt' => 'a long alt'],
            ],
        ];

        yield 'node in front of the line comment' => [
            "a\n\nb{*\\{%`z` %% n %}*} long tail",
            'ab{*{%',
            [$split, self::mark('strong', self::text('{%'), $code, self::line('n %}')), self::text(' long tail')],
        ];

        yield 'node in front of the line comment, closer behind the mark' => [
            "a\n\nb{*\\{%`z` %% n*}%} long tail",
            'ab{*{%',
            [$split, self::mark('strong', self::text('{%'), $code, self::line('n')), self::text('%} long tail')],
        ];

        yield 'more of the line comment behind its closer' => [
            "a\n\nb{*\\{% %% n %} private*} long tail",
            'ab{*{%',
            [$split, self::mark('strong', self::text('{%'), self::line('n %} private')), self::text(' long tail')],
        ];

        yield 'closer that shares its percent sign with an opener' => [
            "a\n\nb{-{% %% n-}\\{%} long tail %}",
            'ab{- long tail %}',
            [$split, self::mark('delete', self::text('{%'), self::line('n')), self::text('{%} long tail %}')],
        ];

        yield 'closer that shares its percent sign with an opener, in one text' => [
            "a\n\nbq \\{%\\{%} r",
            'abq {%{%} r',
            [$split, self::text('q {%{%} r')],
        ];

        yield 'opener that shares its percent sign with a closer, alone' => ["a\n\nb{%} r", 'ab{%} r', [$split, self::text('{%} r')]];

        yield 'carriage return behind the closer' => [
            "a\n\nb{-{% %% n-}%}\r long tail",
            "ab{-\r long tail",
            [$split, self::mark('delete', self::text('{%'), self::line('n')), self::text("%}\r long tail")],
        ];

        yield 'line feed in the line comment' => [
            "a\n\nb{-{% %% n x-}%} long tail",
            'ab{- long tail',
            [$split, self::mark('delete', self::text('{%'), self::line("n\nx")), self::text('%} long tail')],
        ];

        yield 'more bytes but fewer characters behind the closer' => [
            "a\n\nb{-\\{% xyz %% n %}-}😀😀",
            'ab{-{% xyz',
            [$split, self::mark('delete', self::text('{% xyz'), self::line('n %}')), self::text('😀😀')],
        ];

        yield 'at the end of a mark' => [
            "a\n\nb{-q \\{%-}`z`%}",
            'abq {%%}',
            [$split, self::mark('delete', self::text('q {%')), $code, self::text('%}')],
        ];

        yield 'in front of a node' => [
            "a\n\nb{-q \\{%`z`-}%}",
            'abq {%%}',
            [$split, self::mark('delete', self::text('q {%'), $code), self::text('%}')],
        ];

        yield 'in brackets' => [
            "a\n\nb[q \\{%](u)%}",
            'abq {%%}',
            [$split, ['type' => 'link', 'href' => 'u', 'children' => [self::text('q {%')]], self::text('%}')],
        ];

        yield 'two marks up' => [
            "a\n\nb{+{-q \\{%-}`z`+}%}",
            'abq {%%}',
            [$split, self::mark('insert', self::mark('delete', self::text('q {%')), $code), self::text('%}')],
        ];

        yield 'closer behind a blank line' => [
            "a\n\nb{-q {%-}c\n\nd%}",
            'abq {%cd%}',
            [$split, self::mark('delete', self::text('q {%')), self::text("c\n\nd%}")],
        ];

        yield 'no closer' => [
            "a\n\nb{-q {%`z`-}c",
            'abq {%c',
            [$split, self::mark('delete', self::text('q {%'), $code), self::text('c')],
        ];
    }

    public function testBothTextsAreReportedOnlyWhereTheyAreLost(): void
    {
        $written = $this->write([self::mark('strong', self::text(' {%'), self::line('n')), self::text("{%%}\n")]);

        $this->assertSame(
            ['/children/0/children/0', '/children/0/children/0/children/1/value', '/children/0/children/1/value'],
            $written[1],
        );
    }

    public function testAnotherParagraphKeepsItsBackslash(): void
    {
        $written = $this->write(
            [self::text("a\n\n"), self::mark('strong', ['type' => 'hard_break'], self::text('%% more'))],
            [self::mark('strike', self::text('{%'), self::line('%}')), self::text("\u{e9}"), self::mark('emphasis', self::text(']%'))],
        );

        $this->assertSame("a\n\n*\\\n\\%% more*\n\n{~{% %% %}~}\u{e9}{/]%/}\n", $written[0]);
        $this->assertSame('/children/0/children/0/value', $written[1][0]);
        $this->assertStringStartsWith('/children/1/', (string)$written[1][1]);
    }

    /**
     * @param array<array<string, mixed>> ...$paragraphs
     *
     * @return array{string, array<string|null>}
     */
    private function write(array ...$paragraphs): array
    {
        $blocks = array_map(static fn (array $inlines): array => ['type' => 'paragraph', 'children' => $inlines], $paragraphs);
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        return [$written->source, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics)];
    }

    private function texts(Node $node): string
    {
        if ($node instanceof Text) {
            return $node->value;
        }

        return implode('', array_map($this->texts(...), $node->children ?? []));
    }

    /**
     * @param string $type
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function mark(string $type, array ...$children): array
    {
        return ['type' => $type, 'children' => $children];
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(string $value): array
    {
        return ['type' => 'comment', 'form' => 'line', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
