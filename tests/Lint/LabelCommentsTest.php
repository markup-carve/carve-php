<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\PreparedLint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-077 (carve#8467, carve#8481, carve#8504, carve#8527, carve#8547, #7685, #7692, #7695): a comment is reported
 * where the brackets would form a label without it.
 */
final class LabelCommentsTest extends TestCase
{
    /**
     * @return list<int>
     */
    private static function offsets(string $source): array
    {
        $offsets = [];
        foreach (Carve::lint($source) as $entry) {
            if ($entry->code->value === 'comment-in-reference-label') {
                $offsets[] = $entry->range->startOffset ?? -1;
            }
        }

        return $offsets;
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function reported(): iterable
    {
        $cases = [
            ['[`]`][k %% b]', 7],
            ['[[^][ %%]', 5],
            ['[x][ ][k %% b]', 8],
            ['![a][ ][k %% b]', 9],
            ['[x $`]`$][k %% b]', 11],
            ['[x {# ] #}][k %% b]', 13],
            ['[<http://a.b/]>][k %% b]', 18],
            ['[][[ %%]', 4],
            [':s[a][^k %% b]', 8],
            ["[[^\u{A0}]][k %% b]", 9],
            [':[a](u)[^k %% b]', 10],
            // The open note makes `[^x]` an ordinary pair (C2-I-089).
            ['^[see [^x][label %% b]]', 16],
            ['*a*{k="["}[x][k %% b]', 15],
            ["> q\n> [`]`][k %% b]", 13],
            ['- [`]`][k %% b]', 9],
            ['| [`]`][k %% b] |', 9],
            // Each table cell is read on its own.
            ['| a %% hello | [x][a %% b] |', 20],
            // An escaped colon starts no extension.
            ['\\:s[x][k %% b]', 8],
            [':\\:s[x][k %% b]', 9],
            ["[x\u{2028}][k %% b]", 8],
            // No extension starts behind a word or a symbol, and a braced comment does not change that.
            ['foo{% a %}:s[x][k %% b]', 17],
            [':alpha::beta[x][k %% b]', 17],
            ['{^[a [x][^k %% b]]^}', 11],
            ["foo{% a\nb %}:s[x][k %% b]", 19],
            ['\\\\::s[x][k %% b]', 10],
            ["| a | b |\n+ ^[ | [x][^n %% b] |", 23],
            ["| a | b |\n+ `|` | [x][k %% b] |", 23],
            ["\u{1D44E}:s[x][k %% b]", 11],
            // The content of a snippet, a leaf extension and a title, also behind a table.
            ["| a |\n\n" . '{$x}: [x][a %% b]', 18],
            ['::foo[[x][a %% b]]', 11],
            ["| a |\n+ b |\n\n::: note \"[x|y][a %% b]\"\n:::", 30],
            ["| a |\n+ b |\n\n::: panel \"[x|y][a %% b]\"\n:::", 31],
            ['z {x=[`a b`}][k %% b]', 15],
            // An atom that starts on an earlier line ends before the brackets.
            ["a `span\nend` [x][a %% `b`]", 18],
            // A note opener that never closes is text, so the caret behind it opens a label (C2-I-089).
            ['^[see [x][^a %% b]', 12],
            ["^[see\n[^a %% b]", 9],
            ["> ^[see\n> [^a %% b]", 13],
            // Two braced comments leave the word before them to decide, also over two lines (C2-I-026).
            ["foo{% first %}{% second\nline %}:s[x][label %% b]", 42],
            // The pair and the label may open on earlier lines (C2-I-080).
            ["[x\ny][k %% b]", 7],
            ["[x][k\nfoo %% b]", 9],
            ["[^k\nfoo %% b]", 7],
            // A pair inside a link that holds the comment.
            ["[a\n[x][k %% b]\n](u)", 8],
            // A caret bracket in a footnote label opens no note (C2-I-076).
            ["[x]{.a}[^b [c][d]\n[^k %% b]", 21],
            // The note closes behind the comment, so `[^n]` in it is a pair (C2-I-089).
            ["^[a [^n][k %% b]\nc]", 10],
            // An atom in the text of the comment closes no note.
            ["^[a\n[^foo %% b] {% ] %}", 9],
            ["^[a\n[^foo %% b] `]`", 9],
            // The note is text and the caret pair that would let it close an ordinary pair (C2-I-089).
            ['^[a [^][k %% b]', 9],
            // The bracket of a label that a comment cuts still pairs with a later one.
            ["^[a\n[^n %% z]\n[x][b %% c\n]", 7],
            ["[x][k %% a\ny][z %% c]", 15],
            // An attribute block ends on its line.
            ["a {x=\"[x][a %% b]\n\"}", 11],
            // A lone carriage return is no space, so only the second percent signs start a comment.
            ["[x][a\r%% b %% c]", 10],
            // The note closes only because the footnote label in it takes the bracket before `x` (C2-I-089).
            ['^[a [^n [x][k %% b]]', 13],
            ['^[a [^q [x][k %% b] [x][k [q]]', 13],
            // An atom that starts in the text of the comment and ends on a later line closes no note.
            ["^[a\n[^foo %% b] {% ]\nc %}", 9],
            ["^[a\n[^foo %% b] {# ]\nc #}", 9],
            ["^[a\n[^foo %% b] `]\nc `", 9],
            ["^[a\n[^foo %% b] ``]\nc ` ]``", 9],
            ["^[a\n[^foo %% b] $`]\nc `$", 9],
            ["> ^[a\n> [^foo %% b] {% ]\n> c %}", 13],
            ["^[a\n[^foo %% b] {% ]\nc\nd %% ] %}", 9],
            // A blank label is none (C2-I-079), so its brackets are a pair that takes the label.
            ["^[a [^n [x][ ][k\nz %% b]]", 18],
            ["> ^[a [^n [x][ \n> ][k %% b]]", 21],
            // `[]` behind a pair without a key is no collapsed reference.
            ['^[a [^n [][][k %% b]]', 14],
            // The second comment cuts the label, so its brackets stay on the stack.
            ["^[a [^k %% b] {% x\nz %} [q][k [x %% c\n]]", 7],
            // An extension may start behind the atom, and it takes no label.
            ["^[a [^k %% b] {% x\nz %}:s[a][a[b]]", 7],
            ["^[a [^k %% b]{% x\nz %}:s[a][a[b]]", 7],
            ["^[a [^\r\n][^k [x %% b]]", 15],
            // The `]` below the comment closes the extension, which takes no label.
            ["^[a :s[[^k %% b][a[b]\n][a[b]]", 10],
            // In the note the caret pair is an ordinary one, so the braces in it open a comment.
            ["^[a [^k %% b] [^n {%][x[\nz %}[a[b]]", 7],
            // The pair in the note is the text of a complete reference, since the braces hide what would close the note.
            ["^[a [^n [x]][k %% b] {% x\n]] %}", 14],
            // `[q` and `[]` on the next line are a collapsed reference.
            ["^[a [^k %% b] [q\n][][a[b]]", 7],
            ["^[a [^k %% b] [^{%[\n]%}", 7],
            // Both openers are text, so the pair that starts at the second is ordinary.
            ["^[a [^[^n [x]][k %% b] {% x\n]] %}", 16],
            ["^[a [^n [x[x]]][k %% b] {% x\n]] %}", 17],
            ["^[a [^k %% b] [\nx\n][][a[b]]", 7],
            // Only the caret pairs in the note that is text are ordinary.
            ['^[a ^[q][k %% b] [^foo [x]]', 10],
            // The outer pair takes no label from inside the second note.
            ['^[a][u ^[b [x][k %% b]]]', 16],
            // The last line starts with a greater-than sign of the content, so no comment fills it.
            ["^[a [^k %% b] {% x\ny %} {% ]\n> %% c %}", 7],
            // A code span that starts in the comment text hides the `]` behind it, so the note never closes.
            ["^[note\n[^a %% b] `foo\n]` ", 10],
            // The outer note is text, so the note in it holds a full reference (C2-I-089).
            ['^[n][a ^[see [^x][label %% b]]]', 23],
            ['^[n][a ^[see [^x][label %% b]]](url)', 23],
            ['^[a [^x ^[a [x]][k %% b]', 18],
            ['^[a ^[inner][a %% b][a[b]]', 14],
            // Outside a quote the line that starts with `>` is text of the braced comment (C2-B-138).
            ["^[see [^a %% b] {% ]\n> %% remark\n> c %}", 9],
            ['^[note :s[[^a %% b]][x](a]b)', 13],
            ['^[note [^a %% b][[x][y](a]b)', 10],
            // The label of an image behind a comment in a note.
            ["^[a [^k %% b] ]\n![i][k %% b]", 22],
            ["^[a [^k %% b] ]\n![i][k %% b]{.a}", 22],
            // The comment read as text completes no key of a definition.
            ["^[a [^k %% b] ![x %%\ny %% ] [^x][a[b]]\n\n[x x% y %%]: u", 7],
            // The percent signs in the comment are part of the key of the image.
            ["^[a [^x [k][l %% b] [^x][a[b] ![x %%\ny %% ] [^x][a[b]\n]]\n\n[x %% y %%]: u", 13],
            ["^[a [^x [k][l %% b] [^x][a[b] ![x \\] %%\ny %% ] [^x][a[b]\n]]\n\n[x \\] %% y %%]: u", 13],
            // Only a cell takes the backslash off the bar in the key.
            ["| ![x\\| %% ] ^[hi] [x][a %% b] |\n\n[x| %%]: u", 24],
            // A caption is a content of its own.
            ["| a |\n^ ^[see [^x][label %% b]]", 24],
            // The alt of the image takes the comment before the label as source (C2-I-074).
            ["![x %% ][\n> %% b]", 11],
            ["> ![x %% ][\n> > %% b]", 15],
            ["> | a |\n>  ^ [x][k\n>   %% b]", 23],
            ["- == [x][k\n   %% b]", 14],
            ["| a |\n^ [x][k\n  > %% b]", 17],
            ["   {#id}\n== [x][k\n %% b]", 19],
            [" \t== [x][k\n     %% b]", 16],
            ["## [x][k\n  %% b]", 11],
            [":: t\n: == ![x %% ][\n   %% b]", 23],
            ["- > == [x][k\n  >  %% b]", 18],
            ["[^a>b]: == [x][k\n         %% b]", 26],
            ["[^a\\]>b]: == [x][k\n           %% b]", 30],
            ["> \t== [x][k\n  > \t%% b]", 17],
            [". == ![x %% ][\n   %% b]", 18],
            ["== ![x\n%% alt](url) [x][k %% b]", 25],
            ["- [>] == [x][k\n       %% b]", 22],
            ["- a\n+\n| a |\n\t^ [x][k\n   %% b]", 24],
        ];
        foreach ($cases as $case) {
            yield $case[0] => $case;
        }
    }

    #[DataProvider('reported')]
    public function testCommentInsideALabelIsReported(string $source, int $offset): void
    {
        self::assertSame([$offset], self::offsets($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notReported(): iterable
    {
        $sources = [
            '![a `][` %% b]',
            '[x][][ %%]',
            '[x][k][a %% b]',
            '[^x][ %%]',
            '![^a %% b]',
            '[x][@bob %% b]',
            '[x][a `]` %% b]',
            '[x] %% see [other][100%]',
            '| [ | ][k %% b] |',
            "a `b\n[x][k %% b]\nc`",
            '[^][k %% b]',
            '[x][a ` %% ` [ %% b]',
            '*word*{title="[^a ["} %% b]',
            '[x][a ` %% ]` %% b]',
            ':formula[^log[2 %% y]]',
            ':s[x][k %% b]',
            '| [x][a[ | %% b]',
            ':alpha:{.a}:s[^log[2 %% y]]',
            ':' . str_repeat('s', 300) . '[^log[2 %% y]]',
            "| a | b |\n+ [x][[ | y %% z] |",
            'foo {% a %}:s[x][k %% b]',
            '\\:{% a %}:s[x][k %% b]',
            '`a`:s[x][k %% b]',
            '{^^[a [x][^k %% b]]^}',
            '\\\\:s[x][k %% b]',
            '\\::s[x][k %% b]',
            '\\\\\\::s[x][k %% b]',
            "[x][a `\u{A0}%% ` [ %% b]",
            // A note that opened on an earlier line holds the caret bracket, also where it closes behind the comment.
            "^[note\n[^foo %% b]\n]]",
            "^[note\n[^foo %% b]\n]",
            "- ^[note\n  [^foo %% b]\n  ]]",
            // The outer opener is text, so the inner one is a note, and a note takes no label.
            '^[see ^[inner][a %% b]',
            "^[see\n^[inner][a %% b]",
            // The note would close only because the caret pair in it opens, so both are text (C2-I-089).
            '^[[^a %% [b]]',
            // The label in it takes the only closer, so `^[` is text and `[^n]` a footnote reference.
            '^[a [^n][k %% b]',
            '^[see [^a %% b] {# [ #}]',
            "^[a\n[^n][k %% b] [[\n]]",
            '^[a [^x][a[b] [^k %% b]]',
            '^[[^foo %% b][^n][^ ]',
            '^[note [^n [x] [^foo %% b]]',
            "^[a [^n [x] [^q %% b]\n]",
            // The note closes, and in it `[^n][x]` is a complete reference.
            "^[a [^n][x][k\ny %% b]]",
            "^[note [^foo %% b]\n[^n [x]]",
            // The bracket before the comment is a pair, so the text behind it is a label, taken whole (C2-I-076).
            '^[a [^k %% b][a[b]]',
            '| ^[a [^k %% b][a[b]] | c |',
            '^[a [^k %% b][a[b]]' . str_repeat('%', 100),
            // The second percent sign closes the braced comment.
            "^[a [^k %% b] {% 100%%} ]\n{% c %}",
            "^[a [^k %% b] `\nx ` ![x %% ] `\n[^z][a[b]]\n\n[x %%]: u",
            "^[a [^k %% b]\n![x %% ][ ] [^x][a[b]]\n\n[x %%]: u",
            '![^[a][b %% c]][q %% t]',
            '![^[a][b %% c]{.a}][q %% t]',
            "![picture\n           ^[a][b %% c]{.a}][q %% t]",
            '![\\]^[a][b %% c]{.a}][q %% t]',
            // The definition makes the image one, so the percent signs in it start no comment.
            "^[a [^k %% b]\n![x %% ] [^x][a[b]]\n\n[x %%]: u",
            "- > ^[a [^k %% b][a[b\n  > ]]",
            '= ^[a [^k %% b][a[b]]',
            '^[a [u [^k %% b] c][a[b]]',
            '^[a :s[[^k %% b][a[b]]]',
            '^[a [^k %% b][a[b]][x]',
            "^[a [^k %% b][a[b\n]]",
            // The atom ends before the `]` that closes the note, and none crosses a line that a comment fills.
            "^[a\n[^foo %% b] {% ]\nc %} ]",
            "^[a\n[^foo %% b] `]\nc ` d %% e\n]",
            "^[a\n[^foo %% b] {% ]\n%% c %}",
            // `[x][q]` is a complete reference once the note is text (C2-I-089), and a reference takes no label.
            "^[a [^n [x][q][k\nz %% b]]",
            '^[a [^n [x][q][k %% b]]',
            '^[a [^n ][q][k %% [k]]',
            "^[a [^n x][][k\nz %% b]]",
            // The pair opens before the atom and takes a label behind it.
            "^[a [u [^k %% b] {% x\nz %} c][a[b]]",
            "^[a [u [^k %% b] {% x\nz %} c\nd\n][a[b]]",
            "^[a [u [^k %% b] {% x\nz %} c][a[b]]" . str_repeat(' word', 100),
            "^[a [^k %% b] x{% x\nz %}:s[a][a[b]]",
            // A label that wraps and holds only space is none (C2-I-079), so its brackets take the next one.
            "^[a [^k %% b] [q][\n][a[b]]",
            "^[a [^k %% b][^\n]",
            '^[a [^n [x]][^q][k %% b]',
            // The second percent signs stand in the source of an image, where no comment starts (C2-I-074).
            "^[a [^k %% b] [q]\n![img\nx %% ](u)]",
            // The outer note stays open, so the inner one is a note, and a note takes no label.
            '^[a ^[n [^m][a[b]][k %% b][a[b]]',
            "^[a [^k %% b] ^[q\n][a[b\n]]",
            // The pair that wraps has no key, so `[]` behind it is a pair that takes the label.
            "^[a [^k %% b] :\n[\n][][a[b]]",
            "> ^[a [^k %% b] {% ]\n> y\\\n> %% c %}",
            // The second comment takes the braces that look like an atom.
            "^[a [^k %% b] {% x\nz %} y %% {%\nc ] %}",
            '^[note [^a %% b][part [1]]',
            // The construct behind the braced comment runs past the line that the comment ends on.
            "^[note [^a %% b] {% ]\n%} [x][a\n[b]]",
            "^[note [^a %% b] {% ]\nc %} [x\ny](link) ]",
            "^[note [^a %% b] {% 100%%} ]\nx %}",
            "^[note [^a %% b] {% ]\nx %} {% [\n>%% text\nx %} ]",
            // An image, also one in a code span, leaves the note behind or before it to the parse.
            "^[a [^k %% b][a[b]]\n`![ %%`",
            '![a](u) ^[a [^k %% b][a[b]]',
            "^[a [^k %% b][a[b]]\n![x %% ]\n\n[x %%]: u",
            // Here `>` is text, so the comment does not fill its line.
            "^[a [^k\n> %% b][a[b]]",
            "- ^[a [^k\n  > %% b][a[b]]",
            "| a |\n^ ^[a [^k %% b][a[b]]",
            "> | a |\n> ^ ^[a [^k\n>   c %% b][a[b]]",
            // Comments that hide no `]` do not count against the budget.
            "^[a [^k %% b][a[b]]\n" . str_repeat("text %% x\n", 4) . str_repeat('a', 800),
            // The text of the comment closes an image, whose alt holds no label (C2-I-074).
            '![(u)[^a %% b] > %% b][a[b]]',
            '| a | ![[^a %% b]{# ][a[b]][x]][k [x][q] |',
            '![k [^a %% b] c](u)',
            "![x %% ] [\n> %% b]",
            // As text the comment no longer ends the braces before it, which then hold it (C2-B-138).
            "{% [x][k\n%% b]\n%} ^[hi]",
            "> {% [x][k\n> %% b]\n> %} ^[hi]",
            "a {% [^x\n%% b]\nc %}",
            // Only the key of a definition counts, not its tooltip or a long destination.
            "^[a [^k %% b][a[b]] ![x %% ]\n\n[x %%]: u \"%%\"",
            "^[a [^k %% b][a[b]] ![x %% ]\n\n[x %%]: /" . str_repeat('l', 300),
            "^[a [^k %% b]\n![x %% ] [^x][a[b]]\n\n{title=\"]\"}\n[x %%]: u",
            "^[a [^k %% b][a[b]] ![x %% ]\n\n[abcdefghijklmnopqrstvwxyz %%]: z",
            // As text a line that is not indented past the marker ends the caption or the heading (C2-B-234).
            "| a |\n^ ![x %% ][\n%% b]",
            "> | a |\n>  ^ [x][k\n>  %% b]",
            "- == [x][k\n  %% b]",
            "> | a |\n> ^ ![x %% ][\n%% b]",
            "^[a [^k %% b]\n![^x %% ] [^x][a[b]]\n\n[ ^x %%]: u",
            "^[a [^k %% b]\n![x %% \\ ] [^x][a[b]]\n\n[x %% \\ ]: u",
            "- > == [x][k\n  > %% b]",
            ":: [x][k\n%% b]\n: d",
            "a. == ![x %% ][\n %% b]",
            "> a\n+\n== ![x %% ][\n> %% b]",
            "> a\n+\n- > == ![x %% ][\n>  %% b]",
            "- [x] +         \n== ![x %% ][\n %% b]",
            "^[a [^k %% b][a[b]] ![x %% ]\n\n[x %%]: u\n"
                . implode("\n", array_map(static fn (int $n): string => "[@$n %%]: /", range(0, 20))),
            "- [x] +\n== ![x %% ][\n %% b]",
            "== ^[a [^k\n\t> %% b][a[b]]",
            "[^ab\tc]: == ![x %% ][\n          %% b]",
            "> == ^[a [^k\n>  > %% b][a[b]]",
            "^[a [^k %% b][a[b]] ![x %% ]\n\n[x %%]: u\n"
                . implode("\n", array_map(static fn (int $n): string => "[$n %%]: /", range(0, 21))),
        ];
        foreach ($sources as $source) {
            yield $source => [$source];
        }
    }

    /**
     * The block pass tells which lines a heading, a caption or a term holds, and where the text of each starts (carve#8547).
     *
     * @return iterable<string, array{string, list<int>}>
     */
    public static function linesOfTheBlockPass(): iterable
    {
        $cases = [
            // The marker behind a tab.
            ["\t== [x][k\n\t%% b]", []],
            ["\t== [x][k\n\t %% b]", [12]],
            ["\t== ![x %% ][\n\t %% b]", [16]],
            ["| a |\n\t^ [x][k\n\t%% b]", []],
            ["\t:: [x][k\n\t%% b]\n\t: d", []],
            // A quote inside an item.
            ["- > == ![x %% ][\n  >  %% b]", [22]],
            ["- > == ![x %% ][\n  > %% b]", []],
            ["- > == ![x %% ][\n>  %% b]", []],
            ["- > | a |\n  > ^ ![x %% ][\n  >  %% b]", [31]],
            // A marker with attributes, a footnote key with a `>`, and a block attached with `+`.
            ["-{.a} == ![x %% ][\n      %% b]", []],
            ["-{.a} == ![x %% ][\n       %% b]", [26]],
            ["[^a>b]: == ![x %% ][\n         %% b]", [30]],
            ["- a\n+\n== ![x %% ][\n%% b]", []],
            ["- a\n+\n== ![x %% ][\n %% b]", [20]],
            ["> a\n+\n{#id}\n   == ![x %% ][\n >     %% b]", [35]],
            // The `>` of a lazy line is text.
            ["- > {% ![x\n> %% foo\n%} %% ][\n%% b]", []],
            ["- > {% ![x\n  > %% foo\n%} %% ][\n%% b]", [31]],
        ];
        foreach ($cases as [$source, $offsets]) {
            yield $source => [$source, $offsets];
        }
    }

    /**
     * @param string $source
     * @param list<int> $offsets
     */
    #[DataProvider('linesOfTheBlockPass')]
    public function testCommentIsReadOnTheLinesOfTheBlockPass(string $source, array $offsets): void
    {
        self::assertSame($offsets, self::offsets($source));
    }

    #[DataProvider('notReported')]
    public function testCommentOutsideALabelIsNotReported(string $source): void
    {
        self::assertSame([], self::offsets($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function longLines(): iterable
    {
        yield 'closers' => ['^[hi] ' . str_repeat(']', 200000)];
        yield 'closers in a code span and a label that wraps' => ['`' . str_repeat(']', 550000) . "` ^[a [^k %% b] [q][a\nz]]\n\n"];
        yield 'note openers' => ['^[hi] ' . str_repeat('^[', 200000)];
        yield 'image openers' => ['^[hi] ' . str_repeat('![', 1000000)];
    }

    public function testALongCommentStaysInMemory(): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame([11], self::offsets('^[hi] [x][k %% b] ' . str_repeat('[x](u)', 70000)));
        self::assertLessThan(48 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[DataProvider('longLines')]
    public function testManyBracketsStayInMemory(string $start): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame([strlen($start) + 6], self::offsets($start . ' [x][k %% b]'));
        self::assertLessThan(48 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testParseLimitCountsOnlyTheContent(): void
    {
        $source = '^[ [^k %%][a[b]]' . str_repeat("\n[x][key %% abc]", 15);
        self::assertSame(256, strlen($source));
        self::assertSame(range(24, 248, 16), self::offsets($source));
    }

    public function testRestoredPreparedParseReadsTheSameLines(): void
    {
        foreach (["== [x][k\n%% b]", "- > == ![x %% ][\n  >  %% b]"] as $source) {
            $prepared = Carve::prepareLint($source);
            $restored = unserialize(serialize($prepared));
            self::assertInstanceOf(PreparedLint::class, $restored);
            self::assertEquals(Carve::lint($prepared), Carve::lint($restored), $source);
        }
    }

    /**
     * C2-B-190: at 200 containers a line opens no block, so it stays in the content (#7706).
     */
    public function testAContentAtTheContainerLimitIsReadAtItsDepth(): void
    {
        foreach (['::: text', '- x', '> q', '1. x', ': x'] as $line) {
            $prefix = str_repeat('> ', 200);
            $source = $prefix . "![x %% ][\n{$prefix}{$line}\n{$prefix}%% b]";
            $this->assertSame([(int)strrpos($source, '%%')], self::offsets($source), $line);
        }
        $prefix = str_repeat('> ', 199);
        $this->assertSame([], self::offsets("{$prefix}![x %% ][\n{$prefix}::: text\n{$prefix}%% b]"));
        // A list takes two levels, a quote one.
        $prefix = str_repeat('- ', 100);
        $indent = str_repeat(' ', 200);
        $source = "{$prefix}![x %% ][\n{$indent}::: text\n{$indent}%% b]";
        $this->assertSame([(int)strrpos($source, '%%')], self::offsets($source));
    }

    public function testAPreparedParseKeepsTheAnswers(): void
    {
        $prepared = Carve::prepareLint("== ![x %% ][\n %% b]\n\n[a %% b]");
        $comments = array_values(array_filter(
            iterator_to_array((new NodeWalker($prepared->document()))->walk(), false),
            static fn (Node $node): bool => $node instanceof Comment,
        ));
        $kept = TypedSources::origin($prepared->document())?->labelAnswers;
        $this->assertNotNull($kept);
        $first = Carve::lint($prepared);
        $answers = array_map($kept->of(...), $comments);
        $this->assertSame([false, true, false], $answers);
        $this->assertEquals($first, Carve::lint($prepared));
        $this->assertEquals($first, Carve::lint(unserialize(serialize($prepared))));
        // The next lint reads the kept answers.
        $kept->keep($comments[1], false);
        $this->assertCount(count($first) - 1, Carve::lint($prepared));
    }

    /**
     * C2-I-072: a defined shortcut in a long content (#7713).
     */
    public function testADefinedShortcutLeavesTheLabel(): void
    {
        $links = str_repeat('[x](u) ', 200);
        $this->assertSame([14], self::offsets("![a %% [\n] ][k %% b]\n[s] {$links}\n\n[s]: u"));
        $this->assertSame([14], self::offsets("![a %% [\n] ][k %% b]\n![s] {$links}\n\n[S]: u"));
        $this->assertSame([14], self::offsets("![a %% [\n] ][k %% b]\n[s] {$links}"));
        // The labels behind a closed image leave the second reads to the comment in an open one.
        $source = "![i %% ](u) [s] {$links}\n" . str_repeat("[x][k %% ]\n", 4) . "![x %% ][\n%% b]\n\n[s]: u";
        $this->assertContains(1471, self::offsets($source));
    }

    /**
     * Definitions the content does not use leave its reading alone.
     */
    public function testOtherDefinitionsChangeNoReading(): void
    {
        $this->assertSame([], self::offsets("| a\\| ^[a [^k %% b][a[b]] |\n\n[unrelated|bar]: u"));
        $this->assertSame([], self::offsets("^[a [^k %% b][a[b]] ![x %% ]\n\n[@a %% b %%]: u"));
        // A bar in code needs no backslash in a cell.
        $this->assertSame([28], self::offsets("| a\\| ![`|` %% ] ^[hi] [x][a %% b] |\n\n[`|` %%]: u"));
        $percents = implode('%', str_split('abcdefghijklmnopqrstuvwxyz0123456789')) . '%';
        $this->assertSame([], self::offsets("^[a [^k %% b][a[b]]\n\n[{$percents}]: u"));
        $percents = implode('% ', str_split('abcdefghijklmnopqrstuvwxyz0123456789')) . '%';
        $this->assertSame([], self::offsets("^[a [^k %% b][a[b]]\n\n[{$percents}]: u"));
        $this->assertSame([21], self::offsets("![x% %% ] ^[hi] [x][a %% b]\n\n[x% %%]: u\n[{$percents}]: u"));
        $percents .= ' ' . strtoupper($percents);
        $this->assertSame([], self::offsets("^[a [^k %% b][a[b]]\n\n[{$percents}]: u"));
        $this->assertSame([14], self::offsets("![a %% [\n] ][k %% b]\n\n[{$percents}]: u"));
    }

    public function testALongKeyOfPercentSignsStaysInMemory(): void
    {
        $source = "[x][a %% b]\n\n[" . str_repeat('x%', 1000000) . ']: u';
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->assertSame([5], self::offsets($source));
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * C2-I-118: with 200 marks open the bracket in front of the label is text (#7698).
     */
    public function testADepthCapLeavesNoLabel(): void
    {
        $open = str_repeat('*a ', 200);
        $this->assertSame([], self::offsets($open . '[x][k %% b]'));
        $this->assertSame([], self::offsets($open . "[x][k\nz %% b]"));
        $this->assertSame([], self::offsets('> ' . $open . "[x][k\n> z %% b]"));
        $this->assertSame([602], self::offsets(str_repeat('*a ', 199) . '[x][k %% b]'));
        $this->assertSame([607], self::offsets($open . 'b*[x][k %% b]'));
        // A footnote reference is no opener, and the `]` closes the last bracket that opened.
        $this->assertSame([603], self::offsets($open . '[^k %% b]'));
        $this->assertSame([205], self::offsets(str_repeat('[', 200) . '[x][k %% b]'));
        // A defined shortcut takes its mark off the stack.
        $this->assertCount(1, self::offsets('[*a] ' . str_repeat('*a ', 199) . "[x][k %% b]\n\n[*a]: /abc"));
        // Many comments are not read again one by one.
        $this->assertSame([], self::offsets($open . str_repeat("[x][k %% b]\n", 1000)));
        $this->assertCount(1000, self::offsets(str_repeat("[x\ny][k %% b]\n", 1000)));
    }

    public function testALabelMayOpenBehindACommentThatTurnsIntoAlt(): void
    {
        $this->assertSame([14], self::offsets("![a %% [\n] ][k %% b]"));
        $this->assertSame([10], self::offsets("![[] %%][\n%%]"));
        $this->assertSame([17], self::offsets("x ![ %% [\n](u)][k %% b]"));
        // Comments behind a closed image leave the second reads to the ones that need them.
        $before = '![i](u) ' . str_repeat('a', 900) . "\n" . str_repeat("blah %% ]\n", 4);
        $this->assertSame([strlen($before) + 10], self::offsets($before . "![[] %%][\n%%]"));
        $before = '![i](u) ' . str_repeat('a', 900) . "\n" . str_repeat("[x][k %% ]\n", 4);
        $this->assertContains(strlen($before) + 10, self::offsets($before . "![[] %%][\n%%]"));
        $this->assertSame([619], self::offsets('![i %% ](u) [*a] ' . str_repeat('*a ', 199) . "[x][k %% b]\n\n[*a]: /abc"));
        $this->assertSame([], self::offsets("![ %%`\n]`x`][ %%]\n[`"));
    }
}
